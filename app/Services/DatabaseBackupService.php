<?php

namespace App\Services;

use App\Enums\BackupRecordStatus;
use App\Enums\BackupRecordType;
use App\Exceptions\BackupRestoreException;
use App\Models\BackupRecord;
use App\Models\User;
use App\Support\AuditLogImmutability;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use JsonException;
use Throwable;

class DatabaseBackupService
{
    private const SCHEMA_VERSION = '1';

    public function create(?User $actor = null, ?string $ipAddress = null): BackupRecord
    {
        $disk = Storage::disk('local');
        $directory = $disk->path('backups');
        $disk->makeDirectory('backups');
        $estimatedBytes = $this->estimateDatabaseSize();
        $freeBytes = @disk_free_space($directory);

        if ($freeBytes !== false && $freeBytes < ($estimatedBytes + 1048576)) {
            $this->auditBackupFailure($actor, $ipAddress, 'Insufficient disk space.');
            throw new BackupRestoreException('Insufficient disk space. The backup was not created.');
        }

        $file = 'backups/gatepassqr-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(6)).'.json';
        $record = BackupRecord::query()->create([
            'type' => BackupRecordType::Database,
            'file' => $file,
            'checksum' => '',
            'schema_version' => self::SCHEMA_VERSION,
            'status' => BackupRecordStatus::Pending,
            'at' => now(),
            'created_by' => $actor?->id,
        ]);

        try {
            $tables = [];
            foreach ($this->applicationTableListing() as $table) {
                $tableName = str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table;
                if (str_starts_with($tableName, 'sqlite_')) {
                    continue;
                }
                $tables[$tableName] = DB::table($tableName)->get()->map(fn (object $row): array => (array) $row)->all();
            }

            $snapshot = [
                'application' => 'GatePassQR',
                'schema_version' => self::SCHEMA_VERSION,
                'created_at' => now()->toIso8601String(),
                'tables' => $tables,
            ];
            $payload = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
            $checksum = hash('sha256', $payload);
            $disk->put($file, json_encode([
                'checksum_sha256' => $checksum,
                'snapshot' => $snapshot,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $record->update(['checksum' => $checksum, 'status' => BackupRecordStatus::Completed]);
            app(AuditService::class)->logAudit([
                'actorId' => $actor?->id,
                'action' => $actor ? 'backup.created' : 'backup.scheduled_created',
                'entity' => BackupRecord::class,
                'entityId' => $record->id,
                'ip' => $ipAddress,
                'metadata' => ['file' => $file, 'checksum' => $checksum, 'schema_version' => self::SCHEMA_VERSION],
            ]);

            return $record->refresh();
        } catch (Throwable $exception) {
            $disk->delete($file);
            $record->update(['status' => BackupRecordStatus::Failed]);
            $this->auditBackupFailure($actor, $ipAddress, $exception->getMessage(), $record);
            throw $exception;
        }
    }

    public function restore(BackupRecord $record, ?User $actor = null, ?string $ipAddress = null): void
    {
        $disk = Storage::disk('local');
        $snapshot = $this->validatedSnapshot($record);
        $checksum = hash('sha256', json_encode($snapshot, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        if (($snapshot['application'] ?? null) !== 'GatePassQR' || (string) ($snapshot['schema_version'] ?? '') !== self::SCHEMA_VERSION) {
            throw new BackupRestoreException('The backup schema version does not match this application.');
        }

        $tables = $snapshot['tables'] ?? null;
        $existingTables = array_values(array_map(
            fn (string $table): string => str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table,
            array_filter($this->applicationTableListing(), fn (string $table): bool => ! str_starts_with(str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table, 'sqlite_')),
        ));
        if (! is_array($tables) || array_diff($existingTables, array_keys($tables)) !== [] || array_diff(array_keys($tables), $existingTables) !== []) {
            throw new BackupRestoreException('The backup schema does not match the current database.');
        }

        $this->restoreTables($tables);
        BackupRecord::query()->whereKey($record->id)->update([
            'status' => BackupRecordStatus::Completed->value,
            'checksum' => $checksum,
        ]);
        app(AuditService::class)->logAudit([
            'actorId' => $actor?->id,
            'action' => 'backup.restored',
            'entity' => BackupRecord::class,
            'entityId' => $record->id,
            'ip' => $ipAddress,
            'metadata' => ['file' => $record->file, 'checksum' => $checksum],
        ]);
    }

    public function archivedAuditRows(BackupRecord $record): array
    {
        return $this->validatedSnapshot($record)['tables']['audit_logs'] ?? [];
    }

    private function validatedSnapshot(BackupRecord $record): array
    {
        $disk = Storage::disk('local');
        if (! $disk->exists($record->file)) {
            throw new BackupRestoreException('The selected backup file is missing.');
        }

        try {
            $envelope = json_decode($disk->get($record->file), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new BackupRestoreException('The backup file is not valid JSON.', previous: $exception);
        }

        $snapshot = $envelope['snapshot'] ?? null;
        if (! is_array($snapshot) || ! isset($envelope['checksum_sha256'])) {
            throw new BackupRestoreException('The backup file has an invalid format.');
        }

        $checksum = hash('sha256', json_encode($snapshot, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        if (! hash_equals((string) $envelope['checksum_sha256'], $checksum) || ! hash_equals($record->checksum, $checksum)) {
            throw new BackupRestoreException('The backup checksum is invalid. Restore was halted.');
        }

        return $snapshot;
    }

    private function restoreTables(array $tables): void
    {
        AuditLogImmutability::uninstall();
        if (DB::connection()->getDriverName() === 'sqlite' && DB::transactionLevel() > 0) {
            DB::statement('PRAGMA defer_foreign_keys = ON');
        }
        Schema::disableForeignKeyConstraints();

        try {
            DB::transaction(function () use ($tables): void {
                foreach (array_keys($tables) as $table) {
                    DB::table($table)->delete();
                }

                foreach ($tables as $table => $rows) {
                    foreach (array_chunk($rows, 500) as $chunk) {
                        if ($chunk !== []) {
                            DB::table($table)->insert($chunk);
                        }
                    }
                }
            });
        } finally {
            Schema::enableForeignKeyConstraints();
            AuditLogImmutability::install();
        }
    }

    private function estimateDatabaseSize(): int
    {
        $total = 0;
        foreach ($this->applicationTableListing() as $table) {
            $tableName = str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table;
            if (! str_starts_with($tableName, 'sqlite_')) {
                $total += (int) DB::table($tableName)->count() * 1024;
            }
        }

        return max($total, 1048576);
    }

    /** @return list<string> */
    private function applicationTableListing(): array
    {
        $connection = DB::connection();
        $schema = $connection->getDriverName() === 'mysql' ? $connection->getDatabaseName() : null;

        return Schema::getTableListing($schema);
    }

    private function auditBackupFailure(?User $actor, ?string $ipAddress, string $reason, ?BackupRecord $record = null): void
    {
        app(AuditService::class)->logAudit([
            'actorId' => $actor?->id,
            'action' => 'backup.failed',
            'entity' => BackupRecord::class,
            'entityId' => $record?->id,
            'ip' => $ipAddress,
            'metadata' => ['reason' => Str::limit($reason, 500)],
        ]);

        if ($actor === null) {
            try {
                $recipients = User::query()->where('role', 'administrator')->where('is_active', true)->pluck('email');
                if ($recipients->isNotEmpty()) {
                    Mail::raw('The scheduled GatePassQR database backup failed: '.$reason, function ($message) use ($recipients): void {
                        $message->to($recipients->all())->subject('GatePassQR scheduled backup failed');
                    });
                }
            } catch (Throwable) {
                // The failure remains recorded in the audit trail if email delivery is unavailable.
            }
        }
    }
}
