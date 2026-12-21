<?php

namespace Tests\Feature;

use App\Actions\SyncAdhesionMembership;
use App\Models\AidantAdhesionForm;
use App\Models\AppSetting;
use App\Models\Coupon;
use App\Models\FormSubmission;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\FormSubmissionAdminNotification;
use App\Notifications\FormSubmissionConfirmationNotification;
use App\Services\CawlPaymentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

class RenewalTest extends TestCase
{
    use RefreshDatabase;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-28 10:00');
        Notification::fake();

        $this->member = $this->memberFrom([
            'email' => 'Marie@Exemple.fr',
            'prenom' => 'Marie',
            'nom' => 'Dupont',
            'aidants' => [['prenom' => 'Marie', 'nom' => 'Dupont', 'email' => 'Marie@Exemple.fr', 'departement' => '75', 'phone' => null]],
            'aides' => [['aide_genre' => 'homme', 'aidant_type' => 'parent_handicap']],
            'impacts' => ['Isolement social'],
            'don_amount_cents' => 5000,
        ]);
    }

    // ─── Page ───────────────────────────────────────────────────────────────────

    public function test_page_is_prefilled_from_the_latest_form_with_the_default_renewal_coupon(): void
    {
        Coupon::factory()->forRenewal()->asDefault()->create(['code' => 'RENOUV10', 'discount_cents' => 1000]);

        $this->get($this->member->renewalUrl(2027))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('forms/adhesion')
                ->where('renewal.year', 2027)
                ->where('renewal.memberName', 'Marie')
                ->where('renewal.paymentFailed', false)
                ->where('membershipFeeCents', 2000)
                ->where('prefillData.aidants.0.email', 'marie@exemple.fr')
                ->where('prefillData.aidants.0.departement', '75')
                ->where('prefillData.impacts', ['Isolement social'])
                ->where('prefillData.coupon_code', 'RENOUV10')
                ->where('prefillData.coupon_discount_cents', 1000)
                ->where('prefillData.don_amount', '')
                ->where('prefillData.consents_rgpd', false)
                ->where('prefillData.declaration_honneur', false));
    }

    public function test_page_handles_older_forms_without_a_list_of_aidants(): void
    {
        $member = $this->memberFrom(['email' => 'luc@exemple.fr', 'prenom' => 'Luc', 'nom' => 'Bernard', 'departement' => '69']);

        $this->get($member->renewalUrl(2027))->assertInertia(fn ($page) => $page
            ->where('prefillData.aidants.0.nom', 'Bernard')
            ->where('prefillData.aidants.0.departement', '69')
            ->where('prefillData.coupon_code', ''));
    }

    public function test_link_only_opens_the_member_and_year_it_was_made_for(): void
    {
        $other = $this->memberFrom(['email' => 'luc@exemple.fr', 'prenom' => 'Luc', 'nom' => 'Bernard']);
        $url = $this->member->renewalUrl(2027);

        foreach ([
            str_replace("/{$this->member->id}/2027", "/{$other->id}/2027", $url),
            str_replace('/2027?', '/2028?', $url),
            strtok($url, '?'),
        ] as $forgedUrl) {
            $this->get($forgedUrl)->assertForbidden()
                ->assertInertia(fn ($page) => $page->component('forms/renewal-status')->where('status', 'invalid')->missing('prefillData'));
            $this->post($forgedUrl, $this->payload())->assertForbidden();
        }

        $this->assertSame(0, $this->renewals()->count());
    }

    public function test_link_works_until_the_end_of_the_year_in_paris(): void
    {
        $url = $this->member->renewalUrl(2027);

        $this->travelTo('2027-12-31 22:59:00');
        $this->get($url)->assertOk();

        $this->travelTo('2027-12-31 23:01:00');
        $this->get($url)->assertForbidden();
    }

    public function test_link_works_on_another_domain_name(): void
    {
        $this->get(str_replace('://', '://www.', $this->member->renewalUrl(2027)))->assertOk();
    }

    public function test_personal_pages_are_neither_tracked_nor_cached(): void
    {
        AppSetting::query()->create(['key' => 'gtm_container_id', 'value' => 'GTM-TEST']);

        $this->get(route('forms.adhesion.page'))->assertSee('googletagmanager.com');

        $response = $this->get($this->member->renewalUrl(2027))->assertDontSee('googletagmanager.com')->assertSee('noindex', false);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    // ─── Payment ────────────────────────────────────────────────────────────────

    public function test_paid_renewal_creates_next_years_membership(): void
    {
        $admin = User::factory()->admin()->create();
        $coupon = Coupon::factory()->forRenewal()->asDefault()->create(['code' => 'RENOUV10', 'discount_cents' => 1000]);
        $this->mockCawl(1500, 'CAPTURED');

        $this->post($this->member->renewalUrl(2027), $this->payload(['coupon_code' => 'RENOUV10', 'don_amount' => '5']))
            ->assertRedirect('https://payment.example/checkout');

        $renewal = $this->renewals()->sole();
        $this->assertSame(AidantAdhesionForm::STATUS_PENDING_PAYMENT, $renewal->status);
        $this->assertSame($coupon->id, $renewal->coupon_id);
        $this->assertSame('69', $renewal->departement);
        $this->assertFalse($this->member->hasMembershipFor(2027));

        $this->returnFromPayment()->assertInertia(fn ($page) => $page->component('payment/success'));

        $membership = $this->member->memberships()->where('year', 2027)->sole();
        $this->assertSame($renewal->id, $membership->aidant_adhesion_form_id);
        $this->assertSame(1500, $membership->amount_paid_cents);
        $this->assertSame(1, Member::count());
        $this->assertTrue($this->member->hasMembershipFor(2026));
        $this->assertSame(1, $coupon->completedAdhesions()->count());

        Notification::assertSentOnDemandTimes(FormSubmissionConfirmationNotification::class, 1);
        Notification::assertSentTo($admin, FormSubmissionAdminNotification::class, fn ($notification) => str_contains(
            (string) $notification->toMail($admin)->render(), 'Renouvellement d&#039;adhésion',
        ));
    }

    public function test_failed_payment_returns_to_the_renewal_page_and_resumes_the_same_form(): void
    {
        $this->mockCawl(3000, 'CANCELLED');
        $url = $this->member->renewalUrl(2027);

        $this->post($url, $this->payload(['don_amount' => '10']));
        $this->returnFromPayment()->assertRedirect($url);

        $this->get($url)->assertInertia(fn ($page) => $page
            ->component('forms/adhesion')
            ->where('renewal.paymentFailed', true)
            ->where('prefillData.don_amount', '10.00')
            ->where('prefillData.consents_rgpd', true)
            ->where('prefillData.aidants.0.departement', '69'));

        $this->post($url, $this->payload(['don_amount' => '10']));

        $this->assertSame(1, $this->renewals()->count());
        $this->assertSame(2, Payment::count());
        $this->assertSame(1, FormSubmission::where('formable_id', $this->renewals()->sole()->id)->count());
        $this->assertFalse($this->member->hasMembershipFor(2027));
    }

    public function test_coupon_covering_the_fee_renews_without_payment(): void
    {
        Coupon::factory()->forRenewal()->create(['code' => 'OFFERT', 'discount_cents' => 2000]);
        $url = $this->member->renewalUrl(2027);

        $this->post($url, $this->payload(['coupon_code' => 'OFFERT']))->assertRedirect($url);

        $this->assertTrue($this->member->hasMembershipFor(2027));
        Notification::assertSentOnDemandTimes(FormSubmissionConfirmationNotification::class, 1);
    }

    public function test_failed_donation_does_not_undo_a_free_renewal(): void
    {
        Coupon::factory()->forRenewal()->create(['code' => 'OFFERT', 'discount_cents' => 2000]);
        $this->mockCawl(500, 'CANCELLED');
        $url = $this->member->renewalUrl(2027);

        $this->post($url, $this->payload(['coupon_code' => 'OFFERT', 'don_amount' => '5']));
        $this->returnFromPayment()->assertRedirect($url);

        $this->get($url)->assertInertia(fn ($page) => $page->where('status', 'renewed')->where('donationFailed', true));
        $this->assertTrue($this->member->hasMembershipFor(2027));
    }

    // ─── Rules ──────────────────────────────────────────────────────────────────

    public function test_a_member_cannot_renew_the_same_year_twice(): void
    {
        Membership::factory()->create(['member_id' => $this->member->id, 'year' => 2027]);
        $url = $this->member->renewalUrl(2027);

        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->component('forms/renewal-status')
            ->where('status', 'renewed')
            ->where('donationFailed', false));
        $this->post($url, $this->payload())->assertRedirect($url);

        $this->assertSame(0, $this->renewals()->count());
    }

    public function test_email_and_name_sent_by_the_browser_are_ignored(): void
    {
        $this->mockCawl(2000, 'CAPTURED');
        $payload = $this->payload(['email' => 'autre@exemple.fr', 'nom' => 'Autre', 'prenom' => 'Paul']);
        $payload['aidants'][0] = [...$payload['aidants'][0], 'email' => 'autre@exemple.fr', 'nom' => 'Autre', 'prenom' => 'Paul'];

        $this->post($this->member->renewalUrl(2027), $payload);
        $this->returnFromPayment();

        $renewal = $this->renewals()->sole();
        $this->assertSame(['marie@exemple.fr', 'Dupont', 'Marie'], [$renewal->email, $renewal->nom, $renewal->prenom]);
        $this->assertSame('marie@exemple.fr', $renewal->aidants[0]['email']);
        $this->assertSame($this->member->id, $renewal->member_id);
        $this->assertSame(1, Member::count());
    }

    public function test_refused_coupon_is_an_error_rather_than_a_higher_price(): void
    {
        Coupon::factory()->create(['code' => 'ADHESION']);
        Coupon::factory()->forRenewal()->expired()->create(['code' => 'EXPIRE']);

        foreach (['ADHESION', 'EXPIRE', 'INCONNU'] as $code) {
            $this->post($this->member->renewalUrl(2027), $this->payload(['coupon_code' => $code]))
                ->assertSessionHasErrors('coupon_code');
            $this->getJson(route('forms.renewal.validate-coupon', ['code' => $code]))->assertJson(['valid' => false]);
        }

        $this->assertSame(0, $this->renewals()->count());
    }

    public function test_renewal_coupon_can_be_checked(): void
    {
        Coupon::factory()->forRenewal()->create(['code' => 'RENOUV10', 'discount_cents' => 1000]);

        $this->getJson(route('forms.renewal.validate-coupon', ['code' => 'renouv10']))
            ->assertJson(['valid' => true, 'discount_cents' => 1000]);
    }

    public function test_admin_list_marks_renewals(): void
    {
        AidantAdhesionForm::factory()->renewalFor(2027)->create(['created_at' => now()->addMinute()]);

        $this->actingAs(User::factory()->admin()->create())->get(route('admin.adhesion.index'))
            ->assertInertia(fn ($page) => $page
                ->where('entries.data.0.renewal_year', 2027)
                ->where('entries.data.1.renewal_year', null));
    }

    // ─── Helpers ────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function memberFrom(array $attributes): Member
    {
        $form = AidantAdhesionForm::factory()->completed()->create($attributes);
        (new SyncAdhesionMembership)($form);

        return $form->member;
    }

    /**
     * @return Builder<AidantAdhesionForm>
     */
    private function renewals(): Builder
    {
        return AidantAdhesionForm::query()->where('kind', AidantAdhesionForm::KIND_RENEWAL);
    }

    private function mockCawl(int $expectedCents, string $status): void
    {
        $this->mock(CawlPaymentService::class, function (MockInterface $mock) use ($expectedCents, $status): void {
            $mock->shouldReceive('createHostedCheckout')
                ->withArgs(fn (int $cents): bool => $cents === $expectedCents)
                ->andReturnUsing(fn (): array => [
                    'hosted_checkout_id' => fake()->uuid(),
                    'redirect_url' => 'https://payment.example/checkout',
                    'returnmac' => 'mac',
                ]);
            $mock->shouldReceive('getHostedCheckoutStatus')->andReturn([
                'status' => $status,
                'status_code' => 0,
                'cawl_payment_id' => '9000030_1',
                'raw' => [],
            ]);
        });
    }

    private function returnFromPayment(): TestResponse
    {
        return $this->get('/payment/return?hostedCheckoutId='.Payment::latest('id')->first()->hosted_checkout_id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'declaration_honneur' => true,
            'consents_rgpd' => true,
            'aidants' => [['nom' => 'Dupont', 'prenom' => 'Marie', 'email' => 'marie@exemple.fr', 'departement' => '69']],
            'aides' => [['aide_genre' => 'homme', 'aidant_type' => 'parent_handicap']],
        ], $overrides);
    }
}
