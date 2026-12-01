<?php

use App\Contracts\VisitorPassDelivery;
use App\Enums\GateTransactionSubjectType;
use App\Models\AccessEvent;
use App\Models\AuditLog;
use App\Models\Blacklist;
use App\Models\Gate;
use App\Models\GatePass;
use App\Models\GateTransaction;
use App\Models\OccupancyState;
use App\Models\Office;
use App\Models\User;
use App\Models\Visitor;
use App\Models\VisitorRegistration;
use App\Services\CredentialTokenService;
use App\Services\VisitorRegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('completes visitor registration, approval, pass delivery, group entry and single-use exit', function () {
    $this->travelTo('2026-11-19 10:00:00');
    $office = Office::factory()->create(['name' => 'Registrar']);
    $gate = Gate::factory()->create(['name' => 'Main Gate']);
    $security = User::factory()->create(['role' => 'security']);

    $this->post(route('visitor.store'), [
        'name' => 'Avery Visitor',
        'contact_number' => '09171234567',
        'id_type' => 'government',
        'id_number' => 'ID-9988',
        'purpose' => 'Records request',
        'destination_office_id' => $office->id,
        'visit_date' => today()->toDateString(),
        'party_size' => 3,
    ])->assertRedirect();

    $registration = VisitorRegistration::query()->firstOrFail();
    expect($registration->status)->toBe('pending')
        ->and($registration->visitor_id)->not->toBeNull()
        ->and($registration->destination)->toBe('Registrar');

    $this->actingAs($security)->post(route('visitors.decision', $registration), [
        'decision' => 'approved',
        'allowed_gate_id' => $gate->id,
        'usage' => 'single',
    ])->assertSessionHas('status');

    $pass = GatePass::query()->firstOrFail();
    expect($pass->status)->toBe('active')
        ->and($pass->delivery_status)->toBe('delivered')
        ->and($pass->group_size)->toBe(3)
        ->and($pass->valid_from->format('H:i'))->toBe('10:00')
        ->and($pass->expires_at->format('H:i'))->toBe('18:00')
        ->and($pass->pass_code)->toHaveLength(10);

    $token = $this->getJson(route('visitor.pass-token', ['reference' => $registration->tracking_code]))
        ->assertOk()
        ->json('token');

    $this->postJson(route('scanner.verify'), [
        'token' => $token,
        'zone' => 'campus',
        'location' => $gate->name,
        'gateId' => $gate->id,
        'physical_id_check' => 'passed',
    ])->assertOk()->assertJsonPath('direction', 'entry')
        ->assertJsonPath('occupancy', 3);

    $this->postJson(route('scanner.verify'), [
        'token' => $token,
        'zone' => 'campus',
        'location' => $gate->name,
        'gateId' => $gate->id,
    ])->assertUnprocessable()->assertJsonPath('message', 'Invalid, expired, or already scanned QR code.');

    $officeOperator = User::factory()->create(['role' => 'administrator']);
    $destinationOffice = Office::query()->findOrFail($registration->destination_office_id);
    $officeToken = $this->getJson(route('visitor.pass-token', ['reference' => $registration->tracking_code]))->assertOk()->json('token');
    $this->actingAs($officeOperator)->postJson(route('scanner.verify'), [
        'token' => $officeToken,
        'zone' => 'office',
        'location' => $destinationOffice->name,
        'officeId' => $destinationOffice->id,
    ])->assertOk()->assertJsonPath('direction', 'entry');
    $officeExitToken = $this->getJson(route('visitor.pass-token', ['reference' => $registration->tracking_code]))->assertOk()->json('token');
    $this->postJson(route('scanner.verify'), [
        'token' => $officeExitToken,
        'zone' => 'office',
        'location' => $destinationOffice->name,
        'officeId' => $destinationOffice->id,
    ])->assertOk()->assertJsonPath('direction', 'exit');

    $exitToken = $this->getJson(route('visitor.pass-token', ['reference' => $registration->tracking_code]))
        ->assertOk()
        ->json('token');
    $this->actingAs($security)->postJson(route('scanner.verify'), [
        'token' => $exitToken,
        'zone' => 'campus',
        'location' => $gate->name,
        'gateId' => $gate->id,
    ])->assertOk()->assertJsonPath('direction', 'exit')
        ->assertJsonPath('occupancy', 0);

    expect($pass->fresh()->status)->toBe('consumed')
        ->and(OccupancyState::query()->value('current_count'))->toBe(0)
        ->and(GateTransaction::query()->where('subject_type', GateTransactionSubjectType::Visitor->value)->count())->toBe(2)
        ->and(AuditLog::query()->where('action', 'visitor.pass_issued')->exists())->toBeTrue();
});

