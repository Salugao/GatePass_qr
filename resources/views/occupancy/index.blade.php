@extends('layouts.app')
@section('title', 'Campus occupancy')
@section('section', 'Campus occupancy')
@section('content')
<div class="page-heading heading-with-action">
    <div>
        <p class="eyebrow">CAMPUS OPERATIONS</p>
        <h1>Campus occupancy</h1>
        <p class="muted">Live presence, gate alerts, terminal sync, and closing checks.</p>
    </div>
    <span class="occupancy-live-status"><span class="live-dot"></span><span data-occupancy-status>Live updates every 5 seconds</span></span>
</div>

<section class="occupancy-metrics" aria-label="Occupancy summary">
    <article class="metric metric-ink">
        <div class="metric-top">CURRENT HEADCOUNT <i data-lucide="users-round"></i></div>
        <strong data-occupancy-headcount>{{ $headcount }}</strong>
        <small>People currently marked on campus</small>
    </article>
    <article class="metric">
        <div class="metric-top">GLOBAL ALERT THRESHOLD <i data-lucide="gauge"></i></div>
        <strong>{{ $capacityThreshold ?: 'Off' }}</strong>
        <small>Separate campus-wide alert trigger</small>
    </article>
    <article class="metric">
        <div class="metric-top">PRESENT NOW <i data-lucide="log-in"></i></div>
        <strong data-occupancy-present-count>{{ $present->sum(fn ($presence) => $presence->occupancyUnits()) }}</strong>
        <small>Filtered by the selections below</small>
    </article>
    <article class="metric">
        <div class="metric-top">EXITED TODAY <i data-lucide="log-out"></i></div>
        <strong data-occupancy-exited-count>{{ $exited->sum(fn ($presence) => $presence->occupancyUnits()) }}</strong>
        <small>Most recent campus exits</small>
    </article>
</section>

<section class="occupancy-population" aria-labelledby="occupancy-population-title">
    <div class="occupancy-population-heading">
        <div>
            <p class="eyebrow">CAPACITY BY TYPE</p>
            <h2 id="occupancy-population-title">Population breakdown</h2>
        </div>
        <p class="muted">Live member presence and visitors registered for today, compared with their limits.</p>
    </div>
    <div class="occupancy-population-grid">
        @foreach($populationBreakdown as $population)
            <article class="metric occupancy-population-metric">
                <div class="metric-top">{{ $population['label'] }} <i data-lucide="{{ $population['icon'] }}" aria-hidden="true"></i></div>
                <strong><span data-occupancy-population-count="{{ $population['key'] }}">{{ number_format($population['count']) }}</span><span class="occupancy-population-capacity"> / <span data-occupancy-population-limit="{{ $population['key'] }}">{{ number_format($population['capacity']) }}</span></span></strong>
                <small>{{ $population['caption'] }} · {{ $population['key'] === 'visitor' ? 'daily limit' : 'capacity' }}</small>
            </article>
        @endforeach
    </div>
</section>

