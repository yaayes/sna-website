<?php

namespace App\Models;

use Database\Factories\PaymentFactory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    /** CAWL status codes of the PENDING_CAPTURE status. */
    private const PENDING_CAPTURE_CODES = [5, 56];

    /** CAWL keeps a final authorisation for 7 days. A capture refused later leaves it unchanged. */
    private const AUTHORISATION_DAYS = 7;

    /** Longer than the calls to CAWL made while the lock is held. */
    private const CAPTURE_LOCK_SECONDS = 120;

    /** Within this time, a second payment is taken for a mistake rather than another donation. */
    private const RECENTLY_PAID_HOURS = 24;

    protected $fillable = [
        'form_submission_id',
        'merchant_reference',
        'hosted_checkout_id',
        'amount_cents',
        'currency',
        'status',
        'cawl_payment_id',
        'status_code',
        'raw_response',
        'release_requested_at',
    ];

    /**
     * Keep the time the payment first succeeded: it is saved again when its capture is confirmed.
     */
    protected static function booted(): void
    {
        static::saving(function (Payment $payment): void {
            if ($payment->isSuccessful()) {
                $payment->paid_at ??= now();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'status_code' => 'integer',
            'raw_response' => 'array',
            'paid_at' => 'datetime',
            'release_requested_at' => 'datetime',
        ];
    }

    public function formSubmission(): BelongsTo
    {
        return $this->belongsTo(FormSubmission::class);
    }

    public function isCaptured(): bool
    {
        return $this->status === 'captured';
    }

    public function isSuccessful(): bool
    {
        return in_array($this->status, ['captured', 'authorized']);
    }

    /**
     * Authorised by the customer's bank, but the money could not be collected yet. Leaves out the
     * payments given up: they must never be captured.
     *
     * @param  Builder<Payment>  $query
     */
    public function scopeAwaitingCapture(Builder $query): void
    {
        $query->where('status', 'pending')->whereIn('status_code', self::PENDING_CAPTURE_CODES)->whereNull('release_requested_at');
    }

    /**
     * Given up, but still authorised at CAWL.
     *
     * @param  Builder<Payment>  $query
     */
    public function scopeAwaitingRelease(Builder $query): void
    {
        $query->where('status', 'pending')->whereIn('status_code', self::PENDING_CAPTURE_CODES)->whereNotNull('release_requested_at');
    }

    public function isAwaitingCapture(): bool
    {
        return $this->isAuthorised() && $this->release_requested_at === null;
    }

    /**
     * Whether CAWL holds an authorisation that was neither collected nor cancelled.
     */
    public function isAuthorised(): bool
    {
        return $this->status === 'pending' && in_array($this->status_code, self::PENDING_CAPTURE_CODES, true);
    }

    /**
     * Whether a second payment now would be a mistake rather than another donation.
     */
    public function isRecentlyPaid(): bool
    {
        return $this->isSuccessful() && $this->paid_at?->gte(now()->subHours(self::RECENTLY_PAID_HOURS));
    }

    /**
     * Whether it is too late to collect a payment that is still pending.
     */
    public function authorisationHasExpired(): bool
    {
        return $this->status === 'pending' && $this->isOlderThanAnAuthorisation();
    }

    /**
     * Whether an authorisation given for this payment would have run out by now.
     */
    public function isOlderThanAnAuthorisation(): bool
    {
        return $this->created_at->lte(now()->subDays(self::AUTHORISATION_DAYS));
    }

    /**
     * Held while the payment is captured: the return page, the webhook and the hourly job may all
     * try at the same moment. It frees itself if its holder crashes.
     */
    public function captureLock(): Lock
    {
        return Cache::lock('payment-capture:'.$this->id, self::CAPTURE_LOCK_SECONDS);
    }

    public function isFailed(): bool
    {
        return in_array($this->status, ['rejected', 'cancelled', 'failed']);
    }

    /**
     * Our status for a CAWL payment or hosted checkout status. "pending" also covers a checkout
     * the customer left without finishing, which CAWL reports as IN_PROGRESS or REDIRECTED.
     */
    public static function statusFromCawl(string $cawlStatus): string
    {
        return match (strtoupper($cawlStatus)) {
            'CAPTURED', 'PAID' => 'captured',
            'REJECTED', 'REJECTED_CAPTURE' => 'rejected',
            'CANCELLED', 'CANCELLED_BY_CONSUMER' => 'cancelled',
            'AUTHORIZATION_REQUESTED', 'PENDING_CAPTURE', 'CAPTURE_REQUESTED' => 'authorized',
            default => 'pending',
        };
    }

    /**
     * Amount in euros (for display).
     */
    public function amountEuros(): string
    {
        return number_format($this->amount_cents / 100, 2, ',', ' ');
    }
}