it('blocks incomplete visitor registration submissions', function () {
    $this->from(route('visitor.create'))->post(route('visitor.store'), [])
        ->assertSessionHasErrors(['name', 'contact_number', 'id_type', 'id_number', 'purpose', 'destination_office_id', 'visit_date']);

    expect(VisitorRegistration::query()->count())->toBe(0);
});

it('prefills a returning visitor from a mobile number lookup', function () {
    $visitor = Visitor::factory()->create([
        'name' => 'Returning Guest',
        'contact_number' => '09171234567',
        'id_type' => 'passport',
        'id_number' => 'P-555',
    ]);

    $this->postJson(route('visitor.lookup'), ['contact_number' => $visitor->contact_number])
        ->assertOk()
        ->assertJsonPath('visitor.name', 'Returning Guest')
        ->assertJsonPath('visitor.id_type', 'passport')
        ->assertJsonPath('visitor.id_number', 'P-555');
});

it('warns but accepts a request for a closed destination office', function () {
    $office = Office::factory()->create(['status' => 'inactive']);

    $this->post(route('visitor.store'), [
        'name' => 'Closed Office Guest',
        'contact_number' => '09170000001',
        'id_type' => 'government',
        'id_number' => 'ID-CLOSED',
        'purpose' => 'Document pickup',
        'destination_office_id' => $office->id,
        'visit_date' => today()->toDateString(),
    ])->assertRedirect()
        ->assertSessionHas('warning');

    expect(VisitorRegistration::query()->firstOrFail()->status)->toBe('pending');
});

it('flags and alerts security when a registration matches a blacklist entry', function () {
    $visitor = Visitor::factory()->create([
        'name' => 'Blacklisted Guest',
        'contact_number' => '09170000002',
        'id_type' => 'government',
        'id_number' => 'ID-BLOCKED',
    ]);
    $blacklist = Blacklist::factory()->for($visitor)->create();
    $office = Office::factory()->create();

    $this->post(route('visitor.store'), [
        'name' => $visitor->name,
        'contact_number' => $visitor->contact_number,
        'id_type' => $visitor->id_type,
        'id_number' => $visitor->id_number,
        'purpose' => 'Meeting',
        'destination_office_id' => $office->id,
        'visit_date' => today()->toDateString(),
    ])->assertRedirect();

    $registration = VisitorRegistration::query()->firstOrFail();
    expect($registration->blacklist_flagged)->toBeTrue();

    $this->assertDatabaseHas('gate_alerts', [
        'type' => 'visitor_blacklist_match',
        'created_by' => null,
    ]);
    $this->assertDatabaseHas('audit_logs', [
        'action' => 'visitor.blacklist_match',
        'subject_id' => $registration->id,
    ]);
    expect($blacklist->exists)->toBeTrue();
});

it('requires a rejection reason and leaves the registration pending when it is missing', function () {
    [$registration, , , , $security] = visitorPipelineFixture();

    $this->actingAs($security)->post(route('visitors.decision', $registration), [
        'decision' => 'rejected',
    ])->assertSessionHasErrors('remarks');

    expect($registration->fresh()->status)->toBe('pending');
});

