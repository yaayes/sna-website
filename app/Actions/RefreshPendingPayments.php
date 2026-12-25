<?php

namespace App\Actions;

use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use OnlinePayments\Sdk\ReferenceException;
use OnlinePayments\Sdk\ResponseException;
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
        private readonly ReleasePayment $releasePayment,
    ) {}

    /**
     * Only one of the payments is collected: the others are released.
     *
     * @param  Builder<Payment>  $payments  All the payments of one person for the same thing.
     * @return string|null Why the person must not pay again, or null if they can.
     */
    public function __invoke(Builder $payments): ?string
    {
        [$successful, $pending] = $payments
            ->where(fn (Builder $query) => $query
                ->whereIn('status', ['captured', 'authorized'])
                ->orWhere(fn (Builder $query) => $query->where('status', 'pending')->whereNull('release_requested_at')))
            ->with('formSubmission.formable')
            ->oldest('id')
            ->get()
            ->partition(fn (Payment $payment): bool => $payment->isSuccessful());

        // The person has paid since these were started, even if it was too long ago to stop them now.
        $lastPaidAt = $successful->max('paid_at');
        [$replaced, $pending] = $pending->partition(fn (Payment $payment): bool => $lastPaidAt !== null && $payment->created_at->lte($lastPaidAt));
        $replaced->each($this->releasePayment);

        $paid = $successful->first(fn (Payment $payment): bool => $payment->isRecentlyPaid());
        $reason = null;

        foreach ($paid ? [] : $pending as $payment) {
            $error = $this->refresh($payment);
            $isCawlUnreachable = $error !== null && ! $error instanceof ResponseException;

            if ($payment->isSuccessful()) {
                $paid = $payment;

                break;
            }

            if ($payment->authorisationHasExpired() && ! $isCawlUnreachable) {
                ($this->releasePayment)($payment);
            } elseif ($payment->isAwaitingCapture()) {
                $reason = self::AWAITING_CAPTURE;
            } elseif ($error !== null && ! $this->isUnknownToCawl($error)) {
                $reason ??= self::UNCONFIRMED;
            }

            // Each call may wait until it times out: do not ask about the others.
            if ($isCawlUnreachable) {
                break;
            }
        }

        if ($paid === null) {
            return $reason;
        }

        $pending->reject(fn (Payment $payment): bool => $payment->is($paid))->each($this->releasePayment);

        if ($paid->formSubmission) {
            (new SyncAdhesionFormPaymentStatus)($paid->formSubmission);
            (new NotifyOnFormSubmissionCreated)($paid->formSubmission);
        }

        return self::CONFIRMED;
    }

    private function refresh(Payment $payment): ?Throwable
    {
        try {
            ($this->refreshPaymentStatus)($payment);

            return null;
        } catch (Throwable $exception) {
            report($exception);
            $payment->refresh();

            return $exception;
        }
    }

    /**
     * CAWL forgets old checkouts, which must not prevent people from paying.
     */
    private function isUnknownToCawl(Throwable $error): bool
    {
        return $error instanceof ReferenceException && in_array($error->getHttpStatusCode(), [404, 410], true);
    }
}
