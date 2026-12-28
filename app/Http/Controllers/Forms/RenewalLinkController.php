<?php

namespace App\Http\Controllers\Forms;

use App\Http\Controllers\Controller;
use App\Http\Requests\Forms\SendRenewalLinkRequest;
use App\Models\Member;
use App\Models\Membership;
use App\Notifications\MembershipAlreadyActiveNotification;
use App\Notifications\MembershipRenewalNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lets members who lost the campaign's email receive their personal renewal link again.
 */
class RenewalLinkController extends Controller
{
    /** Time to leave between two requests for the same address. */
    private const SECONDS_BETWEEN_REQUESTS = 300;

    private const REQUESTS_PER_MINUTE = 10;

    public function show(): Response
    {
        $year = Membership::renewalYear();

        return Inertia::render('forms/renewal-link', [
            'seo' => [
                'title' => "Renouveler mon adhésion {$year} — Syndicat National des Aidants",
                'description' => 'Déjà membre du Syndicat National des Aidants ? Recevez par email votre lien personnel pour renouveler votre adhésion.',
                'canonical' => route('forms.renewal.link'),
            ],
            'renewalYear' => $year,
        ]);
    }

    /**
     * The response is the same whether or not the address belongs to a member, so that nobody can
     * find out who is one.
     */
    public function send(SendRenewalLinkRequest $request): RedirectResponse
    {
        if (! RateLimiter::attempt('renewal-link-visitor:'.$request->ip(), self::REQUESTS_PER_MINUTE, fn () => true)) {
            throw ValidationException::withMessages([
                'email' => 'Vous avez fait trop de demandes. Réessayez dans une minute.',
            ]);
        }

        $email = Member::normalizeEmail($request->validated('email'));

        RateLimiter::attempt(
            'renewal-link:'.sha1($email),
            1,
            fn () => $this->emailMembers($email, Membership::renewalYear()),
            self::SECONDS_BETWEEN_REQUESTS,
        );

        return to_route('forms.renewal.link');
    }

    /**
     * People sharing an address are separate members, so each gets their own email.
     */
    private function emailMembers(string $email, int $year): void
    {
        Member::query()
            ->where('email', $email)
            ->whereHas('memberships', fn (Builder $memberships) => $memberships->whereIn('year', [$year - 1, $year]))
            ->orderBy('id')
            ->get()
            ->each(fn (Member $member) => Notification::route('mail', $member->email)->notify(
                $member->hasMembershipFor($year)
                    ? new MembershipAlreadyActiveNotification($member, $year)
                    : new MembershipRenewalNotification($member, $year, isRequested: true),
            ));
    }
}
