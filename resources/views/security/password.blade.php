@extends('layouts.app')

@section('title', 'Campus Security Password')
@section('public-content')
<main class="auth-page">
    <section class="auth-panel" aria-labelledby="security-password-title">
        <div class="auth-form-wrap">
            <p class="eyebrow auth-kicker">CAMPUS SECURITY</p>
            <h1 id="security-password-title">Welcome, {{ $user->name }}</h1>
            <p class="muted">Step 2 of 2: enter the password for your selected account.</p>
            @if($errors->any())
                <div class="notice notice-error" role="alert">{{ $errors->first() }}</div>
            @endif
            <form method="POST" action="{{ route('security.login.store') }}" class="stack-form">
                @csrf
                <label for="password">Password</label>
                <div class="auth-input-wrap"><i data-lucide="lock-keyhole" aria-hidden="true"></i><input class="auth-password-input" id="password" name="password" type="password" autocomplete="current-password" required><button class="auth-password-toggle" type="button" data-password-toggle aria-label="Show password" aria-pressed="false"><i data-lucide="eye-off" aria-hidden="true"></i></button></div>
                <button class="button button-primary button-wide" type="submit">Sign in</button>
            </form>
            <p class="auth-footnote"><a href="{{ route('security.login') }}">Choose a different guard</a></p>
        </div>
    </section>
</main>
@endsection
