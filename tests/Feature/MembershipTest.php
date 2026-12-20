<?php

namespace Tests\Feature;

use App\Actions\SyncAdhesionMembership;
use App\Models\AidantAdhesionForm;
use App\Models\FormSubmission;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Payment;
use App\Services\CawlPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery\MockInterface;
use Tests\TestCase;

class MembershipTest extends TestCase
{
    use RefreshDatabase;

    // ─── Identity ───────────────────────────────────────────────────────────────

    public function test_name_key_ignores_accents_case_spacing_and_name_order(): void
    {
        $this->assertSame(Member::nameKey('Élodie', 'Martin'), Member::nameKey(' elodie ', 'MARTIN'));
        $this->assertSame(Member::nameKey('Élodie', 'Martin'), Member::nameKey('Martin', 'Élodie'));
        $this->assertSame(Member::nameKey('Jean-Pierre', "D'Arc"), Member::nameKey('jean pierre', 'darc'));
        $this->assertNotSame(Member::nameKey('Élodie', 'Martin'), Member::nameKey('Paul', 'Martin'));
    }

    public function test_same_person_submitting_twice_is_one_member_with_one_membership_anchored_on_the_oldest_form(): void
    {
        $first = $this->completedForm(['email' => 'Marie@Exemple.fr', 'prenom' => 'Marie', 'nom' => 'Dupont'], '2026-05-12');
        $second = $this->completedForm(['email' => 'marie@exemple.fr ', 'prenom' => 'marie', 'nom' => 'DUPONT'], '2026-09-21');

        $this->sync($first, $second);

        $this->assertSame(1, Member::count());
        $this->assertSame(1, Membership::count());
        $this->assertSame($first->fresh()->member_id, $second->fresh()->member_id);
        $this->assertSame($first->id, Membership::sole()->aidant_adhesion_form_id);
        $this->assertSame($second->id, Member::sole()->latestAdhesionForm()->id);
    }

    public function test_two_people_sharing_an_email_are_two_members(): void
    {
        $mother = $this->completedForm(['email' => 'famille@exemple.fr', 'prenom' => 'Marie', 'nom' => 'Dupont']);
        $father = $this->completedForm(['email' => 'famille@exemple.fr', 'prenom' => 'Paul', 'nom' => 'Dupont']);

        $this->sync($mother, $father);

        $this->assertSame(2, Member::count());
        $this->assertSame(2, Membership::count());
    }

    // ─── Anchor and year ────────────────────────────────────────────────────────

    public function test_membership_is_anchored_on_the_paid_form_even_when_a_free_form_is_older(): void
    {
        $free = $this->completedForm(['email' => 'marie@exemple.fr', 'prenom' => 'Marie', 'nom' => 'Dupont'], '2026-05-12');
        $paid = $this->completedForm(['email' => 'marie@exemple.fr', 'prenom' => 'Marie', 'nom' => 'Dupont'], '2026-08-01');
        $payment = $this->addPayment($paid, 'captured', 3500);

        $this->sync($free, $paid);

        $membership = Membership::sole();
        $this->assertSame($paid->id, $membership->aidant_adhesion_form_id);
        $this->assertSame($payment->id, $membership->payment_id);
        $this->assertSame(3500, $membership->amount_paid_cents);
    }

    public function test_each_calendar_year_gets_its_own_membership(): void
    {
        $december = $this->completedForm(['email' => 'marie@exemple.fr', 'prenom' => 'Marie', 'nom' => 'Dupont'], '2026-12-31 23:00');
        $january = $this->completedForm(['email' => 'marie@exemple.fr', 'prenom' => 'Marie', 'nom' => 'Dupont'], '2027-01-01 08:00');

        $this->sync($december, $january);

        $this->assertSame([2026, 2027], Membership::orderBy('year')->pluck('year')->all());
        $this->assertSame(1, Member::count());
    }

    public function test_unpaid_and_draft_forms_never_create_a_membership(): void
    {
        $pending = AidantAdhesionForm::factory()->pendingPayment()->create();
        $draft = AidantAdhesionForm::factory()->draft()->create();

        $this->sync($pending, $draft);

        $this->assertSame(0, Member::count());
        $this->assertSame(0, Membership::count());
    }

    // ─── Live flow ──────────────────────────────────────────────────────────────

    public function test_free_submission_creates_the_membership_immediately(): void
    {
        config(['cawl.membership_fee_cents' => 0]);

        $this->post(route('forms.adhesion.store'), $this->validAdhesionPayload());

        $membership = Membership::sole();
        $this->assertSame((int) now()->year, $membership->year);
        $this->assertSame(AidantAdhesionForm::sole()->id, $membership->aidant_adhesion_form_id);
        $this->assertSame(0, $membership->amount_paid_cents);
    }

