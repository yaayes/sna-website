<?php

namespace App\Actions;

use App\Models\Payment;
use App\Services\CawlPaymentService;
use Illuminate\Database\Eloquent\Builder;
use OnlinePayments\Sdk\ReferenceException;
use Throwable;

/**
 * Asks CAWL about someone's payments whose outcome is unknown, before letting them pay again. One
 * that went through completes its submission and sends the confirmation.
 */
class RefreshPendingPayments
{
    public const CONFIRMED = 'confirmed';

    public const AWAITING_CAPTURE = 'awaiting_capture';

    public const UNCONFIRMED = 'unconfirmed';

    public function __construct(
        private readonly RefreshPaymentStatus $refreshPaymentStatus,
        private readonly CawlPaymentService $cawlPaymentService,
    ) {}

    /**
     * Only one of the payments is collected: the others are released.
     *
     * @param  Builder<Payment>  $payments  All the payments of one person for the same thing.
     * @return string|null Why the person must not pay again, or null if they can.
     */
    public function __invoke(Builder $payments): ?string
    {
        $payments = $payments->pendingOrRecentlyPaid()->with('formSubmission.formable')->oldest('id')->get();
        $paid = $payments->first(fn (Payment $payment): bool => $payment->isSuccessful());
        $reason = null;

        foreach ($paid ? [] : $payments as $payment) {
            $isVerified = $this->refresh($payment);

            if ($payment->isSuccessful()) {
                $paid = $payment;

                break;
            }

            if ($payment->authorisationHasExpired()) {
                $this->release($payment);
            } elseif ($payment->isAwaitingCapture()) {
                $reason = self::AWAITING_CAPTURE;
            } elseif (! $isVerified) {
                $reason ??= self::UNCONFIRMED;
            }
        }

        if ($paid === null) {
            return $reason;
        }

        $payments->reject(fn (Payment $payment): bool => $payment->is($paid))->each($this->release(...));

        if ($paid->formSubmission) {
            (new SyncAdhesionFormPaymentStatus)($paid->formSubmission);
            (new NotifyOnFormSubmissionCreated)($paid->formSubmission);
        }

        return self::CONFIRMED;
    }

    /**
     * @return bool Whether CAWL answered. It forgets old checkouts, which is an answer too.
     */
    private function refresh(Payment $payment): bool
    {
        try {
            ($this->refreshPaymentStatus)($payment);

            return true;
        } catch (Throwable $exception) {
            report($exception);
            $payment->refresh();

            return $exception instanceof ReferenceException && in_array($exception->getHttpStatusCode(), [404, 410], true);
        }
    }

    /**
     * Give up an authorisation that must no longer be captured, so that nothing collects it later.
     */
    private function release(Payment $payment): void
    {
        if (! $payment->isAwaitingCapture() || $payment->cawl_payment_id === null) {
            return;
        }

        try {
            $this->cawlPaymentService->cancelPayment($payment->cawl_payment_id);
            $payment->update(['status' => 'cancelled']);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
