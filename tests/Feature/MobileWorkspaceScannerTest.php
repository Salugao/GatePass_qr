<?php

use App\Models\AccessEvent;
use App\Models\GateAlert;
use App\Models\LabAccessLog;
use App\Models\Laboratory;
use App\Models\LaboratoryAttendance;
use App\Models\LabPermit;
use App\Models\Member;
use App\Models\Office;
use App\Models\OfficeAccessLog;
use App\Models\User;
use App\Models\Visitor;
use App\Models\VisitorRegistration;
use App\Services\CredentialTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('records laboratory attendance inside the token-assigned laboratory', function () {
    $this->travelTo('2026-11-28 10:00:00');
    $laboratory = Laboratory::factory()->create(['password_hash' => Hash::make('LabWorkspace!123')]);
    $otherLaboratory = Laboratory::factory()->create(['password_hash' => Hash::make('OtherWorkspace!123')]);
    $scanner = User::factory()->create([
        'role' => 'laboratory',
        'laboratory_id' => $laboratory->id,
        'email' => 'lab-mobile@campus.test',
    ]);
    $member = Member::factory()->create([
        'type' => 'student',
        'institutional_id' => 'LAB-STUDENT-01',
        'name' => 'Lab Student',
    ]);
    $holder = User::factory()->create([
        'role' => 'student',
        'id_number' => $member->institutional_id,
        'name' => $member->name,
    ]);
    LabPermit::factory()->create([
        'member_id' => $member->id,
        'laboratory_id' => $laboratory->id,
        'status' => 'approved',
        'valid_from' => now()->subDay(),
        'valid_until' => now()->addDay(),
    ]);
    $login = $this->postJson('/api/mobile/login', [
        'laboratory_id' => $laboratory->id,
        'password' => 'LabWorkspace!123',
    ])->assertCreated()
        ->assertJsonPath('data.workspace.id', $laboratory->id);
    $payload = [
        'token' => app(CredentialTokenService::class)->forMobileAccount($holder->id),
        'deviceId' => (string) Str::uuid(),
        'scanId' => (string) Str::uuid(),
        'laboratoryId' => $otherLaboratory->id,
        'zone' => 'campus',
        'safety_checklist' => ['lab_coat', 'safety_goggles'],
    ];

    $this->withToken($login->json('access_token'))->postJson('/api/mobile/laboratory/scan', $payload)
        ->assertOk()
        ->assertJsonPath('allowed', true)
        ->assertJsonPath('direction', 'entry');

    $this->withToken($login->json('access_token'))->getJson('/api/mobile/laboratory/workspace')
        ->assertOk()
        ->assertJsonPath('data.id', $laboratory->id);
    $this->withToken($login->json('access_token'))->getJson('/api/mobile/laboratory/active-attendance')
        ->assertOk()
        ->assertJsonFragment(['person_id_number' => $member->institutional_id]);
    $this->withToken($login->json('access_token'))->getJson('/api/mobile/laboratory/scan-history')
        ->assertOk()
        ->assertJsonFragment(['id_number' => $member->institutional_id]);

    expect(LabAccessLog::query()->where('laboratory_id', $laboratory->id)->count())->toBe(1)
        ->and(LabAccessLog::query()->where('laboratory_id', $otherLaboratory->id)->count())->toBe(0)
        ->and(LaboratoryAttendance::query()->where('laboratory_id', $laboratory->id)->where('status', 'inside')->count())->toBe(1)
        ->and(AccessEvent::query()->where('scan_uuid', $payload['scanId'])->value('credential_type'))->toBe('member_account');

    $this->actingAs($scanner)->withSession(['laboratory_workspace_id' => $laboratory->id])
        ->get(route('laboratory.dashboard', $laboratory->code))
        ->assertOk()
        ->assertSee($member->name)
        ->assertSee($member->institutional_id);
});

it('scopes office member scans and activity to the authenticated office', function () {
    $this->travelTo('2026-11-28 10:00:00');
    $office = Office::query()->where('code', 'GUIDE')->firstOrFail();
    $office->forceFill(['password_hash' => Hash::make('GuidanceWorkspace!123')])->save();
    $otherOffice = Office::query()->where('code', 'DEAN')->firstOrFail();
    $scanner = User::factory()->create([
        'role' => 'office',
        'email' => 'office-mobile@campus.test',
        'password' => 'OfficeAccount!123',
    ]);
    $member = Member::factory()->create([
        'type' => 'staff',
        'institutional_id' => 'OFFICE-STAFF-01',
        'name' => 'Office Staff Member',
    ]);
    $holder = User::factory()->create([
        'role' => 'staff',
        'id_number' => $member->institutional_id,
        'name' => $member->name,
    ]);
    $login = $this->postJson('/api/mobile/login', [
        'login' => $scanner->email,
        'password' => 'OfficeAccount!123',
        'office_id' => $office->id,
        'office_password' => 'GuidanceWorkspace!123',
    ])->assertCreated()
        ->assertJsonPath('data.workspace.id', $office->id);

    $scanUuid = (string) Str::uuid();
    $this->withToken($login->json('access_token'))->postJson('/api/mobile/office/scan', [
        'token' => app(CredentialTokenService::class)->forMobileAccount($holder->id),
        'deviceId' => (string) Str::uuid(),
        'scanId' => $scanUuid,
        'officeId' => $otherOffice->id,
        'zone' => 'laboratory',
    ])->assertOk()
        ->assertJsonPath('allowed', true)
        ->assertJsonPath('direction', 'entry');

    $this->withToken($login->json('access_token'))->getJson('/api/mobile/office/scan-history')
        ->assertOk()
        ->assertJsonFragment(['id_number' => $member->institutional_id]);
    $this->withToken($login->json('access_token'))->getJson('/api/mobile/office/workspace')
        ->assertOk()
        ->assertJsonPath('data.id', $office->id);

    expect(OfficeAccessLog::query()->where('office_id', $office->id)->count())->toBe(1)
        ->and(OfficeAccessLog::query()->where('office_id', $otherOffice->id)->count())->toBe(0)
        ->and(AccessEvent::query()->where('scan_uuid', $scanUuid)->value('location'))->toContain($office->name);

    $this->actingAs($scanner)->withSession(['office_workspace_id' => $office->id])
        ->get(route('office.dashboard', 'guidance'))
        ->assertOk()
        ->assertSee($member->name);
});

