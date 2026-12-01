<?php

use App\Models\AccessEvent;
use App\Models\Gate;
use App\Models\GateAlert;
use App\Models\GatePass;
use App\Models\GateTransaction;
use App\Models\Member;
use App\Models\OccupancyState;
use App\Models\Office;
use App\Models\User;
use App\Models\Visitor;
use App\Models\VisitorRegistration;
use App\Services\CredentialTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('records student gate entry and exit through the existing occupancy workflow', function () {
    $this->travelTo('2026-11-28 10:00:00');
    $member = Member::factory()->create([
        'type' => 'student',
        'institutional_id' => 'STU-MOBILE-01',
        'name' => 'Mobile Student',
    ]);
    $holder = User::factory()->create([
        'role' => 'student',
        'id_number' => $member->institutional_id,
        'name' => $member->name,
    ]);
    $security = User::factory()->create(['role' => 'security']);
    $gate = Gate::factory()->create();
    $securityToken = $this->postJson('/api/mobile/login', [
        'login' => $security->email,
        'password' => 'password',
    ])->assertCreated()->json('access_token');
    $scanUuid = (string) Str::uuid();
    $scanPayload = [
        'token' => app(CredentialTokenService::class)->forMobileAccount($holder->id),
        'zone' => 'campus',
        'location' => $gate->name,
        'gateId' => $gate->id,
        'deviceId' => (string) Str::uuid(),
        'scanId' => $scanUuid,
    ];

    $this->withToken($securityToken)->postJson('/api/mobile/security/scan', $scanPayload)
        ->assertOk()
        ->assertJsonPath('allowed', true)
        ->assertJsonPath('direction', 'entry')
        ->assertJsonPath('occupancy', 1);

    $this->withToken($securityToken)->postJson('/api/mobile/security/scan', $scanPayload)
        ->assertOk()
        ->assertJsonPath('duplicate', true);

    $exitPayload = [...$scanPayload,
        'token' => app(CredentialTokenService::class)->forMobileAccount($holder->id),
        'scanId' => (string) Str::uuid(),
    ];
    $this->withToken($securityToken)->postJson('/api/mobile/security/scan', $exitPayload)
        ->assertOk()
        ->assertJsonPath('direction', 'exit')
        ->assertJsonPath('occupancy', 0);

    expect(GateTransaction::query()->count())->toBe(2)
        ->and(AccessEvent::query()->where('credential_type', 'member_account')->count())->toBe(2)
        ->and(OccupancyState::query()->value('current_count'))->toBe(0);

    $administrator = User::factory()->create(['role' => 'administrator']);
    $this->actingAs($administrator)->get(route('logs.index'))
        ->assertOk()
        ->assertSee('Mobile Student');
});

it('uses the current visitor pass workflow and requires a security physical ID confirmation', function () {
    $this->travelTo('2026-11-28 10:00:00');
    $security = User::factory()->create(['role' => 'security']);
    $visitor = Visitor::factory()->create([
        'name' => 'Visitor Mobile',
        'id_type' => 'government',
        'id_number' => 'VIS-100',
    ]);
    $gate = Gate::factory()->create();
    $registration = VisitorRegistration::query()->create([
        'tracking_code' => (string) Str::uuid(),
        'visitor_id' => $visitor->id,
        'name' => $visitor->name,
        'contact_number' => $visitor->contact_number,
        'id_type' => $visitor->id_type,
        'id_number' => $visitor->id_number,
        'purpose' => 'Mobile scanner check',
        'destination' => 'Guidance Services Office',
        'visit_date' => today(),
        'status' => 'approved',
    ]);
    $pass = GatePass::query()->create([
        'visitor_registration_id' => $registration->id,
        'pass_uuid' => (string) Str::uuid(),
        'pass_code' => Str::upper(Str::random(10)),
        'status' => 'active',
        'allowed_gate_id' => $gate->id,
        'allowed_gate' => $gate->name,
        'valid_from' => now()->subMinute(),
        'expires_at' => now()->addHours(2),
    ]);
    $securityToken = $this->postJson('/api/mobile/login', [
        'login' => $security->email,
        'password' => 'password',
    ])->assertCreated()->json('access_token');
    $payload = [
        'token' => app(CredentialTokenService::class)->forGatePass($pass->id, now()->addSeconds(30)),
        'zone' => 'campus',
        'location' => $gate->name,
        'gateId' => $gate->id,
        'deviceId' => (string) Str::uuid(),
        'scanId' => (string) Str::uuid(),
    ];

    $this->withToken($securityToken)->postJson('/api/mobile/security/scan', $payload)
        ->assertStatus(428)
        ->assertJsonPath('requiresPhysicalIdCheck', true);

    $this->withToken($securityToken)->postJson('/api/mobile/security/scan', [...$payload, 'physical_id_check' => 'passed'])
        ->assertOk()
        ->assertJsonPath('direction', 'entry');

    expect($pass->fresh()->entered_at)->not->toBeNull()
        ->and($registration->fresh()->gate_status)->toBe('inside')
        ->and(AccessEvent::query()->where('gate_pass_id', $pass->id)->where('result', 'allowed')->exists())->toBeTrue();
});

