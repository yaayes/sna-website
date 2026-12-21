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

        $payment->raw_response = $result['raw'];
        $this->record($payment, $result['status'] ?? '', $result['cawl_payment_id'], $result['status_code']);
    }

    /**
     * Save the status CAWL reports. PENDING_CAPTURE means the payment is authorised but the money
     * is not collected yet: it only counts once the capture went through. If the capture fails,
     * the payment stays pending and is awaiting capture, so that it can be tried again.
     */
    public function record(Payment $payment, string $cawlStatus, ?string $cawlPaymentId, ?int $statusCode): void
    {
        $payment->fill(['cawl_payment_id' => $cawlPaymentId, 'status_code' => $statusCode])->save();

        if (strtoupper($cawlStatus) === 'PENDING_CAPTURE' && $cawlPaymentId) {
            $this->cawlPaymentService->capturePayment($cawlPaymentId, $payment->amount_cents);
        }

        $payment->update(['status' => Payment::statusFromCawl($cawlStatus)]);
    }
}
