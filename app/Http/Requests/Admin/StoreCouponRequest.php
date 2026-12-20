<?php

namespace App\Http\Requests\Admin;

use App\Models\Coupon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCouponRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:50', 'unique:coupons,code'],
            'scope' => ['required', Rule::in(Coupon::SCOPES)],
            'description' => ['nullable', 'string', 'max:255'],
            'discount_euros' => ['required', 'numeric', 'min:0.01', 'max:999999'],
            'max_uses' => ['nullable', 'integer', 'min:1'],
            'expires_at' => ['nullable', 'date', 'after:today'],
            'is_active' => ['boolean'],
            'is_default' => ['boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required' => 'Le code coupon est obligatoire.',
            'scope.required' => "L'usage du coupon est obligatoire.",
            'scope.in' => "L'usage du coupon doit être « adhésion » ou « renouvellement ».",
            'code.unique' => 'Ce code coupon existe deja.',
            'discount_euros.required' => 'Le montant de la reduction est obligatoire.',
            'expires_at.after' => "La date d'expiration doit etre dans le futur.",
        ];
    }
}
