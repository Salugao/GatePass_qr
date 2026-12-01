<?php

use App\Exceptions\BackupRestoreException;
use App\Models\BackupRecord;
use App\Models\User;
use App\Services\DatabaseBackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('creates a checksummed full database backup and restores its data', function () {
    Storage::fake('local');
    $administrator = User::factory()->create(['role' => 'administrator', 'name' => 'Before backup']);
    $backups = app(DatabaseBackupService::class);
    $record = $backups->create($administrator, '127.0.0.1');

    expect($record->status->value)->toBe('completed')
        ->and(Storage::disk('local')->exists($record->file))->toBeTrue()
        ->and(strlen($record->checksum))->toBe(64);

    $administrator->update(['name' => 'After backup']);
    $backups->restore($record, $administrator, '127.0.0.1');

    expect($administrator->fresh()->name)->toBe('Before backup')
        ->and($record->fresh()->status->value)->toBe('completed');
    $this->assertDatabaseHas('audit_logs', ['action' => 'backup.restored']);
});

it('halts a restore when the backup checksum is corrupted', function () {
    Storage::fake('local');
    $administrator = User::factory()->create(['role' => 'administrator', 'name' => 'Current value']);
    $record = app(DatabaseBackupService::class)->create($administrator);
    $envelope = json_decode(Storage::disk('local')->get($record->file), true);
    $envelope['snapshot']['tables']['users'][0]['name'] = 'Tampered value';
    Storage::disk('local')->put($record->file, json_encode($envelope));

    expect(fn () => app(DatabaseBackupService::class)->restore($record, $administrator))
        ->toThrow(BackupRestoreException::class, 'checksum is invalid');

    expect($administrator->fresh()->name)->toBe('Current value');
});

it('requires explicit confirmation before entering maintenance mode for restore', function () {
    $administrator = User::factory()->create(['role' => 'administrator']);
    $backup = BackupRecord::factory()->create(['created_by' => $administrator->id]);

    $this->actingAs($administrator)->post(route('backup.restore', $backup))
        ->assertSessionHasErrors('confirm_restore');
});
