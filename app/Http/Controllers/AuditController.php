<?php

namespace App\Http\Controllers;

use App\Exceptions\BackupRestoreException;
use App\Models\AuditLog;
use App\Models\BackupRecord;
use App\Models\User;
use App\Services\DatabaseBackupService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class AuditController extends Controller
{
    public function index(Request $request, DatabaseBackupService $backups): View
    {
        $filters = $request->validate([
            'user' => ['nullable', 'integer', 'exists:users,id'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'action' => ['nullable', 'string', 'max:120'],
            'record_type' => ['nullable', 'string', 'max:120'],
            'record_id' => ['nullable', 'integer', 'min:1'],
            'suspicious' => ['nullable', 'boolean'],
            'archive_backup_id' => ['nullable', 'integer', 'exists:backup_records,id'],
        ]);
        $query = AuditLog::query()->with('actor:id,name')->latest('created_at');

        if (! empty($filters['user'])) {
            $query->where('actor_id', $filters['user']);
        }
        if (! empty($filters['from'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['from'])->startOfDay());
        }
        if (! empty($filters['to'])) {
            $query->where('created_at', '<=', Carbon::parse($filters['to'])->endOfDay());
        }
        if (! empty($filters['action'])) {
            $query->where('action', 'like', '%'.$filters['action'].'%');
        }
        if (! empty($filters['record_type'])) {
            $query->where('subject_type', 'like', '%'.$filters['record_type'].'%');
        }
        if (! empty($filters['record_id'])) {
            $query->where('subject_id', $filters['record_id']);
        }
        if (! empty($filters['suspicious'])) {
            $suspiciousActions = ['gate.after_hours_override', 'visitor.pass_manual_override', 'auth.login_failed', 'auth.account_lock_rejected'];
            $repeatedActors = AuditLog::query()->select('actor_id')->whereIn('action', $suspiciousActions)
                ->where('created_at', '>=', now()->subDay())->whereNotNull('actor_id')
                ->groupBy('actor_id')->havingRaw('COUNT(*) >= 2');
            $query->whereIn('action', $suspiciousActions)->whereIn('actor_id', $repeatedActors);
        }

        $allowedZonesByRole = [
            'administrator' => ['campus', 'laboratory', 'office'],
            'security' => ['campus'],
            'laboratory' => ['laboratory'],
            'office' => ['office'],
        ];
        $permissionAlerts = User::query()->with('zoneAuthorizations')->get()
            ->filter(fn (User $user): bool => $user->zoneAuthorizations->contains(
                fn ($authorization): bool => ! in_array($authorization->zone, $allowedZonesByRole[$user->role] ?? [], true),
            ));

        $logs = $query->paginate(50)->withQueryString();
        $archive = null;
        if (! empty($filters['archive_backup_id'])) {
            $archive = BackupRecord::query()->where('status', 'completed')->findOrFail($filters['archive_backup_id']);
            try {
                $archivedAuditRows = $backups->archivedAuditRows($archive);
            } catch (BackupRestoreException $exception) {
                return back()->with('warning', $exception->getMessage());
            }
            $archivedRows = collect($archivedAuditRows)->map(function (array $row): AuditLog {
                $log = new AuditLog;
                $log->setRawAttributes($row, true);

                return $log;
            });
            if (! empty($filters['user'])) {
                $archivedRows = $archivedRows->where('actor_id', (int) $filters['user']);
            }
            if (! empty($filters['from'])) {
                $archivedRows = $archivedRows->filter(fn (AuditLog $log): bool => $log->created_at >= Carbon::parse($filters['from'])->startOfDay());
            }
            if (! empty($filters['to'])) {
                $archivedRows = $archivedRows->filter(fn (AuditLog $log): bool => $log->created_at <= Carbon::parse($filters['to'])->endOfDay());
            }
            if (! empty($filters['action'])) {
                $archivedRows = $archivedRows->filter(fn (AuditLog $log): bool => str_contains($log->action, $filters['action']));
            }
            if (! empty($filters['record_type'])) {
                $archivedRows = $archivedRows->filter(fn (AuditLog $log): bool => str_contains($log->subject_type ?? '', $filters['record_type']));
            }
            if (! empty($filters['record_id'])) {
                $archivedRows = $archivedRows->where('subject_id', (int) $filters['record_id']);
            }
            $logs = new LengthAwarePaginator(
                $archivedRows->sortByDesc('created_at')->forPage($request->integer('page', 1), 50)->values(),
                $archivedRows->count(),
                50,
                $request->integer('page', 1),
                ['path' => $request->url(), 'query' => $request->query()],
            );
            $logs->getCollection()->each(fn (AuditLog $log) => $log->load('actor'));
        }

        return view('audit.index', [
            'logs' => $logs,
            'archive' => $archive,
            'users' => User::query()->orderBy('name')->get(['id', 'name', 'role']),
            'permissionAlerts' => $permissionAlerts,
            'backups' => BackupRecord::query()->latest('at')->limit(20)->get(),
        ]);
    }
}
