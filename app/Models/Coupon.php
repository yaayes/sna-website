<?php

namespace App\Models;

use Database\Factories\CouponFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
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

    public function adhesionForms(): HasMany
    {
        return $this->hasMany(AidantAdhesionForm::class);
    }

    /**
     * Recompute the number of uses from the completed adhesions, so that unpaid ones never count.
     * Safe to call repeatedly: the lock makes simultaneous payments count one after the other.
     */
    public function syncUsesCount(): void
    {
        DB::transaction(function (): void {
            $coupon = self::query()->lockForUpdate()->find($this->id);

            $coupon?->update([
                'uses_count' => $coupon->adhesionForms()
                    ->where('status', AidantAdhesionForm::STATUS_COMPLETED)
                    ->count(),
            ]);
        });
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

        if ($this->max_uses !== null && $this->uses_count >= $this->max_uses) {
            return false;
        }

        return true;
    }
}
