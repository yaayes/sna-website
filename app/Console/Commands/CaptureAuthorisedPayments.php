<?php

namespace App\Console\Commands;

use App\Actions\NotifyOnFormSubmissionCreated;
use App\Actions\ReleasePayment;
use App\Actions\SyncAdhesionFormPaymentStatus;
use App\Models\AidantAdhesionForm;
use App\Models\Membership;
use App\Models\Payment;
use App\Services\CawlPaymentService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use OnlinePayments\Sdk\ResponseException;
use Throwable;

class CaptureAuthorisedPayments extends Command
{
    /** A payment touched more recently may be being captured by the return page or the webhook. */
    private const MINUTES_BEFORE_RETRY = 10;

    protected $signature = 'payments:capture-authorised
                            {--renewals : Only process the payments of membership renewals}
                            {--dry-run : List what would be captured without making any API calls}
                            {--chunk=50 : Number of payments to process per batch}';

    protected $description = 'Capture all authorised (PENDING_CAPTURE) payments that have not yet been captured';

    public function __construct(
        private readonly CawlPaymentService $cawlPaymentService,
        private readonly ReleasePayment $releasePayment,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $dryRun = $this->option('dry-run');
        $chunk = (int) $this->option('chunk');

        $query = Payment::query()
            ->where(fn (Builder $query) => $query->where('status', 'authorized')->orWhere(fn (Builder $query) => $query
                ->awaitingCapture()
                ->where('updated_at', '<=', now()->subMinutes(self::MINUTES_BEFORE_RETRY))))
            ->when($this->option('renewals'), fn (Builder $query) => $query->whereHas(
                'formSubmission',
                fn (Builder $submission) => $submission->whereHasMorph(
                    'formable',
                    AidantAdhesionForm::class,
                    fn (Builder $form) => $form->where('kind', AidantAdhesionForm::KIND_RENEWAL),
                ),
            ))
            ->whereNotNull('cawl_payment_id')
            ->orderBy('created_at');

        $total = $query->count();

        if ($total === 0) {
            $this->info('No authorised payments found.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            '%s %d authorised payment(s)%s.',
            $dryRun ? '[DRY RUN] Would process' : 'Processing',
            $total,
            $dryRun ? '' : ' — verifying status with CAWL before capture',
        ));

        if ($dryRun) {
            $this->table(
                ['ID', 'Merchant Reference', 'Amount', 'Created At', 'CAWL Payment ID'],
                $query->get()->map(fn (Payment $p) => [
                    $p->id,
                    $p->merchant_reference,
                    $p->amountEuros().' €',
                    $p->created_at?->toDateTimeString(),
                    $p->cawl_payment_id,
                ])->all(),
            );

            return self::SUCCESS;
        }

        $captured = 0;
        $skipped = 0;
        $synced = 0;
        $failed = 0;
        $expired = 0;

        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $query->chunkById($chunk, function ($payments) use (&$captured, &$skipped, &$synced, &$failed, &$expired, $bar): void {
            foreach ($payments as $payment) {
                /** @var Payment $payment */
                $this->processPayment($payment, $captured, $skipped, $synced, $failed, $expired);
                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine(2);

        $this->table(
            ['Result', 'Count'],
            [
                ['Captured successfully', $captured],
                ['Already captured / in progress (skipped)', $skipped],
                ['DB status corrected (was stale)', $synced],
                ['Authorisation expired or rejected', $expired],
                ['Errors', $failed],
            ],
        );

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function processPayment(
        Payment $payment,
        int &$captured,
        int &$skipped,
        int &$synced,
        int &$failed,
        int &$expired,
    ): void {
        $lock = $payment->captureLock();

        if (! $lock->get()) {
            $skipped++;

            return;
        }

        try {
            $payment->refresh();

            if ($payment->status !== 'authorized' && ! $payment->isAwaitingCapture()) {
                $skipped++;

                return;
            }

            $wasAwaitingCapture = $payment->status === 'pending';

            // Always verify the real status on CAWL before attempting capture —
            // authorisations from weeks ago may have already expired.
            $result = $this->cawlPaymentService->getPaymentStatus($payment->cawl_payment_id);
            $remoteStatus = strtoupper($result['status'] ?? '');

            if ($remoteStatus !== 'PENDING_CAPTURE') {
                // Sync our local status with whatever CAWL reports now.
                $localStatus = $this->mapRemoteStatus($remoteStatus);

                if ($localStatus !== $payment->status) {
                    $payment->update(['status' => $localStatus, 'status_code' => $result['status_code']]);
                    $synced++;
                }

                if (in_array($remoteStatus, ['CAPTURED', 'CAPTURE_REQUESTED'])) {
                    $skipped++;
                } else {
                    // CANCELLED, REJECTED, etc. — authorisation expired or was voided.
                    $expired++;
                    $this->newLine();
                    $this->warn(sprintf(
                        '  Payment %s (%s): remote status is %s — marked as %s.',
                        $payment->id,
                        $payment->merchant_reference,
                        $remoteStatus,
                        $localStatus,
                    ));
                }

                $this->settleSubmission($payment, $wasAwaitingCapture);

                return;
            }

            if ($this->isPaidOtherwise($payment)) {
                $skipped++;
                $this->newLine();
                $this->warn(sprintf(
                    '  Payment %s (%s): released, the customer already paid or joined another way.',
                    $payment->id,
                    $payment->merchant_reference,
                ));
                $this->release($payment, $result['status_code'], $wasAwaitingCapture);

                return;
            }

            if ($this->mayBePaidOtherwise($payment)) {
                $skipped++;

                return;
            }

            try {
                $this->cawlPaymentService->capturePayment($payment->cawl_payment_id, $payment->amount_cents);
            } catch (ResponseException $exception) {
                if (! $payment->isOlderThanAnAuthorisation()) {
                    throw $exception;
                }

                // CAWL keeps reporting it as authorised, so it would be tried again forever.
                $expired++;
                $this->newLine();
                $this->warn(sprintf(
                    '  Payment %s (%s): released, its authorisation has expired.',
                    $payment->id,
                    $payment->merchant_reference,
                ));
                $this->release($payment, $result['status_code'], $wasAwaitingCapture);

                return;
            }

            $payment->update(['status' => 'captured', 'status_code' => $result['status_code']]);
            $this->settleSubmission($payment, $wasAwaitingCapture);
            $captured++;
        } catch (Throwable $e) {
            $failed++;
            $this->newLine();
            $this->error(sprintf(
                '  Payment %s (%s): %s',
                $payment->id,
                $payment->merchant_reference,
                $e->getMessage(),
            ));
        } finally {
            $lock->release();
        }
    }

    /**
     * Give up a payment that CAWL has just reported as not captured, whatever we had saved.
     */
    private function release(Payment $payment, ?int $statusCode, bool $wasAwaitingCapture): void
    {
        $payment->update(['status' => 'pending', 'status_code' => $statusCode]);
        ($this->releasePayment)($payment);
        $this->settleSubmission($payment, $wasAwaitingCapture);
    }

    /**
     * Whether capturing this payment would charge the customer twice: they paid the same submission
     * with another payment, or it is a renewal and they are a member for that year through another
     * form. Of two authorised payments, the first one captured wins.
     */
    private function isPaidOtherwise(Payment $payment): bool
    {
        $membership = $this->membershipThroughAnotherForm($payment);

        return ($membership && $membership->payment?->status !== 'authorized')
            || $this->otherPayments($payment)->where('status', 'captured')->exists();
    }

    /**
     * Whether another payment may still pay for the same thing, but its money is not collected yet.
     * This one is neither captured nor given up until the outcome of the other is known.
     */
    private function mayBePaidOtherwise(Payment $payment): bool
    {
        return $this->membershipThroughAnotherForm($payment) !== null
            || ($payment->status === 'pending' && $this->otherPayments($payment)->where('status', 'authorized')->exists());
    }

    /**
     * The membership a renewal would pay for a second time. Its form may have been deleted since.
     */
    private function membershipThroughAnotherForm(Payment $payment): ?Membership
    {
        $form = $payment->formSubmission?->formable;

        if (! $form instanceof AidantAdhesionForm || $form->kind !== AidantAdhesionForm::KIND_RENEWAL) {
            return null;
        }

        return $form->member?->memberships()
            ->where('year', $form->membershipYear())
            ->where(fn (Builder $query) => $query
                ->whereNull('aidant_adhesion_form_id')
                ->orWhere('aidant_adhesion_form_id', '!=', $form->id))
            ->with('payment')
            ->first();
    }

    /**
     * @return Builder<Payment>
     */
    private function otherPayments(Payment $payment): Builder
    {
        return Payment::query()
            ->where('form_submission_id', $payment->form_submission_id)
            ->whereKeyNot($payment->id);
    }

    /**
     * Keep the adhesion form status in step with the payment (completed once paid, back to
     * pending payment when an authorisation expires). A payment whose first capture failed was
     * never confirmed, so its emails are sent now.
     */
    private function settleSubmission(Payment $payment, bool $wasAwaitingCapture): void
    {
        $submission = $payment->formSubmission()->with('formable')->first();

        if ($submission) {
            (new SyncAdhesionFormPaymentStatus)($submission);

            if ($wasAwaitingCapture && $payment->isSuccessful()) {
                (new NotifyOnFormSubmissionCreated)($submission);
            }
        }
    }

    private function mapRemoteStatus(string $remoteStatus): string
    {
        return match ($remoteStatus) {
            'CAPTURED', 'PAID' => 'captured',
            'REJECTED', 'REJECTED_CAPTURE' => 'rejected',
            'CANCELLED' => 'cancelled',
            'CAPTURE_REQUESTED', 'AUTHORIZATION_REQUESTED', 'PENDING_CAPTURE' => 'authorized',
            default => 'pending',
        };
    }
}