<form class="panel occupancy-filters" method="GET" action="{{ route('occupancy.index') }}">
    <label class="field-inline">MEMBER TYPE
        <select name="member_type">
            <option value="">All types</option>
            @foreach(['student' => 'Student', 'faculty' => 'Faculty', 'staff' => 'Staff'] as $value => $label)
                <option value="{{ $value }}" @selected(($filters['member_type'] ?? '') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <label class="field-inline">DEPARTMENT
        <select name="department">
            <option value="">All departments</option>
            @foreach($departments as $department)
                <option value="{{ $department }}" @selected(($filters['department'] ?? '') === $department)>{{ $department }}</option>
            @endforeach
        </select>
    </label>
    <label class="field-inline">GATE
        <select name="gate_id">
            <option value="">All gates</option>
            @foreach($gates as $gate)
                <option value="{{ $gate->id }}" @selected((string) ($filters['gate_id'] ?? '') === (string) $gate->id)>{{ $gate->name }}</option>
            @endforeach
        </select>
    </label>
    <button class="button button-primary button-small" type="submit"><i data-lucide="list-filter"></i>Apply filters</button>
    <a class="button button-quiet button-small" href="{{ route('occupancy.index') }}">Clear</a>
</form>

<div class="occupancy-grid" data-occupancy data-data-url="{{ route('api.occupancy', $filters) }}" data-alert-resolve-prefix="{{ route('api.gate-alerts.index') }}">
    <section class="panel occupancy-table-panel">
        <div class="panel-heading"><div><p class="eyebrow">ON CAMPUS</p><h2>Present <span data-occupancy-present-count>{{ $present->sum(fn ($presence) => $presence->occupancyUnits()) }}</span></h2></div></div>
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr><th>PERSON</th><th>TYPE / DEPARTMENT</th><th>LAST GATE</th><th>LAST MOVEMENT</th><th>STATUS</th></tr></thead>
                <tbody data-presence-list="present">
                    @forelse($present as $presence)
                        @php($person = $presence->member ?? $presence->visitor)
                        <tr>
                            <td><strong>{{ $person?->name ?? 'Unknown subject' }}</strong><small>{{ $presence->member?->institutional_id ?? $presence->visitor?->id_number ?? 'Visitor' }}{{ $presence->occupancyUnits() > 1 ? ' · Group of '.$presence->occupancyUnits() : '' }}</small></td>
                            <td>{{ $presence->member?->type?->value ? ucfirst($presence->member->type->value) : 'Visitor' }}<small>{{ $presence->member?->department ?? '—' }}</small></td>
                            <td>{{ $presence->gate?->name ?? '—' }}</td>
                            <td>{{ $presence->last_at?->format('M j, g:i A') }}</td>
                            <td><span class="status-pill status-allowed">On campus</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="5"><div class="empty-state"><strong>No one is currently listed</strong><span>Campus entry scans will appear here.</span></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel occupancy-table-panel">
        <div class="panel-heading"><div><p class="eyebrow">TODAY</p><h2>Exited <span data-occupancy-exited-count>{{ $exited->sum(fn ($presence) => $presence->occupancyUnits()) }}</span></h2></div></div>
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr><th>PERSON</th><th>TYPE / DEPARTMENT</th><th>LAST GATE</th><th>EXIT TIME</th></tr></thead>
                <tbody data-presence-list="exited">
                    @forelse($exited as $presence)
                        @php($person = $presence->member ?? $presence->visitor)
                        <tr>
                            <td><strong>{{ $person?->name ?? 'Unknown subject' }}</strong><small>{{ $presence->member?->institutional_id ?? $presence->visitor?->id_number ?? 'Visitor' }}{{ $presence->occupancyUnits() > 1 ? ' · Group of '.$presence->occupancyUnits() : '' }}</small></td>
                            <td>{{ $presence->member?->type?->value ? ucfirst($presence->member->type->value) : 'Visitor' }}<small>{{ $presence->member?->department ?? '—' }}</small></td>
                            <td>{{ $presence->gate?->name ?? '—' }}</td>
                            <td>{{ $presence->last_at?->format('M j, g:i A') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4"><div class="empty-state"><strong>No exits recorded today</strong><span>Completed exit scans will appear here.</span></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>

<div class="occupancy-lower-grid">
    <section class="panel occupancy-section">
        <div class="panel-heading"><div><p class="eyebrow">GATE OPERATIONS</p><h2>Active alerts</h2></div></div>
        <div class="occupancy-alert-list" data-occupancy-alert-list>
            @forelse($alerts as $alert)
                <article class="occupancy-alert occupancy-alert-{{ $alert->priority }}">
                    <div><span class="status-pill {{ $alert->priority === 'critical' ? 'status-denied' : 'status-pending' }}">{{ ucfirst($alert->priority) }}</span><strong>{{ $alert->message }}</strong><small>{{ $alert->created_at->format('M j, g:i A') }}</small></div>
                    <form method="POST" action="{{ route('api.gate-alerts.resolve', $alert) }}">@csrf<button class="button button-quiet button-small" type="submit">Resolve</button></form>
                </article>
            @empty
                <div class="empty-state"><strong>No active alerts</strong><span>Capacity and safety alerts will be listed here.</span></div>
            @endforelse
        </div>
    </section>

    <section class="panel occupancy-section">
        <div class="panel-heading"><div><p class="eyebrow">TERMINAL HEALTH</p><h2>Sync status</h2></div></div>
        <div class="terminal-list" data-occupancy-terminal-list>
            @forelse($terminals as $terminal)
                <article class="terminal-row">
                    <span class="quick-icon {{ $terminal->pending_scan_count ? 'quick-yellow' : 'quick-blue' }}"><i data-lucide="monitor"></i></span>
                    <span><strong>{{ $terminal->gate?->name ?? 'Unassigned terminal' }}</strong><small>{{ $terminal->actor?->name ?? 'Unknown operator' }} · Last seen {{ $terminal->last_seen_at?->diffForHumans() }}</small></span>
                    <span class="status-pill {{ $terminal->pending_scan_count ? 'status-pending' : 'status-expired' }}">{{ $terminal->pending_scan_count ? $terminal->pending_scan_count.' pending' : 'Stale' }}</span>
                </article>
            @empty
                <div class="empty-state"><strong>All terminals are current</strong><span>Offline scans awaiting sync will appear here.</span></div>
            @endforelse
        </div>
    </section>

    <section class="panel occupancy-section">
        <div class="panel-heading"><div><p class="eyebrow">CLOSING CHECK</p><h2>End-of-day audits</h2></div></div>
        <div class="closure-list" data-occupancy-closure-list>
            @forelse($closures as $closure)
                <details class="closure-row">
                    <summary><strong>{{ $closure->campus_date->format('M j, Y') }}</strong><span class="status-pill {{ $closure->pending_count ? 'status-pending' : 'status-allowed' }}">{{ $closure->pending_count }} still marked present</span></summary>
                    <small>Checked {{ $closure->checked_at->format('g:i A') }}{{ $closure->reset_at ? ' · Reset '.$closure->reset_at->format('g:i A') : ' · Reset deferred' }}</small>
                    @if($closure->pending_count)
                        <ul>
                            @foreach($closure->occupants ?? [] as $occupant)
                                <li>{{ $occupant['name'] ?? 'Unknown subject' }}{{ ! empty($occupant['institutionalId']) ? ' · '.$occupant['institutionalId'] : '' }}{{ ! empty($occupant['gate']) ? ' · '.$occupant['gate'] : '' }}</li>
                            @endforeach
                        </ul>
                    @endif
                </details>
            @empty
                <div class="empty-state"><strong>No closing audit yet</strong><span>The scheduled check runs every minute after closing.</span></div>
            @endforelse
        </div>
    </section>

    <section class="panel occupancy-section occupancy-reset">
        <div class="panel-heading"><div><p class="eyebrow">ADMIN ONLY</p><h2>Emergency reset</h2></div><i data-lucide="triangle-alert" class="panel-icon"></i></div>
        <p class="muted">Close all open campus-presence records and reset the headcount. Each forced exit is recorded and audited.</p>
        <form method="POST" action="{{ route('occupancy.reset') }}" class="stack-form" data-confirm="Record an emergency occupancy reset?">
            @csrf
            <label for="reset-reason">Reason for reset</label>
            <textarea id="reset-reason" name="reason" required minlength="8" maxlength="1000" rows="3" placeholder="Explain why the campus count must be reset"></textarea>
            <button class="button button-danger" type="submit"><i data-lucide="rotate-ccw"></i>Reset occupancy</button>
        </form>
    </section>
</div>
@endsection