    public function test_membership_is_created_only_once_the_fee_is_paid(): void
    {
        config(['cawl.membership_fee_cents' => 2000]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createHostedCheckout')->once()->andReturn([
                'hosted_checkout_id' => 'hco_member',
                'redirect_url' => 'https://payment.example/member',
                'returnmac' => 'mac',
            ]);
            $mock->shouldReceive('getHostedCheckoutStatus')->once()->with('hco_member')->andReturn([
                'status' => 'CAPTURED',
                'status_code' => 9,
                'cawl_payment_id' => '9000010_1',
                'raw' => [],
            ]);
        });

        $this->post(route('forms.adhesion.store'), $this->validAdhesionPayload());

        $this->assertSame(0, Membership::count());

        $this->get('/payment/return?hostedCheckoutId=hco_member');

        $membership = Membership::sole();
        $this->assertSame(Payment::sole()->id, $membership->payment_id);
        $this->assertSame(2000, $membership->amount_paid_cents);
    }

    public function test_expired_authorisation_removes_the_membership(): void
    {
        $form = $this->completedForm();
        $payment = $this->addPayment($form, 'authorized', 2000, ['cawl_payment_id' => '9000011_1']);
        $this->sync($form);

        $this->assertSame(1, Membership::count());

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')->once()->andReturn(['status' => 'CANCELLED', 'status_code' => 6]);
        });

        $this->artisan('payments:capture-authorised')->assertSuccessful();

        $this->assertSame('cancelled', $payment->fresh()->status);
        $this->assertSame(AidantAdhesionForm::STATUS_PENDING_PAYMENT, $form->fresh()->status);
        $this->assertSame(0, Membership::count());
    }

    public function test_form_moves_to_the_right_member_when_its_name_changes(): void
    {
        $form = $this->completedForm(['prenom' => 'Marie', 'nom' => 'Dupont']);
        $this->sync($form);
        $originalMember = Member::sole();

        $form->update(['prenom' => 'Paul']);
        $this->sync($form);

        $this->assertNotSame($originalMember->id, $form->fresh()->member_id);
        $this->assertSame(0, $originalMember->memberships()->count());
        $this->assertSame(1, $form->fresh()->member->memberships()->count());
    }

    // ─── Backfill ───────────────────────────────────────────────────────────────

    public function test_backfill_dry_run_reports_totals_without_saving_anything(): void
    {
        $this->completedForm(['email' => 'a@exemple.fr', 'prenom' => 'Marie', 'nom' => 'Dupont']);
        $this->completedForm(['email' => 'a@exemple.fr', 'prenom' => 'Marie', 'nom' => 'Dupont']);
        $this->completedForm(['email' => 'b@exemple.fr', 'prenom' => 'Luc', 'nom' => 'Bernard']);

        $this->artisan('app:backfill-memberships --dry-run')
            ->expectsTable(['Metric', 'Count'], [
                ['Completed adhesion forms', 3],
                ['Forms linked to a member', 3],
                ['Members', 2],
                ['Members with several forms', 1],
                ['Emails shared by several members', 0],
            ])
            ->expectsOutputToContain('[DRY RUN] Nothing was saved.')
            ->assertSuccessful();

        $this->assertSame(0, Member::count());
        $this->assertSame(0, Membership::count());
        $this->assertSame(0, AidantAdhesionForm::query()->whereNotNull('member_id')->count());
    }

    public function test_backfill_creates_members_and_memberships_and_can_run_twice(): void
    {
        $paid = $this->completedForm(['email' => 'marie@exemple.fr', 'prenom' => 'Marie', 'nom' => 'Dupont'], '2026-06-01');
        $this->addPayment($paid, 'captured', 2000);
        $this->completedForm(['prenom' => 'Luc', 'nom' => 'Bernard'], '2026-07-01');
        AidantAdhesionForm::factory()->pendingPayment()->create();
        AidantAdhesionForm::factory()->draft()->create();

        $this->artisan('app:backfill-memberships')->assertSuccessful();
        $this->artisan('app:backfill-memberships')->assertSuccessful();

        $this->assertSame(2, Member::count());
        $this->assertSame(2, Membership::where('year', 2026)->count());
        $this->assertSame(1, Membership::whereNotNull('payment_id')->count());
    }

    // ─── Helpers ────────────────────────────────────────────────────────────────

    private function sync(AidantAdhesionForm ...$forms): void
    {
        foreach ($forms as $form) {
            (new SyncAdhesionMembership)($form->fresh());
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function completedForm(array $attributes = [], ?string $createdAt = null): AidantAdhesionForm
    {
        $form = AidantAdhesionForm::factory()->completed()->create(array_merge(
            ['created_at' => $createdAt ? Carbon::parse($createdAt) : now()],
            $attributes,
        ));

        FormSubmission::factory()->create([
            'email' => $form->email,
            'formable_type' => AidantAdhesionForm::class,
            'formable_id' => $form->id,
        ]);

        return $form;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function addPayment(AidantAdhesionForm $form, string $status, int $amountCents, array $attributes = []): Payment
    {
        return Payment::factory()->create(array_merge([
            'form_submission_id' => $form->submission->id,
            'status' => $status,
            'amount_cents' => $amountCents,
        ], $attributes));
    }

    /**
     * @return array<string, mixed>
     */
    private function validAdhesionPayload(): array
    {
        return [
            'declaration_honneur' => true,
            'consents_rgpd' => true,
            'aidants' => [[
                'nom' => 'Dupont',
                'prenom' => 'Marie',
                'email' => 'marie@exemple.fr',
                'departement' => '75',
                'aidant_type' => 'parent_handicap',
            ]],
            'aides' => [[
                'aide_tranche_age' => 'moins_18',
            ]],
        ];
    }
}