it('escalates a registration to its selected office host for approval', function () {
    [$registration, , $office, $gate, $security] = visitorPipelineFixture();
    $host = User::factory()->create(['role' => 'office']);
    config(['office_access.offices' => [$office->code => ['label' => $office->name]]]);

    $this->actingAs($security)->post(route('visitors.escalate', $registration), [
        'host_user_id' => $host->id,
    ])->assertSessionHas('status');

    expect($registration->fresh()->host_user_id)->toBe($host->id);

    $this->actingAs($host)->withSession(['office_workspace_id' => $registration->destination_office_id])->post(route('visitors.host-decision', $registration), [
        'decision' => 'approved',
        'allowed_gate_id' => $gate->id,
    ])->assertSessionHas('status');

    expect($registration->fresh()->status)->toBe('approved')
        ->and(GatePass::query()->where('visitor_registration_id', $registration->id)->exists())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'visitor.host_escalated')->exists())->toBeTrue();
});

it('archives pending registrations older than two hours and audits the archive', function () {
    [$registration] = visitorPipelineFixture();
    $registration->forceFill(['created_at' => now()->subHours(3)])->save();

    $archivedCount = app(VisitorRegistrationService::class)->archiveStalePending();

    expect($archivedCount)->toBe(1)
        ->and($registration->fresh()->status)->toBe('archived')
        ->and(AuditLog::query()->where('action', 'visitor.registration_archived')->exists())->toBeTrue();
});

it('rejects and cancels a pass after a failed physical ID check at the gate', function () {
    [$registration, $visitor, , $gate, $security] = visitorPipelineFixture(['status' => 'approved']);
    $pass = visitorPipelinePass($registration, [
        'allowed_gate_id' => $gate->id,
        'allowed_gate' => $gate->name,
    ]);
    $token = app(CredentialTokenService::class)->forGatePass($pass->id);

    $this->actingAs($security)->postJson(route('scanner.verify'), [
        'token' => $token,
        'zone' => 'campus',
        'location' => $gate->name,
        'gateId' => $gate->id,
        'physical_id_check' => 'failed',
        'physical_id_failure_reason' => 'The photo does not match the visitor.',
    ])->assertUnprocessable()
        ->assertJsonPath('reason', 'physical_id_check_failed');

    expect($registration->fresh()->status)->toBe('rejected')
        ->and($pass->fresh()->status)->toBe('cancelled')
        ->and(AccessEvent::query()->where('visitor_registration_id', $registration->id)->where('result', 'denied')->exists())->toBeTrue()
        ->and($visitor->exists)->toBeTrue()
        ->and(AuditLog::query()->where('action', 'visitor.physical_id_check_failed')->exists())->toBeTrue();
});

it('alerts security and keeps a printable pass available when delivery fails', function () {
    [$registration, , , $gate, $security] = visitorPipelineFixture();
    app()->instance(VisitorPassDelivery::class, new FailingVisitorPassDelivery);

    $this->actingAs($security)->post(route('visitors.decision', $registration), [
        'decision' => 'approved',
        'allowed_gate_id' => $gate->id,
        'usage' => 'single',
    ])->assertSessionHas('warning');

    $pass = GatePass::query()->firstOrFail();
    expect($pass->delivery_status)->toBe('failed')
        ->and($registration->fresh()->status)->toBe('approved');
    $this->assertDatabaseHas('gate_alerts', ['type' => 'visitor_pass_delivery_failed']);

    $this->get(route('visitor.status', ['reference' => $registration->tracking_code]))
        ->assertOk()
        ->assertSee('Print visitor pass');
});

it('allows a security officer to issue a multi-day pass with a reason', function () {
    [$registration, , , $gate, $security] = visitorPipelineFixture();

    $this->actingAs($security)->post(route('visitors.decision', $registration), [
        'decision' => 'approved',
        'allowed_gate_id' => $gate->id,
        'usage' => 'multi',
        'extended_validity' => true,
        'extended_until' => today()->addDays(2)->toDateString(),
        'validity_reason' => 'Approved for a multi-day campus workshop.',
    ])->assertSessionHas('status');

    $pass = GatePass::query()->firstOrFail();
    expect($pass->expires_at->toDateString())->toBe(today()->addDays(2)->toDateString())
        ->and($pass->validity_reason)->toBe('Approved for a multi-day campus workshop.');
});

