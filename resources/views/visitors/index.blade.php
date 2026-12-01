@extends('layouts.app')
@section('title', 'Visitor requests')
@section('section', 'Visitor requests')
@section('content')
<div class="page-heading heading-with-action"><div><p class="eyebrow">GATE & VISITOR MANAGEMENT</p><h1>{{ auth()->user()->role === 'office' ? 'Host approvals' : 'Visitor requests' }}</h1><p class="muted">Review visit details, route host approvals, and manage issued passes.</p></div><a class="button button-secondary" href="{{ route('visitor.create') }}" target="_blank"><i data-lucide="external-link"></i>Open guest form</a></div>
<div class="filter-bar"><div class="filter-tabs"><a class="{{ request('status') ? '' : 'selected' }}" href="{{ route('visitors.index') }}">All requests</a>@foreach(['pending', 'approved', 'ongoing_processing', 'on_process', 'done', 'completed', 'rejected', 'archived'] as $status)<a class="{{ request('status') === $status ? 'selected' : '' }}" href="{{ route('visitors.index', ['status' => $status]) }}">{{ strtoupper(str_replace('_', ' / ', $status)) }}</a>@endforeach</div><span class="result-count">{{ $registrations->total() }} records</span></div>
<section class="request-list">
    @forelse($registrations as $registration)
        <article class="request-row">
            <div class="request-main"><span class="avatar">{{ mb_substr($registration->name, 0, 1) }}</span><div><div class="request-name-row"><h2>{{ $registration->name }}</h2><span class="status-pill status-{{ $registration->status }}">{{ ucfirst($registration->status) }}</span></div><p>{{ $registration->purpose }}</p><div class="request-meta"><span><i data-lucide="map-pin"></i>{{ $registration->destination }}</span><span><i data-lucide="calendar-days"></i>{{ $registration->visit_date->format('d M Y') }}</span><span><i data-lucide="users-round"></i>{{ $registration->party_size }} visitor{{ $registration->party_size === 1 ? '' : 's' }}</span><span><i data-lucide="clock-3"></i>Submitted {{ $registration->created_at->diffForHumans() }}</span></div></div></div>
            @if($registration->blacklist_flagged)
                <div class="notice notice-error visitor-risk-alert" role="alert"><i data-lucide="shield-alert"></i><span>Active blacklist match. Review carefully and do not issue access without resolving the alert.</span></div>
            @endif
            <details class="request-details"><summary>Review details <i data-lucide="chevron-down"></i></summary><div class="request-detail-grid"><div><small>CONTACT</small><strong>{{ $registration->contact_number }}</strong></div><div><small>{{ strtoupper($registration->id_type) }} ID</small><strong>{{ $registration->id_number }}</strong></div><div><small>REFERENCE</small><strong>{{ $registration->tracking_code }}</strong></div><div><small>DESTINATION OFFICE</small><strong>{{ $registration->destinationOffice?->name ?? $registration->destination }}</strong></div><div><small>REVIEWED BY</small><strong>{{ $registration->reviewer?->name ?? 'Not reviewed' }}</strong></div><div><small>HOST</small><strong>{{ $registration->host?->name ?? 'Not assigned' }}</strong></div><div><small>GATE STATUS</small><strong>{{ strtoupper($registration->gate_status ?? 'pending') }}</strong></div><div><small>OFFICE STATUS</small><strong>{{ strtoupper(str_replace('_', ' ', $registration->office_status ?? 'pending')) }}</strong></div><div><small>OFFICE ARRIVAL</small><strong>{{ $registration->office_arrived_at?->format('d M Y, g:i A') ?? 'Not confirmed' }}</strong></div><div><small>OFFICE COMPLETED</small><strong>{{ $registration->office_completed_at?->format('d M Y, g:i A') ?? 'Not completed' }}</strong></div></div>
                @if($registration->status === 'pending' && $registration->created_at->gte(now()->subHours(2)))
                    @if(auth()->user()->role === 'office')
                        <form method="POST" action="{{ route('visitors.host-decision', $registration) }}" class="decision-form">@csrf
                            <label class="field">Allowed gate <select name="allowed_gate_id" required><option value="">Select gate</option>@foreach($gates as $gate)<option value="{{ $gate->id }}">{{ $gate->name }}</option>@endforeach</select></label>
                            <label class="field">Remarks<textarea name="remarks" rows="2" maxlength="1000" placeholder="Required for rejection"></textarea></label>
                            <div class="decision-actions"><button class="button button-danger" name="decision" value="rejected" type="submit"><i data-lucide="x"></i>Reject</button><button class="button button-primary" name="decision" value="approved" type="submit"><i data-lucide="check"></i>Approve & issue pass</button></div>
                        </form>
                    @elseif($registration->host_user_id)
                        <p class="muted expiry-note">Awaiting approval from {{ $registration->host?->name ?? 'the selected office host' }}.</p>
                    @else
                        <form method="POST" action="{{ route('visitors.decision', $registration) }}" class="decision-form">@csrf
                            <label class="field">Allowed gate <select name="allowed_gate_id"><option value="">Select gate</option>@foreach($gates as $gate)<option value="{{ $gate->id }}">{{ $gate->name }}</option>@endforeach</select></label>
                            <label class="field">Pass usage <select name="usage"><option value="single">Single visit</option><option value="multi">Multiple visits</option></select></label>
                            @if(auth()->user()->role === 'security')
                                <label class="check-row"><input type="checkbox" name="extended_validity" value="1">Extend pass for a multi-day visit</label>
                                <label class="field">Extended through date<input type="date" name="extended_until" min="{{ $registration->visit_date->copy()->addDay()->toDateString() }}" max="{{ $registration->visit_date->copy()->addDays((int) config('visitor_pass.maximum_extension_days'))->toDateString() }}"></label>
                                <label class="field">Extension reason<input type="text" name="validity_reason" minlength="8" maxlength="1000" placeholder="Required for multi-day access"></label>
                            @endif
                            <label class="field">Remarks<textarea name="remarks" rows="2" maxlength="1000" placeholder="Required for rejection"></textarea></label>
                            <div class="decision-actions"><button class="button button-danger" name="decision" value="rejected" type="submit"><i data-lucide="x"></i>Reject</button><button class="button button-primary" name="decision" value="approved" type="submit"><i data-lucide="check"></i>Approve & issue pass</button></div>
                        </form>
                        @if($hosts->isNotEmpty())
                            <form method="POST" action="{{ route('visitors.escalate', $registration) }}" class="decision-form host-escalation-form">@csrf
                                <label class="field">Escalate to destination office host<select name="host_user_id" required><option value="">Select host</option>@foreach($hosts as $host)<option value="{{ $host->id }}">{{ $host->name }}</option>@endforeach</select></label>
                                <button class="button button-secondary" type="submit"><i data-lucide="forward"></i>Request host approval</button>
                            </form>
                        @endif
                    @endif
                @elseif($registration->status === 'pending')
                    <p class="muted expiry-note">This request will be archived after the two-hour review window.</p>
                @elseif($registration->gatePass)
                    <div class="visitor-pass-summary">
                        <p><strong>Pass {{ $registration->gatePass->pass_code ?? substr($registration->gatePass->pass_uuid, 0, 8) }}</strong> · {{ $registration->gatePass->allowedGate?->name ?? $registration->gatePass->allowed_gate ?? 'Any gate' }} · {{ $registration->gatePass->valid_from->format('d M g:i A') }}–{{ $registration->gatePass->expires_at->format('d M g:i A') }}</p>
                        <p>Delivery: {{ ucfirst($registration->gatePass->delivery_status) }} · {{ $registration->gatePass->group_size }} visitor{{ $registration->gatePass->group_size === 1 ? '' : 's' }} · {{ $registration->gatePass->usage->value }} use</p>
                        <a class="button button-secondary button-small" href="{{ route('visitor.status', ['reference' => $registration->tracking_code]) }}" target="_blank"><i data-lucide="printer"></i>View / print slip</a>
                        @if(in_array(auth()->user()->role, ['administrator', 'security'], true) && $registration->gatePass->status === 'active' && ! $registration->gatePass->entered_at)
                            <form method="POST" action="{{ route('visitors.passes.cancel', $registration->gatePass) }}" class="cancel-pass-form">@csrf
                                <label class="field">Cancellation reason<input name="reason" required minlength="8" maxlength="1000" placeholder="Required"></label>
                                <button class="button button-danger button-small" type="submit"><i data-lucide="ban"></i>Cancel pass</button>
                            </form>
                        @endif
                    </div>
                    @if($registration->remarks)<p class="decision-remark"><strong>Decision note:</strong> {{ $registration->remarks }}</p>@endif
                @elseif($registration->remarks)
                    <p class="decision-remark"><strong>Decision note:</strong> {{ $registration->remarks }}</p>
                @endif
            </details>
        </article>
    @empty
        <div class="panel empty-state"><i data-lucide="contact-round"></i><strong>No visitor requests</strong><span>Requests submitted by guests will appear here.</span></div>
    @endforelse
</section>
<div class="pagination-wrap">{{ $registrations->links() }}</div>
@endsection
