<?php

namespace App\Notifications;

use App\Models\AidantAdhesionForm;
use App\Models\FormSubmission;
use App\Models\Payment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class FormSubmissionConfirmationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public FormSubmission $submission,
        public string $accessToken,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = route('forms.access.show', ['token' => $this->accessToken]);

        $name = $this->submission->getSubmitterName();
        $isAdhesion = $this->submission->isAdhesion();
        $renewedYear = $this->renewedYear();
        $subject = match (true) {
            $renewedYear !== null => "Votre adhésion au SNA pour {$renewedYear} est renouvelée",
            (bool) $name => 'Merci '.$name.' - Accusé de réception SNA',
            default => 'Accusé de réception - Votre '.($isAdhesion ? 'adhésion' : 'soumission').' SNA',
        };

        return (new MailMessage)
            ->subject($subject)
            ->view('emails.form-submission-confirmation', [
                'accessUrl' => $url,
                'submitterName' => $name,
                'paymentInfo' => $this->getPaymentInfo(),
                'renewedYear' => $renewedYear,
                'renewedPrenom' => $renewedYear !== null ? $this->submission->formable->member->prenom : null,
                'submissionNoun' => $isAdhesion ? 'adhésion' : 'soumission',
                'submissionNounPlural' => $isAdhesion ? 'adhésions' : 'soumissions',
            ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getPaymentInfo(): ?array
    {
        $payment = $this->submission->payments()->whereIn('status', ['captured', 'authorized'])->latest('id')->first();

        if (! $payment instanceof Payment) {
            return null;
        }

        return [
            'amountEuros' => $payment->amountEuros(),
            'currency' => $payment->currency,
            'merchantReference' => $payment->merchant_reference,
        ];
    }

    /**
     * The year a renewal gives a membership for, once that membership is active.
     */
    private function renewedYear(): ?int
    {
        $form = $this->submission->formable;

        if (! $form instanceof AidantAdhesionForm || $form->kind !== AidantAdhesionForm::KIND_RENEWAL) {
            return null;
        }

        $year = $form->membershipYear();

        return $form->member?->hasMembershipFor($year) ? $year : null;
    }

    public function toArray(object $notifiable): array
    {
        return [];
    }
}
