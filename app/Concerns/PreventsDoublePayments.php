<?php

namespace App\Concerns;

use App\Actions\RefreshPendingPayments;
use App\Models\AidantAdhesionForm;
use App\Models\FormSubmission;
use App\Models\Member;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Stops someone from paying again when an earlier payment was just received or may still be
 * collected, for instance after its capture failed. To be called before starting a checkout.
 */
trait PreventsDoublePayments
{
    /**
     * The status of the earlier payment that prevents a new checkout, or null if the person can pay.
     *
     * The earlier payment is looked for on the form being retried, and on the forms with the same
     * email and name: two people may share an email, and each must be able to pay. An adhesion is
     * paid every year, so only the payments for the current year count.
     *
     * @param  class-string<Model>  $formClass
     * @param  array<int, string>  $nameColumns  One or two columns holding the person's name.
     * @param  array<string, mixed>  $attributes  The submitted values of the form's columns.
     */
    private function earlierPaymentStatus(string $formClass, array $nameColumns, array $attributes, ?int $retriedFormId): ?string
    {
        $formIds = $formClass::query()
            ->whereRaw('lower(trim(email)) = ?', [Member::normalizeEmail($attributes['email'] ?? null)])
            ->whereHas('submission.payments', fn (Builder $payments) => $payments->pendingOrRecentlyPaid())
            ->when($formClass === AidantAdhesionForm::class, fn (Builder $forms) => $forms->forMembershipYear(now()->year))
            ->get(['id', ...$nameColumns])
            ->filter(fn (Model $form): bool => $this->personKey($nameColumns, $form->getAttributes()) === $this->personKey($nameColumns, $attributes))
            ->pluck('id')
            ->push($retriedFormId)
            ->filter();

        return app(RefreshPendingPayments::class)(Payment::query()->whereIn(
            'form_submission_id',
            FormSubmission::query()->select('id')->where('formable_type', $formClass)->whereIn('formable_id', $formIds),
        ));
    }

    /**
     * Ignores capitals, accents and the order of the names, also when they share a single field.
     *
     * @param  array<int, string>  $nameColumns
     * @param  array<string, mixed>  $values
     */
    private function personKey(array $nameColumns, array $values): string
    {
        $names = array_map(fn (string $column): string => (string) ($values[$column] ?? ''), $nameColumns);

        if (count($names) === 2) {
            return Member::nameKey(...$names);
        }

        $words = preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($names[0])), -1, PREG_SPLIT_NO_EMPTY);
        sort($words);

        return implode('|', $words);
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
