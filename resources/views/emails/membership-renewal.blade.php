<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Renouvellement de votre adhésion {{ $year }} - SNA</title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            line-height: 1.6;
            color: #333;
            background-color: #f5f5f5;
            margin: 0;
            padding: 0;
        }
        .container {
            max-width: 600px;
            margin: 0 auto;
            background-color: #ffffff;
            border-radius: 8px;
            overflow: hidden;
        }
        .header {
            background-color: #0052a3;
            background: linear-gradient(135deg, #0066cc 0%, #0052a3 100%);
            color: #ffffff;
            padding: 24px;
            text-align: center;
        }
        .logo {
            max-height: 60px;
            margin-bottom: 16px;
        }
        .header h1 {
            margin: 0;
            font-size: 24px;
            font-weight: 600;
        }
        .content {
            padding: 32px;
        }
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
        .cta {
            text-align: center;
            margin: 28px 0;
        }
        .cta-button {
            display: inline-block;
            background-color: #0066cc;
            color: #ffffff;
            padding: 14px 32px;
            text-decoration: none;
            border-radius: 4px;
            font-weight: 600;
        }
        .text-muted {
            color: #666;
            font-size: 14px;
        }
        .link {
            color: #0066cc;
            word-break: break-all;
        }
        .footer {
            background-color: #f5f5f5;
            padding: 24px;
            text-align: center;
            font-size: 12px;
            color: #666;
            border-top: 1px solid #e0e0e0;
        }
        .footer p {
            margin: 0 0 8px 0;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <img src="{{ asset('favicon-96x96.png') }}" alt="SNA" class="logo">
            <h1>Votre adhésion {{ $year }}</h1>
        </div>

        <div class="content">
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
                changé, puis de régler votre cotisation.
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
                        « Code coupon » de la page de renouvellement{{ $prefilledCode ? ', à la place de celui qui y figure déjà' : '' }}.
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
                <a href="{{ $renewalUrl }}" class="link">{{ $renewalUrl }}</a>
            </p>

            <p>
                Une question ? Écrivez-nous depuis notre
                <a href="{{ url('/formulaire/contact') }}" style="color: #0066cc;">formulaire de contact</a>.
            </p>

            <p>À très bientôt,<br>L'équipe du Syndicat National des Aidants</p>
        </div>

        <div class="footer">
            <p><strong>Syndicat National des Aidants (SNA)</strong></p>
            <p>{{ config('app.url') }}</p>
        </div>
    </div>
</body>
</html>
