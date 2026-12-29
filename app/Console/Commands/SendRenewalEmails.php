<?php

namespace App\Console\Commands;

use App\Models\Coupon;
use App\Models\Member;
use App\Models\Membership;
use App\Notifications\MembershipRenewalNotification;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;

class SendRenewalEmails extends Command
{
    /** Days to leave between two emails to the same member. */
    private const REMINDER_GAP_DAYS = 7;

    protected $signature = 'app:send-renewal-emails
                            {year : The year to renew for, e.g. 2027}
                            {--reminder : Remind the members already emailed who have not renewed}
                            {--email= : Test: send only to the member with this address, without recording it}
                            {--limit= : Email at most this many members}
                            {--per-minute=30 : How many emails to send per minute}
                            {--without-coupon : Allow sending when no valid renewal coupon is marked "Envoyé par email"}
                            {--dry-run : Show what would be sent without sending anything}';

    protected $description = 'Email last year\'s members their personal link to renew their membership';

    public function handle(): int
    {
        $year = (int) $this->argument('year');
        $limit = $this->option('limit');
        $perMinute = (int) $this->option('per-minute');

        // The website would tell members emailed about another year that they have nothing to renew.
        if ($year !== Membership::renewalYear()) {
            $this->error('Members can only renew for '.Membership::renewalYear().' at the moment. The next year opens in December.');

            return self::INVALID;
        }

        if ($perMinute < 1 || ($limit !== null && (int) $limit < 1)) {
            $this->error('--per-minute and --limit must be at least 1.');

            return self::INVALID;
        }

        // Typed without a value, e.g. from an unset shell variable, an option looks the same as if it
        // was left out, which would start the whole campaign.
        foreach (['email', 'limit'] as $option) {
            if ($this->option($option) === null && $this->input->hasParameterOption("--{$option}")) {
                $this->error("--{$option} needs a value.");

                return self::INVALID;
            }
        }

        $coupon = Coupon::validSentInEmail();

        if ($coupon === null && ! $this->option('without-coupon')) {
            $this->error('No valid renewal coupon is marked "Envoyé par email". Set one in the admin, or use --without-coupon to announce the full price.');

            return self::FAILURE;
        }

        $magazine = MembershipRenewalNotification::magazinePath($year);

        if (! $this->option('reminder') && ! Storage::disk('local')->exists($magazine)) {
            $this->error('The magazine to attach is missing. Copy it to '.Storage::disk('local')->path($magazine));

            return self::FAILURE;
        }

        if ($this->option('email') !== null) {
            return $this->sendTest($year, (string) $this->option('email'));
        }

        $memberIds = $this->recipients($year)
            ->when($limit !== null, fn (Builder $query) => $query->limit((int) $limit))
            ->orderBy('id')
            ->pluck('id');

        $this->table(['Setting', 'Value'], [
            ['Email', $this->option('reminder') ? "Reminder for {$year}" : "Invitation for {$year}"],
            ['Members to email', $memberIds->count()],
            ['Coupon', $coupon ? "{$coupon->code} (-".number_format($coupon->discount_cents / 100, 2, ',', ' ').' €)' : 'none'],
            ['Applied on the page', match (true) {
                $coupon === null => '-',
                $coupon->is_default => 'automatically',
                default => 'no, members must type the code',
            }],
            ['Attachment', $this->option('reminder') ? 'none' : $magazine.' ('.Number::fileSize(Storage::disk('local')->size($magazine), 1).')'],
            ['Links open on', config('app.url')],
            ['Time needed', (int) ceil($memberIds->count() / $perMinute)." min at {$perMinute} per minute"],
        ]);

        if ($this->option('dry-run')) {
            $this->info('[DRY RUN] Nothing was sent.');

            return self::SUCCESS;
        }

        if ($memberIds->isEmpty()) {
            $this->info('Nobody to email.');

            return self::SUCCESS;
        }

        if (! $this->confirm("Email {$memberIds->count()} member(s)?")) {
            $this->warn('Nothing was sent.');

            return self::FAILURE;
        }

        $startsAt = now();
        $queued = 0;

        foreach ($memberIds as $memberId) {
            if ($this->queueFor($memberId, $year, $startsAt->copy()->addSeconds(intdiv($queued * 60, $perMinute)))) {
                $queued++;
            }
        }

        $this->info("{$queued} email(s) queued.");

        return self::SUCCESS;
    }

    /**
     * Last year's members who have not renewed: those never emailed about this year, or for a
     * reminder those who were, but not in the last few days.
     *
     * @return Builder<Member>
     */
    private function recipients(int $year): Builder
    {
        $aboutThisYear = fn (Builder $emails): Builder => $emails->where('year', $year);

        return Member::query()
            ->whereHas('memberships', fn (Builder $memberships) => $memberships->where('year', $year - 1))
            ->whereDoesntHave('memberships', fn (Builder $memberships) => $memberships->where('year', $year))
            ->when(
                $this->option('reminder'),
                fn (Builder $members) => $members
                    ->whereHas('renewalEmails', $aboutThisYear)
                    ->whereDoesntHave('renewalEmails', fn (Builder $emails) => $aboutThisYear($emails)
                        ->where('created_at', '>', now()->subDays(self::REMINDER_GAP_DAYS))),
                fn (Builder $members) => $members->whereDoesntHave('renewalEmails', $aboutThisYear),
            );
    }

    /**
     * Record and queue one email. The member is locked and checked again, so that two runs at the
     * same time do not email them twice.
     */
    private function queueFor(int $memberId, int $year, CarbonInterface $sendAt): bool
    {
        return DB::transaction(function () use ($memberId, $year, $sendAt): bool {
            Member::query()->whereKey($memberId)->lockForUpdate()->first();
            $member = $this->recipients($year)->find($memberId);

            if ($member === null) {
                return false;
            }

            $isReminder = (bool) $this->option('reminder');
            $email = $member->renewalEmails()->create(['year' => $year, 'is_reminder' => $isReminder]);

            Notification::route('mail', $member->email)->notify(
                (new MembershipRenewalNotification($member, $year, $isReminder, $email->id))->delay($sendAt),
            );

            return true;
        });
    }

    private function sendTest(int $year, string $address): int
    {
        $members = Member::query()->where('email', Member::normalizeEmail($address))->orderBy('id')->get();

        if ($members->isEmpty()) {
            $this->error("No member has the address \"{$address}\". They must join through the adhesion form first.");

            return self::FAILURE;
        }

        foreach ($members as $member) {
            $name = "{$member->prenom} {$member->nom} <{$member->email}>";

            if ($member->hasMembershipFor($year)) {
                $this->warn("{$name} is already a member for {$year}: not sent.");

                continue;
            }

            if ($this->option('dry-run')) {
                $this->info("[DRY RUN] Would send a test to {$name}.");

                continue;
            }

            Notification::route('mail', $member->email)
                ->notify(new MembershipRenewalNotification($member, $year, (bool) $this->option('reminder')));

            $this->info("Test queued for {$name}.");
        }

        return self::SUCCESS;
    }
}
