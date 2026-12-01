@extends('layouts.app')
@section('title', 'Overview')
@section('section', 'Overview')
@section('content')
<div
    data-dashboard
    data-dashboard-url="{{ route('api.dashboard') }}"
    data-preferences-url="{{ route('api.dashboard.preferences') }}"
    data-widget-order="{{ json_encode($widgetOrder) }}"
>
    <div class="page-heading heading-with-action">
        <div>
            <p class="eyebrow">{{ now()->format('l · d F Y') }}</p>
            <h1>Campus overview</h1>
            <p class="muted">Access activity across campus, updated for today.</p>
        </div>
        <div class="dashboard-actions">
            <span class="dashboard-update" data-dashboard-status role="status">Updated {{ now()->format('g:i A') }}</span>
            <label class="check-row"><input type="checkbox" data-low-bandwidth>Low-bandwidth mode</label>
            <button class="button button-secondary button-small" type="button" data-dashboard-refresh>Refresh</button>
            <button class="button button-primary button-small" type="button" data-dashboard-save>Save layout</button>
            @if(auth()->user()->role === 'administrator')<a class="button button-primary" href="{{ route('reports.index') }}"><i data-lucide="chart-no-axes-column-increasing"></i>Campus reports</a>@endif
        </div>
    </div>
    <div class="dashboard-offline notice notice-warning" data-dashboard-offline role="status" hidden>
        <i data-lucide="wifi-off"></i><span>Offline. Showing the last dashboard update; counters are frozen.</span>
    </div>
    <div class="dashboard-emergency" data-dashboard-emergency role="alert" hidden></div>

    <div class="dashboard-grid" data-dashboard-layout>
        @foreach($widgetOrder as $widget)
            @if($widget === 'metrics')
                <section class="metric-grid dashboard-widget" data-dashboard-widget="metrics" draggable="true" aria-label="Campus metrics">
                    <article class="metric metric-ink">
                        <div class="metric-top"><span>ON CAMPUS</span><i data-lucide="users-round"></i></div>
                        <strong data-dashboard-value="presentCount">{{ number_format($presentCount) }}</strong>
                        <small>Current headcount</small><span class="metric-accent">LIVE</span>
                    </article>
                    <article class="metric">
                        <div class="metric-top"><span>VISITORS TODAY</span><i data-lucide="contact-round"></i></div>
                        <strong data-dashboard-value="visitorCount">{{ number_format($visitorCount) }}</strong>
                        <small>Registered visit requests</small>
                    </article>
                    <article class="metric metric-warm">
                        <div class="metric-top"><span>PENDING REVIEW</span><i data-lucide="hourglass"></i></div>
                        <strong data-dashboard-value="pendingCount">{{ number_format($pendingCount) }}</strong>
                        <small>Awaiting security decision</small>
                        @if($pendingCount)<a class="metric-link" href="{{ route('visitors.index', ['status' => 'pending']) }}">Review queue <i data-lucide="arrow-up-right"></i></a>@endif
                    </article>
                </section>
            @elseif($widget === 'activity')
                <section class="panel activity-panel dashboard-widget" data-dashboard-widget="activity" draggable="true">
                    <div class="panel-heading">
                        <div><p class="eyebrow">GATE ACTIVITY</p><h2>Recent scans</h2></div>
                        <a class="text-link" href="{{ route('logs.index') }}">Full access log <i data-lucide="arrow-up-right"></i></a>
                    </div>
                    <div class="table-scroll">
                        <table class="data-table">
                            <thead><tr><th>PERSON</th><th>AREA</th><th>TIME</th><th>RESULT</th></tr></thead>
                            <tbody data-dashboard-activity>
                                @forelse($recentEvents as $event)
                                    <tr>
                                        <td><span class="person-cell"><span class="avatar avatar-small">{{ mb_substr($event->user?->name ?? $event->visitorRegistration?->name ?? 'U', 0, 1) }}</span><span><strong>{{ $event->user?->name ?? $event->visitorRegistration?->name ?? 'Unknown credential' }}</strong><small>{{ $event->user?->id_number ?? ucfirst(str_replace('_', ' ', $event->credential_type)) }}</small></span></span></td>
                                        <td><span class="zone-label">{{ ucfirst($event->zone) }} · {{ $event->location }}</span></td>
                                        <td>{{ $event->scanned_at->format('g:i A') }}</td>
                                        <td><span class="status-pill {{ $event->result === 'allowed' ? 'status-approved' : 'status-denied' }}">{{ ucfirst($event->result) }}</span></td>
                                    </tr>
                                @empty
                                    <tr><td colspan="4"><div class="empty-state"><i data-lucide="scan-line"></i><strong>No scans yet today</strong><span>Verified access activity will appear here.</span></div></td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </section>
            @elseif($widget === 'quick_access')
                <aside class="panel quick-panel dashboard-widget" data-dashboard-widget="quick_access" draggable="true">
                    <p class="eyebrow">QUICK ACCESS</p><h2>Operations</h2>
                    <a class="quick-link" href="{{ route('visitors.index') }}"><span class="quick-icon quick-yellow"><i data-lucide="clipboard-check"></i></span><span><strong>Visitor requests</strong><small><span data-dashboard-value="pendingCount">{{ $pendingCount }}</span> pending review</small></span><i data-lucide="arrow-up-right"></i></a>
                    @if(auth()->user()->role === 'administrator')
                        <p class="eyebrow" style="margin-top:1rem">MAINTENANCE</p>
                        <a class="quick-link" href="{{ route('members.index') }}"><span class="quick-icon quick-blue"><i data-lucide="users-round"></i></span><span><strong>People and accounts</strong><small>Manage campus and operator accounts</small></span><i data-lucide="arrow-up-right"></i></a>
                        <a class="quick-link" href="{{ route('admin.laboratories.index') }}"><span class="quick-icon quick-blue"><i data-lucide="flask-conical"></i></span><span><strong>Laboratories</strong><small>Manage lab accounts and settings</small></span><i data-lucide="arrow-up-right"></i></a>
                        <a class="quick-link" href="{{ route('admin.security.index') }}"><span class="quick-icon quick-blue"><i data-lucide="shield"></i></span><span><strong>Security accounts</strong><small>Manage guards and review gate activity</small></span><i data-lucide="arrow-up-right"></i></a>
                        <a class="quick-link" href="{{ route('occupancy.index') }}"><span class="quick-icon quick-blue"><i data-lucide="users-round"></i></span><span><strong>Campus occupancy</strong><small>Review current campus capacity</small></span><i data-lucide="arrow-up-right"></i></a>
                        <p class="eyebrow" style="margin-top:1rem">REPORTS</p>
                        <a class="quick-link" href="{{ route('reports.index') }}"><span class="quick-icon quick-green"><i data-lucide="chart-no-axes-column-increasing"></i></span><span><strong>Campus reports</strong><small>Campus, visitor, and incident summaries</small></span><i data-lucide="arrow-up-right"></i></a>
                        <a class="quick-link" href="{{ route('admin.laboratories.reports') }}"><span class="quick-icon quick-green"><i data-lucide="chart-no-axes-column-increasing"></i></span><span><strong>Laboratory reports</strong><small>Attendance across all laboratories</small></span><i data-lucide="arrow-up-right"></i></a>
                        <a class="quick-link" href="{{ route('logs.index') }}"><span class="quick-icon quick-green"><i data-lucide="list-filter"></i></span><span><strong>All access logs</strong><small>Review campus, office, and lab activity</small></span><i data-lucide="arrow-up-right"></i></a>
                        <a class="quick-link" href="{{ route('audit.index') }}"><span class="quick-icon quick-green"><i data-lucide="shield-check"></i></span><span><strong>Audit trail</strong><small>Review administrative activity</small></span><i data-lucide="arrow-up-right"></i></a>
                        <form method="POST" action="{{ route('backup.store') }}" class="quick-link-form">@csrf<button class="quick-link" type="submit"><span class="quick-icon quick-blue"><i data-lucide="database-backup"></i></span><span><strong>Download database backup</strong><small>Save a current system backup</small></span><i data-lucide="arrow-up-right"></i></button></form>
                    @endif
                    <div class="quick-footer"><span class="live-dot"></span>Updated <span data-dashboard-updated>{{ now()->format('g:i A') }}</span></div>
                </aside>
            @endif
        @endforeach
    </div>
</div>
@endsection