it('completes a visitor entry, office processing, and campus exit through the mobile APIs', function () {
    $this->travelTo('2026-11-28 10:00:00');
    $office = Office::query()->where('code', 'GUIDE')->firstOrFail();
    $office->forceFill(['password_hash' => Hash::make('GuidanceWorkspace!123')])->save();
    $security = User::factory()->create(['role' => 'security', 'name' => 'Mobile Gate Guard']);
    $officeUser = User::factory()->create([
        'role' => 'office',
        'email' => 'mobile-journey-office@campus.test',
        'password' => 'OfficeAccount!123',
        'name' => 'Mobile Office Staff',
    ]);
    $gate = Gate::factory()->create();
    $request = $this->postJson('/api/mobile/visitor-requests', [
        'name' => 'Mobile Journey Visitor',
        'contact_number' => '09171234566',
        'id_type' => 'passport',
        'id_number' => 'MOBILE-JOURNEY-100',
        'purpose' => 'Mobile end-to-end workflow',
        'destination_office_id' => $office->id,
        'visit_date' => today()->toDateString(),
        'party_size' => 1,
    ])->assertCreated()->assertJsonPath('data.status', 'pending');
    $reference = $request->json('data.tracking_code');
    $registration = VisitorRegistration::query()->where('tracking_code', $reference)->firstOrFail();
    $visitor = Visitor::query()->findOrFail($registration->visitor_id);
    $securityToken = $this->postJson('/api/mobile/login', [
        'login' => $security->email,
        'password' => 'password',
    ])->assertCreated()->json('access_token');
    $this->withToken($securityToken)->getJson('/api/mobile/security/visitor-requests')
        ->assertOk()
        ->assertJsonFragment(['id' => $registration->id, 'purpose' => 'Mobile end-to-end workflow']);
    $this->withToken($securityToken)->postJson('/api/mobile/security/visitor-requests/'.$registration->id.'/decision', [
        'decision' => 'approved',
        'allowed_gate_id' => $gate->id,
    ])->assertCreated()->assertJsonPath('data.status', 'approved');
    $registration->refresh();
    $pass = GatePass::query()->where('visitor_registration_id', $registration->id)->firstOrFail();
    $this->travel(1)->seconds();
    $officeToken = $this->postJson('/api/mobile/login', [
        'login' => $officeUser->email,
        'password' => 'OfficeAccount!123',
        'office_id' => $office->id,
        'office_password' => 'GuidanceWorkspace!123',
    ])->assertCreated()->json('access_token');
    $visitorQr = $this->getJson('/api/mobile/visitor-requests/'.$reference)
        ->assertOk()->json('data.qr.token');
    $this->withToken($securityToken)->postJson('/api/mobile/qr/validate', ['token' => $visitorQr])
        ->assertOk()
        ->assertJsonPath('person.gate_status', 'not_entered');
    $entryScan = [
        'token' => $visitorQr,
        'zone' => 'campus',
        'location' => $gate->name,
        'gateId' => $gate->id,
        'deviceId' => (string) Str::uuid(),
        'scanId' => (string) Str::uuid(),
    ];
    $this->withToken($securityToken)->postJson('/api/mobile/security/scan', $entryScan)
        ->assertStatus(428)
        ->assertJsonPath('requiresPhysicalIdCheck', true);
    $this->withToken($securityToken)->postJson('/api/mobile/security/scan', [
        ...$entryScan,
        'physical_id_check' => 'passed',
    ])->assertOk()->assertJsonPath('direction', 'entry');

    $prematureExitQr = $this->getJson('/api/mobile/visitor-requests/'.$reference)
        ->assertOk()->json('data.qr.token');
    $this->withToken($securityToken)->postJson('/api/mobile/security/scan', [
        ...$entryScan,
        'token' => $prematureExitQr,
        'scanId' => (string) Str::uuid(),
    ])->assertStatus(409)->assertJsonPath('reason', 'office_transaction_not_complete');

    $arrivalQr = $this->getJson('/api/mobile/visitor-requests/'.$reference)
        ->assertOk()->json('data.qr.token');
    $this->withToken($officeToken)->postJson('/api/mobile/office/scan', [
        'token' => $arrivalQr,
        'deviceId' => (string) Str::uuid(),
        'scanId' => (string) Str::uuid(),
    ])->assertOk()->assertJsonPath('direction', 'entry');
    $this->assertDatabaseHas('gate_alerts', [
        'type' => 'visitor_office_arrived',
        'created_by' => $officeUser->id,
    ]);

    $this->withToken($officeToken)->postJson('/api/mobile/office/visitors/'.$registration->id.'/complete', [
        'deviceId' => (string) Str::uuid(),
        'scanId' => (string) Str::uuid(),
    ])->assertOk()->assertJsonPath('status', 'done');
    $this->assertDatabaseHas('gate_alerts', [
        'type' => 'visitor_ready_to_exit',
        'created_by' => $officeUser->id,
    ]);

    $exitQr = $this->getJson('/api/mobile/visitor-requests/'.$reference)
        ->assertOk()->json('data.qr.token');
    $this->withToken($securityToken)->postJson('/api/mobile/qr/validate', ['token' => $exitQr])
        ->assertOk()
        ->assertJsonPath('person.gate_status', 'inside')
        ->assertJsonPath('person.office_status', 'done');
    $this->withToken($securityToken)->postJson('/api/mobile/security/scan', [
        ...$entryScan,
        'token' => $exitQr,
        'scanId' => (string) Str::uuid(),
    ])->assertOk()->assertJsonPath('direction', 'exit');

    expect($registration->fresh()->status)->toBe('completed')
        ->and($registration->fresh()->gate_status)->toBe('exited')
        ->and($registration->fresh()->office_status)->toBe('done')
        ->and($pass->fresh()->exited_at)->not->toBeNull()
        ->and(AccessEvent::query()->where('visitor_registration_id', $registration->id)->where('result', 'allowed')->count())->toBe(4)
        ->and(GateTransaction::query()->where('subject_id', $visitor->id)->count())->toBe(2);

    $administrator = User::factory()->create(['role' => 'administrator']);
    $this->actingAs($administrator)->get(route('reports.index', ['report_type' => 'visitor_journey']))
        ->assertOk()
        ->assertSee('Mobile Journey Visitor')
        ->assertSee('Mobile end-to-end workflow');
});

