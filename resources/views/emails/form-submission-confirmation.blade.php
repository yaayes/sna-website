@extends('emails.layout')

@section('title', isset($renewedYear) ? "Adhésion {$renewedYear} renouvelée - SNA" : 'Accusé de réception - '.ucfirst($submissionNoun ?? 'soumission').' SNA')
@section('heading', isset($renewedYear) ? "Adhésion {$renewedYear} renouvelée" : 'Accusé de réception')

@section('styles')
        .highlight {
            background-color: #fff3cd;
            padding: 2px 4px;
            border-radius: 2px;
        }
@endsection

@section('content')
    @isset($renewedYear)
        <h2>Merci {{ $renewedPrenom }}&nbsp;!</h2>

        <div class="success-box">
            <strong>✓ Votre adhésion {{ $renewedYear }} est active.</strong>
            <p style="margin: 8px 0 0 0;">
                Votre renouvellement a bien été enregistré, vous n'avez rien d'autre à faire.
            </p>
        </div>

        <p>Vous pouvez relire vos réponses en utilisant le lien ci-dessous.</p>
    @else
        <h2>{{ isset($submitterName) && $submitterName ? 'Merci '.$submitterName.' !' : 'Votre '.($submissionNoun ?? 'soumission').' a bien été enregistrée' }}</h2>

        <div class="success-box">
            <strong>✓ {{ isset($submitterName) && $submitterName ? 'Merci '.$submitterName.' pour votre '.($submissionNoun ?? 'soumission').' !' : 'Merci pour votre '.($submissionNoun ?? 'soumission').' !' }}</strong>
            <p style="margin: 8px 0 0 0; font-size: 14px;">
                Votre formulaire a bien été reçu et enregistré sur le site du SNA.
            </p>
        </div>

        <p>
            Nous avons sauvegardé votre {{ $submissionNoun ?? 'soumission' }} et vous pouvez y accéder à tout moment en utilisant le lien ci-dessous.
        </p>
    @endisset

    <div class="info-section">
        <p style="margin-top: 0;">
            <strong>👉 Accédez à votre {{ $submissionNoun ?? 'soumission' }} :</strong>
        </p>
        <p style="margin: 24px 0;">
            <a href="{{ $accessUrl }}" class="cta-button" style="color: #ffffff;">Voir mes formulaires</a>
        </p>
        <p class="text-muted">
            Ce lien expire dans <span class="highlight">1 heure</span>.
            <br>
            Si vous avez plusieurs {{ $submissionNounPlural ?? 'soumissions' }}, vous les retrouverez toutes une fois connecté.
        </p>
    </div>

    @if (! empty($paymentInfo))
        <div class="info-section">
            <p style="margin-top: 0;">
                <strong>💳 Informations de paiement :</strong>
            </p>
            <p style="margin: 0;">
                Montant : <strong>{{ $paymentInfo['amountEuros'] }} {{ $paymentInfo['currency'] }}</strong>
                <br>
                Référence : <strong>{{ $paymentInfo['merchantReference'] }}</strong>
            </p>
        </div>
    @endif

    <p>
        <strong>Questions ou problème ?</strong>
        <br>
        Si vous avez besoin d'aide ou si vous n'avez pas effectué {{ isset($renewedYear) ? 'ce renouvellement' : 'cette '.($submissionNoun ?? 'soumission') }}, vous pouvez
        <a href="{{ route('forms.access.request') }}" class="link">demander un nouveau lien d'accès</a>
        ou nous contacter via le formulaire de contact du site.
    </p>

    <p>Bien cordialement,<br>Syndicat National des Aidants</p>
@endsection

@section('footer')
    <p style="margin-top: 16px; color: #666; font-size: 11px;">
        Si vous avez reçu cet email par erreur, vous pouvez l'ignorer en toute sécurité.
    </p>
@endsection
