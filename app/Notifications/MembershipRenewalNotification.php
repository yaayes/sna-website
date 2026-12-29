<?php

namespace App\Notifications;

use App\Models\Coupon;
use App\Models\Member;
use App\Models\RenewalEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Invites a member to renew for a year from their personal link.
 */
class MembershipRenewalNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    /**
     * @param  int|null  $renewalEmailId  The campaign's record of this email, null if it is not part of it.
     * @param  bool  $isRequested  Whether the member asked for their link on the website.
     */
    public function __construct(
        public Member $member,
        public int $year,
        public bool $isReminder = false,
        public ?int $renewalEmailId = null,
        public bool $isRequested = false,
    ) {}

    /**
     * Where the magazine attached to the invitation is stored, on the private disk: it is meant for
     * members, so it is neither in the public repository nor in the public folder.
     */
    public static function magazinePath(int $year): string
    {
        return 'magazine-'.($year - 1).'.pdf';
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * The campaign is spread over time, so the member may have renewed since it was queued.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return ! $this->member->hasMembershipFor($this->year);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $coupon = Coupon::validSentInEmail();
        $feeCents = (int) config('cawl.membership_fee_cents');
        $discountCents = min($feeCents, $coupon?->discount_cents ?? 0);
        $isInvitation = ! $this->isRequested && ! $this->isReminder;

        $mail = (new MailMessage)
            ->subject(match (true) {
                $this->isRequested => "Votre lien pour renouveler votre adhésion au SNA pour {$this->year}",
                $this->isReminder => "Rappel : votre adhésion au SNA pour {$this->year}",
                default => "En {$this->year}, votre adhésion fait la différence !",
            })
            ->view($isInvitation ? 'emails.membership-renewal-invitation' : 'emails.membership-renewal', [
                'prenom' => $this->member->prenom,
                'year' => $this->year,
                'isRequested' => $this->isRequested,
                'renewalUrl' => $this->member->renewalUrl($this->year),
                'fee' => $this->euros($feeCents),
                'discount' => $this->euros($discountCents),
                'total' => $this->euros($feeCents - $discountCents),
                'isFree' => $discountCents === $feeCents,
                'couponCode' => $coupon?->code,
                'prefilledCode' => $this->member->renewalCoupon($this->year)?->code,
                // A coupon stops working at the start of its expiry date.
                'couponLastDay' => $coupon?->expires_at?->subSecond()->locale('fr')->isoFormat('LL'),
            ]);

        if ($isInvitation) {
            $mail->attach(Storage::disk('local')->path(self::magazinePath($this->year)), [
                'as' => 'Magazine SNA '.($this->year - 1).'.pdf',
                'mime' => 'application/pdf',
            ]);
        }

        return $mail;
    }

    /**
     * Forget an email that could not be sent, so that the next run of the campaign sends it.
     */
    public function failed(Throwable $exception): void
    {
        RenewalEmail::query()->whereKey($this->renewalEmailId)->delete();
    }

    private function euros(int $cents): string
    {
        return number_format($cents / 100, $cents % 100 === 0 ? 0 : 2, ',', ' ').' €';
    }
}
