<?php

namespace App\Http\Controllers\Forms;

use App\Actions\NotifyOnFormSubmissionCreated;
use App\Actions\SyncAdhesionMembership;
use App\Concerns\HandlesAdhesionSubmissions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Forms\StoreRenewalRequest;
use App\Models\AidantAdhesionForm;
use App\Models\Coupon;
use App\Models\Member;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Yearly renewal of a membership, opened from the member's personal signed link.
 */
class RenewalController extends Controller
{
    use HandlesAdhesionSubmissions;

    public function show(Request $request, int $member, int $year): Response
    {
        $renewingMember = $request->hasValidRelativeSignature() ? Member::find($member) : null;

        if ($renewingMember === null) {
            return $this->statusPage($request, 'invalid', Response::HTTP_FORBIDDEN);
        }

        if ($renewingMember->hasMembershipFor($year)) {
            return $this->statusPage($request, 'renewed', Response::HTTP_OK, [
                'year' => $year,
                'memberName' => $renewingMember->prenom,
                'donationFailed' => (bool) session('renewal_payment_failed'),
            ]);
        }

        return $this->personalPage($request, 'forms/adhesion', [
            'membershipFeeCents' => config('cawl.membership_fee_cents'),
            'prefillData' => $this->prefillData($renewingMember, $year),
            'renewal' => [
                'year' => $year,
                'memberName' => $renewingMember->prenom,
                'submitUrl' => $request->getRequestUri(),
                'paymentFailed' => (bool) session('renewal_payment_failed'),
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

        return DB::transaction(function () use ($request, $member, $year, $attributes, $feeDueCents, $donationCents): RedirectResponse|Response {
            // Submitting twice at the same time must not create two renewals.
            $renewingMember = Member::query()->lockForUpdate()->findOrFail($member);

            if ($renewingMember->hasMembershipFor($year)) {
                return redirect()->to($request->getRequestUri());
            }

            $form = $renewingMember->pendingRenewal($year) ?? new AidantAdhesionForm;
            $form->fill($attributes)->member()->associate($renewingMember)->save();
            $submission = $form->submission ?? $this->createAdhesionSubmission($form);

            if ($form->status === AidantAdhesionForm::STATUS_COMPLETED) {
                (new SyncAdhesionMembership)($form);
            }

            $totalCents = $feeDueCents + ($donationCents ?? 0);

            if ($totalCents > 0) {
                return Inertia::location($this->startCheckout($submission, $totalCents, 'REN'));
            }

            (new NotifyOnFormSubmissionCreated)($submission);

            return redirect()->to($request->getRequestUri());
        });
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
     * The answers of the unpaid renewal if there is one, otherwise of the member's latest adhesion.
     * Consents are asked again every year, and last year's donation is not carried over.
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

        // Older forms only filled their own columns, not the list of aidants.
        $firstAidant = $data['aidants'][0] ?? $form?->only(['genre', 'age', 'phone', 'departement', 'commune']) ?? [];
        $data['aidants'][0] = array_merge($firstAidant, $member->only(['email', 'prenom', 'nom']));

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
     * Pages opened from a personal link must not be indexed, tracked or cached.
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

        return $response;
    }
}
