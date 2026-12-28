<?php

namespace Tests\Feature;

use App\Actions\RefreshPaymentStatus;
use App\Models\AidantAdhesionForm;
use App\Models\FormSubmission;
use App\Models\Member;
use App\Models\Payment;
use App\Services\CawlPaymentService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Mockery\MockInterface;
use OnlinePayments\Sdk\Domain\ErrorResponse;
use OnlinePayments\Sdk\ValidationException;
use Tests\TestCase;

class CaptureAuthorisedPaymentsTest extends TestCase
{
    use RefreshDatabase;
    use WithFaker;

    // ─── Dry-run ──────────────────────────────────────────────────────────────

    public function test_dry_run_lists_payments_without_calling_api(): void
    {
        Payment::factory()->count(3)->create([
            'status' => 'authorized',
            'cawl_payment_id' => '9000001_1',
        ]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('getPaymentStatus');
            $mock->shouldNotReceive('capturePayment');
        });

        $this->artisan('payments:capture-authorised --dry-run')
            ->assertSuccessful();
    }

    public function test_exits_early_when_no_authorised_payments(): void
    {
        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('getPaymentStatus');
            $mock->shouldNotReceive('capturePayment');
        });

        $this->artisan('payments:capture-authorised')
            ->expectsOutput('No authorised payments found.')
            ->assertSuccessful();
    }

    // ─── Happy path ───────────────────────────────────────────────────────────

    public function test_retries_payments_whose_first_capture_failed(): void
    {
        $awaitingCapture = Payment::factory()->create(['status' => 'pending', 'status_code' => 5, 'cawl_payment_id' => '9000002_1', 'amount_cents' => 1500, 'updated_at' => now()->subHour()]);
        $unfinished = Payment::factory()->create(['status' => 'pending', 'status_code' => 46, 'cawl_payment_id' => '9000003_1']);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')->once()->with('9000002_1')->andReturn(['status' => 'PENDING_CAPTURE', 'status_code' => 5]);
            $mock->shouldReceive('capturePayment')->once()->with('9000002_1', 1500);
        });

        $this->artisan('payments:capture-authorised')->assertSuccessful();

        $this->assertSame('captured', $awaitingCapture->fresh()->status);
        $this->assertSame('pending', $unfinished->fresh()->status);
    }

    public function test_payment_being_captured_elsewhere_is_left_alone(): void
    {
        Payment::factory()->create(['status' => 'pending', 'status_code' => 5, 'cawl_payment_id' => '9000002_1', 'updated_at' => now()->subMinutes(2)]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('getPaymentStatus');
            $mock->shouldNotReceive('capturePayment');
        });

        $this->artisan('payments:capture-authorised')->assertSuccessful();
    }

    public function test_submission_already_paid_is_not_charged_twice(): void
    {
        $awaitingCapture = Payment::factory()->create(['status' => 'pending', 'status_code' => 5, 'cawl_payment_id' => '9000002_1', 'updated_at' => now()->subHour()]);
        Payment::factory()->captured()->create(['form_submission_id' => $awaitingCapture->form_submission_id]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')->once()->andReturn(['status' => 'PENDING_CAPTURE', 'status_code' => 5]);
            $mock->shouldNotReceive('capturePayment');
            $mock->shouldReceive('cancelPayment')->once()->with('9000002_1');
        });

        $this->artisan('payments:capture-authorised')->assertSuccessful();

        $this->assertSame('cancelled', $awaitingCapture->fresh()->status);
    }

    public function test_renewal_is_not_charged_when_the_member_joined_with_another_form(): void
    {
        $member = Member::factory()->create();
        $renewal = AidantAdhesionForm::factory()->pendingPayment()->create(['kind' => AidantAdhesionForm::KIND_RENEWAL, 'membership_year' => 2027, 'member_id' => $member->id]);
        $submission = FormSubmission::factory()->create(['formable_type' => AidantAdhesionForm::class, 'formable_id' => $renewal->id]);
        $payment = Payment::factory()->create(['form_submission_id' => $submission->id, 'status' => 'pending', 'status_code' => 5, 'cawl_payment_id' => '9000002_1', 'updated_at' => now()->subHour()]);
        $adhesion = AidantAdhesionForm::factory()->create(['membership_year' => 2027, 'member_id' => $member->id]);
        $member->memberships()->create(['year' => 2027, 'aidant_adhesion_form_id' => $adhesion->id, 'amount_paid_cents' => 2000, 'activated_at' => now()]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')->once()->andReturn(['status' => 'PENDING_CAPTURE', 'status_code' => 5]);
            $mock->shouldNotReceive('capturePayment');
            $mock->shouldReceive('cancelPayment')->once()->with('9000002_1');
        });

        $this->artisan('payments:capture-authorised --renewals')->assertSuccessful();

        $this->assertSame('cancelled', $payment->fresh()->status);
        $this->assertSame($adhesion->id, $member->memberships()->sole()->aidant_adhesion_form_id);
    }

    public function test_only_one_of_two_authorised_payments_is_captured(): void
    {
        $first = Payment::factory()->create(['status' => 'authorized', 'cawl_payment_id' => '9000002_1', 'amount_cents' => 1500]);
        $second = Payment::factory()->create(['status' => 'authorized', 'cawl_payment_id' => '9000003_1', 'form_submission_id' => $first->form_submission_id]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')->twice()->andReturn(['status' => 'PENDING_CAPTURE', 'status_code' => 5]);
            $mock->shouldReceive('capturePayment')->once()->with('9000002_1', 1500);
            $mock->shouldReceive('cancelPayment')->once()->with('9000003_1');
        });

        $this->artisan('payments:capture-authorised')->assertSuccessful();

        $this->assertSame('captured', $first->fresh()->status);
        $this->assertSame('cancelled', $second->fresh()->status);
    }

    public function test_expired_authorisation_is_released_instead_of_being_tried_forever(): void
    {
        $expired = $this->awaitingCapture(['created_at' => now()->subDays(8)]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')->once()->andReturn(['status' => 'PENDING_CAPTURE', 'status_code' => 5]);
            $mock->shouldReceive('capturePayment')->once()->andThrow(new ValidationException(400, new ErrorResponse));
            $mock->shouldReceive('cancelPayment')->once();
        });

        $this->artisan('payments:capture-authorised')->assertSuccessful();
        $this->artisan('payments:capture-authorised')->assertSuccessful();

        $this->assertNotNull($expired->fresh()->release_requested_at);
    }

    public function test_refused_capture_is_tried_again_while_the_authorisation_is_valid(): void
    {
        $payment = $this->awaitingCapture(['created_at' => now()->subDays(6)]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')->twice()->andReturn(['status' => 'PENDING_CAPTURE', 'status_code' => 5]);
            $mock->shouldReceive('capturePayment')->twice()->andThrow(new ValidationException(400, new ErrorResponse));
            $mock->shouldNotReceive('cancelPayment');
        });

        $this->artisan('payments:capture-authorised')->assertFailed();
        $this->artisan('payments:capture-authorised')->assertFailed();

        $this->assertNull($payment->fresh()->release_requested_at);
    }

    public function test_payment_locked_by_the_return_page_is_left_alone(): void
    {
        $payment = $this->awaitingCapture();
        $payment->captureLock()->get();

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('getPaymentStatus');
            $mock->shouldNotReceive('capturePayment');
        });

        $this->artisan('payments:capture-authorised')->assertSuccessful();

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_return_page_does_not_capture_a_payment_the_job_has_just_captured(): void
    {
        $payment = $this->awaitingCapture();
        Payment::whereKey($payment->id)->update(['status' => 'captured']);

        $this->mock(CawlPaymentService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('capturePayment'));

        app(RefreshPaymentStatus::class)->record($payment, 'PENDING_CAPTURE', $payment->cawl_payment_id, 5);

        $this->assertSame('captured', $payment->fresh()->status);
    }

    public function test_payment_waits_for_the_outcome_of_another_one_that_is_only_authorised(): void
    {
        $first = $this->awaitingCapture();
        $second = Payment::factory()->create(['form_submission_id' => $first->form_submission_id, 'status' => 'authorized', 'cawl_payment_id' => '9000003_1']);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')->with('9000002_1')->andReturn(['status' => 'PENDING_CAPTURE', 'status_code' => 5]);
            $mock->shouldReceive('getPaymentStatus')->with('9000003_1')->andReturn(['status' => 'REJECTED', 'status_code' => 2]);
            $mock->shouldReceive('capturePayment')->once()->with('9000002_1', 1500);
            $mock->shouldNotReceive('cancelPayment');
        });

        $this->artisan('payments:capture-authorised')->assertSuccessful();
        $this->assertSame('pending', $first->fresh()->status);
        $this->assertNull($first->fresh()->release_requested_at);
        $this->assertSame('rejected', $second->fresh()->status);

        $this->artisan('payments:capture-authorised')->assertSuccessful();
        $this->assertSame('captured', $first->fresh()->status);
    }

    public function test_renewal_waits_when_the_membership_rests_on_a_payment_that_is_only_authorised(): void
    {
        [$payment, $member] = $this->renewalAwaitingCapture();
        $otherPayment = Payment::factory()->create(['status' => 'authorized']);
        $member->memberships()->create(['year' => 2027, 'aidant_adhesion_form_id' => AidantAdhesionForm::factory()->create()->id, 'payment_id' => $otherPayment->id, 'amount_paid_cents' => 2000, 'activated_at' => now()]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')->once()->andReturn(['status' => 'PENDING_CAPTURE', 'status_code' => 5]);
            $mock->shouldNotReceive('capturePayment');
            $mock->shouldNotReceive('cancelPayment');
        });

        $this->artisan('payments:capture-authorised --renewals')->assertSuccessful();

        $this->assertNull($payment->fresh()->release_requested_at);
    }

    public function test_renewal_is_not_charged_when_the_form_of_the_membership_was_deleted(): void
    {
        [$payment, $member] = $this->renewalAwaitingCapture();
        $member->memberships()->create(['year' => 2027, 'aidant_adhesion_form_id' => null, 'amount_paid_cents' => 2000, 'activated_at' => now()]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')->once()->andReturn(['status' => 'PENDING_CAPTURE', 'status_code' => 5]);
            $mock->shouldNotReceive('capturePayment');
            $mock->shouldReceive('cancelPayment')->once();
        });

        $this->artisan('payments:capture-authorised --renewals')->assertSuccessful();

        $this->assertSame('cancelled', $payment->fresh()->status);
        $this->assertTrue($member->hasMembershipFor(2027));
    }

    public function test_renewals_option_leaves_the_other_forms_out(): void
    {
        foreach ([AidantAdhesionForm::KIND_RENEWAL => '9000002_1', AidantAdhesionForm::KIND_ADHESION => '9000003_1'] as $kind => $cawlPaymentId) {
            $form = AidantAdhesionForm::factory()->pendingPayment()->create(['kind' => $kind]);
            $submission = FormSubmission::factory()->create(['formable_type' => AidantAdhesionForm::class, 'formable_id' => $form->id]);
            Payment::factory()->create(['form_submission_id' => $submission->id, 'status' => 'pending', 'status_code' => 5, 'cawl_payment_id' => $cawlPaymentId, 'amount_cents' => 1500, 'updated_at' => now()->subHour()]);
        }

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')->once()->with('9000002_1')->andReturn(['status' => 'PENDING_CAPTURE', 'status_code' => 5]);
            $mock->shouldReceive('capturePayment')->once()->with('9000002_1', 1500);
        });

        $this->artisan('payments:capture-authorised --renewals')->assertSuccessful();
    }

    public function test_captures_pending_capture_payments(): void
    {
        $payment = Payment::factory()->create([
            'status' => 'authorized',
            'cawl_payment_id' => '9000002_1',
            'amount_cents' => 1500,
        ]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')
                ->once()
                ->with('9000002_1')
                ->andReturn(['status' => 'PENDING_CAPTURE', 'status_code' => 5]);

            $mock->shouldReceive('capturePayment')
                ->once()
                ->with('9000002_1', 1500);
        });

        $this->artisan('payments:capture-authorised')->assertSuccessful();

        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'captured']);
    }

    public function test_skips_payment_already_captured_on_cawl(): void
    {
        $payment = Payment::factory()->create([
            'status' => 'authorized',
            'cawl_payment_id' => '9000003_1',
            'amount_cents' => 2000,
        ]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')
                ->once()
                ->with('9000003_1')
                ->andReturn(['status' => 'CAPTURED', 'status_code' => 9]);

            $mock->shouldNotReceive('capturePayment');
        });

        $this->artisan('payments:capture-authorised')->assertSuccessful();

        // DB was stale (authorized) — should now be corrected to captured.
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'captured', 'status_code' => 9]);
    }

    public function test_skips_payment_with_capture_already_requested(): void
    {
        $payment = Payment::factory()->create([
            'status' => 'authorized',
            'cawl_payment_id' => '9000004_1',
            'amount_cents' => 2000,
        ]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')
                ->once()
                ->with('9000004_1')
                ->andReturn(['status' => 'CAPTURE_REQUESTED', 'status_code' => 91]);

            $mock->shouldNotReceive('capturePayment');
        });

        $this->artisan('payments:capture-authorised')->assertSuccessful();

        // CAPTURE_REQUESTED is in-flight; DB stays as authorized until webhook confirms.
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'authorized']);
    }

    public function test_syncs_stale_db_status_when_already_captured_on_cawl(): void
    {
        // Simulates the scenario where capture succeeded on CAWL in a previous run
        // but the local DB status was never updated (e.g. due to the old chunk() bug).
        $payment = Payment::factory()->create([
            'status' => 'authorized',
            'cawl_payment_id' => '9000009_1',
            'amount_cents' => 3000,
            'status_code' => null,
        ]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')
                ->once()
                ->with('9000009_1')
                ->andReturn(['status' => 'CAPTURED', 'status_code' => 9]);

            $mock->shouldNotReceive('capturePayment');
        });

        $this->artisan('payments:capture-authorised')->assertSuccessful();

        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'captured', 'status_code' => 9]);
    }

    // ─── Expired / voided authorisations ─────────────────────────────────────

    public function test_marks_expired_authorisation_as_cancelled(): void
    {
        $payment = Payment::factory()->create([
            'status' => 'authorized',
            'cawl_payment_id' => '9000005_1',
        ]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')
                ->once()
                ->with('9000005_1')
                ->andReturn(['status' => 'CANCELLED', 'status_code' => 6]);

            $mock->shouldNotReceive('capturePayment');
        });

        $this->artisan('payments:capture-authorised')->assertSuccessful();

        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'cancelled']);
    }

    public function test_marks_rejected_authorisation_as_rejected(): void
    {
        $payment = Payment::factory()->create([
            'status' => 'authorized',
            'cawl_payment_id' => '9000006_1',
        ]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')
                ->once()
                ->with('9000006_1')
                ->andReturn(['status' => 'REJECTED_CAPTURE', 'status_code' => 93]);

            $mock->shouldNotReceive('capturePayment');
        });

        $this->artisan('payments:capture-authorised')->assertSuccessful();

        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'rejected']);
    }

    // ─── Error handling ───────────────────────────────────────────────────────

    public function test_continues_processing_remaining_payments_after_an_error(): void
    {
        $failing = Payment::factory()->create([
            'status' => 'authorized',
            'cawl_payment_id' => '9000007_1',
            'amount_cents' => 500,
            'merchant_reference' => 'ADH-FAIL001',
        ]);

        $succeeding = Payment::factory()->create([
            'status' => 'authorized',
            'cawl_payment_id' => '9000008_1',
            'amount_cents' => 1000,
            'merchant_reference' => 'ADH-OK001',
        ]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getPaymentStatus')
                ->with('9000007_1')
                ->andThrow(new \RuntimeException('API timeout'));

            $mock->shouldReceive('getPaymentStatus')
                ->with('9000008_1')
                ->andReturn(['status' => 'PENDING_CAPTURE', 'status_code' => 5]);

            $mock->shouldReceive('capturePayment')
                ->once()
                ->with('9000008_1', 1000);
        });

        // Returns FAILURE because one payment errored.
        $this->artisan('payments:capture-authorised')->assertFailed();

        // The succeeding payment was still processed.
        $this->assertDatabaseHas('payments', ['id' => $succeeding->id, 'status' => 'captured']);
    }

    public function test_does_not_process_payments_without_cawl_payment_id(): void
    {
        Payment::factory()->create([
            'status' => 'authorized',
            'cawl_payment_id' => null,
        ]);

        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('getPaymentStatus');
            $mock->shouldNotReceive('capturePayment');
        });

        $this->artisan('payments:capture-authorised')
            ->expectsOutput('No authorised payments found.')
            ->assertSuccessful();
    }

    public function test_renewal_captures_are_tried_again_every_hour(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, 'payments:capture-authorised --renewals'));

        $this->assertSame('0 * * * *', $event?->expression);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function awaitingCapture(array $attributes = []): Payment
    {
        return Payment::factory()->create(array_merge([
            'status' => 'pending', 'status_code' => 5, 'cawl_payment_id' => '9000002_1', 'amount_cents' => 1500, 'updated_at' => now()->subHour(),
        ], $attributes));
    }

    /**
     * @return array{Payment, Member}
     */
    private function renewalAwaitingCapture(): array
    {
        $member = Member::factory()->create();
        $renewal = AidantAdhesionForm::factory()->pendingPayment()->create(['kind' => AidantAdhesionForm::KIND_RENEWAL, 'membership_year' => 2027, 'member_id' => $member->id]);
        $submission = FormSubmission::factory()->create(['formable_type' => AidantAdhesionForm::class, 'formable_id' => $renewal->id]);

        return [$this->awaitingCapture(['form_submission_id' => $submission->id]), $member];
    }
}
