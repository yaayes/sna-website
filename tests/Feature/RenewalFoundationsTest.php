<?php

namespace Tests\Feature;

use App\Actions\SyncAdhesionFormPaymentStatus;
use App\Actions\SyncAdhesionMembership;
use App\Models\AidantAdhesionForm;
use App\Models\Coupon;
use App\Models\FormSubmission;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Payment;
use App\Services\CawlPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\TestCase;

class RenewalFoundationsTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = ['email' => 'marie@exemple.fr', 'prenom' => 'Marie', 'nom' => 'Dupont'];

    // ─── Target year ────────────────────────────────────────────────────────────

    public function test_renewal_paid_in_december_counts_for_the_next_year(): void
    {
        $adhesion = AidantAdhesionForm::factory()->completed()->create([...self::PERSON, 'created_at' => Carbon::parse('2026-05-12')]);
        $renewal = AidantAdhesionForm::factory()->renewalFor(2027)->create([...self::PERSON, 'created_at' => Carbon::parse('2026-12-28')]);
        $payment = $this->addPayment($renewal, 'captured', 1000);

        (new SyncAdhesionMembership)($adhesion);
        (new SyncAdhesionMembership)($renewal);

        $this->assertSame(1, Member::count());
        $this->assertSame(
            [2026 => $adhesion->id, 2027 => $renewal->id],
            Membership::orderBy('year')->pluck('aidant_adhesion_form_id', 'year')->all(),
        );
        $this->assertSame($payment->id, Membership::where('year', 2027)->sole()->payment_id);
        $this->assertNull(Membership::where('year', 2026)->sole()->payment_id);
    }

    public function test_renewal_revenue_is_reported_in_its_target_year(): void
    {
        $this->travelTo('2026-12-28');

        $renewal = AidantAdhesionForm::factory()->renewalFor(2027)->create(self::PERSON);
        $this->addPayment($renewal, 'captured', 1000);
        (new SyncAdhesionMembership)($renewal);

        $collected = collect(Membership::statsByYear())->pluck('collected_cents', 'year')->all();

        $this->assertSame([2027 => 1000, 2026 => 0], $collected);
    }

    public function test_forms_are_adhesions_for_their_creation_year_by_default(): void
    {
        $form = AidantAdhesionForm::factory()->create(['created_at' => Carbon::parse('2026-12-31 23:00')]);

        $this->assertSame(AidantAdhesionForm::KIND_ADHESION, $form->fresh()->kind);
        $this->assertNull($form->fresh()->membership_year);
        $this->assertSame(2026, $form->fresh()->membershipYear());
    }

    // ─── Coupon uses ────────────────────────────────────────────────────────────

    public function test_coupon_use_is_counted_once_when_the_payment_succeeds(): void
    {
        $coupon = Coupon::factory()->create(['code' => 'REDUC10', 'discount_cents' => 1000]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createHostedCheckout')->once()->andReturn([
                'hosted_checkout_id' => 'hco_coupon',
                'redirect_url' => 'https://payment.example/coupon',
                'returnmac' => 'mac',
            ]);
            $mock->shouldReceive('getHostedCheckoutStatus')->once()->andReturn([
                'status' => 'CAPTURED',
                'status_code' => 9,
                'cawl_payment_id' => '9000020_1',
                'raw' => [],
            ]);
        });

        $this->post(route('forms.adhesion.store'), $this->adhesionPayload('REDUC10'));

        $this->assertSame($coupon->id, AidantAdhesionForm::sole()->coupon_id);
        $this->assertSame(0, $coupon->fresh()->uses_count);

        $this->get('/payment/return?hostedCheckoutId=hco_coupon');
        $this->get('/payment/return?hostedCheckoutId=hco_coupon');

        $this->assertSame(1, $coupon->fresh()->uses_count);
    }

    public function test_coupon_covering_the_whole_fee_is_counted_on_submission(): void
    {
        $coupon = Coupon::factory()->create(['code' => 'GRATUIT', 'discount_cents' => 2000]);

        $this->post(route('forms.adhesion.store'), $this->adhesionPayload('GRATUIT'));

        $this->assertSame(1, $coupon->fresh()->uses_count);
    }

    public function test_coupon_use_is_given_back_when_the_payment_is_lost(): void
    {
        $coupon = Coupon::factory()->create(['discount_cents' => 1000]);
        $form = $this->formWithCoupon($coupon);
        $payment = $this->addPayment($form, 'authorized', 1000, $coupon);

        (new SyncAdhesionFormPaymentStatus)($form->submission()->first());
        $this->assertSame(1, $coupon->fresh()->uses_count);

        $payment->update(['status' => 'cancelled']);
        (new SyncAdhesionFormPaymentStatus)($form->submission()->first());
        $this->assertSame(0, $coupon->fresh()->uses_count);
    }

    public function test_switching_coupon_on_a_retry_gives_the_first_coupon_its_use_back(): void
    {
        $this->fakeCawlHostedCheckout();
        $free = Coupon::factory()->create(['code' => 'GRATUIT', 'discount_cents' => 2000]);
        $partial = Coupon::factory()->create(['code' => 'REDUC10', 'discount_cents' => 1000]);

        $this->post(route('forms.adhesion.store'), $this->adhesionPayload('GRATUIT', ['don_amount' => '10']));
        $this->assertSame(1, $free->fresh()->uses_count);

        $this->post(route('forms.adhesion.store'), $this->adhesionPayload('REDUC10', [
            'pending_form_id' => AidantAdhesionForm::sole()->id,
        ]));

        $this->assertSame($partial->id, AidantAdhesionForm::sole()->coupon_id);
        $this->assertSame(0, $free->fresh()->uses_count);
        $this->assertSame(0, $partial->fresh()->uses_count);
    }

    public function test_paying_an_earlier_discounted_checkout_counts_its_coupon(): void
    {
        $coupon = Coupon::factory()->create(['code' => 'REDUC10', 'discount_cents' => 1000]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createHostedCheckout')->twice()->andReturn(
                ['hosted_checkout_id' => 'hco_discounted', 'redirect_url' => 'https://payment.example/1', 'returnmac' => 'mac'],
                ['hosted_checkout_id' => 'hco_full_price', 'redirect_url' => 'https://payment.example/2', 'returnmac' => 'mac'],
            );
            $mock->shouldReceive('getHostedCheckoutStatus')->once()->with('hco_discounted')->andReturn([
                'status' => 'CAPTURED',
                'status_code' => 9,
                'cawl_payment_id' => '9000021_1',
                'raw' => [],
            ]);
        });

        $this->post(route('forms.adhesion.store'), $this->adhesionPayload('REDUC10'));
        $this->post(route('forms.adhesion.store'), $this->adhesionPayload('', [
            'pending_form_id' => AidantAdhesionForm::sole()->id,
        ]));
        $this->assertNull(AidantAdhesionForm::sole()->coupon_id);

        $this->get('/payment/return?hostedCheckoutId=hco_discounted');

        $this->assertSame(AidantAdhesionForm::STATUS_COMPLETED, AidantAdhesionForm::sole()->status);
        $this->assertSame(1, $coupon->fresh()->uses_count);
    }

    public function test_paying_an_earlier_full_price_checkout_does_not_count_the_later_coupon(): void
    {
        $coupon = Coupon::factory()->create(['discount_cents' => 1000]);
        $form = $this->formWithCoupon($coupon);
        $this->addPayment($form, 'captured', 2000);

        (new SyncAdhesionFormPaymentStatus)($form->submission()->first());

        $this->assertSame(0, $coupon->fresh()->uses_count);
    }

    public function test_coupon_is_not_locked_while_the_checkout_is_created(): void
    {
        $coupon = Coupon::factory()->create(['code' => 'GRATUIT', 'discount_cents' => 2000]);
        $locksBeforeCheckout = null;
        DB::enableQueryLog();

        $this->mock(CawlPaymentService::class, function (MockInterface $mock) use (&$locksBeforeCheckout): void {
            $mock->shouldReceive('createHostedCheckout')->once()->andReturnUsing(function () use (&$locksBeforeCheckout): array {
                $locksBeforeCheckout = $this->couponLocks();

                return ['hosted_checkout_id' => 'hco_lock', 'redirect_url' => 'https://payment.example/lock', 'returnmac' => 'mac'];
            });
        });

        $this->post(route('forms.adhesion.store'), $this->adhesionPayload('GRATUIT', ['don_amount' => '10']));

        $this->assertSame(0, $locksBeforeCheckout);
        $this->assertSame(1, $this->couponLocks());
        $this->assertSame(1, $coupon->fresh()->uses_count);
    }

    public function test_renaming_a_coupon_keeps_its_uses(): void
    {
        $coupon = Coupon::factory()->create(['code' => 'ANCIEN']);
        $this->formWithCoupon($coupon);

        $coupon->update(['code' => 'NOUVEAU']);
        $coupon->syncUsesCount();

        $this->assertSame(1, $coupon->fresh()->uses_count);
    }

    // ─── Migration ──────────────────────────────────────────────────────────────

    public function test_migration_links_submitted_forms_and_payments_and_recounts_uses(): void
    {
        $coupon = Coupon::factory()->create(['code' => 'AIDANT2026', 'uses_count' => 50, 'max_uses' => 50]);
        $unused = Coupon::factory()->create(['code' => 'ABANDON', 'uses_count' => 3]);
        $paid = AidantAdhesionForm::factory()->completed()->create(['coupon_code' => 'AIDANT2026']);
        $payment = $this->addPayment($paid, 'captured', 1000);
        $unpaid = AidantAdhesionForm::factory()->pendingPayment()->create(['coupon_code' => 'AIDANT2026']);
        $draft = AidantAdhesionForm::factory()->draft()->create(['coupon_code' => 'AIDANT2026']);
        $withoutCoupon = AidantAdhesionForm::factory()->completed()->create();

        $this->rerunMigration();

        $this->assertSame($coupon->id, $paid->fresh()->coupon_id);
        $this->assertSame($coupon->id, $payment->fresh()->coupon_id);
        $this->assertSame($coupon->id, $unpaid->fresh()->coupon_id);
        $this->assertNull($draft->fresh()->coupon_id);
        $this->assertNull($withoutCoupon->fresh()->coupon_id);
        $this->assertSame(1, $coupon->fresh()->uses_count);
        $this->assertSame(0, $unused->fresh()->uses_count);

        $coupon->syncUsesCount();
        $this->assertSame(1, $coupon->fresh()->uses_count);
    }

    public function test_migration_does_not_link_forms_submitted_before_the_coupon_was_recreated(): void
    {
        $coupon = Coupon::factory()->create(['code' => 'REUTILISE', 'created_at' => Carbon::parse('2026-06-01')]);
        $before = AidantAdhesionForm::factory()->completed()->create(['coupon_code' => 'REUTILISE', 'created_at' => Carbon::parse('2026-05-01')]);
        $draftedBefore = AidantAdhesionForm::factory()->completed()->create([
            'coupon_code' => 'REUTILISE',
            'created_at' => Carbon::parse('2026-05-20'),
            'draft_completed_at' => Carbon::parse('2026-06-02'),
        ]);

        $this->rerunMigration();

        $this->assertNull($before->fresh()->coupon_id);
        $this->assertSame($coupon->id, $draftedBefore->fresh()->coupon_id);
        $this->assertSame(1, $coupon->fresh()->uses_count);
    }

    // ─── Helpers ────────────────────────────────────────────────────────────────

    private function rerunMigration(): void
    {
        $migration = require glob(database_path('migrations/*_add_renewal_columns_to_aidant_adhesion_forms_table.php'))[0];
        $migration->down();
        $migration->up();
    }

    private function couponLocks(): int
    {
        return collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'for no key update'))->count();
    }

    private function formWithCoupon(Coupon $coupon): AidantAdhesionForm
    {
        return AidantAdhesionForm::factory()->completed()->create([
            'coupon_id' => $coupon->id,
            'coupon_code' => $coupon->code,
            'coupon_discount_cents' => $coupon->discount_cents,
        ]);
    }

    private function addPayment(AidantAdhesionForm $form, string $status, int $amountCents, ?Coupon $coupon = null): Payment
    {
        $submission = FormSubmission::factory()->create([
            'email' => $form->email,
            'formable_type' => AidantAdhesionForm::class,
            'formable_id' => $form->id,
        ]);

        return Payment::factory()->create([
            'form_submission_id' => $submission->id,
            'coupon_id' => $coupon?->id,
            'status' => $status,
            'amount_cents' => $amountCents,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function adhesionPayload(string $couponCode, array $overrides = []): array
    {
        return array_merge([
            'declaration_honneur' => true,
            'consents_rgpd' => true,
            'aidants' => [[
                'nom' => 'Dupont',
                'prenom' => 'Marie',
                'email' => 'marie@exemple.fr',
                'departement' => '75',
                'aidant_type' => 'parent_handicap',
            ]],
            'aides' => [['aide_tranche_age' => 'moins_18']],
            'coupon_code' => $couponCode,
        ], $overrides);
    }
}
