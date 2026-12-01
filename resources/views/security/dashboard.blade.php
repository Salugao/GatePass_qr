@extends('layouts.app')
@section('title', 'Campus Security Dashboard')
@section('section', 'Campus Security')
@section('content')
<div class="page-heading heading-with-action">
    <div><p class="eyebrow">CAMPUS SECURITY PERSONNEL</p><h1>Welcome, {{ auth()->user()->name }}</h1><p class="muted">Gate activity and visitor requests for today.</p></div>
    <div class="dashboard-actions"><a class="button button-secondary" href="{{ route('security.notifications') }}"><i data-lucide="bell"></i>Notifications <span class="status-pill status-pending">{{ $unreadNotificationCount }}</span></a><a class="button button-primary" href="{{ route('scanner') }}"><i data-lucide="scan-line"></i>Open visitor QR scanner</a></div>
</div>
<section class="metric-grid">
    @foreach([
        ['Total visitors today', $totalToday], ['Inside campus', $insideCount], ['On the way to office', $waitingOfficeCount],
        ['Office processing', $processingCount], ['Ready to exit', $readyToExitCount], ['Exited today', $exitedCount],
    ] as [$label, $value])
        <article class="metric"><div class="metric-top"><span>{{ strtoupper($label) }}</span><i data-lucide="users-round"></i></div><strong>{{ number_format($value) }}</strong><small>{{ $label }}</small></article>
    @endforeach
</section>
<div class="dashboard-grid" style="margin-top:1.25rem">
    <section class="panel">
        <div class="panel-heading"><div><p class="eyebrow">GATE APPROVAL QUEUE</p><h2>Pending visitor requests</h2></div><a class="text-link" href="{{ route('visitors.index', ['status' => 'pending']) }}">Open requests</a></div>
        <div class="table-scroll"><table class="data-table"><thead><tr><th>Visitor</th><th>Office</th><th>Visit date</th><th>Status</th></tr></thead><tbody>
            @forelse($pendingVisitors as $visitor)
                <tr><td><strong>{{ $visitor->name }}</strong><small>{{ $visitor->id_number }}</small></td><td>{{ $visitor->destinationOffice?->name ?? $visitor->destination }}</td><td>{{ $visitor->visit_date->format('d M Y') }}</td><td><span class="status-pill status-pending">PENDING</span></td></tr>
            @empty
                <tr><td colspan="4">No pending requests.</td></tr>
            @endforelse
        </tbody></table></div>
    </section>
    <aside class="panel">
        <div class="panel-heading"><div><p class="eyebrow">SECURITY NOTIFICATIONS</p><h2>Recent updates</h2></div><span class="status-pill status-pending">{{ $notifications->count() }}</span></div>
        @forelse($notifications as $notification)
            <p class="request-meta"><span>{{ $notification->created_at->format('d M, g:i A') }}@if($notification->reads->isEmpty()) · Unread @endif</span><strong>{{ $notification->message }}</strong>@if($notification->reads->isEmpty())<form method="POST" action="{{ route('security.notifications.read', $notification) }}">@csrf<button class="button button-secondary button-small" type="submit">Mark as read</button></form>@endif</p>
        @empty
            <p class="muted">No recent security notifications.</p>
        @endforelse
        <a class="text-link" href="{{ route('security.notifications') }}">Notification history</a>
    </aside>
</div>
<section class="panel" style="margin-top:1.25rem"><div class="panel-heading"><div><p class="eyebrow">CURRENT VISITORS</p><h2>Visitors inside campus</h2></div><a class="button button-secondary button-small" href="{{ route('visitors.index', ['status' => 'ongoing_processing']) }}">View visitor list</a></div><p class="muted">Office confirmation changes the visit to ON PROCESS. Office completion changes it to DONE and makes it eligible for gate exit verification.</p></section>
@endsection
