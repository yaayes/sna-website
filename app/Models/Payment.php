<?php

namespace App\Models;

use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    /** CAWL status codes of the PENDING_CAPTURE status. */
    private const PENDING_CAPTURE_CODES = [5, 56];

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
    ];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'status_code' => 'integer',
            'raw_response' => 'array',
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
     * Authorised by the customer's bank, but the money could not be collected yet.
     *
     * @param  Builder<Payment>  $query
     */
    public function scopeAwaitingCapture(Builder $query): void
    {
        $query->where('status', 'pending')->whereIn('status_code', self::PENDING_CAPTURE_CODES);
    }

    public function isAwaitingCapture(): bool
    {
        return $this->status === 'pending' && in_array($this->status_code, self::PENDING_CAPTURE_CODES, true);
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
