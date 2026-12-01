<div>
    <!-- Act only according to that maxim whereby you can, at the same time, will that it should become a universal law. - Immanuel Kant -->
</div>
@extends('layouts.app')
@section('title', 'Change office password')
@section('section', 'Office security')
@section('content')
<div class="page-heading"><div><p class="eyebrow">OFFICE SECURITY</p><h1>Change password</h1><p class="muted">Update the additional password protecting {{ $officeName }}.</p></div></div>
<section class="panel office-workspace-panel">
    <form method="POST" action="{{ route('office.password.update') }}" class="office-workspace-form">
        @csrf
        @method('PUT')
        <label class="field" for="current-password">Current office password<input id="current-password" type="password" name="current_password" required autocomplete="current-password">@error('current_password')<small class="field-error">{{ $message }}</small>@enderror</label>
        <label class="field" for="new-password">New password<input id="new-password" type="password" name="password" required minlength="12" autocomplete="new-password">@error('password')<small class="field-error">{{ $message }}</small>@enderror</label>
        <label class="field" for="confirm-password">Confirm new password<input id="confirm-password" type="password" name="password_confirmation" required minlength="12" autocomplete="new-password"></label>
        <button class="button button-primary" type="submit"><i data-lucide="key-round"></i>Update office password</button>
    </form>
</section>
@endsection
