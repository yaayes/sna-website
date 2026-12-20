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

    /**
     * Years that have memberships, plus the current year, most recent first.
     *
     * @return array<int, int>
     */
    public static function years(): array
    {
        return self::query()
            ->distinct()
            ->pluck('year')
            ->push((int) now()->year)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();
    }

    /**
     * Membership counters per year, most recent first. The current year is always included.
     *
     * @return array<int, array{year: int, members: int, with_coupon: int, collected_cents: int}>
     */
    public static function statsByYear(): array
    {
        $totals = self::query()
            ->selectRaw('year, count(*) as members, coalesce(sum(amount_paid_cents), 0) as collected_cents')
            ->groupBy('year')
            ->get()
            ->keyBy('year');

        $withCoupon = self::query()
            ->whereHas('adhesionForm', fn ($form) => $form->whereNotNull('coupon_code'))
            ->selectRaw('year, count(*) as members')
            ->groupBy('year')
            ->pluck('members', 'year');

        return collect(self::years())
            ->map(fn (int $year): array => [
                'year' => $year,
                'members' => (int) ($totals[$year]->members ?? 0),
                'with_coupon' => (int) ($withCoupon[$year] ?? 0),
                'collected_cents' => (int) ($totals[$year]->collected_cents ?? 0),
            ])
            ->all();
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