it('does not issue an extended pass without a reason', function () {
    [$registration, , , $gate, $security] = visitorPipelineFixture();

    $this->actingAs($security)->post(route('visitors.decision', $registration), [
        'decision' => 'approved',
        'allowed_gate_id' => $gate->id,
        'extended_validity' => true,
        'extended_until' => today()->addDays(2)->toDateString(),
    ])->assertSessionHasErrors('validity_reason');

    expect(GatePass::query()->count())->toBe(0)
        ->and($registration->fresh()->status)->toBe('pending');
});

it('limits a default pass to 11:59 PM on the requested visit date', function () {
    $this->travelTo('2026-11-19 18:30:00');
    [$registration, , , $gate, $security] = visitorPipelineFixture();

    $this->actingAs($security)->post(route('visitors.decision', $registration), [
        'decision' => 'approved',
        'allowed_gate_id' => $gate->id,
    ])->assertSessionHas('status');

    $pass = GatePass::query()->firstOrFail();
    expect($pass->valid_from->format('H:i:s'))->toBe('18:30:00')
        ->and($pass->expires_at->format('H:i:s'))->toBe('23:59:59');
});

it('does not let an administrator issue a multi-day pass', function () {
    [$registration, , , $gate] = visitorPipelineFixture();
    $admin = User::factory()->create(['role' => 'administrator']);

    $this->actingAs($admin)->post(route('visitors.decision', $registration), [
        'decision' => 'approved',
        'allowed_gate_id' => $gate->id,
        'extended_validity' => true,
        'extended_until' => today()->addDays(2)->toDateString(),
        'validity_reason' => 'Approved for a multi-day campus workshop.',
    ])->assertSessionHasErrors('extended_validity');

    expect($registration->fresh()->status)->toBe('pending')
        ->and(GatePass::query()->count())->toBe(0);
});

it('cancels a pass before use and audits the cancellation', function () {
    [$registration, , , , $security] = visitorPipelineFixture(['status' => 'approved']);
    $pass = visitorPipelinePass($registration);

    $this->actingAs($security)->post(route('visitors.passes.cancel', $pass), [
        'reason' => 'The visit was cancelled by the host.',
    ])->assertSessionHas('status');

    expect($pass->fresh()->status)->toBe('cancelled')
        ->and($pass->fresh()->cancellation_reason)->toBe('The visit was cancelled by the host.')
        ->and(AuditLog::query()->where('action', 'visitor.pass_cancelled')->exists())->toBeTrue();
});

it('denies an expired pass at the gate', function () {
    [$registration, , , $gate, $security] = visitorPipelineFixture(['status' => 'approved']);
    $pass = visitorPipelinePass($registration, [
        'allowed_gate_id' => $gate->id,
        'valid_from' => now()->subHours(10),
        'expires_at' => now()->subMinute(),
    ]);
    $token = app(CredentialTokenService::class)->forGatePass($pass->id, now()->addDay());

    $this->actingAs($security)->postJson(route('scanner.verify'), [
        'token' => $token,
        'zone' => 'campus',
        'location' => $gate->name,
        'gateId' => $gate->id,
        'physical_id_check' => 'passed',
    ])->assertUnprocessable()
        ->assertJsonPath('reason', 'expired_pass');

    expect(GateTransaction::query()->count())->toBe(0);
});

it('specifically denies a single-use pass that has already been consumed', function () {
    [$registration, , , $gate, $security] = visitorPipelineFixture(['status' => 'approved']);
    $pass = visitorPipelinePass($registration, [
        'status' => 'consumed',
        'usage' => 'single',
        'allowed_gate_id' => $gate->id,
        'entered_at' => now()->subHour(),
        'exited_at' => now()->subMinute(),
    ]);
    $token = app(CredentialTokenService::class)->forGatePass($pass->id, now()->addDay());

    $this->actingAs($security)->postJson(route('scanner.verify'), [
        'token' => $token,
        'zone' => 'campus',
        'location' => $gate->name,
        'gateId' => $gate->id,
        'physical_id_check' => 'passed',
    ])->assertUnprocessable()
        ->assertJsonPath('reason', 'pass_already_consumed');
});

