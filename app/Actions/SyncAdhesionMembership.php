<?php

namespace App\Actions;

use App\Models\AidantAdhesionForm;
use App\Models\Member;
use App\Models\Membership;
use Illuminate\Support\Collection;

class SyncAdhesionMembership
{
    /**
     * Link a completed adhesion form to its member and recompute that member's membership
     * for the calendar year the form counts for. Safe to call repeatedly.
     */
    public function __invoke(AidantAdhesionForm $form): ?Membership
    {
        if ($form->status === AidantAdhesionForm::STATUS_COMPLETED) {
            $identifiedMember = Member::forAdhesionForm($form);
            $previousMember = $form->member;

            if ($previousMember?->isNot($identifiedMember) ?? true) {
                $form->member()->associate($identifiedMember)->save();

                if ($previousMember !== null) {
                    $this->syncYear($previousMember, $form->membershipYear());
                }
            }
        }

        $member = $form->member;

        if ($member === null) {
            return null;
        }

        return $this->syncYear($member, $form->membershipYear());
    }

    /**
     * Build the member's membership for a year from their completed adhesion forms, anchored on
     * the form with a successful payment, otherwise the oldest one. Removes the membership when
     * no completed form is left for that year, unless its form was deleted: that does not end it.
     */
    public function syncYear(Member $member, int $year): ?Membership
    {
        /** @var Collection<int, AidantAdhesionForm> $forms */
        $forms = $member->adhesionForms()
            ->where('status', AidantAdhesionForm::STATUS_COMPLETED)
            ->forMembershipYear($year)
            ->with('submission.payments')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        if ($forms->isEmpty()) {
            $member->memberships()->where('year', $year)->whereNotNull('aidant_adhesion_form_id')->delete();

            return null;
        }

        $anchor = $forms->first(fn (AidantAdhesionForm $form) => $this->successfulPayments($form)->isNotEmpty())
            ?? $forms->first();

        $payments = $this->successfulPayments($anchor);
        $latestPayment = $payments->sortByDesc('id')->first();

        return Membership::updateOrCreate(
            ['member_id' => $member->id, 'year' => $year],
            [
                'aidant_adhesion_form_id' => $anchor->id,
                'payment_id' => $latestPayment?->id,
                'amount_paid_cents' => (int) $payments->sum('amount_cents'),
                'activated_at' => $latestPayment?->updated_at ?? $anchor->created_at,
            ],
        );
    }

    private function successfulPayments(AidantAdhesionForm $form): Collection
    {
        return ($form->submission?->payments ?? collect())
            ->filter(fn ($payment) => $payment->isSuccessful())
            ->values();
    }
}
