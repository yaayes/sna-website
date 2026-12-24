<?php

namespace App\Models;

use Database\Factories\CouponFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
        'expires_at',
        'is_active',
        'is_default',
        'is_sent_in_email',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'is_active' => 'boolean',
            'is_default' => 'boolean',
            'is_sent_in_email' => 'boolean',
        ];
    }

    /**
     * The adhesions this coupon was used for. Unpaid ones do not count as a use.
     */
    public function completedAdhesions(): HasMany
    {
        return $this->hasMany(AidantAdhesionForm::class)->where('status', AidantAdhesionForm::STATUS_COMPLETED);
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
     * The coupon to include in renewal emails, only if it is currently valid. It is not
     * necessarily the default one, which the renewal page applies by itself.
     */
    public static function validSentInEmail(): ?self
    {
        $coupon = self::where('is_sent_in_email', true)->where('scope', self::SCOPE_RENEWAL)->first();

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

        // Uses only count once paid, so checkouts opened before that may exceed the limit.
        if ($this->max_uses !== null && $this->completedAdhesions()->count() >= $this->max_uses) {
            return false;
        }

        return true;
    }
}
