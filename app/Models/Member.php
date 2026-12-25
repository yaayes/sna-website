<?php

namespace App\Models;

use Database\Factories\MemberFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * A person who joined the SNA, identified by email and name: two people sharing one email
 * (e.g. both parents of the same child) are two members, while the same person submitting
 * the adhesion form several times stays one member.
 */
class Member extends Model
{
    /** @use HasFactory<MemberFactory> */
    use HasFactory;

    protected $fillable = [
        'email',
        'name_key',
        'prenom',
        'nom',
    ];

    public function adhesionForms(): HasMany
    {
        return $this->hasMany(AidantAdhesionForm::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    public function renewalEmails(): HasMany
    {
        return $this->hasMany(RenewalEmail::class);
    }

    /**
     * The member's most recent completed adhesion form, used to pre-fill renewals.
     */
    public function latestAdhesionForm(): ?AidantAdhesionForm
    {
        return $this->adhesionForms()
            ->where('status', AidantAdhesionForm::STATUS_COMPLETED)
            ->latest('created_at')
            ->latest('id')
            ->first();
    }

    public function hasMembershipFor(int $year): bool
    {
        return $this->memberships()->where('year', $year)->exists();
    }

    /**
     * The member's unpaid renewal for a year, resumed instead of starting another one.
     */
    public function pendingRenewal(int $year): ?AidantAdhesionForm
    {
        return $this->adhesionForms()
            ->where('kind', AidantAdhesionForm::KIND_RENEWAL)
            ->where('membership_year', $year)
            ->where('status', AidantAdhesionForm::STATUS_PENDING_PAYMENT)
            ->latest('id')
            ->first();
    }

    /**
     * The coupon the renewal page fills in: the one of the unpaid renewal while it is valid,
     * otherwise the default one.
     */
    public function renewalCoupon(int $year): ?Coupon
    {
        return Coupon::findValidForScope($this->pendingRenewal($year)?->coupon_code, Coupon::SCOPE_RENEWAL)
            ?? Coupon::validDefault(Coupon::SCOPE_RENEWAL);
    }

    /**
     * The member's personal link to renew for a year, valid until the end of that year. The
     * signature leaves out the domain, so the link works with or without "www".
     */
    public function renewalUrl(int $year): string
    {
        return url(URL::temporarySignedRoute(
            'forms.renewal.page',
            Carbon::create($year, 12, 31, 23, 59, 59, 'Europe/Paris'),
            ['member' => $this->id, 'year' => $year],
            absolute: false,
        ));
    }

    public static function normalizeEmail(?string $email): string
    {
        return Str::lower(trim((string) $email));
    }

    /**
     * Accent-, case- and order-insensitive key for a person's first and last name.
     */
    public static function nameKey(?string $prenom, ?string $nom): string
    {
        $parts = array_map(
            fn (?string $part): string => preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii((string) $part))),
            [$prenom, $nom],
        );

        sort($parts);

        return implode('|', $parts);
    }

    /**
     * Find or create the member who filled in an adhesion form.
     */
    public static function forAdhesionForm(AidantAdhesionForm $form): self
    {
        return self::firstOrCreate(
            [
                'email' => self::normalizeEmail($form->email),
                'name_key' => self::nameKey($form->prenom, $form->nom),
            ],
            [
                'prenom' => trim((string) $form->prenom),
                'nom' => trim((string) $form->nom),
            ],
        );
    }
}
