@extends('layouts.app')

@section('title', 'Campus Security Login')
@section('public-content')
<main class="auth-page">
    <section class="auth-panel" aria-labelledby="security-login-title">
        <div class="auth-form-wrap">
            <p class="eyebrow auth-kicker">CAMPUS SECURITY</p>
            <h1 id="security-login-title">Security personnel sign in</h1>
            <p class="muted">Step 1 of 2: select the security guard currently on duty.</p>
            @if(session('status'))
                <div class="notice notice-success" role="status">{{ session('status') }}</div>
            @endif
            @if($errors->any())
                <div class="notice notice-error" role="alert">{{ $errors->first() }}</div>
            @endif
            <form method="POST" action="{{ route('security.login.select') }}" class="stack-form">
                @csrf
                <label for="security_user_id">Security guard name</label>
                <select id="security_user_id" name="security_user_id" required>
                    <option value="">Select your name</option>
                    @foreach($personnel as $guard)
                        <option value="{{ $guard->id }}" @selected((string) old('security_user_id') === (string) $guard->id)>{{ $guard->name }}</option>
                    @endforeach
                </select>
                @error('security_user_id')<small class="field-error">{{ $message }}</small>@enderror
                <button class="button button-primary button-wide" type="submit">Continue</button>
            </form>
            <p class="auth-footnote"><a href="{{ route('login') }}">Return to campus account login</a></p>
        </div>
    </section>
</main>
@endsection
