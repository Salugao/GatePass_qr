@extends('layouts.app')
@section('title', 'Reports')
@section('section', 'Reports')
@section('content')
<div class="page-heading">
    <div><p class="eyebrow">{{ auth()->user()->role === 'laboratory' ? strtoupper($laboratory->name).' REPORTS' : (auth()->user()->role === 'office' ? strtoupper(session('office_workspace_label', 'OFFICE')).' REPORTS' : 'CAMPUS OPERATIONS') }}</p><h1>{{ auth()->user()->role === 'laboratory' ? $laboratory->name.' reports' : 'Reports' }}</h1><p class="muted">{{ auth()->user()->role === 'laboratory' ? 'Occupancy activity for this laboratory.' : 'Preview and export role-scoped access data.' }}</p></div>
</div>

@if(auth()->user()->role === 'administrator')
    <div class="quick-link-grid report-type-links">
        <a class="quick-link" href="{{ route('reports.index', ['report_type' => 'gate_report']) }}"><span class="quick-icon quick-green"><i data-lucide="door-open"></i></span><span><strong>Gate reports</strong><small>Visitor entry and exit scans</small></span><i data-lucide="arrow-up-right"></i></a>
        <a class="quick-link" href="{{ route('reports.index', ['report_type' => 'office_report']) }}"><span class="quick-icon quick-blue"><i data-lucide="building-2"></i></span><span><strong>Office reports</strong><small>Visitor arrivals and completed visits</small></span><i data-lucide="arrow-up-right"></i></a>
        <a class="quick-link" href="{{ route('reports.index', ['report_type' => 'visitor_journey']) }}"><span class="quick-icon quick-amber"><i data-lucide="route"></i></span><span><strong>Visitor journey</strong><small>Registration through campus exit</small></span><i data-lucide="arrow-up-right"></i></a>
    </div>
@endif

<form class="panel report-filters" method="GET" action="{{ route('reports.index') }}">
    <label class="field-inline">REPORT TYPE
        <select name="report_type">
            @foreach($reportTypes as $type)
                <option value="{{ $type }}" @selected($reportType === $type)>{{ str_replace('_', ' ', ucfirst($type)) }}</option>
            @endforeach
        </select>
    </label>
    <label class="field-inline">FROM<input type="date" name="from" value="{{ $filters['from'] }}"></label>
    <label class="field-inline">TO<input type="date" name="to" value="{{ $filters['to'] }}"></label>
    @if(auth()->user()->role !== 'laboratory')
        <label class="field-inline">GATE / ROOM / OFFICE<input type="text" name="location" value="{{ $filters['location'] ?? '' }}" maxlength="120"></label>
    @endif
    @if(auth()->user()->role === 'administrator' && in_array($reportType, ['visitor_summary', 'gate_report', 'office_report', 'visitor_journey'], true))
        <label class="field-inline">VISITOR NAME OR ID<input type="text" name="visitor" value="{{ $filters['visitor'] ?? '' }}" maxlength="120"></label>
        <label class="field-inline">OFFICE
            <select name="office_id">
                <option value="">All offices</option>
                @foreach($offices as $office)
                    <option value="{{ $office->id }}" @selected((string) ($filters['office_id'] ?? '') === (string) $office->id)>{{ $office->name }}</option>
                @endforeach
            </select>
        </label>
        <label class="field-inline">VISIT STATUS
            <select name="status">
                <option value="">All statuses</option>
                @foreach(['pending', 'approved', 'ongoing_processing', 'on_process', 'done', 'completed', 'rejected', 'archived'] as $status)
                    <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ str_replace('_', ' ', ucfirst($status)) }}</option>
                @endforeach
            </select>
        </label>
        <label class="field-inline">SECURITY PERSONNEL
            <select name="security_personnel_id">
                <option value="">All security personnel</option>
                @foreach($securityPersonnel as $personnel)
                    <option value="{{ $personnel->id }}" @selected((string) ($filters['security_personnel_id'] ?? '') === (string) $personnel->id)>{{ $personnel->name }}</option>
                @endforeach
            </select>
        </label>
        <label class="field-inline">OFFICE PERSONNEL
            <select name="office_personnel_id">
                <option value="">All office personnel</option>
                @foreach($officePersonnel as $personnel)
                    <option value="{{ $personnel->id }}" @selected((string) ($filters['office_personnel_id'] ?? '') === (string) $personnel->id)>{{ $personnel->name }}</option>
                @endforeach
            </select>
        </label>
    @endif
    <button class="button button-dark" type="submit">Preview report</button>
</form>

