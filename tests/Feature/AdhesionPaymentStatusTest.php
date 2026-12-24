<?php

namespace Tests\Feature;

use App\Models\AidantAdhesionForm;
use App\Models\Coupon;
use App\Models\FormSubmission;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\FormSubmissionConfirmationNotification;
use App\Services\CawlPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use Tests\TestCase;

class AdhesionPaymentStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cawl.membership_fee_cents' => 2000]);
    }

    // ─── Submission ─────────────────────────────────────────────────────────────

    public function test_submission_with_fee_due_is_pending_payment_until_paid(): void
    {
        $this->mockCheckouts(['hco_first']);

        $this->post(route('forms.adhesion.store'), $this->validAdhesionPayload());

        $form = AidantAdhesionForm::sole();

        $this->assertSame(AidantAdhesionForm::STATUS_PENDING_PAYMENT, $form->status);
        $this->assertSame($form->id, session('adhesion_payment_form_id'));
    }

    public function test_submission_without_anything_to_pay_is_completed_immediately(): void
    {
        config(['cawl.membership_fee_cents' => 0]);

        $this->mock(CawlPaymentService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('createHostedCheckout'));

        $this->post(route('forms.adhesion.store'), $this->validAdhesionPayload());

        $this->assertSame(AidantAdhesionForm::STATUS_COMPLETED, AidantAdhesionForm::sole()->status);
    }

    public function test_coupon_covering_the_fee_completes_the_adhesion_even_with_a_donation_to_pay(): void
    {
        Coupon::factory()->create(['code' => 'AIDANT2026', 'discount_cents' => 2000, 'is_active' => true]);
        $this->mockCheckouts(['hco_donation']);

        $this->post(route('forms.adhesion.store'), $this->validAdhesionPayload([
            'coupon_code' => 'AIDANT2026',
            'don_amount' => '15',
        ]));

        $this->assertSame(AidantAdhesionForm::STATUS_COMPLETED, AidantAdhesionForm::sole()->status);
        $this->assertDatabaseHas('payments', ['hosted_checkout_id' => 'hco_donation', 'amount_cents' => 1500]);
    }

    // ─── Payment outcome ────────────────────────────────────────────────────────

    public function test_successful_payment_return_completes_the_adhesion(): void
    {
        [$form] = $this->pendingAdhesionWithPayment('hco_paid');

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getHostedCheckoutStatus')->once()->with('hco_paid')->andReturn([
                'status' => 'CAPTURED',
                'status_code' => 9,
                'cawl_payment_id' => '9000001_1',
                'raw' => [],
            ]);
        });

        $this->get('/payment/return?hostedCheckoutId=hco_paid')
            ->assertInertia(fn ($page) => $page->component('payment/success'));

        $this->assertSame(AidantAdhesionForm::STATUS_COMPLETED, $form->fresh()->status);
    }

    public function test_cancelled_payment_keeps_the_adhesion_pending_and_the_retry_reuses_the_same_form(): void
    {
        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createHostedCheckout')->twice()->andReturn(
                ['hosted_checkout_id' => 'hco_first', 'redirect_url' => 'https://payment.example/1', 'returnmac' => 'mac'],
                ['hosted_checkout_id' => 'hco_second', 'redirect_url' => 'https://payment.example/2', 'returnmac' => 'mac'],
            );
            $mock->shouldReceive('getHostedCheckoutStatus')->once()->with('hco_first')->andReturn([
                'status' => 'CANCELLED',
                'status_code' => 1,
                'cawl_payment_id' => null,
                'raw' => [],
            ]);
        });

        $this->post(route('forms.adhesion.store'), $this->validAdhesionPayload());
        $form = AidantAdhesionForm::sole();

        $this->get('/payment/return?hostedCheckoutId=hco_first')
            ->assertRedirect(route('forms.adhesion.page'));

        $this->assertSame(AidantAdhesionForm::STATUS_PENDING_PAYMENT, $form->fresh()->status);
        $this->assertSame($form->id, session('adhesion_prefill')['pending_form_id']);

        $this->post(route('forms.adhesion.store'), $this->validAdhesionPayload([
            'pending_form_id' => $form->id,
        ]));

        $this->assertSame(1, AidantAdhesionForm::count());
        $this->assertSame(2, $form->submission->payments()->count());
        $this->assertSame(AidantAdhesionForm::STATUS_PENDING_PAYMENT, $form->fresh()->status);
    }

    public function test_webhook_completes_the_adhesion_when_the_visitor_never_comes_back(): void
    {
        [$form, $payment] = $this->pendingAdhesionWithPayment('hco_webhook');
        $payment->update(['merchant_reference' => 'ADH-WEBHOOK01']);

        $event = $this->fakeWebhookEvent('ADH-WEBHOOK01', '9000002_1', 'CAPTURED', 9);

        $this->mock(CawlPaymentService::class, fn (MockInterface $mock) => $mock->shouldReceive('unmarshalWebhook')->once()->andReturn($event));

        $this->postJson('/payment/webhook')->assertNoContent();

        $this->assertSame(AidantAdhesionForm::STATUS_COMPLETED, $form->fresh()->status);
    }

    public function test_capture_command_completes_the_adhesion_once_the_payment_is_captured(): void
    {
        [$form, $payment] = $this->pendingAdhesionWithPayment('hco_capture');
        $payment->update(['status' => 'authorized', 'cawl_payment_id' => '9000003_1']);
        $form->update(['status' => AidantAdhesionForm::STATUS_PENDING_PAYMENT]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')->once()->andReturn(['status' => 'PENDING_CAPTURE', 'status_code' => 5]);
            $mock->shouldReceive('capturePayment')->once();
        });

        $this->artisan('payments:capture-authorised')->assertSuccessful();

        $this->assertSame(AidantAdhesionForm::STATUS_COMPLETED, $form->fresh()->status);
    }

    public function test_expired_authorisation_puts_the_adhesion_back_to_pending_payment(): void
    {
        [$form, $payment] = $this->pendingAdhesionWithPayment('hco_expired');
        $payment->update(['status' => 'authorized', 'cawl_payment_id' => '9000004_1']);
        $form->update(['status' => AidantAdhesionForm::STATUS_COMPLETED]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')->once()->andReturn(['status' => 'CANCELLED', 'status_code' => 6]);
            $mock->shouldNotReceive('capturePayment');
        });

        $this->artisan('payments:capture-authorised')->assertSuccessful();

        $this->assertSame(AidantAdhesionForm::STATUS_PENDING_PAYMENT, $form->fresh()->status);
    }

    // ─── Confirmation emails ────────────────────────────────────────────────────

    public function test_member_whose_fee_is_covered_is_notified_even_when_the_donation_payment_is_cancelled(): void
    {
        Notification::fake();

        [$form, $payment] = $this->pendingAdhesionWithPayment('hco_donation_cancelled');
        $form->update([
            'status' => AidantAdhesionForm::STATUS_COMPLETED,
            'coupon_code' => 'AIDANT2026',
            'coupon_discount_cents' => 2000,
        ]);

        $this->mockCheckoutStatus('hco_donation_cancelled', 'CANCELLED');

        $this->get('/payment/return?hostedCheckoutId=hco_donation_cancelled')
            ->assertRedirect(route('forms.adhesion.page'));

        $this->assertNotNull($payment->formSubmission->fresh()->notified_at);
        Notification::assertSentOnDemand(FormSubmissionConfirmationNotification::class);
    }

    public function test_unpaid_adhesion_is_not_notified_when_the_payment_is_cancelled(): void
    {
        Notification::fake();

        [, $payment] = $this->pendingAdhesionWithPayment('hco_fee_cancelled');

        $this->mockCheckoutStatus('hco_fee_cancelled', 'CANCELLED');

        $this->get('/payment/return?hostedCheckoutId=hco_fee_cancelled');

        $this->assertNull($payment->formSubmission->fresh()->notified_at);
        Notification::assertNothingSent();
    }

    public function test_webhook_sends_the_confirmation_when_the_visitor_never_comes_back(): void
    {
        Notification::fake();

        [, $payment] = $this->pendingAdhesionWithPayment('hco_webhook_notify');
        $payment->update(['merchant_reference' => 'ADH-WEBHOOK02']);

        $event = $this->fakeWebhookEvent('ADH-WEBHOOK02', '9000005_1', 'CAPTURED', 9);

        $this->mock(CawlPaymentService::class, fn (MockInterface $mock) => $mock->shouldReceive('unmarshalWebhook')->once()->andReturn($event));

        $this->postJson('/payment/webhook')->assertNoContent();

        $this->assertNotNull($payment->formSubmission->fresh()->notified_at);
        Notification::assertSentOnDemand(FormSubmissionConfirmationNotification::class);
    }

    // ─── Coupon usage ───────────────────────────────────────────────────────────

    public function test_coupon_use_is_never_counted_while_the_fee_is_unpaid(): void
    {
        $coupon = Coupon::factory()->create(['code' => 'REDUC10', 'discount_cents' => 1000]);
        $otherCoupon = Coupon::factory()->create(['code' => 'REDUC15', 'discount_cents' => 1500]);
        $this->mockCheckouts(['hco_first', 'hco_retry', 'hco_switch']);

        $draft = $this->postJson(route('forms.adhesion.draft.save'), [
            'step' => 5,
            'aidants' => [['nom' => 'Dupont', 'prenom' => 'Marie', 'email' => 'marie@exemple.fr', 'aidant_type' => 'parent_handicap']],
            'aides' => [[]],
            'coupon_code' => 'REDUC10',
            'declaration_honneur' => true,
        ]);

        $this->post(route('forms.adhesion.store'), $this->validAdhesionPayload([
            'draft_token' => $draft->json('draft_token'),
            'pending_form_id' => $draft->json('draft_id'),
            'coupon_code' => 'REDUC10',
        ]));

        $this->assertSame(0, $coupon->completedAdhesions()->count());

        $this->post(route('forms.adhesion.store'), $this->validAdhesionPayload([
            'pending_form_id' => $draft->json('draft_id'),
            'coupon_code' => 'REDUC10',
        ]));

        $this->assertSame(0, $coupon->completedAdhesions()->count());

        $this->post(route('forms.adhesion.store'), $this->validAdhesionPayload([
            'pending_form_id' => $draft->json('draft_id'),
            'coupon_code' => 'REDUC15',
        ]));

        $this->assertSame(1, AidantAdhesionForm::count());
        $this->assertSame($otherCoupon->id, AidantAdhesionForm::sole()->coupon_id);
        $this->assertSame(0, $coupon->completedAdhesions()->count());
        $this->assertSame(0, $otherCoupon->completedAdhesions()->count());
    }

    // ─── Reuse protection ───────────────────────────────────────────────────────

    public function test_another_visitors_adhesion_cannot_be_overwritten_through_pending_form_id(): void
    {
        config(['cawl.membership_fee_cents' => 0]);

        $victim = AidantAdhesionForm::factory()->completed()->create(['nom' => 'Victime']);
        FormSubmission::factory()->create([
            'email' => $victim->email,
            'formable_type' => AidantAdhesionForm::class,
            'formable_id' => $victim->id,
        ]);

        $this->post(route('forms.adhesion.store'), $this->validAdhesionPayload([
            'pending_form_id' => $victim->id,
        ]));

        $this->assertSame(2, AidantAdhesionForm::count());
        $this->assertSame('Victime', $victim->fresh()->nom);
    }

    public function test_a_draft_is_not_reused_without_its_draft_token(): void
    {
        config(['cawl.membership_fee_cents' => 0]);

        $draft = AidantAdhesionForm::factory()->draft()->create(['nom' => 'Brouillon']);

        $this->post(route('forms.adhesion.store'), $this->validAdhesionPayload([
            'pending_form_id' => $draft->id,
        ]));

        $this->assertSame(2, AidantAdhesionForm::count());
        $this->assertSame(AidantAdhesionForm::STATUS_DRAFT, $draft->fresh()->status);
        $this->assertSame('Brouillon', $draft->fresh()->nom);
    }

    // ─── Existing data ──────────────────────────────────────────────────────────

    public function test_sync_command_dry_run_reports_without_changing_anything(): void
    {
        [$unpaid] = $this->completedAdhesionWithPayment('cancelled');

        $this->artisan('app:sync-adhesion-payment-statuses --dry-run')
            ->expectsOutputToContain('[DRY RUN] Would change 1 adhesion status(es)')
            ->assertSuccessful();

        $this->assertSame(AidantAdhesionForm::STATUS_COMPLETED, $unpaid->fresh()->status);
    }

    public function test_sync_command_aligns_existing_adhesions_with_their_payments(): void
    {
        [$unpaid] = $this->completedAdhesionWithPayment('cancelled');
        [$freeWithFailedDonation] = $this->completedAdhesionWithPayment('rejected', ['coupon_code' => 'AIDANT2026', 'coupon_discount_cents' => 2000]);
        [$paid] = $this->completedAdhesionWithPayment('captured');
        $withoutPayment = AidantAdhesionForm::factory()->completed()->create();
        [$paidButPending] = $this->completedAdhesionWithPayment('captured');
        $paidButPending->update(['status' => AidantAdhesionForm::STATUS_PENDING_PAYMENT]);

        $this->artisan('app:sync-adhesion-payment-statuses')
            ->expectsOutputToContain('Changed 2 adhesion status(es)')
            ->assertSuccessful();

        $this->assertSame(AidantAdhesionForm::STATUS_PENDING_PAYMENT, $unpaid->fresh()->status);
        $this->assertSame(AidantAdhesionForm::STATUS_COMPLETED, $freeWithFailedDonation->fresh()->status);
        $this->assertSame(AidantAdhesionForm::STATUS_COMPLETED, $paid->fresh()->status);
        $this->assertSame(AidantAdhesionForm::STATUS_COMPLETED, $withoutPayment->fresh()->status);
        $this->assertSame(AidantAdhesionForm::STATUS_COMPLETED, $paidButPending->fresh()->status);
    }

    public function test_prune_command_deletes_unpaid_adhesions_older_than_60_days(): void
    {
        [$stale, $stalePayment] = $this->pendingAdhesionWithPayment('hco_stale');
        [$recent] = $this->pendingAdhesionWithPayment('hco_recent');
        $oldCompleted = AidantAdhesionForm::factory()->completed()->create();

        AidantAdhesionForm::query()->whereKey([$stale->id, $oldCompleted->id])->update(['updated_at' => now()->subDays(61)]);
        AidantAdhesionForm::query()->whereKey($recent->id)->update(['updated_at' => now()->subDays(30)]);

        $this->artisan('app:prune-stale-pending-form-records')
            ->expectsOutput('Pruned 0 stale soutien record(s), 0 stale partenaire record(s) and 1 unpaid adhesion record(s).')
            ->assertSuccessful();

        $this->assertModelMissing($stale);
        $this->assertModelMissing($stalePayment);
        $this->assertModelExists($recent);
        $this->assertModelExists($oldCompleted);
    }

    // ─── Admin visibility ───────────────────────────────────────────────────────

    public function test_pending_payment_adhesions_are_hidden_from_admin_list_dashboard_and_export(): void
    {
        $admin = User::factory()->admin()->create();
        $completed = AidantAdhesionForm::factory()->completed()->create();
        $pending = AidantAdhesionForm::factory()->pendingPayment()->create();

        $this->actingAs($admin)->get('/@/adhesion')
            ->assertInertia(fn ($page) => $page
                ->where('entries.total', 1)
                ->where('entries.data.0.id', $completed->id));

        $this->actingAs($admin)->get('/@')
            ->assertInertia(fn ($page) => $page->where('stats.adhesion', 1));

        $export = $this->actingAs($admin)->get('/@/adhesion/export?'.http_build_query(['format' => 'csv', 'groups' => ['ref']]));
        $content = $export->baseResponse->getFile()->getContent();

        $this->assertStringContainsString($completed->ref, $content);
        $this->assertStringNotContainsString($pending->ref, $content);
    }

    // ─── Helpers ────────────────────────────────────────────────────────────────

    /**
     * @param  list<string>  $hostedCheckoutIds
     */
    private function mockCheckouts(array $hostedCheckoutIds): void
    {
        $this->mock(CawlPaymentService::class, function (MockInterface $mock) use ($hostedCheckoutIds): void {
            $mock->shouldReceive('getHostedCheckoutStatus')->andReturn([
                'status' => 'IN_PROGRESS', 'status_code' => null, 'cawl_payment_id' => null, 'raw' => [],
            ]);
            $mock->shouldReceive('createHostedCheckout')
                ->times(count($hostedCheckoutIds))
                ->andReturn(...array_map(fn (string $id) => [
                    'hosted_checkout_id' => $id,
                    'redirect_url' => 'https://payment.example/'.$id,
                    'returnmac' => 'mac',
                ], $hostedCheckoutIds));
        });
    }

    private function mockCheckoutStatus(string $hostedCheckoutId, string $status): void
    {
        $this->mock(CawlPaymentService::class, function (MockInterface $mock) use ($hostedCheckoutId, $status): void {
            $mock->shouldReceive('getHostedCheckoutStatus')->once()->with($hostedCheckoutId)->andReturn([
                'status' => $status,
                'status_code' => 1,
                'cawl_payment_id' => null,
                'raw' => [],
            ]);
        });
    }

    /**
     * @return array{AidantAdhesionForm, Payment}
     */
    private function pendingAdhesionWithPayment(string $hostedCheckoutId): array
    {
        $form = AidantAdhesionForm::factory()->pendingPayment()->create();
        $submission = FormSubmission::factory()->create([
            'email' => $form->email,
            'formable_type' => AidantAdhesionForm::class,
            'formable_id' => $form->id,
        ]);
        $payment = Payment::factory()->create([
            'form_submission_id' => $submission->id,
            'hosted_checkout_id' => $hostedCheckoutId,
            'amount_cents' => 2000,
            'status' => 'pending',
        ]);

        return [$form, $payment];
    }

    /**
     * @param  array<string, mixed>  $formAttributes
     * @return array{AidantAdhesionForm, Payment}
     */
    private function completedAdhesionWithPayment(string $paymentStatus, array $formAttributes = []): array
    {
        $form = AidantAdhesionForm::factory()->completed()->create($formAttributes);
        $submission = FormSubmission::factory()->create([
            'email' => $form->email,
            'formable_type' => AidantAdhesionForm::class,
            'formable_id' => $form->id,
        ]);
        $payment = Payment::factory()->create([
            'form_submission_id' => $submission->id,
            'status' => $paymentStatus,
        ]);

        return [$form, $payment];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validAdhesionPayload(array $overrides = []): array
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
            'aides' => [[
                'aide_tranche_age' => 'moins_18',
            ]],
        ], $overrides);
    }

    private function fakeWebhookEvent(string $merchantReference, string $paymentId, string $status, int $statusCode): object
    {
        $references = new class($merchantReference)
        {
            public function __construct(private readonly string $reference) {}

            public function getMerchantReference(): string
            {
                return $this->reference;
            }
        };

        $paymentOutput = new class($references)
        {
            public function __construct(private readonly object $references) {}

            public function getReferences(): object
            {
                return $this->references;
            }
        };

        $statusOutput = new class($statusCode)
        {
            public function __construct(private readonly int $code) {}

            public function getStatusCode(): int
            {
                return $this->code;
            }
        };

        $payment = new class($paymentId, $status, $statusOutput, $paymentOutput)
        {
            public function __construct(
                private readonly string $id,
                private readonly string $status,
                private readonly object $statusOutput,
                private readonly object $paymentOutput,
            ) {}

            public function getId(): string
            {
                return $this->id;
            }

            public function getStatus(): string
            {
                return $this->status;
            }

            public function getStatusOutput(): object
            {
                return $this->statusOutput;
            }

            public function getPaymentOutput(): object
            {
                return $this->paymentOutput;
            }
        };

        return new class($payment)
        {
            public function __construct(private readonly object $payment) {}

            public function getPayment(): object
            {
                return $this->payment;
            }
        };
    }
}
