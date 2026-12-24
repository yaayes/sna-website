<?php

namespace App\Concerns;

use App\Actions\RefreshPendingPayments;
use App\Models\FormSubmission;
use App\Models\Member;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Stops someone from paying again while an earlier payment may still be collected, for instance
 * after its capture failed. To be called before starting a checkout.
 */
trait PreventsDoublePayments
{
    /**
     * The page to show instead of a new checkout, or null if the person can pay.
     *
     * The earlier payment is looked for on the form being retried, and on the forms with the same
     * email and name: two people may share an email, and each must be able to pay.
     *
     * @param  class-string<Model>  $formClass
     * @param  array<int, string>  $nameColumns  One or two columns holding the person's name.
     * @param  array<string, mixed>  $attributes  The submitted values of the form's columns.
     */
    private function earlierPaymentPage(string $formClass, array $nameColumns, array $attributes, ?int $retriedFormId): ?Response
    {
        $nameKey = fn (array $values): string => Member::nameKey(...array_pad(
            array_map(fn (string $column): string => (string) ($values[$column] ?? ''), $nameColumns),
            2,
            '',
        ));

        $formIds = $formClass::query()
            ->whereRaw('lower(trim(email)) = ?', [Member::normalizeEmail($attributes['email'] ?? null)])
            ->whereHas('submission.payments', fn (Builder $payments) => $payments->where('status', 'pending'))
            ->get(['id', ...$nameColumns])
            ->filter(fn (Model $form): bool => $nameKey($form->getAttributes()) === $nameKey($attributes))
            ->pluck('id')
            ->push($retriedFormId)
            ->filter();

        $payments = app(RefreshPendingPayments::class)(Payment::query()->whereIn(
            'form_submission_id',
            FormSubmission::query()->select('id')->where('formable_type', $formClass)->whereIn('formable_id', $formIds),
        ));

        return match (true) {
            $payments->contains(fn (Payment $payment): bool => $payment->isSuccessful()) => $this->paymentStatusPage('confirmed'),
            $payments->contains(fn (Payment $payment): bool => $payment->isAwaitingCapture()) => $this->paymentStatusPage('awaiting_capture'),
            default => null,
        };
    }

    /**
     * Says nothing about the payment itself: the visitor is only known by the email and name typed.
     */
    private function paymentStatusPage(string $status): Response
    {
        return Inertia::render('payment/status', [
            'seo' => ['robots' => 'noindex, nofollow'],
            'status' => $status,
        ]);
    }
}
