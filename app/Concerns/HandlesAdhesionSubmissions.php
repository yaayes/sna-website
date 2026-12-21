<?php

namespace App\Concerns;

use App\Models\AidantAdhesionForm;
use App\Models\FormSubmission;
use App\Models\Payment;
use App\Services\CawlPaymentService;
use Illuminate\Support\Str;

/**
 * What a new adhesion and a renewal have in common: the form's columns, its submission and its payment.
 */
trait HandlesAdhesionSubmissions
{
    /**
     * Map the submitted form to the columns of an adhesion form. The first aidant and the first
     * person they care for also fill the form's own columns.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function adhesionAttributes(array $validated): array
    {
        $aidants = $validated['aidants'] ?? [];
        $primaryAidant = $aidants[0] ?? [];
        $aides = array_map($this->withoutHiddenAnswers(...), $validated['aides'] ?? []);
        $primaryAide = $aides[0] ?? [];

        // The page only edits these on the person cared for. The form's own value may be an older
        // pre-filled answer, so it must not win, even over an answer that was cleared.
        $careAnswer = fn (string $key): mixed => array_key_exists($key, $primaryAide)
            ? $primaryAide[$key]
            : ($validated[$key] ?? $primaryAidant[$key] ?? null);

        $attributes = array_merge($validated, [
            'aidants' => $aidants,
            'aides' => $aides,
            'genre' => $validated['genre'] ?? ($primaryAidant['genre'] ?? null),
            'nom' => $validated['nom'] ?? ($primaryAidant['nom'] ?? null),
            'prenom' => $validated['prenom'] ?? ($primaryAidant['prenom'] ?? null),
            'age' => $validated['age'] ?? ($primaryAidant['age'] ?? null),
            'email' => $validated['email'] ?? ($primaryAidant['email'] ?? null),
            'phone' => $validated['phone'] ?? ($primaryAidant['phone'] ?? null),
            'departement' => $validated['departement'] ?? ($primaryAidant['departement'] ?? null),
            'commune' => $validated['commune'] ?? ($primaryAidant['commune'] ?? null),
            'aidant_type' => $validated['aidant_type'] ?? ($primaryAide['aidant_type'] ?? ($primaryAidant['aidant_type'] ?? null)),
            'aidant_type_autre_precisions' => $careAnswer('aidant_type_autre_precisions'),
            'situation_familiale' => $careAnswer('situation_familiale'),
            'situation_familiale_autre_precisions' => $careAnswer('situation_familiale_autre_precisions'),
            'aide_tranche_age' => $validated['aide_tranche_age'] ?? ($primaryAide['aide_tranche_age'] ?? null),
            'aide_age' => $validated['aide_age'] ?? ($primaryAide['aide_age'] ?? null),
            'type_situation' => $validated['type_situation'] ?? ($primaryAide['type_situation'] ?? []),
            'type_situation_autre_precisions' => $validated['type_situation_autre_precisions'] ?? ($primaryAide['type_situation_autre_precisions'] ?? null),
            'reconnaissance_administrative' => $validated['reconnaissance_administrative'] ?? ($primaryAide['reconnaissance_administrative'] ?? null),
            'aide_genre' => $careAnswer('aide_genre'),
            'scolarisation' => $careAnswer('scolarisation'),
            'scolarisation_autre_precisions' => $careAnswer('scolarisation_autre_precisions'),
            'situation_adulte' => $careAnswer('situation_adulte'),
            'situation_adulte_autre_precisions' => $careAnswer('situation_adulte_autre_precisions'),
            'lieu_habitation' => $careAnswer('lieu_habitation'),
            'lieu_habitation_autre_precisions' => $careAnswer('lieu_habitation_autre_precisions'),
        ]);

        foreach (['type_situation', 'impacts'] as $question) {
            if (! in_array('Autre', $attributes[$question] ?? [], true)) {
                $attributes["{$question}_autre_precisions"] = null;
            }
        }

        unset($attributes['don_amount'], $attributes['pending_form_id']);

        return $attributes;
    }

    /**
     * Clear the follow-up answers about a person cared for that the page no longer shows, such as
     * the schooling of someone who is now an adult. They were pre-filled, so they are still sent.
     *
     * @param  array<string, mixed>  $aide
     * @return array<string, mixed>
     */
    private function withoutHiddenAnswers(array $aide): array
    {
        $followUps = [
            ['aide_profile', 'enfant', 'scolarisation'],
            ['aide_profile', 'adulte', 'situation_adulte'],
            ['aidant_type', 'parent_handicap', 'situation_familiale'],
            ['scolarisation', 'autre', 'scolarisation_autre_precisions'],
            ['situation_adulte', 'autre', 'situation_adulte_autre_precisions'],
            ['lieu_habitation', 'autre', 'lieu_habitation_autre_precisions'],
            ['aidant_type', 'autre', 'aidant_type_autre_precisions'],
            ['situation_familiale', 'autre', 'situation_familiale_autre_precisions'],
        ];

        foreach ($followUps as [$question, $answerShowingIt, $followUp]) {
            // A question that was not sent at all says nothing about its follow-up.
            if (array_key_exists($question, $aide) && $aide[$question] !== $answerShowingIt) {
                $aide[$followUp] = null;
            }
        }

        return $aide;
    }

    private function normalizeDonationAmountToCents(mixed $donAmount): ?int
    {
        if ($donAmount === null || $donAmount === '') {
            return null;
        }

        $amount = (float) $donAmount;

        if ($amount <= 0) {
            return null;
        }

        return (int) round($amount * 100);
    }

    private function createAdhesionSubmission(AidantAdhesionForm $form): FormSubmission
    {
        return FormSubmission::create([
            'email' => $form->email,
            'type' => 'adhesion',
            'formable_type' => AidantAdhesionForm::class,
            'formable_id' => $form->id,
            'access_token' => Str::random(64),
            'token_expires_at' => now()->addDays(30),
        ]);
    }

    /**
     * Create the CAWL checkout and its pending payment, and return the URL to pay on.
     */
    private function startCheckout(FormSubmission $submission, int $totalCents, string $referencePrefix): string
    {
        $merchantReference = $referencePrefix.'-'.strtoupper(Str::random(10));

        $checkout = app(CawlPaymentService::class)->createHostedCheckout(
            $totalCents,
            $merchantReference,
            route('payment.return'),
            route('payment.webhook'),
        );

        Payment::create([
            'form_submission_id' => $submission->id,
            'merchant_reference' => $merchantReference,
            'hosted_checkout_id' => $checkout['hosted_checkout_id'],
            'amount_cents' => $totalCents,
            'currency' => 'EUR',
            'status' => 'pending',
        ]);

        return $checkout['redirect_url'];
    }
}
