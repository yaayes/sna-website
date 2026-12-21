<?php

namespace App\Models;

use Database\Factories\CouponFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Coupon extends Model
{
    /** @use HasFactory<CouponFactory> */
    use HasFactory;

    /** Usable on the adhesion form (new members). */
    public const SCOPE_ADHESION = 'adhesion';

    /** Usable when an existing member renews their membership. */
    public const SCOPE_RENEWAL = 'renewal';

    public const SCOPES = [self::SCOPE_ADHESION, self::SCOPE_RENEWAL];

    protected $fillable = [
        'code',
        'scope',
        'description',
        'discount_cents',
        'max_uses',
        'uses_count',
        'expires_at',
        'is_active',
        'is_default',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'is_active' => 'boolean',
            'is_default' => 'boolean',
        ];
    }

    /**
     * Recompute the number of uses from the completed adhesions, so that unpaid ones never count.
     * Safe to call repeatedly. Call it outside the transaction that saves a form.
     *
     * The row lock makes simultaneous payments count one after the other. "No key update" does not
     * conflict with the lock Postgres takes on the coupon when a form or payment references it.
     */
    public function syncUsesCount(): void
    {
        DB::transaction(function (): void {
            $coupon = self::query()->lock('for no key update')->find($this->id);

            $coupon?->update(['uses_count' => $coupon->completedAdhesions()->count()]);
        });
    }

    /**
     * Completed adhesions this coupon was used for. A retry can change the form's coupon while an
     * earlier checkout is still payable, so the coupon of the successful payment prevails.
     */
    private function completedAdhesions(): Builder
    {
        $successful = fn (Builder $payments) => $payments->whereIn('status', Payment::SUCCESSFUL_STATUSES);

        return AidantAdhesionForm::query()
            ->where('status', AidantAdhesionForm::STATUS_COMPLETED)
            ->where(fn (Builder $forms) => $forms
                ->whereHas('submission.payments', fn (Builder $payments) => $successful($payments)->where('coupon_id', $this->id))
                ->orWhere(fn (Builder $unpaid) => $unpaid
                    ->where('coupon_id', $this->id)
                    ->whereDoesntHave('submission.payments', $successful)));
    }

    /**
     * Returns the default coupon of a scope only if it is currently valid, otherwise null.
     */
    public static function validDefault(string $scope): ?self
    {
        $coupon = self::where('is_default', true)->where('scope', $scope)->first();

        return $coupon?->isValid() ? $coupon : null;
    }

    /**
     * Find a coupon by code that is currently valid for the given scope, otherwise null.
     */
    public static function findValidForScope(?string $code, string $scope): ?self
    {
        $code = strtoupper(trim((string) $code));

        if ($code === '') {
            return null;
        }

        $coupon = self::where('code', $code)->where('scope', $scope)->first();

        return $coupon?->isValid() ? $coupon : null;
    }

    public function isValid(): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->expires_at !== null && $this->expires_at->isPast()) {
            return false;
        }

        // Uses only count once paid, so checkouts opened at the same time may slightly exceed the limit.
        if ($this->max_uses !== null && $this->uses_count >= $this->max_uses) {
            return false;
        }

        return true;
    }
}
