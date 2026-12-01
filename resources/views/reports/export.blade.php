@extends('layouts.app')
@section('title', 'Report export')
@section('section', 'Reports')
@section('content')
<div class="page-heading"><div><p class="eyebrow">BACKGROUND EXPORT</p><h1>{{ str_replace('_', ' ', ucfirst($reportExport->report_type)) }}</h1><p class="muted">Requested {{ $reportExport->created_at->format('M j, Y g:i A') }}</p></div></div>
<section class="panel export-status-panel">
    <div><span class="status-pill status-{{ $reportExport->status === 'ready' ? 'allowed' : ($reportExport->status === 'failed' ? 'denied' : 'pending') }}">{{ ucfirst($reportExport->status) }}</span>
        <p>{{ number_format($reportExport->row_count) }} matching record(s) · {{ strtoupper($reportExport->format) }}</p>
        @if($reportExport->status === 'queued' || $reportExport->status === 'processing')
            <p class="muted">This report is being generated. A download link will be emailed when it is ready.</p>
        @elseif($reportExport->status === 'ready')
            <p class="muted">The download link was also emailed to your account.</p>
            <a class="button button-primary" href="{{ $downloadUrl }}"><i data-lucide="download"></i>Download report</a>
        @elseif($reportExport->status === 'failed')
            <p class="notice notice-error">{{ $reportExport->failure_reason ?? 'The report export failed.' }}</p>
            <form method="POST" action="{{ route('reports.exports.retry', $reportExport) }}">@csrf<button class="button button-primary" type="submit">Retry export</button></form>
        @elseif($reportExport->status === 'empty')
            <p class="notice notice-warning">No records matched the cached query; no file was generated.</p>
        @endif
    </div>
    <a class="button button-secondary" href="{{ route('reports.index') }}">Back to reports</a>
</section>
@endsection
