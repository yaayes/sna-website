<?php

namespace Tests\Feature\Admin;

use App\Actions\SyncAdhesionMembership;
use App\Models\AidantAdhesionForm;
use App\Models\FormSubmission;
use App\Models\Payment;
use App\Models\SoutienForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class MembershipYearCountersTest extends TestCase
{
    use RefreshDatabase;

    private AidantAdhesionForm $aliceFirst2026;

    private AidantAdhesionForm $aliceDuplicate2026;

    private AidantAdhesionForm $bob2026;

    private AidantAdhesionForm $alice2027;

    private AidantAdhesionForm $carolUnpaid2026;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-03-01 10:00'));
    }

    // ─── Dashboard ──────────────────────────────────────────────────────────────

    public function test_dashboard_counts_each_member_once_per_year(): void
    {
        $this->seedMembers();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('membershipYears', [
                    ['year' => 2027, 'members' => 1, 'with_coupon' => 0, 'collected_cents' => 2000],
                    ['year' => 2026, 'members' => 2, 'with_coupon' => 1, 'collected_cents' => 2500],
                ])
                ->where('stats.adhesion', 4));
    }

    public function test_dashboard_collected_amount_includes_payments_on_a_members_other_forms(): void
    {
        $this->seedMembers();
        $this->addCapturedPayment($this->completedForm(['prenom' => 'Bob', 'nom' => 'Durand', 'email' => 'bob@example.com'], '2026-07-01'), 2000);

        $this->assertCollectedIn2026(4500);
    }

    public function test_dashboard_collected_amount_ignores_authorised_and_other_form_payments(): void
    {
        $this->seedMembers();
        Payment::factory()->create([
            'form_submission_id' => $this->aliceFirst2026->submission->id,
            'status' => 'authorized',
            'amount_cents' => 1500,
        ]);
        Payment::factory()->captured()->create([
            'form_submission_id' => FormSubmission::factory()->create([
                'formable_type' => SoutienForm::class,
                'formable_id' => $this->bob2026->id,
            ])->id,
            'amount_cents' => 9900,
        ]);

        $this->assertCollectedIn2026(2500);
    }

    public function test_dashboard_always_shows_the_current_year(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.dashboard'))
            ->assertInertia(fn ($page) => $page->where('membershipYears', [
                ['year' => 2027, 'members' => 0, 'with_coupon' => 0, 'collected_cents' => 0],
            ]));
    }

    // ─── Adhesion list ──────────────────────────────────────────────────────────

    public function test_list_without_year_keeps_every_completed_form(): void
    {
        $this->seedMembers();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.adhesion.index'))
            ->assertInertia(fn ($page) => $page
                ->where('entries.total', 4)
                ->where('filters.year', null)
                ->where('years', [2027, 2026]));
    }

    public function test_list_filtered_by_year_shows_one_form_per_member(): void
    {
        $this->seedMembers();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.adhesion.index', ['year' => 2026]))
            ->assertInertia(fn ($page) => $page
                ->where('entries.total', 2)
                ->where('filters.year', 2026)
                ->where('entries.data', fn ($entries) => collect($entries)->pluck('id')->sort()->values()->all()
                    === collect([$this->aliceFirst2026->id, $this->bob2026->id])->sort()->values()->all()));
    }

    public function test_year_filter_combines_with_search(): void
    {
        $this->seedMembers();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.adhesion.index', ['year' => 2026, 'search' => 'alice@example.com']))
            ->assertInertia(fn ($page) => $page
                ->where('entries.total', 1)
                ->where('entries.data.0.id', $this->aliceFirst2026->id));
    }

    // ─── Export ─────────────────────────────────────────────────────────────────

    public function test_export_filtered_by_year_has_one_row_per_member(): void
    {
        $this->seedMembers();

        $response = $this->actingAs(User::factory()->admin()->create())
            ->get('/@/adhesion/export?'.http_build_query(['format' => 'csv', 'groups' => ['ref'], 'year' => 2026]));

        $response->assertOk();
        $content = $response->baseResponse->getFile()->getContent();

        $this->assertStringContainsString($this->aliceFirst2026->ref, $content);
        $this->assertStringContainsString($this->bob2026->ref, $content);
        $this->assertStringNotContainsString($this->aliceDuplicate2026->ref, $content);
        $this->assertStringNotContainsString($this->alice2027->ref, $content);
        $this->assertStringNotContainsString($this->carolUnpaid2026->ref, $content);
    }

    public function test_export_rejects_an_invalid_year(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get('/@/adhesion/export?'.http_build_query(['format' => 'csv', 'groups' => ['ref'], 'year' => 'abc']))
            ->assertSessionHasErrors('year');
    }

    // ─── Helpers ────────────────────────────────────────────────────────────────

    private function assertCollectedIn2026(int $expectedCents): void
    {
        foreach (AidantAdhesionForm::query()->get() as $form) {
            (new SyncAdhesionMembership)($form);
        }

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('membershipYears.1.year', 2026)
                ->where('membershipYears.1.members', 2)
                ->where('membershipYears.1.collected_cents', $expectedCents));
    }

    /**
     * 2026: Alice twice with the free coupon (one member), Bob paid 20 € + 5 € donation,
     * Carol never paid. 2027: Alice renews and pays 20 €.
     */
    private function seedMembers(): void
    {
        $alice = ['prenom' => 'Alice', 'nom' => 'Martin', 'email' => 'alice@example.com'];
        $coupon = ['coupon_code' => 'AIDANT2026', 'coupon_discount_cents' => 2000];

        $this->aliceFirst2026 = $this->completedForm([...$alice, ...$coupon], '2026-02-01');
        $this->aliceDuplicate2026 = $this->completedForm([...$alice, ...$coupon], '2026-02-01 10:30');

        $this->bob2026 = $this->completedForm(['prenom' => 'Bob', 'nom' => 'Durand', 'email' => 'bob@example.com'], '2026-05-10');
        $this->addCapturedPayment($this->bob2026, 2500);

        $this->carolUnpaid2026 = AidantAdhesionForm::factory()->pendingPayment()->create([
            'prenom' => 'Carol',
            'nom' => 'Petit',
            'email' => 'carol@example.com',
            'created_at' => Carbon::parse('2026-06-01'),
        ]);

        $this->alice2027 = $this->completedForm($alice, '2027-01-15');
        $this->addCapturedPayment($this->alice2027, 2000);

        foreach ([$this->aliceFirst2026, $this->aliceDuplicate2026, $this->bob2026, $this->carolUnpaid2026, $this->alice2027] as $form) {
            (new SyncAdhesionMembership)($form->fresh());
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function completedForm(array $attributes, string $createdAt): AidantAdhesionForm
    {
        $form = AidantAdhesionForm::factory()->completed()->create([
            ...$attributes,
            'created_at' => Carbon::parse($createdAt),
        ]);

        FormSubmission::factory()->create([
            'email' => $form->email,
            'formable_type' => AidantAdhesionForm::class,
            'formable_id' => $form->id,
        ]);

        return $form;
    }

    private function addCapturedPayment(AidantAdhesionForm $form, int $amountCents): void
    {
        Payment::factory()->captured()->create([
            'form_submission_id' => $form->submission->id,
            'amount_cents' => $amountCents,
        ]);
    }
}
