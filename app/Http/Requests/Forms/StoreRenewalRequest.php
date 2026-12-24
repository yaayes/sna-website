<?php

namespace App\Http\Requests\Forms;

use App\Models\Coupon;
use App\Models\Member;
use Illuminate\Validation\Validator;

class StoreRenewalRequest extends StoreAidantAdhesionFormRequest
{
    public function authorize(): bool
    {
        return $this->hasValidRelativeSignature();
    }

    /**
     * The email and name identify the member, so they are never taken from the browser.
     */
    protected function prepareForValidation(): void
    {
        $member = Member::find($this->route('member'));
        $aidants = $this->input('aidants');

        if ($member === null || ! is_array($aidants)) {
            return;
        }

        $identity = $member->only(['email', 'prenom', 'nom']);
        $aidants[0] = array_merge(is_array($aidants[0] ?? null) ? $aidants[0] : [], $identity);

        $this->merge([...$identity, 'aidants' => $aidants]);
    }

    /**
     * Errors go back to the personal link. The page sends no referrer to go back to.
     */
    protected function getRedirectUrl(): string
    {
        return $this->fullUrl();
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);

        // Refuse the code instead of ignoring it, so nobody pays more than the page announced.
        $validator->after(function (Validator $validator): void {
            $code = $this->input('coupon_code');

            if (is_string($code) && trim($code) !== '' && ! Coupon::findValidForScope($code, Coupon::SCOPE_RENEWAL)) {
                $validator->errors()->add('coupon_code', "Ce code coupon n'est plus valable. Retirez-le pour continuer.");
            }
        });
    }
}
