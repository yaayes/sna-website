<?php

namespace App\Http\Controllers\Forms;

use App\Actions\NotifyOnFormSubmissionCreated;
use App\Actions\SyncAdhesionMembership;
use App\Http\Controllers\Controller;
use App\Http\Requests\Forms\SaveAidantAdhesionDraftRequest;
use App\Http\Requests\Forms\StoreAidantAdhesionFormRequest;
use App\Models\AidantAdhesionForm;
use App\Models\Coupon;
use App\Models\FormSubmission;
use App\Models\Payment;
use App\Services\CawlPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class AidantAdhesionFormController extends Controller
{
    private const PAYMENT_FORM_SESSION_KEY = 'adhesion_payment_form_id';

    public function show(): Response
    {
        $defaultCoupon = Coupon::validDefault(Coupon::SCOPE_ADHESION);

        return Inertia::render('forms/adhesion', [
            'seo' => ['robots' => 'noindex, nofollow'],
            'membershipFeeCents' => config('cawl.membership_fee_cents'),
            'prefillData' => session('adhesion_prefill'),
            'defaultCouponCode' => $defaultCoupon?->code,
        ]);
    }

    public function validateCoupon(Request $request): JsonResponse
    {
        $code = strtoupper(trim($request->string('code')->value()));

        if (empty($code)) {
            return response()->json(['valid' => false, 'message' => 'Veuillez saisir un code coupon.']);
        }

        $coupon = Coupon::where('code', $code)->first();

        if (! $coupon?->isValid()) {
            return response()->json(['valid' => false, 'message' => 'Ce code coupon est invalide ou expiré.']);
        }

        if ($coupon->scope === Coupon::SCOPE_RENEWAL) {
            return response()->json(['valid' => false, 'message' => "Ce code coupon est réservé au renouvellement d'adhésion : utilisez le lien reçu par email."]);
        }

        return response()->json([
            'valid' => true,
            'discount_cents' => $coupon->discount_cents,
            'message' => 'Coupon appliqué : -'.number_format($coupon->discount_cents / 100, 2, ',', '').' €',
        ]);
    }

    public function saveDraft(SaveAidantAdhesionDraftRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $draftToken = $validated['draft_token'] ?? null;

        $payload = $this->buildDraftPayload($validated);

        if ($draftToken) {
            $form = AidantAdhesionForm::where('draft_token', $draftToken)
                ->where('status', AidantAdhesionForm::STATUS_DRAFT)
                ->whereNull('draft_completed_at')
                ->first();

            if ($form) {
                $form->update($payload);

                return response()->json([
                    'draft_token' => $form->draft_token,
                    'draft_id' => $form->id,
                    'step' => $form->draft_step,
                ]);
            }
        }

        $aidants = $validated['aidants'] ?? [];

        $form = AidantAdhesionForm::create(array_merge($payload, [
            'draft_token' => Str::random(64),
            'status' => AidantAdhesionForm::STATUS_DRAFT,
            'nom' => $aidants[0]['nom'] ?? '',
            'prenom' => $aidants[0]['prenom'] ?? '',
            'aidant_type' => $aides[0]['aidant_type'] ?? ($aidants[0]['aidant_type'] ?? 'autre'),
            'email' => $aidants[0]['email'] ?? '',
        ]));

        return response()->json([
            'draft_token' => $form->draft_token,
            'draft_id' => $form->id,
            'step' => $form->draft_step,
        ]);
    }

    public function fetchDraft(Request $request): JsonResponse
    {
        $token = $request->string('draft_token')->value();

        if (empty($token)) {
            return response()->json(['found' => false], 404);
        }

        $form = AidantAdhesionForm::where('draft_token', $token)
            ->where('status', AidantAdhesionForm::STATUS_DRAFT)
            ->whereNull('draft_completed_at')
            ->first();

        if (! $form) {
            return response()->json(['found' => false], 404);
        }

        return response()->json([
            'found' => true,
            'step' => $form->draft_step ?? 0,
            'draft_token' => $form->draft_token,
            'draft_id' => $form->id,
            'data' => $this->buildFormDataFromDraft($form),
        ]);
    }

    public function store(StoreAidantAdhesionFormRequest $request): RedirectResponse|SymfonyResponse
    {
        $validated = $request->validated();
        $reusableForm = $this->findReusableForm(
            isset($validated['pending_form_id']) ? (int) $validated['pending_form_id'] : null,
            $validated['draft_token'] ?? null,
        );

        $aidants = $validated['aidants'] ?? [];
        $primaryAidant = $aidants[0] ?? [];
        $primaryAide = $aides[0] ?? [];
        $aides = $validated['aides'] ?? [];
        $primaryAide = $aides[0] ?? [];

        // Resolve coupon server-side
        if ($this->keepsItsCoupon($reusableForm, $validated['coupon_code'] ?? null)) {
            $couponId = $reusableForm->coupon_id;
            $couponCode = $reusableForm->coupon_code;
            $couponDiscountCents = $reusableForm->coupon_discount_cents ?? 0;
        } else {
            $coupon = Coupon::findValidForScope($validated['coupon_code'] ?? null, Coupon::SCOPE_ADHESION);
            $couponId = $coupon?->id;
            $couponCode = $coupon?->code;
            $couponDiscountCents = $coupon?->discount_cents ?? 0;
        }

        $donAmountCents = $this->normalizeDonationAmountToCents($validated['don_amount'] ?? null);

        $payload = array_merge($validated, [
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
            'don_amount_cents' => $donAmountCents,
            'coupon_id' => $couponId,
            'coupon_code' => $couponCode,
            'coupon_discount_cents' => $couponDiscountCents > 0 ? $couponDiscountCents : null,
        ]);

        unset($payload['don_amount'], $payload['pending_form_id']);

        // Draft fields must not be carried over to a completed submission.
        // If the user triggered saveDraft() after a cancelled payment (creating a new
        // orphaned draft record), resubmitting with the same pending_form_id would try
        // to copy the new draft's token onto the existing form, violating the unique
        // constraint on draft_token.
        $payload['draft_token'] = null;
        $payload['draft_step'] = null;
        $payload['draft_saved_at'] = null;

        $membershipFeeDueCents = max(0, (int) config('cawl.membership_fee_cents') - $couponDiscountCents);
        $totalCents = $membershipFeeDueCents + ($donAmountCents ?? 0);

        // The adhesion only counts once its membership fee is paid. When a coupon covers the
        // whole fee, the adhesion is complete even if the optional donation payment fails.
        $status = $membershipFeeDueCents > 0
            ? AidantAdhesionForm::STATUS_PENDING_PAYMENT
            : AidantAdhesionForm::STATUS_COMPLETED;

        return DB::transaction(function () use ($payload, $reusableForm, $totalCents, $status) {
            if ($reusableForm) {
                $form = $reusableForm;
                $submission = $form->submission;

                // Only reuse if this submission is pending (not already captured)
                if (! $this->hasSuccessfulPayment($form)) {
                    $form->update(array_merge($payload, [
                        'status' => $status,
                        'draft_completed_at' => now(),
                    ]));
                    $form->refresh();

                    if ($submission && $submission->email !== $form->email) {
                        // The confirmation and its access link must only reach the corrected address.
                        $submission->forceFill(['email' => $form->email, 'notified_at' => null])->save();
                    }

                    if (! $submission) {
                        $submission = FormSubmission::create([
                            'email' => $form->email,
                            'type' => 'adhesion',
                            'formable_type' => AidantAdhesionForm::class,
                            'formable_id' => $form->id,
                            'access_token' => Str::random(64),
                            'token_expires_at' => now()->addDays(30),
                        ]);
                    }

                    return $this->redirectToPaymentOrSuccess($form, $submission, $totalCents);
                }
            }

            // Fresh submission
            $form = AidantAdhesionForm::create(array_merge($payload, [
                'status' => $status,
                'draft_completed_at' => now(),
            ]));

            $submission = FormSubmission::create([
                'email' => $form->email,
                'type' => 'adhesion',
                'formable_type' => AidantAdhesionForm::class,
                'formable_id' => $form->id,
                'access_token' => Str::random(64),
                'token_expires_at' => now()->addDays(30),
            ]);

            return $this->redirectToPaymentOrSuccess($form, $submission, $totalCents);
        });
    }

    /**
     * Whether a retry keeps the coupon that already completed the adhesion. Only its donation is
     * still unpaid, so a coupon that expired or reached its limit since must not undo the membership.
     */
    private function keepsItsCoupon(?AidantAdhesionForm $form, ?string $submittedCode): bool
    {
        return $form !== null
            && $form->status === AidantAdhesionForm::STATUS_COMPLETED
            && $form->coupon_code !== null
            && $form->coupon_code === strtoupper(trim((string) $submittedCode))
            && ! $this->hasSuccessfulPayment($form);
    }

    private function hasSuccessfulPayment(AidantAdhesionForm $form): bool
    {
        return (bool) $form->submission?->payments()->whereIn('status', ['captured', 'authorized'])->exists();
    }

    /**
     * Resolve the existing form a submission may update instead of creating a new one.
     *
     * A form is only reusable by the visitor who owns it: a draft through its secret draft
     * token, or the form this session was just sent to pay for. The client-supplied
     * pending_form_id alone is never trusted.
     */
    private function findReusableForm(?int $pendingFormId, ?string $draftToken): ?AidantAdhesionForm
    {
        if ($draftToken) {
            $draftForm = AidantAdhesionForm::where('draft_token', $draftToken)
                ->where('status', AidantAdhesionForm::STATUS_DRAFT)
                ->whereNull('draft_completed_at')
                ->first();

            if ($draftForm && ($pendingFormId === null || $draftForm->id === $pendingFormId)) {
                return $draftForm;
            }
        }

        if ($pendingFormId !== null && $pendingFormId === session(self::PAYMENT_FORM_SESSION_KEY)) {
            return AidantAdhesionForm::query()
                ->whereKey($pendingFormId)
                ->whereIn('status', [AidantAdhesionForm::STATUS_PENDING_PAYMENT, AidantAdhesionForm::STATUS_COMPLETED])
                ->first();
        }

        return null;
    }

    private function redirectToPaymentOrSuccess(AidantAdhesionForm $form, FormSubmission $submission, int $totalCents): RedirectResponse|SymfonyResponse
    {
        // Free adhesions, and adhesions whose fee is covered by a coupon, count straight away.
        (new SyncAdhesionMembership)($form);

        if ($totalCents > 0) {
            $merchantReference = 'ADH-'.strtoupper(Str::random(10));
            $returnUrl = route('payment.return');
            $webhookUrl = route('payment.webhook');

            $cawl = app(CawlPaymentService::class);
            $checkout = $cawl->createHostedCheckout($totalCents, $merchantReference, $returnUrl, $webhookUrl);

            Payment::create([
                'form_submission_id' => $submission->id,
                'merchant_reference' => $merchantReference,
                'hosted_checkout_id' => $checkout['hosted_checkout_id'],
                'amount_cents' => $totalCents,
                'currency' => 'EUR',
                'status' => 'pending',
            ]);

            session()->put(self::PAYMENT_FORM_SESSION_KEY, $form->id);

            return Inertia::location($checkout['redirect_url']);
        }

        (new NotifyOnFormSubmissionCreated)($submission);

        return back()->with('success', 'Votre adhesion a bien ete enregistree. Merci de soutenir le SNA !');
    }

    /** @param array<string, mixed> $validated */
    private function buildDraftPayload(array $validated): array
    {
        return [
            'status' => AidantAdhesionForm::STATUS_DRAFT,
            'draft_step' => $validated['step'],
            'draft_saved_at' => now(),
            'draft_completed_at' => null,
            'aidants' => $validated['aidants'] ?? null,
            'aides' => $validated['aides'] ?? null,
            'aide_tranche_age' => $validated['aide_tranche_age'] ?? null,
            'aide_age' => $validated['aide_age'] ?? null,
            'type_situation' => $validated['type_situation'] ?? null,
            'type_situation_autre_precisions' => $validated['type_situation_autre_precisions'] ?? null,
            'reconnaissance_administrative' => $validated['reconnaissance_administrative'] ?? null,
            'aide_genre' => $validated['aide_genre'] ?? null,
            'scolarisation' => $validated['scolarisation'] ?? null,
            'scolarisation_autre_precisions' => $validated['scolarisation_autre_precisions'] ?? null,
            'situation_adulte' => $validated['situation_adulte'] ?? null,
            'situation_adulte_autre_precisions' => $validated['situation_adulte_autre_precisions'] ?? null,
            'lieu_habitation' => $validated['lieu_habitation'] ?? null,
            'lieu_habitation_autre_precisions' => $validated['lieu_habitation_autre_precisions'] ?? null,
            'impacts' => $validated['impacts'] ?? null,
            'impacts_autre_precisions' => $validated['impacts_autre_precisions'] ?? null,
            'situation_professionnelle' => $validated['situation_professionnelle'] ?? null,
            'expression_libre' => $validated['expression_libre'] ?? null,
            'soutient_sna' => $validated['soutient_sna'] ?? false,
            'wants_info' => $validated['wants_info'] ?? false,
            'declaration_honneur' => $validated['declaration_honneur'] ?? false,
            'consents_rgpd' => $validated['consents_rgpd'] ?? false,
            'don_amount_cents' => $this->normalizeDonationAmountToCents($validated['don_amount'] ?? null),
            'coupon_code' => isset($validated['coupon_code']) ? strtoupper(trim($validated['coupon_code'])) : null,
        ];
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

    private function buildFormDataFromDraft(AidantAdhesionForm $form): array
    {
        return [
            'aidants' => $form->aidants ?? [],
            'aides' => $form->aides ?? [],
            'aide_tranche_age' => $form->aide_tranche_age ?? '',
            'aide_age' => $form->aide_age ?? '',
            'type_situation' => $form->type_situation ?? [],
            'type_situation_autre_precisions' => $form->type_situation_autre_precisions ?? '',
            'reconnaissance_administrative' => $form->reconnaissance_administrative ?? '',
            'aide_genre' => $form->aide_genre ?? '',
            'scolarisation' => $form->scolarisation ?? '',
            'scolarisation_autre_precisions' => $form->scolarisation_autre_precisions ?? '',
            'situation_adulte' => $form->situation_adulte ?? '',
            'situation_adulte_autre_precisions' => $form->situation_adulte_autre_precisions ?? '',
            'lieu_habitation' => $form->lieu_habitation ?? '',
            'lieu_habitation_autre_precisions' => $form->lieu_habitation_autre_precisions ?? '',
            'impacts' => $form->impacts ?? [],
            'impacts_autre_precisions' => $form->impacts_autre_precisions ?? '',
            'situation_professionnelle' => $form->situation_professionnelle ?? '',
            'expression_libre' => $form->expression_libre ?? '',
            'soutient_sna' => (bool) $form->soutient_sna,
            'wants_info' => (bool) $form->wants_info,
            'declaration_honneur' => (bool) $form->declaration_honneur,
            'consents_rgpd' => (bool) $form->consents_rgpd,
            'don_amount' => $form->don_amount_cents !== null && $form->don_amount_cents > 0
                ? number_format($form->don_amount_cents / 100, 2, '.', '')
                : '',
            'coupon_code' => $form->coupon_code ?? '',
            'coupon_discount_cents' => $form->coupon_discount_cents ?? 0,
        ];
    }
}
