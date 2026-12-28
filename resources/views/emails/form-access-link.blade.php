@extends('emails.layout')

@section('title', 'Accédez à vos formulaires - SNA')
@section('heading', 'Accédez à vos formulaires')

@section('content')
    <p>Bonjour,</p>

    <p>Vous avez demandé un lien pour accéder à vos formulaires soumis sur le site du SNA.</p>

    <p>Ce lien est valable <strong>1 heure</strong> et ne peut être utilisé qu'une seule fois.</p>

    <p class="cta">
        <a href="{{ $accessUrl }}" class="cta-button" style="color: #ffffff;">Accéder à mes formulaires</a>
    </p>

    <p class="text-muted">
        Si le bouton ne fonctionne pas, copiez cette adresse dans votre navigateur :<br>
        <a href="{{ $accessUrl }}" class="link" style="word-break: break-all;">{{ $accessUrl }}</a>
    </p>

    <p>Si vous n'avez pas fait cette demande, ignorez simplement cet email.</p>

    <p>Bien cordialement,<br>Syndicat National des Aidants</p>
@endsection
