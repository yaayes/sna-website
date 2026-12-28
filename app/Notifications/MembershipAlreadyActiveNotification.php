<?php

namespace App\Notifications;

use App\Models\Member;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Answers a member who asked for their renewal link but has nothing left to renew.
 */
class MembershipAlreadyActiveNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    public function __construct(public Member $member, public int $year) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Votre adhésion au SNA pour {$this->year} est déjà active")
            ->view('emails.membership-already-active', [
                'prenom' => $this->member->prenom,
                'year' => $this->year,
            ]);
    }
}
