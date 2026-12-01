<?php

namespace App\Http\Controllers;

use App\Exceptions\BackupRestoreException;
use App\Models\BackupRecord;
use App\Services\AuditService;
use App\Services\DatabaseBackupService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BackupController extends Controller
{
    public function store(Request $request, DatabaseBackupService $backups): RedirectResponse|StreamedResponse
    {
        try {
            $record = $backups->create($request->user(), $request->ip());
        } catch (BackupRestoreException $exception) {
            return back()->with('warning', $exception->getMessage());
        }

        return Storage::disk('local')->download($record->file);
    }

    public function restore(Request $request, BackupRecord $backupRecord, DatabaseBackupService $backups, AuditService $audit): RedirectResponse
    {
        $request->validate(['confirm_restore' => ['accepted']]);
        abort_unless($backupRecord->status->value === 'completed', 409, 'Only completed backups can be restored.');

        Artisan::call('down', ['--retry' => 0]);
        try {
            $backups->restore($backupRecord, $request->user(), $request->ip());
        } catch (BackupRestoreException $exception) {
            $audit->logAudit([
                'actorId' => $request->user()->id,
                'action' => 'backup.restore_failed',
                'entity' => BackupRecord::class,
                'entityId' => $backupRecord->id,
                'ip' => $request->ip(),
                'metadata' => ['reason' => $exception->getMessage()],
            ]);

            return back()->with('warning', $exception->getMessage());
        } finally {
            Artisan::call('up');
        }

        return back()->with('status', 'Database restored and checksum verified.');
    }
}
