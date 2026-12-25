<?php

namespace App\Actions;

use App\Models\Payment;
use App\Services\CawlPaymentService;
use Throwable;

/**
 * Gives up a payment that must no longer be collected, for instance because the person paid
 * another way. The decision is saved before calling CAWL: whatever it answers, nothing captures
 * the payment afterwards, even if the customer only authorises it later.
 */
class ReleasePayment
{
    public function __construct(private readonly CawlPaymentService $cawlPaymentService) {}

    public function __invoke(Payment $payment): void
    {
        if ($payment->status !== 'pending') {
            return;
        }

        $payment->update(['release_requested_at' => $payment->release_requested_at ?? now()]);

        if (! $payment->isAuthorised() || $payment->cawl_payment_id === null) {
            return;
        }

        try {
            $this->cawlPaymentService->cancelPayment($payment->cawl_payment_id);
            $payment->update(['status' => 'cancelled']);
        } catch (Throwable $exception) {
            // Tried again by the payments:release command.
            report($exception);
        }
    }
}
