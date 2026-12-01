@extends('layouts.app')
@section('title', 'Record laboratory exit')
@section('section', 'Laboratory exit')
@section('content')
<div class="page-heading"><div><p class="eyebrow">{{ strtoupper($laboratory->department?->code ?? '') }} LABORATORY</p><h1>Record an exit</h1><p class="muted">Confirm the person's ID number or name to close the active visit.</p></div></div>
<form class="panel lab-exit-search" method="GET"><label class="field">Search by name or ID<input name="search" value="{{ $search }}" maxlength="120" placeholder="Enter name or ID number"></label><button class="button button-primary" type="submit">Search active entries</button></form>
<section class="panel table-panel"><div class="table-scroll"><table class="data-table"><thead><tr><th>PERSON</th><th>TYPE</th><th>ID NUMBER</th><th>ENTRY TIME</th><th>CONFIRM EXIT</th></tr></thead><tbody>
@forelse($records as $record)
<tr><td>{{ $record->full_name }}</td><td>{{ ucfirst($record->identification_type) }}</td><td>{{ $record->person_id_number ?? '—' }}</td><td>{{ $record->entered_at->format('d M Y, g:i A') }}</td><td><form method="POST" action="{{ route('laboratory.exits.confirm', ['laboratoryCode' => $laboratory->code, 'attendance' => $record]) }}" class="lab-exit-confirm" data-confirm="Confirm this person's exit from the laboratory?">@csrf<label class="sr-only">Confirm ID number or full name<input name="identity_confirmation" required maxlength="255" placeholder="ID number or full name"></label><button class="button button-secondary button-small" type="submit">Confirm exit</button></form>@error('identity_confirmation')<small class="field-error">{{ $message }}</small>@enderror</td></tr>
@empty<tr><td colspan="5"><div class="empty-state"><strong>No one is currently inside</strong><span>Active laboratory entries will appear here.</span></div></td></tr>@endforelse
</tbody></table></div><div class="pagination-wrap">{{ $records->links() }}</div></section>
@endsection
