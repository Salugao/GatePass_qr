<?php

use App\Enums\GateTransactionDirection;
use App\Enums\GateTransactionSubjectType;
use App\Enums\MemberType;
use App\Models\AccessEvent;
use App\Models\Blacklist;
use App\Models\Gate;
use App\Models\GateAlert;
use App\Models\GateTransaction;
use App\Models\Member;
use App\Models\OccupancyPresence;
use App\Models\OccupancyState;
use App\Models\User;
use App\Services\CredentialTokenService;
use App\Services\GateTransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function createGateTransactionFixture(User $scanner): array
{
    $holder = User::factory()->create(['role' => 'faculty', 'id_number' => (string) Str::uuid()]);
    $member = Member::factory()->create([
        'institutional_id' => $holder->id_number,
        'name' => 'Campus Member',
        'type' => MemberType::Faculty,
    ]);
    $gate = Gate::factory()->create();

    return compact('scanner', 'holder', 'member', 'gate');
}

function campusScanRequest(array $fixture, ?string $token = null, array $overrides = []): array
{
    return array_merge([
        'token' => $token ?? app(CredentialTokenService::class)->forMobileAccount($fixture['holder']->id),
        'zone' => 'campus',
        'location' => $fixture['gate']->name,
        'deviceId' => (string) Str::uuid(),
        'scanId' => (string) Str::uuid(),
        'gateId' => $fixture['gate']->id,
    ], $overrides);
}

it('toggles entry to exit across midnight using the open campus presence', function () {
    $this->travelTo('2026-11-18 21:59:30');
    $scanner = User::factory()->create(['role' => 'security']);
    $fixture = createGateTransactionFixture($scanner);

    $this->actingAs($scanner)->postJson(route('scanner.verify'), campusScanRequest($fixture))
        ->assertOk()
        ->assertJsonPath('direction', 'entry')
        ->assertJsonPath('occupancy', 1);

    $this->travelTo('2026-11-19 00:01:00');
    $result = app(GateTransactionService::class)->record(
        $scanner,
        $fixture['gate'],
        GateTransactionSubjectType::Member,
        $fixture['member']->id,
        (string) Str::uuid(),
        at: now(),
    );

    expect($result['allowed'])->toBeTrue()
        ->and($result['direction'])->toBe('exit')
        ->and($result['occupancy'])->toBe(0);
    expect(GateTransaction::query()->orderBy('id')->pluck('direction')->map(fn ($direction) => $direction->value)->all())
        ->toBe(['entry', 'exit'])
        ->and(OccupancyState::query()->value('current_count'))->toBe(0);
});

it('repairs and audits a forced double entry while recording the new entry', function () {
    $this->travelTo('2026-11-19 10:00:00');
    $scanner = User::factory()->create(['role' => 'security']);
    $fixture = createGateTransactionFixture($scanner);
    $this->actingAs($scanner);

    $this->postJson(route('scanner.verify'), campusScanRequest($fixture))
        ->assertOk()
        ->assertJsonPath('direction', 'entry');

    $this->travel(31)->seconds();

    $this->postJson(route('scanner.verify'), campusScanRequest($fixture, overrides: ['direction' => 'entry']))
        ->assertOk()
        ->assertJsonPath('direction', 'entry')
        ->assertJsonPath('anomaly', 'missing_exit')
        ->assertJsonPath('occupancy', 1);

    expect(GateTransaction::query()->count())->toBe(3)
        ->and(GateTransaction::query()->where('direction', GateTransactionDirection::Exit)->count())->toBe(1)
        ->and(OccupancyPresence::query()->where('subject_type', GateTransactionSubjectType::Member)->value('direction'))
        ->toBe(GateTransactionDirection::Entry)
        ->and(OccupancyState::query()->value('current_count'))->toBe(1);

    $this->assertDatabaseHas('audit_logs', ['action' => 'gate.double_entry_anomaly']);
});

it('requires a different active supervisor and records after-hours approval', function () {
    $this->travelTo('2026-11-19 22:30:00');
    $scanner = User::factory()->create(['role' => 'security']);
    $supervisor = User::factory()->create([
        'role' => 'administrator',
        'email' => 'supervisor@campus.test',
        'password' => 'SupervisorPassword!123',
    ]);
    $fixture = createGateTransactionFixture($scanner);
    $this->actingAs($scanner);

    $this->postJson(route('scanner.verify'), campusScanRequest($fixture))
        ->assertUnprocessable()
        ->assertJsonPath('reason', 'supervisor_override_required');

    $this->postJson(route('scanner.verify'), campusScanRequest($fixture, overrides: [
        'supervisor_email' => $supervisor->email,
        'supervisor_password' => 'SupervisorPassword!123',
        'override_reason' => 'Approved for urgent campus access.',
    ]))
        ->assertOk()
        ->assertJsonPath('direction', 'entry');

    $transaction = GateTransaction::query()->firstOrFail();
    expect($transaction->flags['after_hours_override']['supervisor_id'])->toBe($supervisor->id)
        ->and($transaction->flags['after_hours_override']['reason'])->toBe('Approved for urgent campus access.');
    $this->assertDatabaseHas('audit_logs', ['action' => 'gate.after_hours_override']);
});

