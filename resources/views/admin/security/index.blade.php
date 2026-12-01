@extends('layouts.app')
@section('title', 'Security personnel and reports')
@section('section', 'Security management')
@section('content')
<div class="page-heading heading-with-action"><div><p class="eyebrow">CONTROL</p><h1>Security personnel</h1><p class="muted">Manage active accounts and review gate entry and exit activity.</p></div><a class="button button-secondary" href="{{ route('admin.security.export', request()->query()) }}">Export CSV</a></div>
<section class="panel">
    <div class="panel-heading"><div><p class="eyebrow">ACCOUNTS</p><h2>Campus security accounts</h2></div></div>
    <div class="table-scroll"><table class="data-table"><thead><tr><th>Name</th><th>Status</th><th>Last login</th><th>Approvals</th><th>Exits</th><th>Account controls</th></tr></thead><tbody>
        @foreach($securityUsers as $guard)
            <tr><td><strong>{{ $guard->name }}</strong><small>{{ $guard->email }}</small></td><td>{{ $guard->is_active ? 'Active' : 'Inactive' }}</td><td>{{ $guard->last_login_at?->format('d M Y, g:i A') ?? 'Never' }}</td><td>{{ $guard->gateTransactions()->where('subject_type', 'visitor')->where('direction', 'entry')->count() }}</td><td>{{ $guard->gateTransactions()->where('subject_type', 'visitor')->where('direction', 'exit')->count() }}</td><td>
                <form method="POST" action="{{ route('admin.security.personnel.update', $guard) }}" class="decision-form">@csrf @method('PUT')<input name="name" aria-label="Guard name" value="{{ $guard->name }}" required><select name="is_active" aria-label="Account status"><option value="1" @selected($guard->is_active)>Active</option><option value="0" @selected(!$guard->is_active)>Inactive</option></select><button class="button button-secondary button-small" type="submit">Save</button></form>
                <details><summary>Reset password</summary><form method="POST" action="{{ route('admin.security.personnel.password', $guard) }}" class="decision-form">@csrf @method('PUT')<input type="password" name="password" minlength="12" required placeholder="New password"><input type="password" name="password_confirmation" minlength="12" required placeholder="Confirm password"><button class="button button-secondary button-small" type="submit">Reset</button></form></details>
            </td></tr>
        @endforeach
    </tbody></table></div>
</section>
<section class="panel" style="margin-top:1rem">
    <div class="panel-heading"><div><p class="eyebrow">NEW ACCOUNT</p><h2>Add security personnel</h2></div></div>
    <form method="POST" action="{{ route('admin.security.personnel.store') }}" class="decision-form">@csrf<label class="field">Full name<input name="name" required maxlength="255"></label><label class="field">Email<input name="email" type="email" required maxlength="255"></label><label class="field">Initial password<input name="password" type="password" required minlength="12"></label><button class="button button-primary" type="submit">Create account</button></form>
</section>
<section class="panel" style="margin-top:1rem">
    <div class="panel-heading"><div><p class="eyebrow">SECURITY ACTIVITY REPORT</p><h2>Gate transactions</h2></div></div>
    <form method="GET" class="filter-bar"><select name="security_user_id"><option value="">All personnel</option>@foreach($securityUsers as $guard)<option value="{{ $guard->id }}" @selected((string) request('security_user_id') === (string) $guard->id)>{{ $guard->name }}</option>@endforeach</select><input name="visitor_name" value="{{ request('visitor_name') }}" placeholder="Visitor name"><input name="visitor_id" value="{{ request('visitor_id') }}" placeholder="Visitor ID"><select name="direction"><option value="">All transactions</option><option value="entry" @selected(request('direction') === 'entry')>Entry</option><option value="exit" @selected(request('direction') === 'exit')>Exit</option></select><select name="gate_status"><option value="">Any gate status</option>@foreach(['pending', 'inside', 'exited'] as $status)<option value="{{ $status }}" @selected(request('gate_status') === $status)>{{ ucfirst($status) }}</option>@endforeach</select><select name="visit_status"><option value="">Any visit status</option>@foreach(['pending', 'ongoing_processing', 'on_process', 'done', 'completed'] as $status)<option value="{{ $status }}" @selected(request('visit_status') === $status)>{{ strtoupper(str_replace('_', ' / ', $status)) }}</option>@endforeach</select><label>From <input type="date" name="from" value="{{ request('from') }}"></label><label>To <input type="date" name="to" value="{{ request('to') }}"></label><button class="button button-secondary button-small">Filter</button></form>
    <div class="table-scroll"><table class="data-table"><thead><tr><th>Visitor</th><th>Visitor ID</th><th>Gate</th><th>Entry/exit</th><th>Date/time</th><th>Security personnel</th></tr></thead><tbody>
        @forelse($transactions as $transaction)
            @php($visitor = $visitors->get($transaction->subject_id))
            <tr><td>{{ $visitor?->name ?? 'Visitor record unavailable' }}</td><td>{{ $visitor?->id_number ?? '—' }}</td><td>{{ $transaction->gate?->name }}</td><td>{{ strtoupper($transaction->direction->value) }}</td><td>{{ $transaction->at->format('d M Y, g:i A') }}</td><td>{{ $transaction->actor?->name ?? 'Account removed' }}</td></tr>
        @empty
            <tr><td colspan="6">No visitor gate transactions match these filters.</td></tr>
        @endforelse
    </tbody></table></div>
    <div class="pagination-wrap">{{ $transactions->links() }}</div>
</section>
@endsection
