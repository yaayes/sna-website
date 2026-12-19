<?php

namespace App\Models;

use Database\Factories\MembershipFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member's valid adhesion for one calendar year.
 */
class Membership extends Model
{
    /** @use HasFactory<MembershipFactory> */
    use HasFactory;

    protected $fillable = [
        'member_id',
        'year',
        'aidant_adhesion_form_id',
        'payment_id',
        'amount_paid_cents',
        'activated_at',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'amount_paid_cents' => 'integer',
            'activated_at' => 'datetime',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function adhesionForm(): BelongsTo
    {
        return $this->belongsTo(AidantAdhesionForm::class, 'aidant_adhesion_form_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
