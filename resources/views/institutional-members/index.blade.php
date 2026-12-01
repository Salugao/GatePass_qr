@extends('layouts.app')
@section('title', 'Institutional Members')
@section('section', 'Institutional Members')
@section('content')
<div class="page-heading heading-with-action">
    <div>
        <p class="eyebrow">CAMPUS DIRECTORY</p>
        <h1>Institutional members</h1>
        <p class="muted">Manage member records and private institutional photos.</p>
    </div>
    <a class="button button-secondary" href="{{ route('members.index') }}"><i data-lucide="users-round"></i>Account management</a>
</div>

<div class="institutional-layout">
    <section class="panel institutional-create">
        <div class="panel-heading">
            <div><p class="eyebrow">NEW RECORD</p><h2>Add member</h2></div>
            <i data-lucide="user-round-plus" class="panel-icon"></i>
        </div>
        <form method="POST" action="{{ route('institutional-members.store') }}" enctype="multipart/form-data" class="stack-form">
            @csrf
            <label for="name">Full name</label>
            <input id="name" name="name" value="{{ old('name') }}" required maxlength="160" aria-invalid="{{ $errors->has('name') ? 'true' : 'false' }}">
            @error('name')<small class="field-error">{{ $message }}</small>@enderror

            <label for="institutional_id">Institutional ID</label>
            <input id="institutional_id" name="institutional_id" value="{{ old('institutional_id') }}" required maxlength="80" aria-invalid="{{ $errors->has('institutional_id') ? 'true' : 'false' }}">
            @error('institutional_id')<small class="field-error">{{ $message }}</small>@enderror

            <div class="form-two">
                <label class="field">Member type
                    <select name="type" required aria-invalid="{{ $errors->has('type') ? 'true' : 'false' }}">
                        @foreach(\App\Enums\MemberType::cases() as $type)
                            <option value="{{ $type->value }}" @selected(old('type', 'student') === $type->value)>{{ ucfirst($type->value) }}</option>
                        @endforeach
                    </select>
                    @error('type')<small class="field-error">{{ $message }}</small>@enderror
                </label>
                <label class="field">Enrollment / employment
                    <select name="enrollment_status" required aria-invalid="{{ $errors->has('enrollment_status') ? 'true' : 'false' }}">
                        @foreach(\App\Enums\EnrollmentStatus::cases() as $status)
                            <option value="{{ $status->value }}" @selected(old('enrollment_status', 'active') === $status->value)>{{ ucfirst($status->value) }}</option>
                        @endforeach
                    </select>
                    @error('enrollment_status')<small class="field-error">{{ $message }}</small>@enderror
                </label>
            </div>

            <label for="department">Department</label>
            <input id="department" name="department" value="{{ old('department') }}" maxlength="160" aria-invalid="{{ $errors->has('department') ? 'true' : 'false' }}">
            @error('department')<small class="field-error">{{ $message }}</small>@enderror

            <label for="photo">Institutional photo <span class="muted">(JPEG, PNG, or WebP; up to 2 MB)</span></label>
            <input id="photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp" aria-invalid="{{ $errors->has('photo') ? 'true' : 'false' }}">
            @error('photo')<small class="field-error">{{ $message }}</small>@enderror

            <button class="button button-primary button-wide" type="submit">Add member <i data-lucide="arrow-right"></i></button>
        </form>
    </section>

    <section class="member-list-panel">
        <div class="panel-heading list-heading">
            <div><p class="eyebrow">DIRECTORY</p><h2>Members <span class="count-badge">{{ $members->total() }}</span></h2></div>
            <form class="search-form" method="GET" action="{{ route('institutional-members.index') }}">
                <i data-lucide="search"></i>
                <input aria-label="Search members" name="q" value="{{ request('q') }}" placeholder="Name, ID, or department">
                <button class="icon-button" type="submit" title="Search"><i data-lucide="arrow-right"></i></button>
            </form>
        </div>
        <div class="institutional-member-list">
            @forelse($members as $member)
                <a class="institutional-member-row" href="{{ route('institutional-members.show', $member) }}">
                    @if($member->photo_url)
                        <img class="institutional-avatar" src="{{ route('institutional-members.photo', $member) }}" alt="">
                    @else
                        <span class="institutional-avatar institutional-avatar-placeholder">{{ mb_substr($member->name, 0, 1) }}</span>
                    @endif
                    <span class="institutional-member-main">
                        <strong>{{ $member->name }}</strong>
                        <small>{{ $member->institutional_id }} · {{ ucfirst($member->type->value) }} · {{ $member->department ?: 'No department' }}</small>
                    </span>
                    <span class="status-pill {{ $member->enrollment_status === \App\Enums\EnrollmentStatus::Active ? 'status-approved' : 'status-denied' }}">{{ ucfirst($member->enrollment_status->value) }}</span>
                    <i data-lucide="chevron-right" class="institutional-member-arrow"></i>
                </a>
            @empty
                <div class="empty-state"><i data-lucide="users-round"></i><strong>No institutional members found</strong><span>Try a different search or add a member record.</span></div>
            @endforelse
        </div>
        <div class="pagination-wrap">{{ $members->links() }}</div>
    </section>
</div>
@endsection
