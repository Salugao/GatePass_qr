<?php

use App\Models\AccessEvent;
use App\Models\GateAlert;
use App\Models\GatePass;
use App\Models\LabAccessLog;
use App\Models\LabClassSchedule;
use App\Models\Laboratory;
use App\Models\LaboratoryAttendance;
use App\Models\LabPermit;
use App\Models\Member;
use App\Models\Office;
use App\Models\OfficeAccessLog;
use App\Models\User;
use App\Models\VisitorRegistration;
use App\Services\CredentialTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(today()->setTime(10, 0));
});

function labOfficeDigitalId(User $holder, array $memberAttributes = []): array
{
    $institutionalId = $holder->id_number ?? 'TEST-ID-'.$holder->id;
    if ($holder->id_number === null) {
        $holder->update(['id_number' => $institutionalId]);
    }

    $member = Member::factory()->create(array_merge([
        'institutional_id' => $institutionalId,
        'name' => $holder->name,
        'type' => $holder->role,
    ], $memberAttributes));

    return compact('member');
}

function postZoneScan(TestCase $test, User $actor, User $holder, string $zone, array $data = []): TestResponse
{
    if ($actor->role === 'office' && isset($data['officeId'])) {
        $test->withSession(['office_workspace_id' => $data['officeId']]);
    }
    if ($actor->role === 'laboratory' && isset($data['laboratoryId'])) {
        $test->withSession(['laboratory_workspace_id' => $actor->laboratory_id]);
    }

    return $test->actingAs($actor)->postJson(route('scanner.verify'), array_merge([
        'token' => app(CredentialTokenService::class)->forMobileAccount($holder->id),
        'zone' => $zone,
        'location' => 'Test location',
        'deviceId' => (string) Str::uuid(),
        'scanId' => (string) Str::uuid(),
    ], $data));
}

it('requires a lab schedule or permit and confirms all required safety equipment', function () {
    $laboratory = Laboratory::factory()->create(['safety_checklist' => ['lab_coat', 'safety_goggles']]);
    $actor = User::factory()->create(['role' => 'laboratory', 'laboratory_id' => $laboratory->id]);
    $holder = User::factory()->create(['role' => 'faculty']);
    $fixture = labOfficeDigitalId($holder);

    postZoneScan($this, $actor, $holder, 'laboratory', [
        'laboratoryId' => $laboratory->id,
    ])->assertUnprocessable()->assertJsonPath('message', 'No Lab Permit: no active class schedule or approved permit covers this lab and time.');

    LabClassSchedule::factory()->create([
        'member_id' => $fixture['member']->id,
        'laboratory_id' => $laboratory->id,
        'day_of_week' => now()->dayOfWeekIso,
        'starts_at' => '09:00:00',
        'ends_at' => '11:00:00',
    ]);

    postZoneScan($this, $actor, $holder, 'laboratory', [
        'laboratoryId' => $laboratory->id,
    ])->assertUnprocessable()->assertJsonPath('message', 'Confirm all required safety equipment before entering the laboratory.');

    postZoneScan($this, $actor, $holder, 'laboratory', [
        'laboratoryId' => $laboratory->id,
        'safety_checklist' => ['lab_coat', 'safety_goggles'],
    ])->assertOk()->assertJsonPath('direction', 'entry');

    $attendance = LaboratoryAttendance::query()
        ->where('laboratory_id', $laboratory->id)
        ->where('person_id_number', $fixture['member']->institutional_id)
        ->firstOrFail();

    expect(LabAccessLog::query()->where('result', 'denied')->count())->toBe(2)
        ->and(LabAccessLog::query()->where('result', 'allowed')->count())->toBe(1)
        ->and($attendance->full_name)->toBe($fixture['member']->name)
        ->and($attendance->identification_type)->toBe('faculty')
        ->and($attendance->person_department)->toBe($fixture['member']->department)
        ->and($attendance->purpose)->toBe('QR-verified laboratory entry')
        ->and($attendance->status)->toBe('inside');
});

it('accepts a current special research permit and alerts when laboratory capacity is full', function () {
    $laboratory = Laboratory::factory()->create(['capacity' => 1]);
    $actor = User::factory()->create(['role' => 'laboratory', 'laboratory_id' => $laboratory->id]);
    $holder = User::factory()->create(['role' => 'faculty']);
    $fixture = labOfficeDigitalId($holder);
    LabPermit::factory()->create([
        'member_id' => $fixture['member']->id,
        'laboratory_id' => $laboratory->id,
        'status' => 'approved',
        'valid_from' => now()->subMinute(),
        'valid_until' => now()->addHour(),
    ]);

    postZoneScan($this, $actor, $holder, 'laboratory', [
        'laboratoryId' => $laboratory->id,
        'safety_checklist' => ['lab_coat', 'safety_goggles'],
    ])->assertOk()->assertJsonPath('authorization', 'permit');

    $occupant = Member::factory()->create();
    LabAccessLog::factory()->create([
        'member_id' => $occupant->id,
        'laboratory_id' => $laboratory->id,
        'direction' => 'entry',
    ]);
    $secondHolder = User::factory()->create(['role' => 'faculty']);
    $secondFixture = labOfficeDigitalId($secondHolder);
    LabPermit::factory()->create([
        'member_id' => $secondFixture['member']->id,
        'laboratory_id' => $laboratory->id,
        'status' => 'approved',
    ]);

    postZoneScan($this, $actor, $secondHolder, 'laboratory', [
        'laboratoryId' => $laboratory->id,
        'safety_checklist' => ['lab_coat', 'safety_goggles'],
    ])->assertUnprocessable()
        ->assertJsonPath('capacityAlert', true)
        ->assertJsonPath('message', 'Room capacity full. Notify the laboratory officer.');

    expect(GateAlert::query()->where('type', 'lab_capacity')->count())->toBe(1);
});

