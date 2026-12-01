@extends('layouts.app')
@section('title', 'Visit status')
@section('public-content')
<main class="public-page public-status-page">
    <header class="public-header"><a class="brand" href="{{ route('login') }}"><img class="brand-logo" src="{{ asset('images/chmsu_logo.jpg') }}" alt="CHMSU official logo"><span><strong>GatePass<span>QR</span></strong><small>Campus access</small></span></a><a class="text-link" href="{{ route('visitor.create') }}">New visit request <i data-lucide="arrow-up-right"></i></a></header>
    <section class="status-wrap">
        @if(session('warning'))<div class="notice notice-warning visitor-status-notice" role="status"><i data-lucide="triangle-alert"></i><span>{{ session('warning') }}</span></div>@endif
        <div class="status-copy"><p class="eyebrow">VISITOR REQUEST · {{ $registration->tracking_code }}</p><h1>Visit <em>status</em></h1>
            <span class="status-pill status-{{ $registration->status }}">{{ ucfirst($registration->status) }}</span>
            <dl class="detail-list"><div><dt>Visitor</dt><dd>{{ $registration->name }}</dd></div><div><dt>Visit date</dt><dd>{{ $registration->visit_date->format('d M Y') }}</dd></div><div><dt>Destination</dt><dd>{{ $registration->destinationOffice?->name ?? $registration->destination }}</dd></div><div><dt>Purpose</dt><dd>{{ $registration->purpose }}</dd></div><div><dt>Group size</dt><dd>{{ $registration->party_size }}</dd></div>@if($registration->remarks)<div><dt>Security note</dt><dd>{{ $registration->remarks }}</dd></div>@endif</dl>
            @if($registration->blacklist_flagged)<p class="muted status-note">This request requires additional security screening.</p>@endif
            @if($registration->status === 'pending')<p class="muted status-note">Submitted {{ $registration->created_at->format('d M Y · g:i A') }}</p>@elseif(in_array($registration->status, ['rejected', 'archived'], true))<p class="muted status-note">Decision recorded {{ $registration->reviewed_at?->format('d M Y · g:i A') ?? $registration->updated_at->format('d M Y · g:i A') }}</p>@elseif($registration->status === 'approved' && $registration->gatePass)<p class="muted status-note">Approved {{ $registration->reviewed_at?->format('d M Y · g:i A') }}</p>@endif
        </div>
        @if($registration->status === 'approved' && $registration->gatePass)
            @if($registration->gatePass->status === 'active')
                <aside class="pass-card" data-print-pass><div class="pass-card-top"><span class="pass-kicker">DIGITAL GATE PASS</span><span class="pass-valid"><i data-lucide="{{ $registration->gatePass->expires_at->isPast() ? 'clock-3' : 'circle-check' }}"></i>{{ $registration->gatePass->expires_at->isPast() ? 'Expired' : 'Approved' }}</span></div><div id="gate-pass-qr" class="qr-code" data-qr-token data-token-url="{{ route('visitor.pass-token', ['reference' => $registration->tracking_code]) }}"></div><p data-token-countdown class="qr-countdown"></p><p class="qr-holder">{{ $registration->name }}</p><p class="qr-detail">Destination: {{ $registration->destinationOffice?->name ?? $registration->destination }}</p><p class="qr-detail">Gate: {{ $registration->gatePass->allowedGate?->name ?? $registration->gatePass->allowed_gate ?? 'Any gate' }}</p><p class="qr-detail">Valid {{ $registration->gatePass->valid_from->format('d M Y · g:i A') }} – {{ $registration->gatePass->expires_at->format('d M Y · g:i A') }}</p><p class="qr-detail">Party size: {{ $registration->gatePass->group_size }} · {{ $registration->gatePass->usage->value }} use</p><div class="qr-divider"></div><p class="qr-small">Pass code {{ $registration->gatePass->pass_code ?? substr($registration->gatePass->pass_uuid, 0, 8) }}</p><button class="button button-secondary button-wide print-pass-button" type="button" data-print-page><i data-lucide="printer"></i>Print visitor pass</button></aside>
            @else
                <aside class="pass-card"><div class="pass-card-top"><span class="pass-kicker">DIGITAL GATE PASS</span><span class="status-pill status-{{ $registration->gatePass->status }}">{{ ucfirst($registration->gatePass->status) }}</span></div><p class="qr-holder">{{ $registration->name }}</p><p class="qr-detail">This pass is no longer valid for campus entry.</p><p class="qr-small">Pass code {{ $registration->gatePass->pass_code ?? substr($registration->gatePass->pass_uuid, 0, 8) }}</p></aside>
            @endif
        @endif
    </section>
    <footer class="public-footer"><span>GatePassQR · CHMSU Binalbagan Campus</span><a class="text-link" href="{{ route('visitor.status', ['reference' => $registration->tracking_code]) }}">Refresh status</a></footer>
</main>
@endsection
@push('scripts')
@endpush
