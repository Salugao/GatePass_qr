@extends('layouts.app')
@section('title', $member->name)
@section('section', 'Institutional Members')
@section('content')
<div class="page-heading">
    <div>
        <p class="eyebrow">INSTITUTIONAL MEMBER</p>
        <h1>{{ $member->name }}</h1>
        <p class="muted">{{ $member->institutional_id }} · {{ ucfirst($member->type->value) }}</p>
    </div>
    <a class="button button-secondary" href="{{ route('institutional-members.index') }}"><i data-lucide="arrow-left"></i>Back to members</a>
</div>

<div class="institutional-detail-grid">
    <section class="panel institutional-profile">
        <div class="institutional-profile-photo">
            @if($photoExists)
                <img src="{{ route('institutional-members.photo', $member) }}" alt="{{ $member->name }}">
            @else
                <span>{{ mb_substr($member->name, 0, 1) }}</span>
            @endif
        </div>
        <div class="institutional-profile-meta">
            <span class="status-pill {{ $member->enrollment_status === \App\Enums\EnrollmentStatus::Active ? 'status-approved' : 'status-denied' }}">{{ ucfirst($member->enrollment_status->value) }}</span>
            <strong>{{ $member->department ?: 'Department not set' }}</strong>
            <small>{{ $member->user ? 'Linked sign-in account: '.$member->user->email : 'No sign-in account is linked yet' }}</small>
            <small>Created {{ $member->created_at->format('Y-m-d H:i') }} · Updated {{ $member->updated_at->format('Y-m-d H:i') }}</small>
        </div>
    </section>

    <section class="panel institutional-edit-panel">
        <div class="panel-heading"><div><p class="eyebrow">MEMBER RECORD</p><h2>Update details</h2></div></div>
        <form method="POST" action="{{ route('institutional-members.update', $member) }}" enctype="multipart/form-data" class="stack-form">
            @csrf
            @method('PUT')
            <label for="name">Full name</label>
            <input id="name" name="name" value="{{ $member->name }}" required maxlength="160" aria-invalid="{{ $errors->has('name') ? 'true' : 'false' }}">
            @error('name')<small class="field-error">{{ $message }}</small>@enderror

            <label for="type">Member type</label>
            <select id="type" name="type" required aria-invalid="{{ $errors->has('type') ? 'true' : 'false' }}">
                @foreach(\App\Enums\MemberType::cases() as $type)
                    <option value="{{ $type->value }}" @selected($member->type === $type)>{{ ucfirst($type->value) }}</option>
                @endforeach
            </select>
            @error('type')<small class="field-error">{{ $message }}</small>@enderror

            <label for="department">Department</label>
            <input id="department" name="department" value="{{ $member->department }}" maxlength="160" aria-invalid="{{ $errors->has('department') ? 'true' : 'false' }}">
            @error('department')<small class="field-error">{{ $message }}</small>@enderror

            <label for="enrollment_status">Enrollment / employment status</label>
            <select id="enrollment_status" name="enrollment_status" required aria-invalid="{{ $errors->has('enrollment_status') ? 'true' : 'false' }}">
                @foreach(\App\Enums\EnrollmentStatus::cases() as $status)
                    <option value="{{ $status->value }}" @selected($member->enrollment_status === $status)>{{ ucfirst($status->value) }}</option>
                @endforeach
            </select>
            @error('enrollment_status')<small class="field-error">{{ $message }}</small>@enderror

            <label for="photo">Institutional photo <span class="muted">(JPEG, PNG, or WebP; up to 2 MB)</span></label>
            <input id="photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp" aria-invalid="{{ $errors->has('photo') ? 'true' : 'false' }}">
            @error('photo')<small class="field-error">{{ $message }}</small>@enderror

            <button class="button button-primary" type="submit">Save member details</button>
        </form>
    </section>

</div>
@endsection
