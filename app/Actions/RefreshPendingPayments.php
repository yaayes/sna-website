<?php

namespace App\Actions;

use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Asks CAWL about payments whose outcome is unknown, before letting someone pay again. One that
 * went through completes its submission and sends the confirmation.
 */
class RefreshPendingPayments
{
    public function __construct(private readonly RefreshPaymentStatus $refreshPaymentStatus) {}

    /**
     * @param  Builder<Payment>  $payments
     * @return Collection<int, Payment> The payments that were pending, with their current status.
     */
    public function __invoke(Builder $payments): Collection
    {
        return $payments->where('status', 'pending')->with('formSubmission.formable')->get()->each(function (Payment $payment): void {
            try {
                ($this->refreshPaymentStatus)($payment);
            } catch (Throwable $exception) {
                // CAWL forgets old checkouts, which must not prevent people from paying.
                report($exception);
                $payment->refresh();
            }

            if ($payment->isSuccessful() && $payment->formSubmission) {
                (new SyncAdhesionFormPaymentStatus)($payment->formSubmission);
                (new NotifyOnFormSubmissionCreated)($payment->formSubmission);
            }
        });
    }
}