it('lists only office-assigned visitors and marks completion with an idempotent activity record', function () {
    $office = Office::query()->where('code', 'GUIDE')->firstOrFail();
    $office->forceFill(['password_hash' => Hash::make('GuidanceWorkspace!123')])->save();
    $otherOffice = Office::query()->where('code', 'DEAN')->firstOrFail();
    $scanner = User::factory()->create([
        'role' => 'office',
        'email' => 'guidance-mobile@campus.test',
        'password' => 'OfficeAccount!123',
    ]);
    $visitor = Visitor::factory()->create();
    $registration = VisitorRegistration::query()->create([
        'tracking_code' => (string) Str::uuid(),
        'visitor_id' => $visitor->id,
        'name' => $visitor->name,
        'contact_number' => $visitor->contact_number,
        'id_type' => 'government',
        'id_number' => 'OFF-VISITOR-01',
        'purpose' => 'Guidance appointment',
        'destination' => $office->name,
        'destination_office_id' => $office->id,
        'visit_date' => today(),
        'status' => 'on_process',
        'gate_status' => 'inside',
        'office_status' => 'in_process',
        'office_arrived_at' => now()->subMinutes(15),
    ]);
    VisitorRegistration::query()->create([
        'tracking_code' => (string) Str::uuid(),
        'visitor_id' => $visitor->id,
        'name' => $visitor->name,
        'contact_number' => $visitor->contact_number,
        'id_type' => 'government',
        'id_number' => 'OFF-VISITOR-02',
        'purpose' => 'Other office appointment',
        'destination' => $otherOffice->name,
        'destination_office_id' => $otherOffice->id,
        'visit_date' => today(),
        'status' => 'on_process',
        'gate_status' => 'inside',
        'office_status' => 'in_process',
    ]);
    $login = $this->postJson('/api/mobile/login', [
        'login' => $scanner->email,
        'password' => 'OfficeAccount!123',
        'office_id' => $office->id,
        'office_password' => 'GuidanceWorkspace!123',
    ])->assertCreated();
    $accessToken = $login->json('access_token');

    $this->withToken($accessToken)->getJson('/api/mobile/office/incoming-visitors')
        ->assertOk()
        ->assertJsonFragment(['id' => $registration->id, 'purpose' => 'Guidance appointment'])
        ->assertJsonMissing(['purpose' => 'Other office appointment']);

    $completion = [
        'deviceId' => (string) Str::uuid(),
        'scanId' => (string) Str::uuid(),
    ];
    $path = '/api/mobile/office/visitors/'.$registration->id.'/complete';
    $this->withToken($accessToken)->postJson($path, $completion)
        ->assertOk()
        ->assertJsonPath('status', 'done');
    $this->withToken($accessToken)->postJson($path, $completion)
        ->assertOk()
        ->assertJsonPath('duplicate', true);

    expect($registration->fresh()->office_status)->toBe('done')
        ->and(OfficeAccessLog::query()->where('visitor_registration_id', $registration->id)->where('direction', 'completion')->count())->toBe(1)
        ->and(GateAlert::query()->where('type', 'visitor_ready_to_exit')->exists())->toBeTrue();
});

it('scopes mobile office notifications and read state to its assigned office', function () {
    $office = Office::query()->where('code', 'GUIDE')->firstOrFail();
    $office->forceFill(['password_hash' => Hash::make('GuidanceWorkspace!123')])->save();
    $otherOffice = Office::query()->where('code', 'DEAN')->firstOrFail();
    $scanner = User::factory()->create([
        'role' => 'office',
        'email' => 'guidance-notifications@campus.test',
        'password' => 'OfficeAccount!123',
    ]);
    $login = $this->postJson('/api/mobile/login', [
        'login' => $scanner->email,
        'password' => 'OfficeAccount!123',
        'office_id' => $office->id,
        'office_password' => 'GuidanceWorkspace!123',
    ])->assertCreated();
    $ownAlert = GateAlert::factory()->create([
        'type' => 'visitor_ready_to_exit',
        'metadata' => ['office_id' => $office->id],
    ]);
    GateAlert::factory()->create([
        'type' => 'visitor_ready_to_exit',
        'metadata' => ['office_id' => $otherOffice->id],
    ]);
    $accessToken = $login->json('access_token');

    $this->withToken($accessToken)->getJson('/api/mobile/office/notifications')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonFragment(['id' => $ownAlert->id])
        ->assertJsonPath('unread_count', 1);
    $this->withToken($accessToken)->postJson('/api/mobile/office/notifications/'.$ownAlert->id.'/read')
        ->assertOk()
        ->assertJsonPath('read', true);
    $this->withToken($accessToken)->getJson('/api/mobile/office/notifications')
        ->assertOk()
        ->assertJsonPath('unread_count', 0);
});
