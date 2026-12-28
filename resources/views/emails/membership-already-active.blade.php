@extends('emails.layout')

@section('title', "Votre adhésion {$year} est active - SNA")
@section('heading', "Votre adhésion {$year}")

@section('content')
    <p>Bonjour {{ $prenom }},</p>

    <p>Vous avez demandé un lien pour renouveler votre adhésion au Syndicat National des Aidants.</p>

    <div class="success-box">
        <strong>✓ Bonne nouvelle : votre adhésion {{ $year }} est déjà active.</strong>
        <p style="margin: 8px 0 0 0;">Vous n'avez rien d'autre à faire, merci de votre soutien&nbsp;!</p>
    </div>

    <p>Si vous n'avez pas fait cette demande, ignorez simplement cet email.</p>

    <p>Bien cordialement,<br>Syndicat National des Aidants</p>
@endsection
