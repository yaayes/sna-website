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
            ->greeting("Bonjour {$this->member->prenom},")
            ->line('Vous avez demandé un lien pour renouveler votre adhésion au Syndicat National des Aidants.')
            ->line("Bonne nouvelle : votre adhésion {$this->year} est déjà active. Vous n'avez rien d'autre à faire, merci de votre soutien !")
            ->line("Si vous n'avez pas fait cette demande, ignorez simplement cet email.")
            ->salutation("À très bientôt, l'équipe du Syndicat National des Aidants");
    }
}
