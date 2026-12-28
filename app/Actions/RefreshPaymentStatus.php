<?php

namespace App\Actions;

use App\Models\Payment;
use App\Services\CawlPaymentService;

class RefreshPaymentStatus
{
    /** CAWL answers about a hosted checkout for three hours, and about its payment at any time. */
    private const CHECKOUT_LIFETIME_HOURS = 3;

    /** Longer than a capture takes, so that waiting for another one tells how it ended. */
    private const CAPTURE_WAIT_SECONDS = 20;

    public function __construct(private readonly CawlPaymentService $cawlPaymentService) {}

    /**
     * Ask CAWL what became of a payment, unless its outcome is already known.
     */
    public function __invoke(Payment $payment): void
    {
        if ($payment->status !== 'pending') {
            return;
        }

        if ($payment->created_at->lte(now()->subHours(self::CHECKOUT_LIFETIME_HOURS))) {
            $this->refreshFromPayment($payment);

            return;
        }

        $result = $this->cawlPaymentService->getHostedCheckoutStatus($payment->hosted_checkout_id);

        $payment->raw_response = $result['raw'];
        $this->record($payment, $result['status'] ?? '', $result['cawl_payment_id'], $result['status_code']);
    }

    /**
     * Without a payment id, the customer left the checkout before paying: there is nothing to ask.
     */
    private function refreshFromPayment(Payment $payment): void
    {
        if ($payment->cawl_payment_id === null) {
            return;
        }

        $result = $this->cawlPaymentService->getPaymentStatus($payment->cawl_payment_id);

        $this->record($payment, $result['status'], $payment->cawl_payment_id, $result['status_code']);
    }

    /**
     * Save the status CAWL reports. PENDING_CAPTURE means the payment is authorised but the money
     * is not collected yet: it only counts once the capture went through. If the capture fails,
     * the payment stays pending and is awaiting capture, so that it can be tried again. A payment
     * that was given up is cancelled instead of captured.
     */
    public function record(Payment $payment, string $cawlStatus, ?string $cawlPaymentId, ?int $statusCode): void
    {
        $payment->fill(['cawl_payment_id' => $cawlPaymentId, 'status_code' => $statusCode])->save();

        if (strtoupper($cawlStatus) === 'PENDING_CAPTURE' && $cawlPaymentId) {
            $payment->captureLock()->block(self::CAPTURE_WAIT_SECONDS, fn () => $this->capture($payment, $cawlStatus, $cawlPaymentId));

            return;
        }

        $this->saveStatus($payment, $cawlStatus);
    }

    private function capture(Payment $payment, string $cawlStatus, string $cawlPaymentId): void
    {
        $statusBeforeWaiting = $payment->status;
        $payment->refresh();

        if ($payment->release_requested_at !== null) {
            app(ReleasePayment::class)($payment);

            return;
        }

        if ($payment->isSuccessful() && $payment->status !== $statusBeforeWaiting) {
            return;
        }

        $this->cawlPaymentService->capturePayment($cawlPaymentId, $payment->amount_cents);
        $this->saveStatus($payment, $cawlStatus);
    }

    private function saveStatus(Payment $payment, string $cawlStatus): void
    {
        // The webhook may have saved "captured" while the capture was running: never go back from it.
        Payment::query()
            ->whereKey($payment->id)
            ->where('status', '!=', 'captured')
            ->update(['status' => Payment::statusFromCawl($cawlStatus)]);

        $payment->refresh()->save();
    }
}
