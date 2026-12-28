<?php

namespace App\Models;

use Database\Factories\MembershipFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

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
     * The year members can currently renew for: the next one from December, otherwise the current one.
     */
    public static function renewalYear(): int
    {
        $today = now('Europe/Paris');

        return $today->month === 12 ? $today->year + 1 : $today->year;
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
        $members = self::query()
            ->selectRaw('year, count(*) as members')
            ->groupBy('year')
            ->pluck('members', 'year');

        $withCoupon = self::query()
            ->whereHas('adhesionForm', fn ($form) => $form->whereNotNull('coupon_code'))
            ->selectRaw('year, count(*) as members')
            ->groupBy('year')
            ->pluck('members', 'year');

        $collected = self::collectedCentsByYear();

        return collect(self::years())
            ->map(fn (int $year): array => [
                'year' => $year,
                'members' => (int) ($members[$year] ?? 0),
                'with_coupon' => (int) ($withCoupon[$year] ?? 0),
                'collected_cents' => (int) ($collected[$year] ?? 0),
            ])
            ->all();
    }

    /**
     * Money actually captured on completed adhesion forms, by the membership year of the form.
     * Unlike amount_paid_cents, it includes a member's other forms and leaves out authorisations.
     *
     * @return Collection<int, int|string>
     */
    private static function collectedCentsByYear(): Collection
    {
        return Payment::query()
            ->join('form_submissions', 'form_submissions.id', '=', 'payments.form_submission_id')
            ->join('aidant_adhesion_forms', 'aidant_adhesion_forms.id', '=', 'form_submissions.formable_id')
            ->where('form_submissions.formable_type', AidantAdhesionForm::class)
            ->where('aidant_adhesion_forms.status', AidantAdhesionForm::STATUS_COMPLETED)
            ->where('payments.status', 'captured')
            ->selectRaw('coalesce(aidant_adhesion_forms.membership_year, extract(year from aidant_adhesion_forms.created_at))::int as year, sum(payments.amount_cents) as collected_cents')
            ->groupBy('year')
            ->pluck('collected_cents', 'year');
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
