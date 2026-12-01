@extends('layouts.app')

@section('title', 'Reset password')
@section('public-content')
<main class="auth-page">
    <img class="auth-campus-photo" src="{{ asset('images/chmsu_campus.jpg') }}" alt="" aria-hidden="true">
    <section class="auth-visual" aria-labelledby="auth-hero-title">
        <div class="auth-visual-top">
            <img class="auth-logo" src="{{ asset('images/chmsu_logo.jpg') }}" alt="Carlos Hilado Memorial State University seal">
            <span class="auth-school-divider" aria-hidden="true"></span>
            <span class="auth-school-copy"><strong>CARLOS HILADO MEMORIAL<br>STATE UNIVERSITY</strong><small>Negros Occidental, Philippines</small></span>
        </div>
        <div class="auth-visual-copy">
            <p class="auth-location"><i data-lucide="shield-check" aria-hidden="true"></i><span>ACCOUNT SECURITY</span><b>GATEPASSQR</b></p>
            <h1 id="auth-hero-title">Reset your<br><span>password.</span></h1>
            <p>Choose a new password to regain secure access to your campus account.</p>
        </div>
        <div class="auth-visual-foot"><span><i data-lucide="lock-keyhole" aria-hidden="true"></i> SECURE ACCESS</span><span>Binalbagan Campus</span><em>GatePassQR</em></div>
    </section>
    <section class="auth-panel" aria-labelledby="reset-title">
        <div class="auth-form-wrap">
            <p class="eyebrow auth-kicker">ACCOUNT RECOVERY</p>
            <h2 id="reset-title">Set a new password</h2>
            <p class="muted">Use at least 12 characters. This reset link can only be used once.</p>
            @if($errors->any())
                <div class="notice notice-error auth-error" role="alert"><i data-lucide="triangle-alert" aria-hidden="true"></i><span>{{ $errors->first() }}</span></div>
            @endif
            <form method="POST" action="{{ route('password.reset.store') }}" class="stack-form">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <label for="email">Email</label>
                <div class="auth-input-wrap"><i data-lucide="mail" aria-hidden="true"></i><input id="email" name="email" type="email" value="{{ old('email', $email) }}" autocomplete="username" required></div>
                <label for="password">New password</label>
                <div class="auth-input-wrap"><i data-lucide="lock-keyhole" aria-hidden="true"></i><input id="password" name="password" type="password" minlength="12" autocomplete="new-password" required></div>
                <label for="password_confirmation">Confirm new password</label>
                <div class="auth-input-wrap"><i data-lucide="lock-keyhole" aria-hidden="true"></i><input id="password_confirmation" name="password_confirmation" type="password" minlength="12" autocomplete="new-password" required></div>
                <button class="button button-primary button-wide" type="submit">Reset password <i data-lucide="arrow-right" aria-hidden="true"></i></button>
            </form>
            <p class="auth-footnote"><a href="{{ route('login') }}">Return to sign in</a></p>
        </div>
    </section>
</main>
@endsection
