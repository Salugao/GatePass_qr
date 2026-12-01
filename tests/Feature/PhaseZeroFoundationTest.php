<?php

use App\Enums\GateStatus;
use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\DigitalId;
use App\Models\Gate;
use App\Models\Laboratory;
use App\Models\Member;
use App\Models\Office;
use App\Models\User;
use App\Services\DigitalIdSecretService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\GateSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('seeds the required foundation data without duplicating it on rerun', function () {
    config(['lab_access.initial_passwords' => array_fill_keys(['room1', 'room2', 'room3', 'room4', 'room6', 'crimlab1', 'crimlab2', 'crimlab3', 'smartroom', 'caplab-gf', 'caplab-sea', 'caplab-oceano', 'aqualab01', 'aqualab02'], 'TestingLaboratoryPass#2026')]);
    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(User::where('role', 'administrator')->count())->toBe(4)
        ->and(User::where('role', 'security')->count())->toBe(8)
        ->and(User::where('role', 'laboratory')->whereNotNull('laboratory_id')->count())->toBe(14)
        ->and(User::where('role', 'office')->count())->toBe(3)
        ->and(Member::count())->toBe(69)
        ->and(Gate::count())->toBe(2)
        ->and(Laboratory::count())->toBe(14)
        ->and(Office::count())->toBe(9);
});

it('adds missing standard gates without overwriting existing gate configuration', function () {
    $existingGate = Gate::factory()->create([
        'code' => 'MAIN',
        'name' => 'Configured Main Gate',
        'location' => 'North Campus',
        'status' => GateStatus::Closed,
    ]);

    $this->seed(GateSeeder::class);
    $this->seed(GateSeeder::class);

    expect($existingGate->fresh()->name)->toBe('Configured Main Gate')
        ->and($existingGate->fresh()->location)->toBe('North Campus')
        ->and($existingGate->fresh()->status)->toBe(GateStatus::Closed)
        ->and(Gate::query()->where('code', 'EAST')->value('name'))->toBe('East Gate')
        ->and(Gate::query()->count())->toBe(2);
});

it('stores digital id secrets encrypted and excludes them from serialized data', function () {
    config(['digital_id.encryption_key' => base64_encode(str_repeat('a', 32))]);
    $member = Member::factory()->create();
    $secret = random_bytes(32);
    $secrets = app(DigitalIdSecretService::class);

    $digitalId = DigitalId::create([
        'member_id' => $member->id,
        'credential_uuid' => (string) Str::uuid(),
        'secret_encrypted' => $secrets->encrypt($secret),
    ]);

    expect($secrets->decrypt($digitalId->secret_encrypted))->toBe($secret)
        ->and(DB::table('digital_ids')->where('id', $digitalId->id)->value('secret_encrypted'))->not->toBe($secret)
        ->and($digitalId->toArray())->not->toHaveKey('secret_encrypted');
});

it('keeps account status synchronized with the existing active flag', function () {
    $user = User::factory()->create();

    $user->update(['is_active' => false]);

    expect($user->fresh()->status)->toBe(UserStatus::Disabled);

    $user->update(['status' => UserStatus::Suspended]);

    expect($user->fresh()->status)->toBe(UserStatus::Suspended)
        ->and($user->fresh()->is_active)->toBeFalse();
});

it('prevents audit log updates', function () {
    $auditLog = AuditLog::create(['action' => 'foundation.test']);

    expect(fn () => $auditLog->update(['action' => 'foundation.changed']))
        ->toThrow(LogicException::class, 'Audit logs cannot be updated.');

    $this->assertDatabaseHas('audit_logs', ['action' => 'audit.mutation_blocked']);
});

it('prevents audit log deletion', function () {
    $auditLog = AuditLog::create(['action' => 'foundation.test']);

    expect(fn () => $auditLog->delete())
        ->toThrow(LogicException::class, 'Audit logs cannot be deleted.');

    $this->assertDatabaseHas('audit_logs', ['action' => 'audit.mutation_blocked']);
});

it('blocks direct database updates and deletions of audit records', function () {
    $auditLog = AuditLog::create(['action' => 'foundation.database-test']);

    expect(fn () => DB::table('audit_logs')->where('id', $auditLog->id)->update(['action' => 'tampered']))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::table('audit_logs')->where('id', $auditLog->id)->delete())
        ->toThrow(QueryException::class);
});