it('exposes assigned visitor approvals and scanner history only to security accounts', function () {
    $this->travelTo('2026-11-28 10:00:00');
    $security = User::factory()->create(['role' => 'security']);
    $visitor = Visitor::factory()->create();
    $registration = VisitorRegistration::query()->create([
        'tracking_code' => (string) Str::uuid(),
        'visitor_id' => $visitor->id,
        'name' => $visitor->name,
        'contact_number' => $visitor->contact_number,
        'id_type' => 'government',
        'id_number' => 'VIS-200',
        'purpose' => 'Campus visit',
        'destination' => 'Guidance Services Office',
        'visit_date' => today(),
        'status' => 'pending',
    ]);
    $securityToken = $this->postJson('/api/mobile/login', [
        'login' => $security->email,
        'password' => 'password',
    ])->assertCreated()->json('access_token');

    $this->withToken($securityToken)->getJson('/api/mobile/security/gates')->assertOk();
    $this->withToken($securityToken)->getJson('/api/mobile/security/visitor-requests')
        ->assertOk()
        ->assertJsonFragment(['id' => $registration->id, 'purpose' => 'Campus visit']);

    $this->withToken($securityToken)->postJson('/api/mobile/security/visitor-requests/'.$registration->id.'/decision', [
        'decision' => 'rejected',
        'remarks' => 'The visit details could not be verified.',
    ])->assertOk()->assertJsonPath('data.status', 'rejected');

    $approval = VisitorRegistration::query()->create([
        'tracking_code' => (string) Str::uuid(),
        'visitor_id' => $visitor->id,
        'name' => $visitor->name,
        'contact_number' => $visitor->contact_number,
        'id_type' => 'government',
        'id_number' => 'VIS-201',
        'purpose' => 'Verified campus appointment',
        'destination' => 'Guidance Services Office',
        'visit_date' => today(),
        'status' => 'pending',
    ]);
    $gate = Gate::factory()->create();
    $this->withToken($securityToken)->postJson('/api/mobile/security/visitor-requests/'.$approval->id.'/decision', [
        'decision' => 'approved',
        'allowed_gate_id' => $gate->id,
    ])->assertCreated()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.delivered', true);
    $this->assertDatabaseHas('gate_passes', ['visitor_registration_id' => $approval->id, 'status' => 'active']);

    $this->withToken($securityToken)->getJson('/api/mobile/security/scan-history')->assertOk();

    $student = User::factory()->create(['role' => 'student']);
    $studentToken = $this->postJson('/api/mobile/login', [
        'login' => $student->email,
        'password' => 'password',
    ])->assertCreated()->json('access_token');
    $this->withToken($studentToken)->getJson('/api/mobile/security/gates')->assertForbidden();
});

