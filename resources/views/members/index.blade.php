@extends('layouts.app')
@section('title', 'People & Accounts')
@section('section', 'People & Accounts')
@section('content')
<div class="page-heading heading-with-action">
    <div>
        <p class="eyebrow">CAMPUS ACCOUNTS</p>
        <h1>People & Accounts</h1>
        <p class="muted">Campus members and operator accounts.</p>
    </div>
    <a class="button button-secondary" href="{{ route('institutional-members.index') }}"><i data-lucide="contact-round"></i>Institutional members</a>
</div>
<div class="members-layout">
    <section class="panel member-create-panel">
        <div class="panel-heading">
            <div><p class="eyebrow">NEW ACCOUNT</p><h2>Create account</h2></div>
            <i data-lucide="user-round-plus" class="panel-icon"></i>
        </div>
        <form method="POST" action="{{ route('members.store') }}" enctype="multipart/form-data" class="stack-form">
            @csrf
            <label for="name">Full name</label>
            <input id="name" name="name" value="{{ old('name') }}" required maxlength="160" aria-invalid="{{ $errors->has('name') ? 'true' : 'false' }}" @class(['input-invalid' => $errors->has('name')])>
            @error('name')<small class="field-error">{{ $message }}</small>@enderror

            <label for="email">Campus email</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" required maxlength="255" aria-invalid="{{ $errors->has('email') ? 'true' : 'false' }}" @class(['input-invalid' => $errors->has('email')])>
            @error('email')<small class="field-error">{{ $message }}</small>@enderror

            <label for="temporary_password">Temporary password</label>
            <input id="temporary_password" name="temporary_password" type="password" minlength="12" autocomplete="new-password" required aria-invalid="{{ $errors->has('temporary_password') ? 'true' : 'false' }}" @class(['input-invalid' => $errors->has('temporary_password')])>
            @error('temporary_password')<small class="field-error">{{ $message }}</small>@enderror

            <div class="form-two">
                <label for="role">Role
                    <select id="role" name="role" data-account-role required aria-invalid="{{ $errors->has('role') ? 'true' : 'false' }}" @class(['input-invalid' => $errors->has('role')])>
                        @foreach(['student', 'faculty', 'staff', 'visitor', 'security', 'laboratory', 'office', 'administrator'] as $role)
                            <option value="{{ $role }}" @selected(old('role', 'student') === $role)>{{ ucfirst($role) }}</option>
                        @endforeach
                    </select>
                    @error('role')<small class="field-error">{{ $message }}</small>@enderror
                </label>
                <label for="status">Status
                    <select id="status" name="status" required aria-invalid="{{ $errors->has('status') ? 'true' : 'false' }}" @class(['input-invalid' => $errors->has('status')])>
                        @foreach(\App\Enums\UserStatus::cases() as $status)
                            <option value="{{ $status->value }}" @selected(old('status', 'active') === $status->value)>{{ ucfirst($status->value) }}</option>
                        @endforeach
                    </select>
                    @error('status')<small class="field-error">{{ $message }}</small>@enderror
                </label>
            </div>

            <label for="department">Department</label>
            <input id="department" name="department" value="{{ old('department') }}" maxlength="160" aria-invalid="{{ $errors->has('department') ? 'true' : 'false' }}" @class(['input-invalid' => $errors->has('department')])>
            @error('department')<small class="field-error">{{ $message }}</small>@enderror

            <div class="member-only-fields" data-member-fields>
                <label for="id_number">Institutional ID number</label>
                <input id="id_number" name="id_number" value="{{ old('id_number') }}" maxlength="80" aria-invalid="{{ $errors->has('id_number') ? 'true' : 'false' }}" @class(['input-invalid' => $errors->has('id_number')])>
                @error('id_number')<small class="field-error">{{ $message }}</small>@enderror

                <label for="photo">Profile photo</label>
                <input id="photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp" aria-invalid="{{ $errors->has('photo') ? 'true' : 'false' }}" @class(['input-invalid' => $errors->has('photo')])>
                @error('photo')<small class="field-error">{{ $message }}</small>@enderror

                <fieldset class="zone-fieldset">
                    <legend>Facility authorization</legend>
                    <label class="check-row"><input type="checkbox" name="zones[]" value="laboratory"><span>Laboratory access</span></label>
                    <label class="check-row"><input type="checkbox" name="zones[]" value="office"><span>Office access</span></label>
                </fieldset>
            </div>
            <div data-visitor-fields hidden>
                <label for="visitor_contact_number">Visitor contact number</label>
                <input id="visitor_contact_number" name="visitor_contact_number" value="{{ old('visitor_contact_number') }}" maxlength="40" aria-invalid="{{ $errors->has('visitor_contact_number') ? 'true' : 'false' }}" @class(['input-invalid' => $errors->has('visitor_contact_number')])>
                @error('visitor_contact_number')<small class="field-error">{{ $message }}</small>@enderror

                <label for="visitor_id_type">Identification type</label>
                <select id="visitor_id_type" name="visitor_id_type" aria-invalid="{{ $errors->has('visitor_id_type') ? 'true' : 'false' }}" @class(['input-invalid' => $errors->has('visitor_id_type')])>
                    @foreach(['government' => 'Government ID', 'school' => 'School ID', 'passport' => 'Passport', 'other' => 'Other'] as $value => $label)
                        <option value="{{ $value }}" @selected(old('visitor_id_type') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('visitor_id_type')<small class="field-error">{{ $message }}</small>@enderror

                <label for="visitor_id_number">Identification number</label>
                <input id="visitor_id_number" name="visitor_id_number" value="{{ old('visitor_id_number') }}" maxlength="100" aria-invalid="{{ $errors->has('visitor_id_number') ? 'true' : 'false' }}" @class(['input-invalid' => $errors->has('visitor_id_number')])>
                @error('visitor_id_number')<small class="field-error">{{ $message }}</small>@enderror
            </div>
            <button class="button button-primary button-wide" type="submit">Create account <i data-lucide="arrow-right"></i></button>
        </form>
    </section>

    <section class="member-list-panel">
        <div class="panel-heading list-heading">
            <div><p class="eyebrow">CAMPUS DIRECTORY</p><h2>Accounts <span class="count-badge">{{ $members->total() }}</span></h2></div>
            <form class="search-form" method="GET">
                <i data-lucide="search"></i>
                <input aria-label="Search accounts" name="q" value="{{ request('q') }}" placeholder="Name, email or ID">
                <button class="icon-button" type="submit" title="Search"><i data-lucide="arrow-right"></i></button>
            </form>
        </div>
        <div class="member-list">
            @forelse($members as $member)
                <article class="member-row">
                    <div class="member-summary">
                        <span class="avatar">{{ mb_substr($member->name, 0, 1) }}</span>
                        <div class="member-name">
                            <strong>{{ $member->name }}</strong>
                            <small>{{ $member->email }} · {{ ucfirst($member->role) }}</small>
                            <small>{{ $member->id_number }} · Created {{ $member->created_at->format('Y-m-d H:i') }} · Updated {{ $member->updated_at->format('Y-m-d H:i') }}</small>
                            @if($member->visitor)
                                <small>{{ $member->visitor->contact_number }} · {{ ucfirst($member->visitor->id_type) }} ID {{ $member->visitor->id_number }}</small>
                            @endif
                        </div>
                        <span class="status-pill {{ $member->is_active ? 'status-approved' : 'status-denied' }}">{{ ucfirst($member->status->value) }}</span>
                    </div>
                    <div class="member-actions">
                        @unless(auth()->user()->is($member))
                            <form method="POST" action="{{ route('members.deactivate', $member) }}">
                                @csrf
                                @method('PATCH')
                                <button class="button button-small button-danger" type="submit" @disabled(! $member->is_active)>Deactivate</button>
                            </form>
                        @endunless
                        <details class="edit-member">
                            <summary class="button button-small button-quiet"><i data-lucide="pencil"></i>Edit</summary>
                            <form method="POST" action="{{ route('members.update', $member) }}" enctype="multipart/form-data" class="edit-member-form">
                                @csrf
                                @method('PUT')
                                <label class="field">Full name
                                    <input name="name" value="{{ $member->name }}" required maxlength="160" aria-invalid="{{ $errors->has('name') ? 'true' : 'false' }}" @class(['input-invalid' => $errors->has('name')])>
                                    @error('name')<small class="field-error">{{ $message }}</small>@enderror
                                </label>
                                <label class="field">Email
                                    <input name="email" type="email" value="{{ $member->email }}" required maxlength="255" aria-invalid="{{ $errors->has('email') ? 'true' : 'false' }}" @class(['input-invalid' => $errors->has('email')])>
                                    @error('email')<small class="field-error">{{ $message }}</small>@enderror
                                </label>
                                <div class="form-two">
                                    <label>Role
                                        <select name="role" required aria-invalid="{{ $errors->has('role') ? 'true' : 'false' }}" @class(['input-invalid' => $errors->has('role')])>
                                            @foreach(['student', 'faculty', 'staff', 'security', 'laboratory', 'office', 'administrator', ...($member->role === 'visitor' ? ['visitor'] : [])] as $role)
                                                <option value="{{ $role }}" @selected($member->role === $role)>{{ ucfirst($role) }}</option>
                                            @endforeach
                                        </select>
                                        @error('role')<small class="field-error">{{ $message }}</small>@enderror
                                    </label>
                                    <label>Status
                                        <select name="status" required aria-invalid="{{ $errors->has('status') ? 'true' : 'false' }}" @class(['input-invalid' => $errors->has('status')])>
                                            @foreach(\App\Enums\UserStatus::cases() as $status)
                                                <option value="{{ $status->value }}" @selected($member->status === $status)>{{ ucfirst($status->value) }}</option>
                                            @endforeach
                                        </select>
                                        @error('status')<small class="field-error">{{ $message }}</small>@enderror
                                    </label>
                                </div>
                                <label class="field">Department
                                    <input name="department" value="{{ $member->department }}" maxlength="160" aria-invalid="{{ $errors->has('department') ? 'true' : 'false' }}" @class(['input-invalid' => $errors->has('department')])>
                                    @error('department')<small class="field-error">{{ $message }}</small>@enderror
                                </label>
                                <label class="field">Institutional ID
                                    <input name="id_number" value="{{ $member->id_number }}" maxlength="80" aria-invalid="{{ $errors->has('id_number') ? 'true' : 'false' }}" @class(['input-invalid' => $errors->has('id_number')])>
                                    @error('id_number')<small class="field-error">{{ $message }}</small>@enderror
                                </label>
                                <label class="field">Replace photo
                                    <input name="photo" type="file" accept="image/jpeg,image/png,image/webp" aria-invalid="{{ $errors->has('photo') ? 'true' : 'false' }}" @class(['input-invalid' => $errors->has('photo')])>
                                    @error('photo')<small class="field-error">{{ $message }}</small>@enderror
                                </label>
                                @if($member->visitor)
                                    <label class="field">Visitor contact number
                                        <input name="visitor_contact_number" value="{{ $member->visitor->contact_number }}" maxlength="40" required>
                                    </label>
                                    <label class="field">Identification type
                                        <select name="visitor_id_type" required>
                                            @foreach(['government' => 'Government ID', 'school' => 'School ID', 'passport' => 'Passport', 'other' => 'Other'] as $value => $label)
                                                <option value="{{ $value }}" @selected($member->visitor->id_type === $value)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <label class="field">Identification number
                                        <input name="visitor_id_number" value="{{ $member->visitor->id_number }}" maxlength="100" required>
                                    </label>
                                @endif
                                <fieldset class="zone-fieldset">
                                    <legend>Facility authorization</legend>
                                    <label class="check-row"><input type="checkbox" name="zones[]" value="laboratory" @checked($member->zoneAuthorizations->contains('zone', 'laboratory'))><span>Laboratory</span></label>
                                    <label class="check-row"><input type="checkbox" name="zones[]" value="office" @checked($member->zoneAuthorizations->contains('zone', 'office'))><span>Office</span></label>
                                </fieldset>
                                <button class="button button-primary" type="submit">Save changes</button>
                            </form>
                        </details>
                        <details class="edit-member">
                            <summary class="button button-small button-quiet">Reset password</summary>
                            <form method="POST" action="{{ route('members.password', $member) }}" class="edit-member-form">
                                @csrf
                                @method('PUT')
                                <label class="field">Temporary password
                                    <input name="temporary_password" type="password" minlength="12" maxlength="128" autocomplete="new-password" required>
                                </label>
                                <label class="field">Confirm temporary password
                                    <input name="temporary_password_confirmation" type="password" minlength="12" maxlength="128" autocomplete="new-password" required>
                                </label>
                                <button class="button button-primary" type="submit">Reset and require password change</button>
                            </form>
                        </details>
                    </div>
                </article>
            @empty
                <div class="empty-state"><i data-lucide="users-round"></i><strong>No account records found</strong><span>Try a different search or create the first account.</span></div>
            @endforelse
        </div>
        <div class="pagination-wrap">{{ $members->links() }}</div>
    </section>
</div>
@endsection
