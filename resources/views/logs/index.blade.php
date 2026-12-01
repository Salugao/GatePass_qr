@extends('layouts.app')
@section('title', 'Access log')
@section('section', 'Access log')
@section('content')
@php
    $zones = match (auth()->user()->role) {
        'security' => ['campus'],
        'laboratory' => ['laboratory'],
        'office' => ['office'],
        default => ['campus', 'laboratory', 'office'],
    };
    $reportType = match (auth()->user()->role) {
        'laboratory' => 'occupancy',
        'office' => 'visitor_summary',
        default => 'occupancy',
    };
@endphp
<div class="page-heading heading-with-action">
    <div><p class="eyebrow">MOVEMENT RECORDS</p><h1>Access log</h1><p class="muted">Search gate, laboratory, and office activity.</p></div>
    <a class="button button-secondary" href="{{ route('reports.index', ['report_type' => $reportType]) }}"><i data-lucide="chart-no-axes-column-increasing"></i>Reports</a>
</div>
<nav class="log-tabs" aria-label="Access log zones">
    @foreach($zones as $zone)
        <a class="log-tab {{ $activeZone === $zone ? 'active' : '' }}" href="{{ route('logs.index', array_merge(request()->except(['page', 'zone']), ['zone' => $zone])) }}">{{ ucfirst($zone) }}</a>
    @endforeach
</nav>
<form class="log-filters panel" method="GET" action="{{ route('logs.index') }}">
    @if(auth()->user()->role === 'administrator')
        <label class="field-inline"><span>ZONE</span><select name="zone"><option value="">All zones</option>@foreach($zones as $zone)<option value="{{ $zone }}" @selected(request('zone') === $zone)>{{ ucfirst($zone) }}</option>@endforeach</select></label>
    @else
        <input type="hidden" name="zone" value="{{ $zones[0] }}">
    @endif
    <label class="field-inline"><span>NAME</span><input name="name" value="{{ request('name') }}" placeholder="Person name" maxlength="120"></label>
    <label class="field-inline"><span>ID NUMBER</span><input name="id_number" value="{{ request('id_number') }}" placeholder="Institutional or visitor ID" maxlength="120"></label>
    <label class="field-inline"><span>GATE / ROOM</span><input name="location" value="{{ request('location') }}" placeholder="Gate, room, or office" maxlength="120"></label>
    <label class="field-inline"><span>FROM</span><input type="date" name="from" value="{{ request('from') }}"></label>
    <label class="field-inline"><span>TO</span><input type="date" name="to" value="{{ request('to') }}"></label>
    <label class="field-inline"><span>RESULT</span><select name="result"><option value="">All results</option><option value="allowed" @selected(request('result') === 'allowed')>Allowed</option><option value="denied" @selected(request('result') === 'denied')>Denied</option></select></label>
    <button class="button button-dark" type="submit"><i data-lucide="list-filter"></i>Search</button>
    <a class="button button-quiet" href="{{ route('logs.index', ['zone' => $zones[0]]) }}">Clear filters</a>
</form>
@if($capped)
    <div class="notice notice-warning" role="status"><i data-lucide="triangle-alert"></i><span>Showing the first 1,000 of {{ number_format($matchedCount) }} records. Narrow the date range or add a name, ID, or location filter.</span></div>
@endif
<section class="panel table-panel">
    <div class="table-meta"><span>{{ number_format($events->total()) }} record(s) shown{{ $capped ? ' · capped at 1,000' : '' }}</span><span>{{ request('from', today()->toDateString()) }}{{ request('to') ? ' to '.request('to') : '' }}</span></div>
    <div class="table-scroll">
        <table class="data-table">
            <thead><tr><th>TIME</th><th>PERSON</th><th>SCANNED BY</th><th>CREDENTIAL</th><th>ZONE</th><th>DIRECTION</th><th>LOCATION</th><th>DEVICE</th><th>RESULT</th></tr></thead>
            <tbody>
                @forelse($events as $event)
                    <tr>
                        <td class="nowrap">{{ $event->scanned_at->format('d M · g:i A') }}</td>
                        <td><strong>{{ $event->user?->name ?? $event->digitalId?->member?->name ?? $event->visitorRegistration?->name ?? 'Unknown' }}</strong><small class="table-subline">{{ $event->user?->id_number ?? $event->digitalId?->member?->institutional_id ?? $event->visitorRegistration?->id_number ?? '' }}</small></td>
                        <td>{{ $event->actor?->name ?? 'Unknown' }}</td>
                        <td>{{ ucfirst(str_replace('_', ' ', $event->credential_type)) }}</td>
                        <td>{{ ucfirst($event->zone) }}</td>
                        <td>{{ ucfirst($event->direction ?? '—') }}</td>
                        <td>{{ $event->location }}</td>
                        <td>{{ $event->device_id ? \Illuminate\Support\Str::limit($event->device_id, 12, '…') : '—' }}</td>
                        <td><span class="status-pill {{ $event->result === 'allowed' ? 'status-approved' : 'status-denied' }}">{{ ucfirst($event->result) }}</span>@if($event->anomaly)<small class="table-subline">{{ str_replace('_', ' ', $event->anomaly) }}</small>@endif @if($event->offline_verified)<small class="table-subline">Offline verified</small>@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="9"><div class="empty-state"><i data-lucide="list-filter"></i><strong>No records match</strong><span>Try a wider date range or remove a name, ID, or location filter.</span></div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="pagination-wrap">{{ $events->links() }}</div>
</section>
@endsection
