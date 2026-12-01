@extends('layouts.app')
@section('title', 'Record laboratory entry')
@section('section', 'Laboratory entry')
@section('content')
<div class="page-heading"><div><p class="eyebrow">{{ strtoupper($laboratory->department?->code ?? '') }} LABORATORY</p><h1>Record an entry</h1><p class="muted">Identify each person before entering {{ $laboratory->name }}.</p></div><a class="button button-secondary" href="{{ route('laboratory.dashboard', ['laboratoryCode' => $laboratory->code]) }}">Back to dashboard</a></div>
<section class="panel lab-entry-panel"><form method="POST" action="{{ route('laboratory.entry.store', ['laboratoryCode' => $laboratory->code]) }}" class="form-grid lab-attendance-form" data-lab-identification-form>
    @csrf
    <label class="field field-wide">Identification type<select name="identification_type" required data-lab-identification-type><option value="student" @selected(old('identification_type', 'student') === 'student')>Student</option><option value="faculty" @selected(old('identification_type') === 'faculty')>Faculty</option><option value="staff" @selected(old('identification_type') === 'staff')>Staff</option><option value="visitor" @selected(old('identification_type') === 'visitor')>Visitor</option></select></label>
    <label class="field field-wide">Full name<input name="full_name" required maxlength="255" value="{{ old('full_name') }}"></label>
    <div class="field-wide lab-identification-fields" data-identification-fields="student">
        <label class="field">Student ID number<input name="person_id_number" data-identification-input="student" maxlength="120" value="{{ old('person_id_number') }}"></label>
        <label class="field">Course / Program<input name="course_or_program" data-identification-input="student" maxlength="255" value="{{ old('course_or_program') }}"></label>
        <label class="field">Year level<input name="year_level" data-identification-input="student" maxlength="40" value="{{ old('year_level') }}"></label>
        <label class="field">Section (optional)<input name="section" maxlength="80" value="{{ old('section') }}"></label>
    </div>
    <div class="field-wide lab-identification-fields" data-identification-fields="faculty" hidden>
        <label class="field">Faculty ID<input name="person_id_number" data-identification-input="faculty" maxlength="120" value="{{ old('person_id_number') }}"></label>
        <label class="field">Department<input name="person_department" data-identification-input="faculty" maxlength="255" value="{{ old('person_department') }}"></label>
    </div>
    <div class="field-wide lab-identification-fields" data-identification-fields="staff" hidden>
        <label class="field">Employee ID<input name="person_id_number" data-identification-input="staff" maxlength="120" value="{{ old('person_id_number') }}"></label>
        <label class="field">Office / Department<input name="person_department" data-identification-input="staff" maxlength="255" value="{{ old('person_department') }}"></label>
    </div>
    <div class="field-wide lab-identification-fields" data-identification-fields="visitor" hidden>
        <label class="field">Contact number<input name="contact_number" data-identification-input="visitor" maxlength="40" value="{{ old('contact_number') }}"></label>
        <label class="field">Organization or affiliation (optional)<input name="organization" maxlength="255" value="{{ old('organization') }}"></label>
        <label class="field">Person to visit (optional)<input name="person_to_visit" maxlength="255" value="{{ old('person_to_visit') }}"></label>
    </div>
    <label class="field field-wide">Purpose of laboratory use<input name="purpose" required maxlength="500" value="{{ old('purpose') }}"></label>
    <button class="button button-primary field-wide" type="submit"><i data-lucide="log-in"></i>Submit entry</button>
</form></section>
@endsection
