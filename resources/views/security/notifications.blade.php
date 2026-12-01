@extends('layouts.app')
@section('title', 'Security notifications')
@section('section', 'Notifications')
@section('content')
<div class="page-heading"><div><p class="eyebrow">CAMPUS SECURITY</p><h1>Notification history</h1><p class="muted">Shared security team updates. Read state is tracked per guard.</p></div></div>
<section class="request-list">
    @forelse($notifications as $notification)
        <article class="request-row"><div class="request-main"><span class="avatar"><i data-lucide="bell"></i></span><div><div class="request-name-row"><h2>{{ $notification->message }}</h2><span class="status-pill {{ $notification->reads->isEmpty() ? 'status-pending' : 'status-approved' }}">{{ $notification->reads->isEmpty() ? 'UNREAD' : 'READ' }}</span></div><p>{{ $notification->created_at->format('d M Y, g:i A') }}</p></div></div>
            @if($notification->reads->isEmpty())<form method="POST" action="{{ route('security.notifications.read', $notification) }}">@csrf<button class="button button-secondary button-small" type="submit">Mark as read</button></form>@endif
        </article>
    @empty
        <div class="panel empty-state"><i data-lucide="bell-off"></i><strong>No notifications</strong><span>New visitor requests and office completions appear here.</span></div>
    @endforelse
</section>
<div class="pagination-wrap">{{ $notifications->links() }}</div>
@endsection