it('exposes security notifications and tracks read state per authenticated guard', function () {
    $security = User::factory()->create(['role' => 'security']);
    $otherSecurity = User::factory()->create(['role' => 'security']);
    $alert = GateAlert::factory()->create([
        'type' => 'visitor_ready_to_exit',
        'message' => 'A visitor is ready to leave campus.',
        'metadata' => ['office_id' => 1],
    ]);
    $securityToken = $this->postJson('/api/mobile/login', [
        'login' => $security->email,
        'password' => 'password',
    ])->assertCreated()->json('access_token');
    $otherToken = $this->postJson('/api/mobile/login', [
        'login' => $otherSecurity->email,
        'password' => 'password',
    ])->assertCreated()->json('access_token');

    $this->withToken($securityToken)->getJson('/api/mobile/security/notifications')
        ->assertOk()
        ->assertJsonFragment(['id' => $alert->id, 'read_at' => null])
        ->assertJsonPath('unread_count', 1);
    $this->withToken($securityToken)->postJson('/api/mobile/security/notifications/'.$alert->id.'/read')
        ->assertOk()
        ->assertJsonPath('read', true);
    $securityNotifications = $this->withToken($securityToken)->getJson('/api/mobile/security/notifications')->assertOk();
    expect($securityNotifications->json('data.0.read_at'))->toBeString()
        ->and($securityNotifications->json('unread_count'))->toBe(0);
    $otherNotifications = $this->withToken($otherToken)->getJson('/api/mobile/security/notifications')->assertOk();
    expect($otherNotifications->json('data.0.read_at'))->toBeNull()
        ->and($otherNotifications->json('unread_count'))->toBe(1);
});
