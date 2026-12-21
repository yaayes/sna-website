<?php

namespace App\Http\Controllers\Forms;

use App\Actions\NotifyOnFormSubmissionCreated;
use App\Actions\RefreshPaymentStatus;
use App\Actions\SyncAdhesionFormPaymentStatus;
use App\Actions\SyncAdhesionMembership;
use App\Concerns\HandlesAdhesionSubmissions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Forms\StoreRenewalRequest;
use App\Models\AidantAdhesionForm;
use App\Models\Coupon;
use App\Models\Member;
use App\Models\Payment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Yearly renewal of a membership, opened from the member's personal signed link.
 */
class RenewalController extends Controller
{
    use HandlesAdhesionSubmissions;

    public const PAYMENT_FORM_SESSION_KEY = 'renewal_payment_form_id';

    public function show(Request $request, int $member, int $year): Response
    {
        $renewingMember = $request->hasValidRelativeSignature() ? Member::find($member) : null;

        if ($renewingMember === null) {
            return $this->statusPage($request, 'invalid', Response::HTTP_FORBIDDEN);
        }

        $this->refreshPendingPayments($renewingMember, $year);

        if ($renewingMember->hasMembershipFor($year)) {
            return $this->statusPage($request, 'renewed', Response::HTTP_OK, [
                'year' => $year,
                'memberName' => $renewingMember->prenom,
                'donationFailed' => $this->donationFailed($renewingMember, $year),
            ]);
        }

        $payments = $renewingMember->pendingRenewal($year)?->submission?->payments();
        $lastPayment = $payments?->clone()->latest('id')->first();

        return $this->personalPage($request, 'forms/adhesion', [
            'membershipFeeCents' => config('cawl.membership_fee_cents'),
            'prefillData' => $this->prefillData($renewingMember, $year),
            'renewal' => [
                'year' => $year,
                'memberName' => $renewingMember->prenom,
                'submitUrl' => $request->getRequestUri(),
                'lastPayment' => match (true) {
                    $lastPayment === null => null,
                    $payments->clone()->awaitingCapture()->exists() => 'awaiting_capture',
                    $lastPayment->isFailed() => 'failed',
                    default => 'unconfirmed',
                },
            ],
        ]);
    }

    public function store(StoreRenewalRequest $request, int $member, int $year): RedirectResponse|Response
    {
        $validated = $request->validated();
        $coupon = Coupon::findValidForScope($validated['coupon_code'] ?? null, Coupon::SCOPE_RENEWAL);
        $discountCents = $coupon?->discount_cents ?? 0;
        $donationCents = $this->normalizeDonationAmountToCents($validated['don_amount'] ?? null);
        $feeDueCents = max(0, (int) config('cawl.membership_fee_cents') - $discountCents);

        $attributes = array_merge($this->adhesionAttributes($validated), [
            'kind' => AidantAdhesionForm::KIND_RENEWAL,
            'membership_year' => $year,
            'don_amount_cents' => $donationCents,
            'coupon_id' => $coupon?->id,
            'coupon_code' => $coupon?->code,
            'coupon_discount_cents' => $discountCents > 0 ? $discountCents : null,
            'status' => $feeDueCents > 0 ? AidantAdhesionForm::STATUS_PENDING_PAYMENT : AidantAdhesionForm::STATUS_COMPLETED,
            'draft_token' => null,
            'draft_completed_at' => now(),
        ]);

        // A payment made in the meantime must complete the renewal, not be asked for twice.
        $renewingMember = Member::findOrFail($member);
        $this->refreshPendingPayments($renewingMember, $year);

        if ($renewingMember->pendingRenewal($year)?->submission?->payments()->awaitingCapture()->exists()) {
            return redirect()->to($request->getRequestUri());
        }

        [$submission, $checkoutUrl] = DB::transaction(function () use ($member, $year, $attributes, $feeDueCents, $donationCents): array {
            // Submitting twice at the same time must not create two renewals.
            $renewingMember = Member::query()->lockForUpdate()->findOrFail($member);

            if ($renewingMember->hasMembershipFor($year)) {
                return [null, null];
            }

            $form = $renewingMember->pendingRenewal($year) ?? new AidantAdhesionForm;
            $form->fill($attributes)->member()->associate($renewingMember)->save();
            $submission = $form->submission ?? $this->createAdhesionSubmission($form);

            if ($form->status === AidantAdhesionForm::STATUS_COMPLETED) {
                (new SyncAdhesionMembership)($form);
            }

            $totalCents = $feeDueCents + ($donationCents ?? 0);
            $checkoutUrl = $totalCents > 0 ? $this->startCheckout($submission, $totalCents, 'REN') : null;

            session()->put(self::PAYMENT_FORM_SESSION_KEY, $form->id);

            return [$submission, $checkoutUrl];
        });

        // The membership is active, whether or not the member goes on to pay the donation.
        if ($submission !== null && $feeDueCents === 0) {
            (new NotifyOnFormSubmissionCreated)($submission);
        }

        return $checkoutUrl !== null
            ? Inertia::location($checkoutUrl)
            : redirect()->to($request->getRequestUri());
    }

