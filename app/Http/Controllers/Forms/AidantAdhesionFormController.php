<?php

namespace App\Http\Controllers\Forms;

use App\Actions\NotifyOnFormSubmissionCreated;
use App\Actions\RefreshPendingPayments;
use App\Actions\ReleasePayment;
use App\Actions\SyncAdhesionMembership;
use App\Concerns\HandlesAdhesionSubmissions;
use App\Concerns\PreventsDoublePayments;
use App\Http\Controllers\Controller;
use App\Http\Requests\Forms\SaveAidantAdhesionDraftRequest;
use App\Http\Requests\Forms\StoreAidantAdhesionFormRequest;
use App\Models\AidantAdhesionForm;
use App\Models\Coupon;
use App\Models\FormSubmission;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class AidantAdhesionFormController extends Controller
{
    use HandlesAdhesionSubmissions, PreventsDoublePayments;

    private const PAYMENT_FORM_SESSION_KEY = 'adhesion_payment_form_id';

    private const ADHESION_SAVED = 'adhesion_saved';

    public function show(): Response
    {
        $defaultCoupon = Coupon::validDefault(Coupon::SCOPE_ADHESION);

        return Inertia::render('forms/adhesion', [
            'seo' => ['robots' => 'noindex, nofollow'],
            'membershipFeeCents' => config('cawl.membership_fee_cents'),
            'prefillData' => session('adhesion_prefill'),
            'defaultCouponCode' => $defaultCoupon?->code,
            'renewalYear' => Membership::renewalYear(),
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
            return response()->json([
                'valid' => false,
                'message' => "Ce code coupon est réservé au renouvellement d'adhésion : utilisez le lien reçu par email.",
                'is_for_renewal' => true,
            ]);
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
            'data' => $form->toFormData(),
        ]);
    }

    public function store(StoreAidantAdhesionFormRequest $request): RedirectResponse|Response|SymfonyResponse
    {
        $validated = $request->validated();
        $reusableForm = $this->findReusableForm(
            isset($validated['pending_form_id']) ? (int) $validated['pending_form_id'] : null,
            $validated['draft_token'] ?? null,
        );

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

        $payload = array_merge($this->adhesionAttributes($validated), [
            'don_amount_cents' => $donAmountCents,
            'coupon_id' => $couponId,
            'coupon_code' => $couponCode,
            'coupon_discount_cents' => $couponDiscountCents > 0 ? $couponDiscountCents : null,
        ]);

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

        if ($membershipFeeDueCents === 0 && $totalCents > 0 && ! $this->isSubmitted($reusableForm) && $this->isDonationHeldBack($payload)) {
            return $this->paymentStatusPage(self::ADHESION_SAVED);
        }

        [$earlierPaymentStatus, $reusableForm] = $totalCents > 0
            ? $this->checkEarlierPayment(AidantAdhesionForm::class, ['prenom', 'nom'], $payload, $reusableForm)
            : [null, $reusableForm];

        if ($earlierPaymentStatus !== null) {
            $isAdhesionToSave = $membershipFeeDueCents === 0
                && $earlierPaymentStatus !== RefreshPendingPayments::CONFIRMED
                && ($this->isSubmitted($reusableForm) || ! $this->isMemberThisYear($payload));

            if (! $isAdhesionToSave) {
                return $this->blockedByEarlierPayment($earlierPaymentStatus, 'forms.adhesion.page');
            }

            // The coupon covers the fee: only the donation has to wait for the earlier payment.
            $totalCents = 0;
        }

        // The adhesion only counts once its membership fee is paid. When a coupon covers the
        // whole fee, the adhesion is complete even if the optional donation payment fails.
        $status = $membershipFeeDueCents > 0
            ? AidantAdhesionForm::STATUS_PENDING_PAYMENT
            : AidantAdhesionForm::STATUS_COMPLETED;

        // A coupon covering the fee replaces the payments started for it.
        $replacedPayments = $membershipFeeDueCents === 0 ? $this->unpaidFeePayments($payload, $reusableForm) : collect();

        $response = DB::transaction(function () use ($payload, $reusableForm, $totalCents, $status) {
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
                        $submission = $this->createAdhesionSubmission($form);
                    }

                    return $this->redirectToPaymentOrSuccess($form, $submission, $totalCents);
                }
            }

            // Fresh submission
            $form = AidantAdhesionForm::create(array_merge($payload, [
                'status' => $status,
                'draft_completed_at' => now(),
            ]));

            $submission = $this->createAdhesionSubmission($form);

            return $this->redirectToPaymentOrSuccess($form, $submission, $totalCents);
        });

        $replacedPayments->each(app(ReleasePayment::class));

        return $earlierPaymentStatus !== null ? $this->paymentStatusPage(self::ADHESION_SAVED) : $response;
    }

    private function isSubmitted(?AidantAdhesionForm $form): bool
    {
        return $form !== null && $form->status !== AidantAdhesionForm::STATUS_DRAFT;
    }

    /**
     * Whether the same person just joined with a coupon, and their donation was held back because
     * of an earlier payment. Submitting again must not save the adhesion a second time.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function isDonationHeldBack(array $attributes): bool
    {
        return AidantAdhesionForm::query()
            ->whereKey($this->formIdsOfPerson(AidantAdhesionForm::class, ['prenom', 'nom'], $attributes))
            ->where('status', AidantAdhesionForm::STATUS_COMPLETED)
            ->where('don_amount_cents', '>', 0)
            ->where('draft_completed_at', '>=', now()->subDay())
            ->whereDoesntHave('submission.payments', fn (Builder $payments) => $payments->whereNull('release_requested_at'))
            ->exists();
    }

    /**
     * The payments of the same person that include the membership fee of the current year.
     *
     * @param  array<string, mixed>  $attributes
     * @return Collection<int, Payment>
     */
    private function unpaidFeePayments(array $attributes, ?AidantAdhesionForm $reusableForm): Collection
    {
        $formIds = AidantAdhesionForm::query()
            ->whereKey($this->formIdsOfPerson(AidantAdhesionForm::class, ['prenom', 'nom'], $attributes)->push($reusableForm?->id)->filter())
            ->where('status', AidantAdhesionForm::STATUS_PENDING_PAYMENT)
            ->pluck('id');

        return $this->paymentsOfForms(AidantAdhesionForm::class, $formIds)->where('status', 'pending')->get();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function isMemberThisYear(array $attributes): bool
    {
        return (bool) Member::query()
            ->where('email', Member::normalizeEmail($attributes['email']))
            ->where('name_key', Member::nameKey($attributes['prenom'], $attributes['nom']))
            ->first()
            ?->hasMembershipFor(now()->year);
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
     * pending_form_id alone is never trusted. A form started last year would give a membership
     * for last year, so it is not reused.
     */
    private function findReusableForm(?int $pendingFormId, ?string $draftToken): ?AidantAdhesionForm
    {
        if ($draftToken) {
            $draftForm = AidantAdhesionForm::where('draft_token', $draftToken)
                ->where('status', AidantAdhesionForm::STATUS_DRAFT)
                ->whereNull('draft_completed_at')
                ->forMembershipYear(now()->year)
                ->first();

            if ($draftForm && ($pendingFormId === null || $draftForm->id === $pendingFormId)) {
                return $draftForm;
            }
        }

        if ($pendingFormId !== null && $pendingFormId === session(self::PAYMENT_FORM_SESSION_KEY)) {
            return AidantAdhesionForm::query()
                ->whereKey($pendingFormId)
                ->whereIn('status', [AidantAdhesionForm::STATUS_PENDING_PAYMENT, AidantAdhesionForm::STATUS_COMPLETED])
                ->forMembershipYear(now()->year)
                ->first();
        }

        return null;
    }

    private function redirectToPaymentOrSuccess(AidantAdhesionForm $form, FormSubmission $submission, int $totalCents): RedirectResponse|SymfonyResponse
    {
        // Free adhesions, and adhesions whose fee is covered by a coupon, count straight away.
        (new SyncAdhesionMembership)($form);

        if ($totalCents > 0) {
            $redirectUrl = $this->startCheckout($submission, $totalCents, 'ADH');

            session()->put(self::PAYMENT_FORM_SESSION_KEY, $form->id);

            return Inertia::location($redirectUrl);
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
}
