<?php

namespace App\Models;

use App\Concerns\HasRef;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;

class AidantAdhesionForm extends Model
{
    use HasFactory, HasRef;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING_PAYMENT = 'pending_payment';

    public const STATUS_COMPLETED = 'completed';

    /** A person joining the SNA through the public form. */
    public const KIND_ADHESION = 'adhesion';

    /** A member renewing for another year. */
    public const KIND_RENEWAL = 'renewal';

    protected $attributes = [
        'kind' => self::KIND_ADHESION,
    ];

    protected $fillable = [
        'ref',
        'kind',
        'membership_year',
        'draft_token',
        'draft_step',
        'draft_saved_at',
        'draft_completed_at',
        'status',
        'genre',
        'nom',
        'prenom',
        'age',
        'email',
        'phone',
        'departement',
        'commune',
        'aidants',
        'aides',
        'aidant_type',
        'aidant_type_autre_precisions',
        'situation_familiale',
        'situation_familiale_autre_precisions',
        'aide_tranche_age',
        'aide_age',
        'type_situation',
        'type_situation_autre_precisions',
        'reconnaissance_administrative',
        'aide_genre',
        'scolarisation',
        'scolarisation_autre_precisions',
        'situation_adulte',
        'situation_adulte_autre_precisions',
        'lieu_habitation',
        'lieu_habitation_autre_precisions',
        'impacts',
        'impacts_autre_precisions',
        'situation_professionnelle',
        'expression_libre',
        'soutient_sna',
        'wants_info',
        'consents_rgpd',
        'declaration_honneur',
        'don_amount_cents',
        'coupon_id',
        'coupon_code',
        'coupon_discount_cents',
    ];

    protected function casts(): array
    {
        return [
            'aidants' => 'array',
            'aides' => 'array',
            'type_situation' => 'array',
            'impacts' => 'array',
            'soutient_sna' => 'boolean',
            'wants_info' => 'boolean',
            'consents_rgpd' => 'boolean',
            'declaration_honneur' => 'boolean',
            'draft_step' => 'integer',
            'membership_year' => 'integer',
            'draft_saved_at' => 'datetime',
            'draft_completed_at' => 'datetime',
            'status' => 'string',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    /**
     * The calendar year this form gives a membership for: the target year of a renewal,
     * otherwise the year the form was created in.
     */
    public function membershipYear(): int
    {
        return $this->membership_year ?? $this->created_at->year;
    }

    /**
     * Keep only the forms that count for a membership of the given year.
     */
    public function scopeForMembershipYear(Builder $query, int $year): void
    {
        $query->where(fn (Builder $forms) => $forms
            ->where('membership_year', $year)
            ->orWhere(fn (Builder $undated) => $undated->whereNull('membership_year')->whereYear('created_at', $year)));
    }

    /**
     * The membership this form is the anchor of, if any (one per member and year).
     */
    public function membership(): HasOne
    {
        return $this->hasOne(Membership::class);
    }

    /**
     * Keep only the forms that anchor a membership of the given year: one row per member.
     */
    public function scopeAnchoringMembershipOf(Builder $query, int $year): void
    {
        $query->whereHas('membership', fn (Builder $membership) => $membership->where('year', $year));
    }

    /**
     * The form's answers as the adhesion page expects them.
     *
     * @return array<string, mixed>
     */
    public function toFormData(): array
    {
        return [
            'aidants' => $this->aidants ?? [],
            'aides' => $this->aides ?? [],
            'aide_tranche_age' => $this->aide_tranche_age ?? '',
            'aide_age' => $this->aide_age ?? '',
            'type_situation' => $this->type_situation ?? [],
            'type_situation_autre_precisions' => $this->type_situation_autre_precisions ?? '',
            'reconnaissance_administrative' => $this->reconnaissance_administrative ?? '',
            'aide_genre' => $this->aide_genre ?? '',
            'scolarisation' => $this->scolarisation ?? '',
            'scolarisation_autre_precisions' => $this->scolarisation_autre_precisions ?? '',
            'situation_adulte' => $this->situation_adulte ?? '',
            'situation_adulte_autre_precisions' => $this->situation_adulte_autre_precisions ?? '',
            'lieu_habitation' => $this->lieu_habitation ?? '',
            'lieu_habitation_autre_precisions' => $this->lieu_habitation_autre_precisions ?? '',
            'impacts' => $this->impacts ?? [],
            'impacts_autre_precisions' => $this->impacts_autre_precisions ?? '',
            'situation_professionnelle' => $this->situation_professionnelle ?? '',
            'expression_libre' => $this->expression_libre ?? '',
            'soutient_sna' => (bool) $this->soutient_sna,
            'wants_info' => (bool) $this->wants_info,
            'declaration_honneur' => (bool) $this->declaration_honneur,
            'consents_rgpd' => (bool) $this->consents_rgpd,
            'don_amount' => $this->don_amount_cents !== null && $this->don_amount_cents > 0
                ? number_format($this->don_amount_cents / 100, 2, '.', '')
                : '',
            'coupon_code' => $this->coupon_code ?? '',
            'coupon_discount_cents' => $this->coupon_discount_cents ?? 0,
        ];
    }

    public function submission(): MorphOne
    {
        return $this->morphOne(FormSubmission::class, 'formable');
    }

    /**
     * Membership fee left to pay once the coupon discount is applied (donation excluded).
     */
    public function membershipFeeDueCents(): int
    {
        return max(0, (int) config('cawl.membership_fee_cents') - (int) ($this->coupon_discount_cents ?? 0));
    }
}
