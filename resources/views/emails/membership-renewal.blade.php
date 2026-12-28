@extends('emails.layout')

@section('title', "Renouvellement de votre adhésion {$year} - SNA")
@section('heading', "Votre adhésion {$year}")

@section('styles')
        .price {
            width: 100%;
            border-collapse: collapse;
            margin: 24px 0;
            background-color: #f9f9f9;
        }
        .price td {
            padding: 10px 16px;
        }
        .price .amount {
            text-align: right;
            white-space: nowrap;
        }
        .price .total td {
            border-top: 1px solid #d0d0d0;
            font-size: 18px;
            font-weight: 600;
        }
@endsection

@section('content')
    <p>Bonjour {{ $prenom }},</p>

    @if ($isRequested)
        <p>
            Vous avez demandé votre lien personnel pour renouveler votre adhésion au Syndicat National des
            Aidants pour {{ $year }}. Le voici : cela ne prend que quelques minutes.
        </p>
        <p>Si vous n'avez pas fait cette demande, ignorez simplement cet email.</p>
    @elseif ($isReminder)
        <p>
            Nous vous avons écrit récemment au sujet de votre adhésion au Syndicat National des Aidants.
            Sauf erreur de notre part, vous ne l'avez pas encore renouvelée pour {{ $year }}.
        </p>
        <p>Il est encore temps de le faire, et cela ne prend que quelques minutes.</p>
    @else
        <p>
            Merci d'avoir rejoint le Syndicat National des Aidants. Chaque adhésion compte pour faire
            entendre la voix des aidants.
        </p>
        <p>
            L'adhésion au SNA est valable pour une année civile. Pour rester membre en {{ $year }}, nous vous
            invitons à renouveler la vôtre. Cela ne prend que quelques minutes.
        </p>
    @endif

    <p>
        Vos réponses précédentes sont déjà remplies : il vous suffit de les vérifier, de corriger ce qui a
        changé, puis de {{ $isFree ? 'valider votre renouvellement' : 'régler votre cotisation' }}.
    </p>

    <table class="price" role="presentation">
        <tr>
            <td>Cotisation {{ $year }}</td>
            <td class="amount">{{ $fee }}</td>
        </tr>
        @if ($couponCode)
            <tr>
                <td>Réduction renouvellement (code <strong>{{ $couponCode }}</strong>)</td>
                <td class="amount">−{{ $discount }}</td>
            </tr>
            <tr class="total">
                <td>À régler</td>
                <td class="amount">{{ $total }}</td>
            </tr>
        @endif
    </table>

    @if ($couponCode)
        <p>
            @if ($couponCode === $prefilledCode)
                La réduction est appliquée automatiquement, vous n'avez rien à saisir.
            @else
                Pour en profiter, saisissez le code <strong>{{ $couponCode }}</strong> dans le champ
                «&nbsp;Code coupon&nbsp;» de la page de renouvellement{{ $prefilledCode ? ', à la place de celui qui y figure déjà' : '' }}.
            @endif
            @if ($couponLastDay)
                Elle est valable jusqu'au <strong>{{ $couponLastDay }}</strong> inclus.
            @endif
        </p>
    @endif

    <p class="cta">
        <a href="{{ $renewalUrl }}" class="cta-button" style="color: #ffffff;">Renouveler mon adhésion</a>
    </p>

    <p>Si vous le souhaitez, vous pourrez aussi ajouter un don pour soutenir nos actions.</p>

    <p class="text-muted">
        <strong>Ce lien est personnel.</strong> Il donne accès à vos réponses : merci de ne pas transférer
        cet email. Si le bouton ne fonctionne pas, copiez cette adresse dans votre navigateur :<br>
        <a href="{{ $renewalUrl }}" class="link" style="word-break: break-all;">{{ $renewalUrl }}</a>
    </p>

    <p>
        Une question ? Écrivez-nous depuis notre
        <a href="{{ url('/formulaire/contact') }}" class="link">formulaire de contact</a>.
    </p>

    <p>Bien cordialement,<br>Syndicat National des Aidants</p>
@endsection
