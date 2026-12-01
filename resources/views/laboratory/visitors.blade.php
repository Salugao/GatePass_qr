<div>
    <!-- No surplus words or unnecessary actions. - Marcus Aurelius -->
</div>
@extends('layouts.app')
@section('title', 'Lab visitors')
@section('section', 'Lab visitors')
@section('content')
<div class="page-heading heading-with-action">
    <div>
        <p class="eyebrow">LABORATORY ACCESS</p>
        <h1>Visitor scan attempts</h1>
        <p class="muted">Visitor pass scans at laboratory terminals. This log does not grant lab entry.</p>
    </div>
    <a class="button button-secondary" href="{{ route('scanner') }}"><i data-lucide="scan-line"></i>Open lab scanner</a>
</div>

<section class="panel table-panel lab-visitor-attempts">
    <div class="table-meta">
        <span>{{ number_format($visitorAttempts->total()) }} visitor scan attempt(s)</span>
        <span>Laboratory terminals only</span>
    </div>
    <div class="table-scroll">
        <table class="data-table">
            <thead><tr><th>TIME</th><th>VISITOR</th><th>REFERENCE</th><th>LAB LOCATION</th><th>RESULT</th><th>DETAILS</th></tr></thead>
            <tbody>
                @forelse($visitorAttempts as $attempt)
                    <tr>
                        <td class="nowrap">{{ $attempt->scanned_at?->format('d M Y · g:i A') ?? '—' }}</td>
                        <td>{{ $attempt->visitorRegistration?->name ?? 'Visitor record unavailable' }}</td>
                        <td>{{ $attempt->visitorRegistration?->id_number ?? '—' }}</td>
                        <td>{{ $attempt->location ?: 'Laboratory terminal' }}</td>
                        <td><span class="status-pill status-{{ $attempt->result === 'allowed' ? 'allowed' : 'denied' }}">{{ ucfirst($attempt->result) }}</span></td>
                        <td>{{ $attempt->anomaly ? str_replace('_', ' ', $attempt->anomaly) : 'Visitor pass scan' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6"><div class="empty-state"><i data-lucide="contact-round"></i><strong>No visitor scans at lab terminals</strong><span>Visitor pass attempts made in laboratory access will appear here.</span></div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
<div class="pagination-wrap">{{ $visitorAttempts->links() }}</div>
@endsection