<div class="report-preview-heading">
    <div><p class="eyebrow">ONLINE PREVIEW</p><h2>{{ str_replace('_', ' ', ucfirst($reportType)) }}</h2></div>
    <div class="report-export-actions">
        <form method="POST" action="{{ route('reports.export') }}">
            @csrf
            <input type="hidden" name="report_type" value="{{ $reportType }}">
            <input type="hidden" name="from" value="{{ $filters['from'] }}">
            <input type="hidden" name="to" value="{{ $filters['to'] }}">
            <input type="hidden" name="location" value="{{ $filters['location'] ?? '' }}">
            <input type="hidden" name="visitor" value="{{ $filters['visitor'] ?? '' }}">
            <input type="hidden" name="office_id" value="{{ $filters['office_id'] ?? '' }}">
            <input type="hidden" name="status" value="{{ $filters['status'] ?? '' }}">
            <input type="hidden" name="security_personnel_id" value="{{ $filters['security_personnel_id'] ?? '' }}">
            <input type="hidden" name="office_personnel_id" value="{{ $filters['office_personnel_id'] ?? '' }}">
            <input type="hidden" name="format" value="csv">
            <button class="button button-secondary" type="submit"><i data-lucide="file-spreadsheet"></i>Export CSV</button>
        </form>
        <form method="POST" action="{{ route('reports.export') }}">
            @csrf
            <input type="hidden" name="report_type" value="{{ $reportType }}">
            <input type="hidden" name="from" value="{{ $filters['from'] }}">
            <input type="hidden" name="to" value="{{ $filters['to'] }}">
            <input type="hidden" name="location" value="{{ $filters['location'] ?? '' }}">
            <input type="hidden" name="visitor" value="{{ $filters['visitor'] ?? '' }}">
            <input type="hidden" name="office_id" value="{{ $filters['office_id'] ?? '' }}">
            <input type="hidden" name="status" value="{{ $filters['status'] ?? '' }}">
            <input type="hidden" name="security_personnel_id" value="{{ $filters['security_personnel_id'] ?? '' }}">
            <input type="hidden" name="office_personnel_id" value="{{ $filters['office_personnel_id'] ?? '' }}">
            <input type="hidden" name="format" value="xls">
            <button class="button button-secondary" type="submit"><i data-lucide="table"></i>Export Excel</button>
        </form>
        <form method="POST" action="{{ route('reports.export') }}">
            @csrf
            <input type="hidden" name="report_type" value="{{ $reportType }}">
            <input type="hidden" name="from" value="{{ $filters['from'] }}">
            <input type="hidden" name="to" value="{{ $filters['to'] }}">
            <input type="hidden" name="location" value="{{ $filters['location'] ?? '' }}">
            <input type="hidden" name="visitor" value="{{ $filters['visitor'] ?? '' }}">
            <input type="hidden" name="office_id" value="{{ $filters['office_id'] ?? '' }}">
            <input type="hidden" name="status" value="{{ $filters['status'] ?? '' }}">
            <input type="hidden" name="security_personnel_id" value="{{ $filters['security_personnel_id'] ?? '' }}">
            <input type="hidden" name="office_personnel_id" value="{{ $filters['office_personnel_id'] ?? '' }}">
            <input type="hidden" name="format" value="pdf">
            <button class="button button-primary" type="submit"><i data-lucide="file-down"></i>Export PDF</button>
        </form>
    </div>
</div>

<section class="panel table-panel">
    <div class="table-meta"><span>{{ number_format($preview['total']) }} matching record(s)</span><span>{{ $filters['from'] }} to {{ $filters['to'] }}</span></div>
    <div class="table-scroll">
        <table class="data-table">
            <thead><tr>@foreach($preview['headers'] as $header)<th>{{ strtoupper($header) }}</th>@endforeach</tr></thead>
            <tbody>
                @forelse($preview['rows'] as $row)
                    <tr>@foreach($row as $value)<td>{{ $value }}</td>@endforeach</tr>
                @empty
                    <tr><td colspan="{{ count($preview['headers']) }}"><div class="empty-state"><i data-lucide="chart-no-axes-column-increasing"></i><strong>No records match</strong><span>Try a wider date range or remove the location filter.</span></div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($preview['total'] > count($preview['rows']))
        <div class="table-meta">Preview is limited to {{ count($preview['rows']) }} rows. Export the report for the full result.</div>
    @endif
</section>

<section class="panel report-export-history">
    <div class="panel-heading"><div><p class="eyebrow">BACKGROUND EXPORTS</p><h2>Recent requests</h2></div></div>
    @forelse($exports as $export)
        <a class="report-export-row" href="{{ route('reports.exports.show', $export) }}">
            <span><strong>{{ str_replace('_', ' ', ucfirst($export->report_type)) }}</strong><small>{{ strtoupper($export->format) }} · {{ $export->created_at->format('M j, g:i A') }}</small></span>
            <span class="status-pill status-{{ $export->status === 'ready' ? 'allowed' : ($export->status === 'failed' ? 'denied' : 'pending') }}">{{ ucfirst($export->status) }}</span>
        </a>
    @empty
        <div class="empty-state"><strong>No background exports</strong><span>Multi-month reports will appear here.</span></div>
    @endforelse
</section>
@endsection