it('updates occupancy safely across two gates and raises then clears the capacity alert', function () {
    $this->travelTo('2026-11-19 10:00:00');
    config(['gate_access.capacity_threshold' => 2]);
    $scanner = User::factory()->create(['role' => 'security']);
    $first = createGateTransactionFixture($scanner);
    $second = createGateTransactionFixture($scanner);
    $second['gate'] = Gate::factory()->create();
    $this->actingAs($scanner);

    $this->postJson(route('scanner.verify'), campusScanRequest($first))
        ->assertOk()
        ->assertJsonPath('occupancy', 1);
    $this->postJson(route('scanner.verify'), campusScanRequest($second))
        ->assertOk()
        ->assertJsonPath('occupancy', 2)
        ->assertJsonPath('capacityAlert', true);

    $this->assertDatabaseHas('gate_alerts', ['type' => 'capacity', 'resolved_at' => null]);

    $this->travel(31)->seconds();

    $this->postJson(route('scanner.verify'), campusScanRequest($first, overrides: [
        'gateId' => $second['gate']->id,
        'location' => $second['gate']->name,
    ]))
        ->assertOk()
        ->assertJsonPath('direction', 'exit')
        ->assertJsonPath('occupancy', 1);

    expect(OccupancyState::query()->value('current_count'))->toBe(1)
        ->and(GateAlert::query()->where('type', 'capacity')->whereNull('resolved_at')->exists())->toBeFalse();
});

it('records manual institutional-ID scans with an audit trail', function () {
    $this->travelTo('2026-11-19 10:00:00');
    $scanner = User::factory()->create(['role' => 'security']);
    $member = Member::factory()->create(['institutional_id' => 'ST-MANUAL-22']);
    $gate = Gate::factory()->create();
    $scanId = (string) Str::uuid();

    $this->actingAs($scanner)->postJson(route('api.gate-transactions.manual'), [
        'institutionalId' => $member->institutional_id,
        'gateId' => $gate->id,
        'deviceId' => (string) Str::uuid(),
        'scanId' => $scanId,
        'reason' => 'QR scanner hardware failure',
    ])->assertOk()
        ->assertJsonPath('result', 'verified')
        ->assertJsonPath('direction', 'entry')
        ->assertJsonPath('manual', true);

    $transaction = GateTransaction::query()->firstOrFail();
    expect($transaction->flags['manual'])->toBeTrue()
        ->and($transaction->flags['manual_reason'])->toBe('QR scanner hardware failure');
    $this->assertDatabaseHas('access_events', [
        'scan_uuid' => $scanId,
        'credential_type' => 'manual_id',
        'result' => 'allowed',
    ]);
    $this->assertDatabaseHas('audit_logs', ['action' => 'gate.manual_scan']);
});

it('alerts guards and audits a blacklisted member instead of recording entry', function () {
    $this->travelTo('2026-11-19 10:00:00');
    $scanner = User::factory()->create(['role' => 'security']);
    $fixture = createGateTransactionFixture($scanner);
    Blacklist::factory()->create(['member_id' => $fixture['member']->id]);
    $request = campusScanRequest($fixture);

    $this->actingAs($scanner)->postJson(route('scanner.verify'), $request)
        ->assertUnprocessable()
        ->assertJsonPath('reason', 'blacklisted')
        ->assertJsonPath('highPriorityAlert', true)
        ->assertJsonPath('message', 'HIGH PRIORITY: Blacklisted individual. Deny access and notify the supervisor.');

    expect(GateTransaction::query()->count())->toBe(0)
        ->and(GateAlert::query()->where('type', 'blacklisted_access')->where('priority', 'critical')->exists())->toBeTrue()
        ->and(AccessEvent::query()->where('scan_uuid', $request['scanId'])->value('anomaly'))->toBe('blacklisted');
    $this->assertDatabaseHas('audit_logs', ['action' => 'gate.blacklist_denied']);
});

it('logs and audits an unrecognized manual institutional ID', function () {
    $scanner = User::factory()->create(['role' => 'security']);
    $gate = Gate::factory()->create();
    $scanId = (string) Str::uuid();

    $this->actingAs($scanner)->postJson(route('api.gate-transactions.manual'), [
        'institutionalId' => 'UNKNOWN-01',
        'gateId' => $gate->id,
        'deviceId' => (string) Str::uuid(),
        'scanId' => $scanId,
        'reason' => 'QR scanner hardware failure',
    ])->assertUnprocessable()
        ->assertJsonPath('message', 'Institutional ID was not found or is inactive.');

    $this->assertDatabaseHas('access_events', [
        'scan_uuid' => $scanId,
        'result' => 'denied',
        'anomaly' => 'manual_identifier_not_found_or_inactive',
    ]);
    $this->assertDatabaseHas('audit_logs', ['action' => 'gate.manual_scan_denied']);
});
