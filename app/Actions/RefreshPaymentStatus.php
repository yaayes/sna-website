<?php

namespace App\Actions;

use App\Models\Payment;
use App\Services\CawlPaymentService;

class RefreshPaymentStatus
{
    public function __construct(private readonly CawlPaymentService $cawlPaymentService) {}

    /**
     * Ask CAWL what became of a payment, unless its outcome is already known.
     */
    public function __invoke(Payment $payment): void
    {
        if ($payment->status !== 'pending') {
            return;
        }

        $result = $this->cawlPaymentService->getHostedCheckoutStatus($payment->hosted_checkout_id);

        $payment->update([
            'status' => Payment::statusFromCawl($result['status'] ?? ''),
            'cawl_payment_id' => $result['cawl_payment_id'],
            'status_code' => $result['status_code'],
            'raw_response' => $result['raw'],
        ]);

        // PENDING_CAPTURE means the authorisation succeeded but the funds have not yet
        // been transferred. We must explicitly request capture to collect the money.
        if (strtoupper($result['status'] ?? '') === 'PENDING_CAPTURE' && $result['cawl_payment_id']) {
            $this->cawlPaymentService->capturePayment($result['cawl_payment_id'], $payment->amount_cents);
        }
    }
}
