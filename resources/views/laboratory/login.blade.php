@extends('layouts.app')
@section('title', 'Choose laboratory')
@section('section', 'Laboratory access')
@section('content')
<div class="page-heading">
    <div>
        <p class="eyebrow">LABORATORY PERSONNEL</p>
        <h1>Choose your laboratory</h1>
        <p class="muted">Select the laboratory workspace and verify its password to continue.</p>
    </div>
</div>

<section class="panel office-workspace-panel">
    <div class="office-workspace-heading">
        <span class="quick-icon quick-green"><i data-lucide="flask-conical"></i></span>
        <div><h2>Laboratory sign-in</h2><p class="muted">Each laboratory has its own protected workspace.</p></div>
    </div>
    @if($laboratories->isEmpty())
        <div class="notice notice-error"><i data-lucide="triangle-alert"></i><span>No laboratory workspaces are configured. Contact an administrator.</span></div>
    @else
        <form method="POST" action="{{ route('laboratory.login.store') }}" class="office-workspace-form">
            @csrf
            <label class="field" for="laboratory-id">Laboratory
                <select id="laboratory-id" name="laboratory_id" required>
                    <option value="">Choose a laboratory</option>
                    @foreach($laboratories as $laboratory)
                        <option value="{{ $laboratory->id }}" @selected((string) old('laboratory_id') === (string) $laboratory->id)>{{ $laboratory->department->code }} - {{ $laboratory->name }}</option>
                    @endforeach
                </select>
                @error('laboratory_id')<small class="field-error">{{ $message }}</small>@enderror
            </label>
            <label class="field" for="laboratory-password">Laboratory password
                <input id="laboratory-password" type="password" name="password" required maxlength="255" autocomplete="current-password" placeholder="Enter this laboratory's password">
                @error('password')<small class="field-error">{{ $message }}</small>@enderror
            </label>
            <button class="button button-primary" type="submit"><i data-lucide="lock-keyhole"></i>Open laboratory workspace</button>
        </form>
    @endif
</section>
@endsection
