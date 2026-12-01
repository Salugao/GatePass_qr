@extends('layouts.app')
@section('title', $laboratory->name.' dashboard')
@section('section', $laboratory->name)
@section('content')
<div class="page-heading heading-with-action"><div><p class="eyebrow">{{ $laboratory->department?->code }} - {{ $laboratory->department?->name }}</p><h1>{{ $laboratory->name }}</h1><p class="muted">Laboratory attendance and usage for today.</p></div><div class="dashboard-actions"><a class="button button-primary" href="{{ route('scanner') }}"><i data-lucide="scan-line"></i>Scan QR entry</a><a class="text-link" href="{{ route('laboratory.entry.create', ['laboratoryCode' => $laboratory->code]) }}">Manual or visitor entry</a></div></div>
<section class="metric-grid lab-metric-grid" aria-label="Laboratory summary">
    <article class="metric metric-ink"><div class="metric-top"><span>USERS TODAY</span><i data-lucide="users-round"></i></div><strong>{{ number_format($metrics['total_today']) }}</strong><small>Total entries recorded today</small></article>
    <article class="metric"><div class="metric-top"><span>CURRENTLY INSIDE</span><i data-lucide="door-open"></i></div><strong>{{ number_format($metrics['inside']) }}</strong><small>Active attendance records</small></article>
    <article class="metric"><div class="metric-top"><span>ENTRIES TODAY</span><i data-lucide="log-in"></i></div><strong>{{ number_format($metrics['entries_today']) }}</strong><small>Student, faculty, staff, visitors</small></article>
    <article class="metric metric-warm"><div class="metric-top"><span>EXITS TODAY</span><i data-lucide="log-out"></i></div><strong>{{ number_format($metrics['exits_today']) }}</strong><small>Completed visits today</small></article>
</section>
<section class="lab-type-breakdown" aria-label="Daily attendance by type">
@foreach(['student' => 'Students', 'faculty' => 'Faculty', 'staff' => 'Staff', 'visitor' => 'Visitors'] as $type => $label)
    <article class="panel lab-type-card"><span>{{ $label }}</span><strong>{{ number_format($metrics['types'][$type]) }}</strong><small>today</small></article>
@endforeach
</section>
<div class="lab-dashboard-grid">
<section class="panel table-panel lab-attendance-panel"><div class="panel-heading"><div><p class="eyebrow">ATTENDANCE HISTORY</p><h2>Laboratory records</h2></div></div>
<form method="GET" class="lab-record-filters"><label class="field">Search<input name="search" value="{{ $filters['search'] ?? '' }}" placeholder="Name or ID"></label><label class="field">Type<select name="type"><option value="">All types</option>@foreach(['student','faculty','staff','visitor'] as $type)<option value="{{ $type }}" @selected(($filters['type'] ?? '') === $type)>{{ ucfirst($type) }}</option>@endforeach</select></label><label class="field">Status<select name="status"><option value="">All statuses</option>@foreach(['inside','outside'] as $status)<option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ ucfirst($status) }}</option>@endforeach</select></label><label class="field">From<input type="date" name="from" value="{{ $filters['from'] ?? '' }}"></label><label class="field">To<input type="date" name="to" value="{{ $filters['to'] ?? '' }}"></label><button class="button button-secondary button-small" type="submit">Filter</button></form>
<div class="table-scroll"><table class="data-table"><thead><tr><th>PERSON</th><th>TYPE</th><th>ID</th><th>PURPOSE</th><th>ENTRY</th><th>EXIT</th><th>DURATION</th><th>STATUS</th></tr></thead><tbody>
@forelse($records as $record)<tr><td>{{ $record->full_name }}</td><td>{{ ucfirst($record->identification_type) }}</td><td>{{ $record->person_id_number ?? '—' }}</td><td>{{ $record->purpose }}</td><td class="nowrap">{{ $record->entered_at->format('d M, g:i A') }}</td><td class="nowrap">{{ $record->exited_at?->format('d M, g:i A') ?? '—' }}</td><td>{{ $record->duration_minutes === null ? '—' : $record->duration_minutes.' min' }}</td><td><span class="status-pill status-{{ $record->status === 'inside' ? 'pending' : 'allowed' }}">{{ ucfirst($record->status) }}</span></td></tr>
@empty<tr><td colspan="8"><div class="empty-state"><strong>No laboratory records match</strong><span>New entries for this laboratory will appear here.</span></div></td></tr>@endforelse
</tbody></table></div><div class="pagination-wrap">{{ $records->links() }}</div></section>
<aside class="panel lab-recent-activity"><div class="panel-heading"><div><p class="eyebrow">RECENT ACTIVITY</p><h2>Latest updates</h2></div></div>@forelse($activities as $activity)<div class="lab-activity-row"><span class="live-dot"></span><div><strong>{{ $activity->description }}</strong><small>{{ $activity->created_at->format('d M, g:i A') }}@if($activity->performer) · {{ $activity->performer->name }}@endif</small></div></div>@empty<div class="empty-state"><strong>No activity yet</strong><span>Entries and exits will be recorded here.</span></div>@endforelse</aside>
</div>
@endsection