it('denies a pass presented at a gate outside its allowed gate', function () {
    [$registration, , , $allowedGate, $security] = visitorPipelineFixture(['status' => 'approved']);
    $otherGate = Gate::factory()->create();
    $pass = visitorPipelinePass($registration, ['allowed_gate_id' => $allowedGate->id]);
    $token = app(CredentialTokenService::class)->forGatePass($pass->id);

    $this->actingAs($security)->postJson(route('scanner.verify'), [
        'token' => $token,
        'zone' => 'campus',
        'location' => $otherGate->name,
        'gateId' => $otherGate->id,
        'physical_id_check' => 'passed',
    ])->assertUnprocessable()
        ->assertJsonPath('reason', 'wrong_gate');

    expect(GateTransaction::query()->count())->toBe(0);
});

it('allows a wrong-gate override only with a reason and a different supervisor confirmation', function () {
    [$registration, , , $allowedGate, $security] = visitorPipelineFixture(['status' => 'approved']);
    $otherGate = Gate::factory()->create();
    $supervisor = User::factory()->create([
        'role' => 'administrator',
        'password' => 'Supervisor!123',
    ]);
    $pass = visitorPipelinePass($registration, ['allowed_gate_id' => $allowedGate->id]);
    $token = app(CredentialTokenService::class)->forGatePass($pass->id);

    $this->actingAs($security)->postJson(route('scanner.verify'), [
        'token' => $token,
        'zone' => 'campus',
        'location' => $otherGate->name,
        'gateId' => $otherGate->id,
        'physical_id_check' => 'passed',
        'manual_override' => true,
        'supervisor_email' => $supervisor->email,
        'supervisor_password' => 'Supervisor!123',
        'override_reason' => 'The assigned gate is temporarily closed.',
    ])->assertOk()->assertJsonPath('direction', 'entry');

    expect(GateTransaction::query()->firstOrFail()->flags['manual_override'])->toBeTrue()
        ->and(AuditLog::query()->where('action', 'visitor.pass_manual_override')->exists())->toBeTrue();
});

function visitorPipelineFixture(array $registrationOverrides = []): array
{
    $office = Office::factory()->create();
    $visitor = Visitor::factory()->create();
    $security = User::factory()->create(['role' => 'security']);
    $registration = VisitorRegistration::query()->create(array_replace([
        'tracking_code' => (string) Str::uuid(),
        'visitor_id' => $visitor->id,
        'name' => $visitor->name,
        'contact_number' => $visitor->contact_number,
        'id_type' => $visitor->id_type,
        'id_number' => $visitor->id_number,
        'purpose' => 'Meeting',
        'destination' => $office->name,
        'destination_office_id' => $office->id,
        'visit_date' => today(),
        'status' => 'pending',
    ], $registrationOverrides));
    $gate = Gate::factory()->create();

    return [$registration, $visitor, $office, $gate, $security];
}

function visitorPipelinePass(VisitorRegistration $registration, array $overrides = []): GatePass
{
    return GatePass::query()->create(array_replace([
        'visitor_registration_id' => $registration->id,
        'pass_uuid' => (string) Str::uuid(),
        'pass_code' => Str::upper(Str::random(10)),
        'status' => 'active',
        'usage' => 'single',
        'group_size' => $registration->party_size,
        'valid_from' => now()->subMinute(),
        'expires_at' => now()->addHours(8),
    ], $overrides));
}

class FailingVisitorPassDelivery implements VisitorPassDelivery
{
    public function deliver(VisitorRegistration $registration, GatePass $pass): bool
    {
        return false;
    }
}