    public function validateCoupon(Request $request): JsonResponse
    {
        $coupon = Coupon::findValidForScope($request->string('code')->value(), Coupon::SCOPE_RENEWAL);

        if ($coupon === null) {
            return response()->json(['valid' => false, 'message' => "Ce code coupon n'est pas valable pour un renouvellement."]);
        }

        return response()->json([
            'valid' => true,
            'discount_cents' => $coupon->discount_cents,
            'message' => 'Coupon appliqué : -'.number_format($coupon->discount_cents / 100, 2, ',', '').' €',
        ]);
    }

    /**
     * Ask CAWL about the renewal's payments whose outcome is unknown, and complete the renewal if
     * one of them succeeded.
     */
    private function refreshPendingPayments(Member $member, int $year): void
    {
        $submission = $member->pendingRenewal($year)?->submission;

        foreach ($submission?->payments()->where('status', 'pending')->get() ?? [] as $payment) {
            try {
                app(RefreshPaymentStatus::class)($payment);
            } catch (Throwable $exception) {
                // CAWL forgets old checkouts, which must not prevent the member from renewing.
                report($exception);
                $payment->refresh();
            }

            if ($payment->isSuccessful()) {
                (new SyncAdhesionFormPaymentStatus)($submission);
                (new NotifyOnFormSubmissionCreated)($submission);
            }
        }
    }

    /**
     * Whether the member renewed for free but the donation they added could not be paid.
     */
    private function donationFailed(Member $member, int $year): bool
    {
        $renewal = $member->adhesionForms()
            ->where('kind', AidantAdhesionForm::KIND_RENEWAL)
            ->where('membership_year', $year)
            ->where('status', AidantAdhesionForm::STATUS_COMPLETED)
            ->latest('id')
            ->first();

        $payments = $renewal?->submission?->payments()->get() ?? collect();

        // A failed payment may also be the fee, cancelled before a coupon covered it.
        return $renewal?->don_amount_cents > 0 && $payments->isNotEmpty() && $payments->every(fn (Payment $payment): bool => $payment->isFailed());
    }

    /**
     * The answers of the unpaid renewal if there is one, otherwise of the member's latest adhesion.
     * The declaration and the GDPR consent are asked again every year, and last year's donation is
     * not carried over. The choice to receive news (wants_info) stays as the member left it.
     *
     * @return array<string, mixed>
     */
    private function prefillData(Member $member, int $year): array
    {
        $pendingRenewal = $member->pendingRenewal($year);
        $form = $pendingRenewal ?? $member->latestAdhesionForm();
        $data = ($form ?? new AidantAdhesionForm)->toFormData();

        $coupon = Coupon::findValidForScope($pendingRenewal?->coupon_code, Coupon::SCOPE_RENEWAL)
            ?? Coupon::validDefault(Coupon::SCOPE_RENEWAL);

        // Older forms only filled their own columns, not the lists of aidants and people cared for.
        $firstAidant = $data['aidants'][0] ?? $form?->only(['genre', 'age', 'phone', 'departement', 'commune']) ?? [];
        $data['aidants'][0] = array_merge($firstAidant, $member->only(['email', 'prenom', 'nom']));

        if ($data['aides'] === [] && $form !== null) {
            $data['aides'] = [$form->only([
                'aide_genre', 'scolarisation', 'scolarisation_autre_precisions', 'situation_adulte', 'situation_adulte_autre_precisions',
                'lieu_habitation', 'lieu_habitation_autre_precisions', 'aidant_type', 'aidant_type_autre_precisions',
                'situation_familiale', 'situation_familiale_autre_precisions',
            ])];
        }

        if ($pendingRenewal === null) {
            $data = array_merge($data, ['declaration_honneur' => false, 'consents_rgpd' => false, 'don_amount' => '']);
        }

        return array_merge($data, [
            'coupon_code' => $coupon?->code ?? '',
            'coupon_discount_cents' => $coupon?->discount_cents ?? 0,
        ]);
    }

    /**
     * @param  array<string, mixed>  $props
     */
    private function statusPage(Request $request, string $status, int $httpStatus, array $props = []): Response
    {
        return $this->personalPage($request, 'forms/renewal-status', ['status' => $status, ...$props])
            ->setStatusCode($httpStatus);
    }

    /**
     * Pages opened from a personal link must not be indexed, tracked or cached, nor send their
     * address to the next page, which may be tracked.
     *
     * @param  array<string, mixed>  $props
     */
    private function personalPage(Request $request, string $component, array $props): Response
    {
        $response = Inertia::render($component, [
            'seo' => ['robots' => 'noindex, nofollow'],
            'withoutAnalytics' => true,
            ...$props,
        ])->toResponse($request);

        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
