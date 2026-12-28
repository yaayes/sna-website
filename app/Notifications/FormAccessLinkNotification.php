<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class FormAccessLinkNotification extends Notification
{
    use Queueable;

    public function __construct(public string $token) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = route('forms.access.show', ['token' => $this->token]);

        return (new MailMessage)
            ->subject('Accédez à vos formulaires SNA')
            ->view('emails.form-access-link', ['accessUrl' => $url]);
    }

    public function toArray(object $notifiable): array
    {
        return [];
    }
}
