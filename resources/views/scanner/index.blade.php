@extends('layouts.app')
@section('title', 'Scan access')
@section('section', 'Scan access')
@section('content')
@php
    $scanZone = match (auth()->user()->role) {
        'laboratory' => 'laboratory',
        'office' => 'office',
        default => 'campus',
    };
    $scanLocation = match ($scanZone) {
        'laboratory' => $laboratories->first()?->name ?? 'Laboratory',
        'office' => $offices->first()?->name ?? 'Office',
        default => $gates->first()?->name ?? 'Main Gate',
    };
@endphp
<div class="page-heading"><div><p class="eyebrow">{{ strtoupper(auth()->user()->role) }} TERMINAL</p><h1>Verify access</h1><p class="muted">Scan campus member or visitor QR codes for campus, laboratory, and office access.</p></div></div>
<div class="scanner-layout">
    <section
        class="scanner-panel"
        data-scanner
        data-zone="{{ $scanZone }}"
        data-manual-url="{{ route('api.gate-transactions.manual') }}"
        @if($scanZone === 'laboratory') data-zone-log-url="{{ route('api.laboratory.access-logs') }}" @endif
        @if($scanZone === 'office') data-zone-log-url="{{ route('api.office.access-logs') }}" data-walk-in-url="{{ route('api.office.walk-ins') }}" @endif
        @if($scanZone === 'campus') data-gate-alerts-url="{{ route('api.gate-alerts.index') }}" @endif
    >
        <div class="scanner-panel-head">
            <span class="scanner-live"><span class="live-dot"></span>TERMINAL READY</span>
            @if($scanZone === 'campus')
                <label class="gate-select-label" for="gate-select"><i data-lucide="map-pin"></i>Gate
                    <select id="gate-select" data-gate-select required>
                        @foreach($gates as $gate)
                            <option value="{{ $gate->id }}" @selected($loop->first)>{{ $gate->name }}</option>
                        @endforeach
                    </select>
                </label>
            @else
                <span class="scanner-location-label"><i data-lucide="map-pin"></i>{{ ucfirst(auth()->user()->role) }} terminal</span>
            @endif
        </div>
        <div class="scanner-offline-status" data-scanner-status role="status">Connecting to GatePassQR…</div>
        @if($scanZone === 'campus')
            <div class="guard-alerts" data-guard-alerts role="status" aria-live="polite" hidden></div>
        @endif
        <div id="qr-reader" class="camera-frame">
            <div class="camera-placeholder">
                <span><i data-lucide="scan-qr-code"></i></span>
                <strong>Camera scanner</strong>
                <small>Start the camera to scan a QR credential.</small>
                <button class="button button-primary" type="button" data-camera-start><i data-lucide="camera"></i>Start camera</button>
            </div>
        </div>
        <div class="scanner-manual">
            <span>OR ENTER TOKEN MANUALLY</span>
            <form id="scan-form" class="manual-form">
                <input type="hidden" name="zone" value="{{ $scanZone }}">
                <label class="sr-only" for="location">{{ $scanZone === 'office' ? 'Office' : 'Gate or room' }}</label>
                @if($scanZone === 'laboratory')
                    <label class="sr-only" for="laboratory-select">Laboratory</label>
                    <select id="laboratory-select" name="laboratoryId" data-laboratory-select required>
                        @foreach($laboratories as $laboratory)
                            <option value="{{ $laboratory->id }}" data-name="{{ $laboratory->name }}" @selected($loop->first)>{{ $laboratory->name }}{{ $laboratory->room ? ' · '.$laboratory->room : '' }}</option>
                        @endforeach
                    </select>
                    <input type="hidden" name="location" value="{{ $scanLocation }}">
                @elseif($scanZone === 'office')
                    <label class="sr-only" for="office-select">Office</label>
                    <select id="office-select" name="officeId" data-office-select required>
                        @foreach($offices as $office)
                            <option value="{{ $office->id }}" data-name="{{ $office->name }}" @selected($loop->first)>{{ $office->name }}{{ $office->room ? ' · '.$office->room : '' }}</option>
                        @endforeach
                    </select>
                    <input type="hidden" name="location" value="{{ $scanLocation }}">
                @else
                    <input id="location" name="location" value="{{ $scanLocation }}" placeholder="Gate or room" required maxlength="120">
                @endif
                <label class="sr-only" for="token">QR token</label>
                <input id="token" name="token" placeholder="Paste QR payload" required maxlength="4096" autocomplete="off">
                <button class="button button-primary" type="submit" aria-label="Verify token"><i data-lucide="arrow-right"></i></button>
            </form>
            @if($scanZone === 'laboratory')
                <fieldset class="scan-checklist">
                    <legend>Confirm safety equipment before entry</legend>
                    @foreach($safetyChecklist as $key => $label)
                        <label class="check-row"><input type="checkbox" name="safety_checklist[]" value="{{ $key }}" form="scan-form">{{ $label }}</label>
                    @endforeach
                </fieldset>
            @endif
            @if($scanZone === 'office')
                <label class="after-hours-reason">After-hours staff entry reason
                    <input type="text" name="after_hours_reason" form="scan-form" maxlength="1000" placeholder="Required outside office hours for staff">
                </label>
                <form class="walk-in-form" data-walk-in-form>
                    <strong>Approve office walk-in</strong>
                    <label>Visitor name<input name="name" required maxlength="255"></label>
                    <label>Contact number<input name="contact_number" required maxlength="40"></label>
                    <label>ID type<input name="id_type" required maxlength="80"></label>
                    <label>ID number<input name="id_number" required maxlength="120"></label>
                    <label>Visit purpose<input name="purpose" required maxlength="255"></label>
                    <input type="hidden" name="office_id" value="{{ $offices->first()?->id }}">
                    <button class="button button-secondary" type="submit">Approve and log walk-in</button>
                </form>
            @endif
            @if($scanZone === 'campus')
                <details class="supervisor-override">
                    <summary>After-hours supervisor override</summary>
                    <div class="supervisor-fields">
                        <label>Supervisor email<input type="email" name="supervisor_email" form="scan-form" autocomplete="username"></label>
                        <label>Supervisor password<input type="password" name="supervisor_password" form="scan-form" autocomplete="current-password"></label>
                        <label class="field-wide">Reason<input type="text" name="override_reason" form="scan-form" minlength="8" maxlength="1000"></label>
                        <label class="check-row field-wide"><input type="checkbox" name="manual_override" form="scan-form" value="1">Confirm a manual visitor-pass override</label>
                    </div>
                    <small>A different active ADMIN or SECURITY user must reauthenticate. Manual overrides are audited.</small>
                </details>
                <form class="manual-id-form" data-manual-id-form>
                    <div><strong>Scanner hardware unavailable?</strong><small>Record an institutional ID manually; the reason is required and audited.</small></div>
                    <label class="sr-only" for="manual-institutional-id">Institutional ID</label>
                    <input id="manual-institutional-id" name="institutionalId" required maxlength="100" placeholder="Institutional ID">
                    <label class="sr-only" for="manual-reason">Manual log reason</label>
                    <input id="manual-reason" name="reason" required minlength="8" maxlength="500" placeholder="Reason for manual log">
                    <button class="button button-secondary" type="submit"><i data-lucide="keyboard"></i>Manual scan</button>
                </form>
            @endif
        </div>
    </section>
    <aside class="scan-result-panel">
        <div class="result-empty" id="scan-result" role="status" aria-live="assertive" aria-atomic="true">
            <span class="result-icon"><i data-lucide="scan-line"></i></span>
            <p class="eyebrow">AWAITING CREDENTIAL</p>
            <h2>Ready to verify</h2>
            <p class="muted">A result will appear here after each scan.</p>
        </div>
        <div class="result-log"><div><span class="live-dot"></span>TERMINAL</div><strong data-scanner-time>{{ now()->format('g:i A') }}</strong></div>
    </aside>
</div>
@if(in_array($scanZone, ['laboratory', 'office'], true))
    <section class="panel zone-access-log" data-zone-access-log data-zone="{{ $scanZone }}">
        <div class="panel-heading">
            <div><p class="eyebrow">{{ strtoupper($scanZone) }} ACCESS</p><h2>Live access log</h2></div>
            <span class="dashboard-update" data-zone-log-status>Waiting for first update</span>
        </div>
        <div class="zone-log-alerts" data-zone-log-alerts aria-live="polite"></div>
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr><th>PERSON</th><th>ROOM / OFFICE</th><th>DIRECTION</th><th>RESULT</th><th>TIME</th></tr></thead>
                <tbody data-zone-log-rows><tr><td colspan="5"><div class="empty-state">Loading latest access activity…</div></td></tr></tbody>
            </table>
        </div>
    </section>
@endif
@endsection
