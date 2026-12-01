<?php

use App\Enums\GateTransactionSubjectType;
use App\Models\AuditLog;
use App\Models\Gate;
use App\Models\GateAlert;
use App\Models\GateTransaction;
use App\Models\Member;
use App\Models\OccupancyClosure;
use App\Models\OccupancyState;
use App\Models\ScannerTerminal;
use App\Models\User;
use App\Services\GateTransactionService;
use App\Services\OccupancyService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('restricts occupancy monitoring and reset to administrators', function () {
    $security = User::factory()->create(['role' => 'security']);
    $this->actingAs($security)->get(route('occupancy.index'))->assertForbidden();
    $this->post(route('occupancy.reset'), ['reason' => 'Emergency building sweep'])->assertForbidden();

    $admin = User::factory()->create(['role' => 'administrator']);
    $this->actingAs($admin)->get(route('occupancy.index'))->assertOk()->assertSee('Campus occupancy');
});

it('shows unsynced terminals and returns a live occupancy snapshot to administrators', function () {
    $admin = User::factory()->create(['role' => 'administrator']);
    $terminal = ScannerTerminal::factory()->create([
        'actor_id' => $admin->id,
        'pending_scan_count' => 2,
        'last_seen_at' => now()->subMinutes(10),
        'last_synced_at' => now()->subMinutes(10),
    ]);

    $this->actingAs($admin)->get(route('occupancy.index'))
        ->assertOk()
        ->assertSee('2 pending')
        ->assertSee($terminal->gate->name);

    $this->getJson(route('api.occupancy'))
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('headcount', 0)
        ->assertJsonPath('present', [])
        ->assertJsonPath('exited', []);
});

it('audits emergency reset and writes exit transactions for everyone still present', function () {
    $this->travelTo('2026-11-19 10:00:00');
    $security = User::factory()->create(['role' => 'security']);
    $admin = User::factory()->create(['role' => 'administrator']);
    $member = Member::factory()->create();
    $gate = Gate::factory()->create();
    $overnightAlert = GateAlert::query()->create([
        'type' => 'overnight_occupancy',
        'priority' => 'high',
        'message' => 'Closing check found people still on campus.',
    ]);
    app(GateTransactionService::class)->record(
        $security,
        $gate,
        GateTransactionSubjectType::Member,
        $member->id,
        null,
        at: now(),
    );

    $this->actingAs($admin)->post(route('occupancy.reset'), [
        'reason' => 'Emergency evacuation headcount reset',
    ])->assertSessionHas('status');

    expect(OccupancyState::query()->value('current_count'))->toBe(0)
        ->and(GateTransaction::query()->where('direction', 'exit')->count())->toBe(1)
        ->and($overnightAlert->fresh()->resolved_at)->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'occupancy.emergency_reset')->exists())->toBeTrue();
    $this->assertDatabaseHas('access_events', [
        'actor_id' => $admin->id,
        'credential_type' => 'occupancy_reset',
        'anomaly' => 'emergency_reset',
    ]);
});

it('defers closing reset until the campus is empty and records auto-reset once', function () {
    $this->travelTo('2026-11-19 10:00:00');
    $security = User::factory()->create(['role' => 'security']);
    $member = Member::factory()->create();
    $gate = Gate::factory()->create();
    $transactions = app(GateTransactionService::class);
    $occupancy = app(OccupancyService::class);
    $transactions->record($security, $gate, GateTransactionSubjectType::Member, $member->id, null, at: now());

    $this->travelTo('2026-11-19 22:00:00');
    $occupancy->checkClosing(now());

    $closure = OccupancyClosure::query()->firstOrFail();
    expect($closure->pending_count)->toBe(1)
        ->and($closure->reset_at)->toBeNull()
        ->and(OccupancyState::query()->value('current_count'))->toBe(1);
    expect(GateAlert::query()->where('type', 'overnight_occupancy')->whereNull('resolved_at')->exists())->toBeTrue();

    $this->travelTo('2026-11-19 22:15:00');
    $transactions->record(
        $security,
        $gate,
        GateTransactionSubjectType::Member,
        $member->id,
        null,
        requestedDirection: 'exit',
        at: now(),
    );
    $occupancy->checkClosing(now());

    expect($closure->fresh()->pending_count)->toBe(0)
        ->and($closure->fresh()->reset_at)->not->toBeNull()
        ->and(GateAlert::query()->where('type', 'overnight_occupancy')->whereNull('resolved_at')->exists())->toBeFalse()
        ->and(AuditLog::query()->where('action', 'occupancy.auto_reset')->count())->toBe(1);

    $this->travelTo('2026-11-19 22:30:00');
    $occupancy->checkClosing(now());
    expect(AuditLog::query()->where('action', 'occupancy.auto_reset')->count())->toBe(1)
        ->and(OccupancyClosure::query()->count())->toBe(1);
});
