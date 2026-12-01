<div>
    <!-- Always remember that you are absolutely unique. Just like everyone else. - Margaret Mead -->
</div>
@extends('layouts.app')
@section('title', $officeName ?? ucfirst($zone).' overview')
@section('section', $officeName ?? ucfirst($zone).' overview')
@section('content')
<div class="page-heading heading-with-action">
    <div>
        <p class="eyebrow">{{ strtoupper($zone) }} ACCESS</p>
        <h1>{{ $officeName ?? ucfirst($zone).' overview' }}</h1>
        <p class="muted">Recent scan activity for your work area.</p>
    </div>
    <a class="button button-primary" href="{{ route('scanner') }}"><i data-lucide="scan-line"></i>Open scanner</a>
</div>

<section class="metric-grid" aria-label="{{ ucfirst($zone) }} access summary">
    <article class="metric metric-ink"><div class="metric-top"><span>SCANS TODAY</span><i data-lucide="scan-line"></i></div><strong>{{ number_format($totalScansToday) }}</strong><small>All attempts in this area</small></article>
    <article class="metric"><div class="metric-top"><span>ALLOWED</span><i data-lucide="circle-check"></i></div><strong>{{ number_format($allowedScansToday) }}</strong><small>Successful access checks today</small></article>
    <article class="metric metric-warm"><div class="metric-top"><span>DENIED</span><i data-lucide="circle-x"></i></div><strong>{{ number_format($deniedScansToday) }}</strong><small>Declined access checks today</small></article>
    @if($zone === 'laboratory')
        <article class="metric"><div class="metric-top"><span>VISITOR ATTEMPTS</span><i data-lucide="contact-round"></i></div><strong>{{ number_format($visitorAttemptsToday) }}</strong><small>Visitor pass scans at lab terminals</small><a class="metric-link" href="{{ route('laboratory.visitors') }}">View lab visitor attempts <i data-lucide="arrow-up-right"></i></a></article>
    @else
        <article class="metric"><div class="metric-top"><span>HOST REVIEWS</span><i data-lucide="hourglass"></i></div><strong>{{ number_format($pendingHostReviews) }}</strong><small>Visitor requests awaiting your review</small><a class="metric-link" href="{{ route('visitors.index') }}">Review visitors <i data-lucide="arrow-up-right"></i></a></article>
    @endif
</section>

<section class="panel table-panel operator-activity-panel">
    <div class="panel-heading operator-activity-heading">
        <div><p class="eyebrow">{{ strtoupper($zone) }} ACTIVITY</p><h2>Recent scans</h2></div>
        @if($zone === 'laboratory')<a class="text-link" href="{{ route('laboratory.visitors') }}">Lab visitor attempts <i data-lucide="arrow-up-right"></i></a>@else<a class="text-link" href="{{ route('logs.index') }}">Access log <i data-lucide="arrow-up-right"></i></a>@endif
    </div>
    <div class="table-scroll">
        <table class="data-table">
            <thead><tr><th>PERSON</th><th>LOCATION</th><th>TIME</th><th>RESULT</th></tr></thead>
            <tbody>
                @forelse($recentEvents as $event)
                    <tr>
                        <td>{{ $event->user?->name ?? $event->member?->name ?? $event->visitorRegistration?->name ?? 'Unknown credential' }}</td>
                        <td>{{ $event->office?->name ?? $event->location ?? ucfirst($zone) }}</td>
                        <td class="nowrap">{{ ($event->scanned_at ?? $event->accessed_at)?->format('d M · g:i A') ?? '—' }}</td>
                        <td><span class="status-pill status-{{ $event->result === 'allowed' ? 'allowed' : 'denied' }}">{{ ucfirst($event->result) }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="4"><div class="empty-state"><i data-lucide="scan-line"></i><strong>No scans yet</strong><span>Scans for this work area will appear here.</span></div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
