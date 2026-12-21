<?php

namespace App\Actions;

use App\Models\AidantAdhesionForm;
use App\Models\FormSubmission;

class SyncAdhesionFormPaymentStatus
{
    /**
     * Align an adhesion form's status with the outcome of its payments.
     *
     * Returns the resolved status, or null when the submission is not a
     * submitted adhesion with at least one payment attempt.
     */
    public function __invoke(FormSubmission $submission, bool $dryRun = false): ?string
    {
        $form = $submission->formable;

        if (! $form instanceof AidantAdhesionForm || $form->status === AidantAdhesionForm::STATUS_DRAFT) {
            return null;
        }

        $status = $this->resolveStatus($form, $submission);

        if ($status !== null && ! $dryRun) {
            if ($form->status !== $status) {
                $form->update(['status' => $status]);
            }

            (new SyncAdhesionMembership)($form);
            $form->coupon?->syncUsesCount();
        }

        return $status;
    }

    /**
     * A form with a successful payment, or whose membership fee was fully covered by a coupon
     * (only a donation was due), is a completed adhesion. A form that still owes its fee is
     * pending payment. Forms without any payment attempt were free at submission and are left as is.
     */
    private function resolveStatus(AidantAdhesionForm $form, FormSubmission $submission): ?string
    {
        $payments = $submission->payments()->get();

        if ($payments->isEmpty()) {
            return null;
        }

        if ($payments->contains(fn ($payment) => $payment->isSuccessful()) || $form->membershipFeeDueCents() === 0) {
            return AidantAdhesionForm::STATUS_COMPLETED;
        }

        return AidantAdhesionForm::STATUS_PENDING_PAYMENT;
    }
}
