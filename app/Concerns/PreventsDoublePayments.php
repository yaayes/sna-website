<?php

namespace App\Concerns;

use App\Actions\RefreshPendingPayments;
use App\Models\AidantAdhesionForm;
use App\Models\FormSubmission;
use App\Models\Member;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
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
     * Save an email corrected on a retry before asking about the earlier payment: if it went
     * through, the confirmation and its access link must only reach the corrected address.
     *
     * @return bool Whether the form is still the one being retried. If it was paid some time ago
     *              with another email, this is a new form, maybe from someone else.
     */
    private function correctEmail(Model $form, string $email): bool
    {
        $submission = $form->submission;

        if (! $submission || $submission->email === $email) {
            return true;
        }

        $payments = $submission->payments();

        if ($payments->clone()->whereIn('status', ['captured', 'authorized'])->exists() && ! $payments->clone()->pendingOrRecentlyPaid()->exists()) {
            return false;
        }

        $form->fill(['email' => $email]);

        if ($form instanceof AidantAdhesionForm && isset($form->aidants[0])) {
            $form->aidants = array_replace_recursive($form->aidants, [['email' => $email]]);
        }

        $form->save();
        $submission->forceFill(['email' => $email, 'notified_at' => null])->save();

        return true;
    }

    /**
     * What to show instead of a new checkout. While CAWL does not answer, the person stays on the
     * form to try again with their answers. Otherwise they have nothing left to pay.
     */
    private function blockedByEarlierPayment(string $status, string $formRoute): RedirectResponse|Response
    {
        if ($status !== RefreshPendingPayments::UNCONFIRMED) {
            return $this->paymentStatusPage($status);
        }

        return back(fallback: route($formRoute))->withErrors([
            'payment' => "Nous n'arrivons pas à vérifier votre paiement précédent pour le moment. Aucun nouveau paiement n'a été lancé. Gardez cette page ouverte et réessayez dans quelques minutes : vos réponses restent affichées.",
        ]);
    }

    /**
     * Says nothing about the payment itself: the visitor is only known by the email and name typed.
     *
     * @param  string|null  $formUrl  Where to try again, if the person can.
     */
    private function paymentStatusPage(string $status, ?string $formUrl = null): Response
    {
        return Inertia::render('payment/status', [
            'seo' => ['robots' => 'noindex, nofollow'],
            'status' => $status,
            'formUrl' => $formUrl,
        ]);
    }
}
