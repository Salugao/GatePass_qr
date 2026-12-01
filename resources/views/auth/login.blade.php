@extends('layouts.app')

@section('title', 'Sign in')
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
            <p class="auth-location"><i data-lucide="map-pin" aria-hidden="true"></i><span>CAMPUS ACCESS</span><b>BINALBAGAN</b></p>
            <h1 id="auth-hero-title">One scan.<br><span>Clear passage.</span></h1>
            <p>Campus access and visitor management,<br class="auth-copy-break"> brought into one secure view.</p>
        </div>
        <div class="auth-visual-foot"><span><i data-lucide="shield-check" aria-hidden="true"></i> CHMSU</span><span>Binalbagan Campus</span><em>A Premier University in the Heart of Negros</em></div>
    </section>
    <section class="auth-panel" aria-labelledby="auth-title">
        <div class="auth-form-wrap">
            <p class="eyebrow auth-kicker">OPERATOR ACCESS</p>
            <h2 id="auth-title">Welcome back</h2>
            <p class="muted">Sign in with your campus account.</p>
            @if($errors->any())
                <div class="notice notice-error auth-error" role="alert"><i data-lucide="triangle-alert" aria-hidden="true"></i><span>{{ $errors->first() }}</span></div>
            @endif
            <form method="POST" action="{{ route('login.store') }}" class="stack-form">
                @csrf
                <label for="login">Email or ID number</label>
                <div class="auth-input-wrap"><i data-lucide="mail" aria-hidden="true"></i><input id="login" name="login" value="{{ old('login') }}" placeholder="Enter email or ID number" autocomplete="username" required></div>
                <label for="password">Password</label>
                <div class="auth-input-wrap"><i data-lucide="lock-keyhole" aria-hidden="true"></i><input class="auth-password-input" id="password" name="password" type="password" placeholder="Enter your password" autocomplete="current-password" required><button class="auth-password-toggle" type="button" data-password-toggle aria-label="Show password" aria-pressed="false"><i data-lucide="eye-off" aria-hidden="true"></i></button></div>
                <button class="button button-primary button-wide" type="submit">Sign in <i data-lucide="arrow-right" aria-hidden="true"></i></button>
            </form>
            <div class="auth-separator"><span>GUEST ACCESS</span></div>
            <a class="button button-secondary button-wide" href="{{ route('visitor.create') }}"><i data-lucide="user-round-plus" aria-hidden="true"></i>Register a campus visit</a>
            <p class="auth-footnote"><a href="{{ route('security.login') }}">Campus Security sign in</a></p>
            <p class="auth-footnote"><i data-lucide="lock-keyhole" aria-hidden="true"></i>Access is limited to authorized campus accounts.</p>
        </div>
    </section>
</main>
@endsection
