<div>
    <!-- Life is available only in the present moment. - Thich Nhat Hanh -->
</div>
@extends('layouts.app')
@section('title', 'Choose office')
@section('section', 'Office access')
@section('content')
<div class="page-heading">
    <div>
        <p class="eyebrow">OFFICE PERSONNEL</p>
        <h1>Choose your office</h1>
        <p class="muted">Select the office workspace and verify its password to continue.</p>
    </div>
</div>

<section class="panel office-workspace-panel">
    <div class="office-workspace-heading">
        <span class="quick-icon quick-green"><i data-lucide="building-2"></i></span>
        <div><h2>Office sign-in</h2><p class="muted">Each office has its own protected workspace.</p></div>
    </div>
    @if($offices->isEmpty())
        <div class="notice notice-error"><i data-lucide="triangle-alert"></i><span>No office workspaces are configured. Contact an administrator.</span></div>
    @else
        <form method="POST" action="{{ route('office.select.store') }}" class="office-workspace-form">
            @csrf
            <label class="field" for="office-id">Office
                <select id="office-id" name="office_id" required>
                    <option value="">Choose an office</option>
                    @foreach($offices as $office)
                        <option value="{{ $office->id }}" @selected((string) old('office_id') === (string) $office->id)>{{ $office->workspace_label }}</option>
                    @endforeach
                </select>
                @error('office_id')<small class="field-error">{{ $message }}</small>@enderror
            </label>
            <label class="field" for="office-password">Office password
                <input id="office-password" type="password" name="office_password" required maxlength="255" autocomplete="current-password" placeholder="Enter this office's password">
                @error('office_password')<small class="field-error">{{ $message }}</small>@enderror
            </label>
            <button class="button button-primary" type="submit"><i data-lucide="lock-keyhole"></i>Open office workspace</button>
        </form>
    @endif
</section>
@endsection
