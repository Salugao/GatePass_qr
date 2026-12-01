<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Models\UserZoneAuthorization;
use App\Services\DatabaseBackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('filters audit events by user, date, and action and flags repeated suspicious activity', function () {
    $administrator = User::factory()->create(['role' => 'administrator']);
    $security = User::factory()->create(['role' => 'security']);
    AuditLog::create(['actor_id' => $security->id, 'action' => 'auth.login_failed', 'subject_type' => User::class, 'subject_id' => $security->id, 'ip_address' => '192.0.2.10', 'created_at' => now()]);
    AuditLog::create(['actor_id' => $security->id, 'action' => 'auth.login_failed', 'subject_type' => User::class, 'subject_id' => $security->id, 'ip_address' => '192.0.2.10', 'created_at' => now()->subMinute()]);
    AuditLog::create(['actor_id' => $administrator->id, 'action' => 'account.updated', 'created_at' => now()]);

    $this->actingAs($administrator)->get(route('audit.index', [
        'user' => $security->id,
        'action' => 'auth.login_failed',
        'from' => today()->toDateString(),
        'to' => today()->toDateString(),
        'suspicious' => 1,
        'record_type' => 'User',
        'record_id' => $security->id,
    ]))->assertOk()
        ->assertSee('192.0.2.10')
        ->assertDontSee('account updated');
});

it('flags zone grants that exceed a user role and reads archived audit events from a verified backup', function () {
    Storage::fake('local');
    $administrator = User::factory()->create(['role' => 'administrator']);
    $security = User::factory()->create(['role' => 'security']);
    UserZoneAuthorization::query()->create(['user_id' => $security->id, 'zone' => 'office']);
    AuditLog::create(['actor_id' => $security->id, 'action' => 'account.updated', 'ip_address' => '192.0.2.11', 'created_at' => now()]);
    $backup = app(DatabaseBackupService::class)->create($administrator);
    expect(collect(app(DatabaseBackupService::class)->archivedAuditRows($backup))->contains('ip_address', '192.0.2.11'))->toBeTrue();

    $this->actingAs($administrator)->get(route('audit.index', ['archive_backup_id' => $backup->id]))
        ->assertOk()
        ->assertSee('Zone permissions exceed role')
        ->assertSee('office')
        ->assertSee('192.0.2.11')
        ->assertSee('Viewing the audit records preserved in backup');
});
