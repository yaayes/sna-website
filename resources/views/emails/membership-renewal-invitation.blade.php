@extends('emails.layout')

@section('title', "Renouvellement de votre adhésion {$year} - SNA")
@section('heading', "Votre adhésion {$year}")

@section('content')
    <p>Bonjour {{ $prenom }},</p>

    <p>
        Au nom du Syndicat National des Aidants et en mon nom personnel, je vous adresse mes meilleurs vœux
        pour {{ $year }}.
    </p>

    <p>Merci d'avoir cru en nous dès notre première année d'existence&nbsp;!</p>

    <p>
        En seulement douze mois, notre mobilisation a dépassé toutes nos attentes. Ensemble, nous avons
        installé le SNA dans le paysage institutionnel et politique national et démontré que les aidants
        constituent une véritable force collective.
    </p>

    <p>
        Découvrez en pièce jointe notre magazine annuel {{ $year - 1 }}, qui témoigne de l'ampleur du chemin
        parcouru ensemble.
    </p>

    <p>
        Votre adhésion en {{ $year }} est essentielle. Elle renforce notre représentativité, notre
        indépendance et notre capacité à transformer nos revendications en droits effectifs.
    </p>

    <p>Ne nous arrêtons pas en si bon chemin&nbsp;!</p>

    <p class="cta">
        <a href="{{ $renewalUrl }}" class="cta-button" style="color: #ffffff;">JE RENOUVELLE MON ADHÉSION POUR {{ $year }}</a>
    </p>

    <p class="text-muted">
        Si le bouton ne fonctionne pas, copiez cette adresse dans votre navigateur&nbsp;:<br>
        <a href="{{ $renewalUrl }}" class="link" style="word-break: break-all;">{{ $renewalUrl }}</a>
    </p>

    <p>Quelques clics suffisent&nbsp;: vos informations sont déjà préremplies.</p>

    @if ($couponCode)
        <div class="success-box">
            Pour vous remercier de votre fidélité, votre adhésion {{ $year }} est à
            <strong>{{ $total }} au lieu de {{ $fee }}</strong> avec le code exclusif <strong>{{ $couponCode }}</strong>.
            @if ($couponCode === $prefilledCode)
                Il est appliqué automatiquement, vous n'avez rien à saisir.
            @else
                Saisissez-le dans le champ «&nbsp;Code coupon&nbsp;» de la page de renouvellement{{ $prefilledCode ? ', à la place de celui qui y figure déjà' : '' }}.
            @endif
            @if ($couponLastDay)
                Il est valable jusqu'au <strong>{{ $couponLastDay }}</strong> inclus.
            @endif
        </div>
    @endif

    <p>
        En {{ $year - 1 }}, vous nous avez permis d'exister. En {{ $year }}, permettez-nous de peser encore
        davantage.
    </p>

    <p>Très belle année {{ $year }} et excellente lecture&nbsp;!</p>

    <p><strong>Sonia JABRI</strong><br>Fondatrice et Présidente du Syndicat National des Aidants</p>

    <p class="text-muted">
        Votre lien de renouvellement est personnel. Merci de ne pas transférer ce courriel.
    </p>
@endsection
