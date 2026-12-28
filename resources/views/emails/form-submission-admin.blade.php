@extends('emails.layout')

@section('title', 'Nouvelle soumission de formulaire SNA')
@section('heading', 'Nouvelle soumission de formulaire')

@section('styles')
        .detail-row {
            display: flex;
            margin-bottom: 12px;
            align-items: flex-start;
        }
        .detail-row:last-child {
            margin-bottom: 0;
        }
        .detail-label {
            font-weight: 600;
            color: #1c6b6b;
            min-width: 140px;
        }
        .detail-value {
            flex: 1;
            word-break: break-all;
        }
@endsection

@section('content')
    <h2>Détails de la soumission</h2>
    <p>Une nouvelle soumission de formulaire a été reçue sur le site du SNA.</p>

    <div class="info-section">
        <div class="detail-row">
            <span class="detail-label">Type :</span>
            <span class="detail-value">{{ $formTypeLabel }}</span>
        </div>
        <div class="detail-row">
            <span class="detail-label">Email :</span>
            <span class="detail-value">{{ $submitterEmail }}</span>
        </div>
        <div class="detail-row">
            <span class="detail-label">Date :</span>
            <span class="detail-value">{{ $submissionDate }}</span>
        </div>
        @if (! empty($paymentInfo))
            <div class="detail-row">
                <span class="detail-label">Paiement :</span>
                <span class="detail-value">{{ $paymentInfo['amountEuros'] }} {{ $paymentInfo['currency'] }} ({{ $paymentInfo['statusLabel'] }})</span>
            </div>
            <div class="detail-row">
                <span class="detail-label">Référence :</span>
                <span class="detail-value">{{ $paymentInfo['merchantReference'] }}</span>
            </div>
            @if (! empty($paymentInfo['transactionId']))
                <div class="detail-row">
                    <span class="detail-label">Transaction :</span>
                    <span class="detail-value">{{ $paymentInfo['transactionId'] }}</span>
                </div>
            @endif
        @endif
    </div>

    <p>
        <a href="{{ $adminUrl }}" class="cta-button" style="color: #ffffff;">Voir la soumission</a>
    </p>

    <p class="text-muted">
        Ce lien vous permet d'accéder directement à la soumission dans l'espace d'administration SNA.
    </p>
@endsection