it('flags confidential-office attempts and requires an after-hours reason for staff entry', function () {
    $officeActor = User::factory()->create(['role' => 'office']);
    $student = User::factory()->create(['role' => 'faculty']);
    $studentFixture = labOfficeDigitalId($student);
    $confidentialOffice = Office::query()->where('code', 'ALUMNI')->firstOrFail();
    $confidentialOffice->update(['is_confidential' => true, 'restricted_roles' => ['faculty']]);

    postZoneScan($this, $officeActor, $student, 'office', [
        'officeId' => $confidentialOffice->id,
        'location' => $confidentialOffice->name,
    ])->assertUnprocessable()->assertJsonPath('flagged', true);

    expect(GateAlert::query()->where('type', 'confidential_office_restricted_access')->exists())->toBeTrue()
        ->and(OfficeAccessLog::query()->where('result', 'denied')->exists())->toBeTrue();

    config(['office_access.closing_time' => '09:59:59']);
    $staff = User::factory()->create(['role' => 'staff']);
    $staffFixture = labOfficeDigitalId($staff);
    $regularOffice = $confidentialOffice;

    postZoneScan($this, $officeActor, $staff, 'office', [
        'officeId' => $regularOffice->id,
        'location' => $regularOffice->name,
    ])->assertUnprocessable()
        ->assertJsonPath('message', 'A reason of at least 8 characters is required for after-hours staff entry.');
    expect(OfficeAccessLog::query()->latest('id')->value('flags'))
        ->toHaveKey('reason', 'after_hours_reason_required');

    postZoneScan($this, $officeActor, $staff, 'office', [
        'officeId' => $regularOffice->id,
        'location' => $regularOffice->name,
        'after_hours_reason' => 'Approved evening maintenance.',
    ])->assertOk()->assertJsonPath('direction', 'entry');

    expect(OfficeAccessLog::query()->where('result', 'allowed')->latest('id')->value('flags'))
        ->toHaveKey('after_hours_reason', 'Approved evening maintenance.');
});

it('warns when a checked-in visitor pass is scanned at the wrong office', function () {
    $actor = User::factory()->create(['role' => 'office']);
    $destination = Office::query()->where('code', 'REG')->firstOrFail();
    $destination->update(['name' => 'Registrar']);
    $selectedOffice = Office::query()->where('code', 'DEAN')->firstOrFail();
    $selectedOffice->update(['name' => 'Finance']);
    $registration = VisitorRegistration::query()->create([
        'tracking_code' => (string) Str::uuid(),
        'name' => 'Taylor Visitor',
        'contact_number' => '09170000000',
        'id_type' => 'passport',
        'id_number' => 'P-12345',
        'purpose' => 'Collect records',
        'destination' => $destination->name,
        'destination_office_id' => $destination->id,
        'visit_date' => today(),
        'status' => 'approved',
        'gate_status' => 'inside',
    ]);
    $pass = GatePass::query()->create([
        'visitor_registration_id' => $registration->id,
        'pass_uuid' => (string) Str::uuid(),
        'status' => 'active',
        'valid_from' => now()->subHour(),
        'expires_at' => now()->addHour(),
        'entered_at' => now()->subMinutes(10),
    ]);

    $this->actingAs($actor)->withSession(['office_workspace_id' => $selectedOffice->id])->postJson(route('scanner.verify'), [
        'token' => app(CredentialTokenService::class)->forGatePass($pass->id, $pass->expires_at),
        'zone' => 'office',
        'location' => $selectedOffice->name,
        'officeId' => $selectedOffice->id,
        'deviceId' => (string) Str::uuid(),
        'scanId' => (string) Str::uuid(),
    ])->assertUnprocessable()
        ->assertJsonPath('warning', true)
        ->assertJsonPath('message', 'This pass is restricted to Registrar.');

    expect(OfficeAccessLog::query()->latest('id')->value('result'))->toBe('denied')
        ->and(OfficeAccessLog::query()->latest('id')->value('flags'))->toHaveKey('reason', 'destination_mismatch');
});

it('approves and logs an office walk-in and keeps laboratory and office log endpoints separated', function () {
    $officeActor = User::factory()->create(['role' => 'office']);
    $office = Office::query()->where('code', 'ALUMNI')->firstOrFail();

    $this->actingAs($officeActor)->withSession(['office_workspace_id' => $office->id])->postJson(route('api.office.walk-ins'), [
        'office_id' => $office->id,
        'name' => 'Walk-in Guest',
        'contact_number' => '09171112222',
        'id_type' => 'government',
        'id_number' => 'WALK-1',
        'purpose' => 'Submit documents',
    ])->assertCreated()->assertJsonPath('manual', true);

    expect(OfficeAccessLog::query()->whereNull('member_id')->where('result', 'allowed')->exists())->toBeTrue()
        ->and(AccessEvent::query()->where('credential_type', 'manual_visitor')->exists())->toBeTrue();

    $laboratory = Laboratory::factory()->create(['must_change_password' => false]);
    $labActor = User::factory()->create(['role' => 'laboratory', 'laboratory_id' => $laboratory->id]);
    LabAccessLog::factory()->create(['laboratory_id' => $laboratory->id]);

    $this->actingAs($labActor)->withSession(['laboratory_workspace_id' => $laboratory->id])->getJson(route('api.laboratory.access-logs'))
        ->assertOk()->assertJsonCount(1, 'logs');
    $this->getJson(route('api.office.access-logs'))->assertForbidden();

    $this->actingAs($officeActor)->getJson(route('api.office.access-logs'))
        ->assertOk()->assertJsonCount(1, 'logs');
    $this->getJson(route('api.laboratory.access-logs'))->assertForbidden();
});
