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
        $aides = $validated['aides'] ?? [];
        $primaryAide = $aides[0] ?? [];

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
            'aidant_type_autre_precisions' => $validated['aidant_type_autre_precisions'] ?? ($primaryAide['aidant_type_autre_precisions'] ?? ($primaryAidant['aidant_type_autre_precisions'] ?? null)),
            'situation_familiale' => $validated['situation_familiale'] ?? ($primaryAide['situation_familiale'] ?? ($primaryAidant['situation_familiale'] ?? null)),
            'situation_familiale_autre_precisions' => $validated['situation_familiale_autre_precisions'] ?? ($primaryAide['situation_familiale_autre_precisions'] ?? ($primaryAidant['situation_familiale_autre_precisions'] ?? null)),
            'aide_tranche_age' => $validated['aide_tranche_age'] ?? ($primaryAide['aide_tranche_age'] ?? null),
            'aide_age' => $validated['aide_age'] ?? ($primaryAide['aide_age'] ?? null),
            'type_situation' => $validated['type_situation'] ?? ($primaryAide['type_situation'] ?? []),
            'type_situation_autre_precisions' => $validated['type_situation_autre_precisions'] ?? ($primaryAide['type_situation_autre_precisions'] ?? null),
            'reconnaissance_administrative' => $validated['reconnaissance_administrative'] ?? ($primaryAide['reconnaissance_administrative'] ?? null),
            'aide_genre' => $validated['aide_genre'] ?? ($primaryAide['aide_genre'] ?? null),
            'scolarisation' => $validated['scolarisation'] ?? ($primaryAide['scolarisation'] ?? null),
            'scolarisation_autre_precisions' => $validated['scolarisation_autre_precisions'] ?? ($primaryAide['scolarisation_autre_precisions'] ?? null),
            'situation_adulte' => $validated['situation_adulte'] ?? ($primaryAide['situation_adulte'] ?? null),
            'situation_adulte_autre_precisions' => $validated['situation_adulte_autre_precisions'] ?? ($primaryAide['situation_adulte_autre_precisions'] ?? null),
            'lieu_habitation' => $validated['lieu_habitation'] ?? ($primaryAide['lieu_habitation'] ?? null),
            'lieu_habitation_autre_precisions' => $validated['lieu_habitation_autre_precisions'] ?? ($primaryAide['lieu_habitation_autre_precisions'] ?? null),
        ]);

        unset($attributes['don_amount'], $attributes['pending_form_id']);

        return $attributes;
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
