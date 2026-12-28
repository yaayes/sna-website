<?php

namespace Tests\Feature;

use App\Actions\SyncAdhesionMembership;
use App\Models\AidantAdhesionForm;
use App\Models\AppSetting;
use App\Models\Coupon;
use App\Models\FormAccessToken;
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
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use OnlinePayments\Sdk\Domain\ErrorResponse;
use OnlinePayments\Sdk\ReferenceException;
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
                ->where('renewal.lastPayment', null)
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
        $response->assertHeader('Referrer-Policy', 'no-referrer');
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
        $this->assertConfirmationEmailSays('Votre adhésion 2027 est active.');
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
            ->where('renewal.lastPayment', 'failed')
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
        $this->assertConfirmationEmailSays('Votre adhésion 2027 est active.');
    }

    public function test_confirmation_email_only_announces_an_active_renewal(): void
    {
        $this->mockCawl(2000, 'IN_PROGRESS');
        $this->post($this->member->renewalUrl(2027), $this->payload());

        $unpaidRenewal = FormSubmission::where('formable_id', $this->renewals()->sole()->id)->sole();
        $adhesion = FormSubmission::factory()->create([
            'formable_type' => AidantAdhesionForm::class,
            'formable_id' => $this->member->adhesionForms()->where('kind', AidantAdhesionForm::KIND_ADHESION)->sole()->id,
        ]);

        $this->assertStringNotContainsString('est active', $this->confirmationEmail($unpaidRenewal));
        $this->assertStringNotContainsString('est active', $this->confirmationEmail($adhesion));
    }

    public function test_confirmation_email_of_a_renewal_is_about_the_renewal(): void
    {
        Coupon::factory()->forRenewal()->create(['code' => 'OFFERT', 'discount_cents' => 2000]);
        $this->post($this->member->renewalUrl(2027), $this->payload(['coupon_code' => 'OFFERT']));

        $submission = FormSubmission::where('formable_id', $this->renewals()->sole()->id)->sole();
        $mail = (new FormSubmissionConfirmationNotification($submission, 'access-token'))->toMail(new \stdClass);
        $html = (string) $mail->render();

        $this->assertSame('Votre adhésion au SNA pour 2027 est renouvelée', $mail->subject);
        $this->assertStringContainsString('Adhésion 2027 renouvelée', $html);
        $this->assertStringNotContainsString('Accusé de réception', $html);
        $this->assertSame(1, substr_count($html, 'Merci'));
        $this->assertStringContainsString('Bien cordialement,<br>Syndicat National des Aidants', $html);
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

    public function test_free_renewal_is_confirmed_even_if_the_donation_is_abandoned(): void
    {
        $admin = User::factory()->admin()->create();
        Coupon::factory()->forRenewal()->create(['code' => 'OFFERT', 'discount_cents' => 2000]);
        $this->mockCawl(500, 'IN_PROGRESS');

        $this->post($this->member->renewalUrl(2027), $this->payload(['coupon_code' => 'OFFERT', 'don_amount' => '5']));

        Notification::assertSentOnDemand(
            FormSubmissionConfirmationNotification::class,
            fn (FormSubmissionConfirmationNotification $notification): bool => $notification->toMail(new \stdClass)->viewData['paymentInfo'] === null,
        );
        Notification::assertSentTo(
            $admin,
            fn (FormSubmissionAdminNotification $notification): bool => $notification->toMail($admin)->viewData['paymentInfo'] === null,
        );
    }

    public function test_reopening_an_old_failed_payment_does_not_mention_a_donation(): void
    {
        $this->mockCawl(2000, 'CANCELLED', 'CAPTURED');
        $url = $this->member->renewalUrl(2027);

        $this->post($url, $this->payload());
        $this->returnFromPayment();
        $this->post($url, $this->payload());
        $this->returnFromPayment();

        $this->returnFromPayment(Payment::oldest('id')->first())->assertRedirect($url);
        $this->get($url)->assertInertia(fn ($page) => $page->where('status', 'renewed')->where('donationFailed', false));
    }

    public function test_fee_cancelled_before_a_free_renewal_is_not_reported_as_a_donation(): void
    {
        Coupon::factory()->forRenewal()->create(['code' => 'OFFERT', 'discount_cents' => 2000]);
        $this->mockCawl(2000, 'CANCELLED');
        $url = $this->member->renewalUrl(2027);

        $this->post($url, $this->payload());
        $this->returnFromPayment();
        $this->post($url, $this->payload(['coupon_code' => 'OFFERT']));

        $this->get($url)->assertInertia(fn ($page) => $page->where('status', 'renewed')->where('donationFailed', false));
    }

    public function test_failed_capture_does_not_renew_and_is_tried_again_without_a_second_payment(): void
    {
        $captureWorks = false;
        $this->mock(CawlPaymentService::class, function (MockInterface $mock) use (&$captureWorks): void {
            $mock->shouldReceive('createHostedCheckout')->once()->andReturn([
                'hosted_checkout_id' => 'hco', 'redirect_url' => 'https://payment.example/checkout', 'returnmac' => 'mac',
            ]);
            $mock->shouldReceive('getHostedCheckoutStatus')->andReturn([
                'status' => 'PENDING_CAPTURE', 'status_code' => 5, 'cawl_payment_id' => '9000030_1', 'raw' => [],
            ]);
            $mock->shouldReceive('capturePayment')->with('9000030_1', 2000)->andReturnUsing(function () use (&$captureWorks): void {
                throw_unless($captureWorks, new \RuntimeException('Capture failed'));
            });
        });
        $url = $this->member->renewalUrl(2027);

        $this->post($url, $this->payload());
        $this->returnFromPayment()->assertRedirect($url);
        $this->get($url)->assertInertia(fn ($page) => $page->where('renewal.lastPayment', 'awaiting_capture'));
        $this->post($url, $this->payload())->assertRedirect($url);

        $this->assertSame(1, Payment::count());
        $this->assertFalse($this->member->hasMembershipFor(2027));
        Notification::assertNothingSent();

        $captureWorks = true;
        $this->get($url)->assertInertia(fn ($page) => $page->where('status', 'renewed'));

        $this->assertTrue($this->member->hasMembershipFor(2027));
        Notification::assertSentOnDemandTimes(FormSubmissionConfirmationNotification::class, 1);
    }

    public function test_failed_capture_does_not_lock_the_member_out_once_the_checkout_expired(): void
    {
        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createHostedCheckout')->twice()->andReturnUsing(fn (): array => [
                'hosted_checkout_id' => fake()->uuid(), 'redirect_url' => 'https://payment.example/checkout', 'returnmac' => 'mac',
            ]);
            $mock->shouldReceive('getHostedCheckoutStatus')->once()->andReturn([
                'status' => 'PENDING_CAPTURE', 'status_code' => 5, 'cawl_payment_id' => '9000030_1', 'raw' => [],
            ]);
            $mock->shouldReceive('capturePayment')->once()->andThrow(new \RuntimeException('Capture failed'));
            $mock->shouldReceive('getPaymentStatus')->once()->with('9000030_1')->andReturn(['status' => 'CANCELLED', 'status_code' => 6]);
        });
        $url = $this->member->renewalUrl(2027);

        $this->post($url, $this->payload());
        $this->get('/payment/return?hostedCheckoutId='.Payment::sole()->hosted_checkout_id);
        $this->travelTo('2027-05-28 10:00');

        $this->get($url)->assertInertia(fn ($page) => $page->where('renewal.lastPayment', 'failed'));
        $this->post($url, $this->payload())->assertRedirect('https://payment.example/checkout');
    }

    public function test_expired_checkout_without_a_payment_is_not_checked(): void
    {
        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createHostedCheckout')->once()->andReturn([
                'hosted_checkout_id' => 'hco', 'redirect_url' => 'https://payment.example/checkout', 'returnmac' => 'mac',
            ]);
            $mock->shouldNotReceive('getHostedCheckoutStatus');
            $mock->shouldNotReceive('getPaymentStatus');
        });
        $url = $this->member->renewalUrl(2027);

        $this->post($url, $this->payload());
        $this->travel(4)->hours();

        $this->get($url)->assertInertia(fn ($page) => $page->where('renewal.lastPayment', 'unconfirmed'));
    }

    public function test_capture_confirmed_by_the_webhook_meanwhile_is_kept(): void
    {
        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createHostedCheckout')->andReturn([
                'hosted_checkout_id' => 'hco', 'redirect_url' => 'https://payment.example/checkout', 'returnmac' => 'mac',
            ]);
            $mock->shouldReceive('getHostedCheckoutStatus')->andReturn([
                'status' => 'PENDING_CAPTURE', 'status_code' => 5, 'cawl_payment_id' => '9000030_1', 'raw' => [],
            ]);
            $mock->shouldReceive('capturePayment')->once()->andReturnUsing(function (): void {
                Payment::query()->update(['status' => 'captured']);
            });
        });

        $this->post($this->member->renewalUrl(2027), $this->payload());
        $this->returnFromPayment()->assertInertia(fn ($page) => $page->component('payment/success'));

        $this->assertSame('captured', Payment::sole()->status);
    }

    public function test_capture_command_confirms_a_renewal_whose_first_capture_failed(): void
    {
        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createHostedCheckout')->andReturn([
                'hosted_checkout_id' => 'hco', 'redirect_url' => 'https://payment.example/checkout', 'returnmac' => 'mac',
            ]);
            $mock->shouldReceive('getPaymentStatus')->once()->andReturn(['status' => 'PENDING_CAPTURE', 'status_code' => 5]);
            $mock->shouldReceive('capturePayment')->once();
        });

        $this->post($this->member->renewalUrl(2027), $this->payload());
        Payment::sole()->update(['cawl_payment_id' => '9000030_1', 'status_code' => 5]);
        $this->travel(15)->minutes();

        $this->artisan('payments:capture-authorised --renewals')->assertSuccessful();

        $this->assertTrue($this->member->hasMembershipFor(2027));
        Notification::assertSentOnDemandTimes(FormSubmissionConfirmationNotification::class, 1);
    }

    public function test_return_url_does_not_give_the_personal_link_to_another_browser(): void
    {
        $this->mockCawl(2000, 'CANCELLED');
        $this->post($this->member->renewalUrl(2027), $this->payload());
        $this->flushSession();

        $this->returnFromPayment()->assertOk()
            ->assertInertia(fn ($page) => $page->component('forms/renewal-status')->where('status', 'payment_unconfirmed'))
            ->assertDontSee('signature=')
            ->assertDontSee('Dupont');
    }

    public function test_unfinished_payment_is_not_reported_as_failed_and_can_be_retried(): void
    {
        $this->mockCawl(2000, 'REDIRECTED');
        $url = $this->member->renewalUrl(2027);

        $this->post($url, $this->payload());
        $this->returnFromPayment()->assertRedirect($url);
        $this->get($url)->assertInertia(fn ($page) => $page->where('renewal.lastPayment', 'unconfirmed'));

        $this->post($url, $this->payload())->assertRedirect('https://payment.example/checkout');
        $this->assertSame(2, Payment::count());
    }

    public function test_cancelled_checkout_is_reported_as_failed(): void
    {
        $this->mockCawl(2000, 'CANCELLED_BY_CONSUMER');
        $url = $this->member->renewalUrl(2027);

        $this->post($url, $this->payload());
        $this->returnFromPayment();

        $this->get($url)->assertInertia(fn ($page) => $page->where('renewal.lastPayment', 'failed'));
    }

    public function test_retry_after_a_payment_that_went_through_does_not_charge_twice(): void
    {
        $this->mockCawl(2000, 'REDIRECTED', 'CAPTURED');
        $url = $this->member->renewalUrl(2027);

        $this->post($url, $this->payload());
        $this->returnFromPayment();
        $this->post($url, $this->payload())->assertRedirect($url);

        $this->assertSame(1, Payment::count());
        $this->assertTrue($this->member->hasMembershipFor(2027));
        Notification::assertSentOnDemandTimes(FormSubmissionConfirmationNotification::class, 1);
    }

    public function test_page_still_works_when_cawl_no_longer_knows_the_checkout(): void
    {
        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createHostedCheckout')->twice()->andReturnUsing(fn (): array => [
                'hosted_checkout_id' => fake()->uuid(), 'redirect_url' => 'https://payment.example/checkout', 'returnmac' => 'mac',
            ]);
            $mock->shouldReceive('getHostedCheckoutStatus')->andThrow(new ReferenceException(404, new ErrorResponse));
        });
        $url = $this->member->renewalUrl(2027);

        $this->post($url, $this->payload());
        $this->get($url)->assertOk();
        $this->post($url, $this->payload())->assertRedirect('https://payment.example/checkout');
    }

    public function test_member_cannot_pay_again_while_cawl_does_not_answer(): void
    {
        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createHostedCheckout')->once()->andReturn([
                'hosted_checkout_id' => 'hco', 'redirect_url' => 'https://payment.example/checkout', 'returnmac' => 'mac',
            ]);
            $mock->shouldReceive('getHostedCheckoutStatus')->andThrow(new \RuntimeException('CAWL is down'));
        });
        $url = $this->member->renewalUrl(2027);

        $this->post($url, $this->payload());
        $changed = $this->payload();
        $changed['aidants'][0]['commune'] = 'Nouvelle Commune';
        $this->post($url, $changed)->assertRedirect($url);
        $this->get($url)->assertInertia(fn ($page) => $page
            ->where('renewal.lastPayment', 'unverified')
            ->where('prefillData.aidants.0.commune', 'Nouvelle Commune'));

        $this->assertSame(1, Payment::count());
    }

    public function test_member_renews_for_free_while_cawl_does_not_answer_and_only_the_donation_waits(): void
    {
        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createHostedCheckout')->once()->andReturn([
                'hosted_checkout_id' => 'hco', 'redirect_url' => 'https://payment.example/checkout', 'returnmac' => 'mac',
            ]);
            $mock->shouldReceive('getHostedCheckoutStatus')->andThrow(new \RuntimeException('CAWL is down'));
        });
        Coupon::factory()->create(['code' => 'OFFERT', 'discount_cents' => 2000, 'scope' => Coupon::SCOPE_RENEWAL]);
        $url = $this->member->renewalUrl(2027);

        $this->post($url, $this->payload());
        $this->post($url, [...$this->payload(), 'coupon_code' => 'OFFERT', 'don_amount' => '10'])->assertRedirect($url);

        $this->assertTrue($this->member->hasMembershipFor(2027));
        $this->assertSame(1, Payment::count());
        $this->get($url)->assertInertia(fn ($page) => $page->where('status', 'renewed')->where('donationFailed', true));
        Notification::assertSentOnDemandTimes(FormSubmissionConfirmationNotification::class, 1);
    }

    public function test_the_fee_is_no_longer_collected_once_a_coupon_renews_the_membership(): void
    {
        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createHostedCheckout')->once()->andReturn([
                'hosted_checkout_id' => 'hco', 'redirect_url' => 'https://payment.example/checkout', 'returnmac' => 'mac',
            ]);
            $mock->shouldReceive('getHostedCheckoutStatus')->andReturn([
                'status' => 'PENDING_CAPTURE', 'status_code' => 5, 'cawl_payment_id' => '9000030_1', 'raw' => [],
            ]);
            $mock->shouldReceive('capturePayment')->andThrow(new \RuntimeException('Capture failed'));
            $mock->shouldReceive('cancelPayment')->once()->with('9000030_1');
        });
        Coupon::factory()->create(['code' => 'OFFERT', 'discount_cents' => 2000, 'scope' => Coupon::SCOPE_RENEWAL]);
        $url = $this->member->renewalUrl(2027);

        $this->post($url, $this->payload());
        $this->returnFromPayment();
        $this->post($url, [...$this->payload(), 'coupon_code' => 'OFFERT'])->assertRedirect($url);

        $this->assertTrue($this->member->hasMembershipFor(2027));
        $this->assertSame('cancelled', Payment::sole()->status);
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

    public function test_edited_and_cleared_answers_replace_last_years_everywhere(): void
    {
        $this->mockCawl(2000, 'CAPTURED');
        $this->member->latestAdhesionForm()->update(['scolarisation' => 'ecole_primaire', 'lieu_habitation' => 'domicile']);

        $this->post($this->member->renewalUrl(2027), $this->payload([
            'scolarisation' => 'ecole_primaire',
            'lieu_habitation' => 'domicile',
            'aides' => [['aide_genre' => 'homme', 'aidant_type' => 'parent_handicap', 'scolarisation' => 'college', 'lieu_habitation' => '']],
        ]));

        $renewal = $this->renewals()->sole();
        $this->assertSame('college', $renewal->scolarisation);
        $this->assertNull($renewal->lieu_habitation);
    }

    public function test_answers_to_questions_no_longer_shown_are_cleared(): void
    {
        $this->mockCawl(2000, 'CAPTURED');

        $this->post($this->member->renewalUrl(2027), $this->payload([
            'scolarisation' => 'ulis',
            'type_situation' => ['Polyhandicap'],
            'type_situation_autre_precisions' => 'Ancienne précision',
            'aides' => [[
                'aide_genre' => 'homme',
                'aide_profile' => 'adulte',
                'scolarisation' => 'ulis',
                'situation_adulte' => 'emploi',
                'lieu_habitation' => 'domicile',
                'lieu_habitation_autre_precisions' => 'Chez sa tante',
                'aidant_type' => 'conjoint',
                'situation_familiale' => 'autre',
                'situation_familiale_autre_precisions' => 'Ancienne situation',
            ]],
        ]));

        $renewal = $this->renewals()->sole();

        $this->assertSame(['emploi', 'domicile'], [$renewal->situation_adulte, $renewal->lieu_habitation]);
        $this->assertNull($renewal->type_situation_autre_precisions);

        foreach (['scolarisation', 'lieu_habitation_autre_precisions', 'situation_familiale', 'situation_familiale_autre_precisions'] as $hidden) {
            $this->assertNull($renewal->{$hidden}, $hidden);
            $this->assertNull($renewal->aides[0][$hidden], $hidden);
        }
    }

    public function test_validation_errors_go_back_to_the_personal_link(): void
    {
        $url = $this->member->renewalUrl(2027);

        $this->post($url, $this->payload(['consents_rgpd' => false]))
            ->assertSessionHasErrors('consents_rgpd')
            ->assertRedirect($url);
    }

    public function test_renewal_is_listed_with_an_adhesion_typed_with_capitals(): void
    {
        Coupon::factory()->forRenewal()->create(['code' => 'OFFERT', 'discount_cents' => 2000]);
        FormSubmission::factory()->create([
            'email' => 'Marie@Exemple.fr',
            'type' => 'adhesion',
            'formable_type' => AidantAdhesionForm::class,
            'formable_id' => $this->member->latestAdhesionForm()->id,
        ]);
        $this->post($this->member->renewalUrl(2027), $this->payload(['coupon_code' => 'OFFERT']));

        foreach (['marie@exemple.fr', 'Marie@Exemple.fr'] as $email) {
            $token = FormAccessToken::create(['email' => $email, 'token' => Str::random(64), 'expires_at' => now()->addHour()]);

            $this->get(route('forms.access.show', $token->token))
                ->assertInertia(fn ($page) => $page->has('submissions', 2));
        }
    }

    // ─── Helpers ────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function assertConfirmationEmailSays(string $text): void
    {
        Notification::assertSentOnDemand(
            FormSubmissionConfirmationNotification::class,
            fn (FormSubmissionConfirmationNotification $notification): bool => str_contains((string) $notification->toMail(new \stdClass)->render(), $text),
        );
    }

    private function confirmationEmail(FormSubmission $submission): string
    {
        return (string) (new FormSubmissionConfirmationNotification($submission, 'access-token'))->toMail(new \stdClass)->render();
    }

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

    /**
     * Each check of a payment gets the next status, and the last one is repeated.
     */
    private function mockCawl(int $expectedCents, string ...$statuses): void
    {
        $this->mock(CawlPaymentService::class, function (MockInterface $mock) use ($expectedCents, $statuses): void {
            $mock->shouldReceive('createHostedCheckout')
                ->withArgs(fn (int $cents): bool => $cents === $expectedCents)
                ->andReturnUsing(fn (): array => [
                    'hosted_checkout_id' => fake()->uuid(),
                    'redirect_url' => 'https://payment.example/checkout',
                    'returnmac' => 'mac',
                ]);
            $mock->shouldReceive('getHostedCheckoutStatus')->andReturn(...array_map(fn (string $status): array => [
                'status' => $status,
                'status_code' => 0,
                'cawl_payment_id' => '9000030_1',
                'raw' => [],
            ], $statuses));
        });
    }

    private function returnFromPayment(?Payment $payment = null): TestResponse
    {
        $payment ??= Payment::latest('id')->first();

        return $this->get('/payment/return?hostedCheckoutId='.$payment->hosted_checkout_id);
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
