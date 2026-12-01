<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateReportExport;
use App\Models\Office;
use App\Models\ReportExport;
use App\Models\User;
use App\Services\AuditService;
use App\Services\ReportExportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function index(Request $request, ReportExportService $reports): View
    {
        $data = $request->validate([
            'report_type' => ['nullable', 'in:occupancy,visitor_summary,gate_report,office_report,visitor_journey,incident_log'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'location' => ['nullable', 'string', 'max:120'],
            'visitor' => ['nullable', 'string', 'max:120'],
            'office_id' => ['nullable', 'integer', 'exists:offices,id'],
            'status' => ['nullable', 'in:pending,approved,ongoing_processing,on_process,done,completed,rejected,archived'],
            'security_personnel_id' => ['nullable', 'integer', 'exists:users,id'],
            'office_personnel_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);
        $reportTypes = $reports->availableTypes($request->user());
        $reportType = $data['report_type'] ?? $reportTypes[0] ?? null;
        abort_unless($reportType && in_array($reportType, $reportTypes, true), 403);

        $filters = [
            'from' => $data['from'] ?? now()->startOfMonth()->toDateString(),
            'to' => $data['to'] ?? today()->toDateString(),
        ];
        if (! empty($data['location'])) {
            $filters['location'] = $data['location'];
        }
        foreach (['visitor', 'office_id', 'status', 'security_personnel_id', 'office_personnel_id'] as $filterKey) {
            if (! empty($data[$filterKey])) {
                $filters[$filterKey] = $data[$filterKey];
            }
        }
        if ($request->user()->role === 'office') {
            $workspace = $request->attributes->get('officeWorkspace');
            abort_unless($workspace, 403);
            $filters['office_id'] = $workspace->id;
        }
        if ($request->user()->role === 'laboratory') {
            $workspace = $request->attributes->get('laboratoryWorkspace');
            abort_unless($workspace, 403);
            $filters['location'] = trim($workspace->name.' '.$workspace->room);
        }
        $preview = $reports->preview($request->user(), $reportType, $filters);

        return view('reports.index', [
            'reportTypes' => $reportTypes,
            'reportType' => $reportType,
            'filters' => $filters,
            'laboratory' => $request->attributes->get('laboratoryWorkspace'),
            'offices' => $request->user()->role === 'administrator'
                ? Office::query()->where('status', 'active')->orderBy('name')->get(['id', 'name'])
                : collect(),
            'securityPersonnel' => $request->user()->role === 'administrator'
                ? User::query()->where('role', 'security')->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                : collect(),
            'officePersonnel' => $request->user()->role === 'administrator'
                ? User::query()->where('role', 'office')->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                : collect(),
            'preview' => $preview,
            'exports' => ReportExport::query()
                ->where('user_id', $request->user()->id)
                ->whereIn('report_type', $reportTypes)
                ->when($request->user()->role === 'office', fn ($query) => $query->where('filters->office_id', $filters['office_id']))
                ->latest('id')
                ->limit(10)
                ->get(),
        ]);
    }

    public function export(Request $request, ReportExportService $reports, AuditService $audit): RedirectResponse|StreamedResponse
    {
        $data = $request->validate([
            'report_type' => ['required', 'in:occupancy,visitor_summary,gate_report,office_report,visitor_journey,incident_log'],
            'format' => ['required', 'in:csv,xls,pdf'],
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'location' => ['nullable', 'string', 'max:120'],
            'visitor' => ['nullable', 'string', 'max:120'],
            'office_id' => ['nullable', 'integer', 'exists:offices,id'],
            'status' => ['nullable', 'in:pending,approved,ongoing_processing,on_process,done,completed,rejected,archived'],
            'security_personnel_id' => ['nullable', 'integer', 'exists:users,id'],
            'office_personnel_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);
        abort_unless(in_array($data['report_type'], $reports->availableTypes($request->user()), true), 403);

        $filters = array_filter([
            'from' => Carbon::parse($data['from'])->toDateString(),
            'to' => Carbon::parse($data['to'])->toDateString(),
            'location' => $data['location'] ?? null,
            'visitor' => $data['visitor'] ?? null,
            'office_id' => $data['office_id'] ?? null,
            'status' => $data['status'] ?? null,
            'security_personnel_id' => $data['security_personnel_id'] ?? null,
            'office_personnel_id' => $data['office_personnel_id'] ?? null,
        ], fn ($value) => $value !== null && $value !== '');
        if ($request->user()->role === 'office') {
            $workspace = $request->attributes->get('officeWorkspace');
            abort_unless($workspace, 403);
            $filters['office_id'] = $workspace->id;
        }
        if ($request->user()->role === 'laboratory') {
            $workspace = $request->attributes->get('laboratoryWorkspace');
            abort_unless($workspace, 403);
            $filters['location'] = $workspace->name;
        }
        $query = $reports->query($request->user(), $data['report_type'], $filters);
        $rowCount = $query->count();

        $audit->logAudit([
            'actorId' => $request->user()->id,
            'action' => 'report.export_requested',
            'entity' => ReportExport::class,
            'entityId' => null,
            'ip' => $request->ip(),
            'metadata' => ['report_type' => $data['report_type'], 'format' => $data['format'], 'filters' => $filters, 'rows' => $rowCount],
        ]);

        if ($rowCount === 0) {
            return redirect()->route('reports.index', ['report_type' => $data['report_type']] + $filters)
                ->with('warning', 'No records match these filters. No export was generated.');
        }

        $periodDays = Carbon::parse($filters['from'])->diffInDays(Carbon::parse($filters['to']));
        if ($periodDays > (int) config('reports.background_after_days', 31)) {
            $reportExport = ReportExport::query()->create([
                'user_id' => $request->user()->id,
                'report_type' => $data['report_type'],
                'format' => $data['format'],
                'filters' => $filters,
                'status' => 'queued',
                'row_count' => $rowCount,
                'ip_address' => $request->ip(),
            ]);
            GenerateReportExport::dispatch($reportExport->id)->afterCommit();

            return redirect()->route('reports.exports.show', $reportExport)
                ->with('status', 'Your report is queued. A download link will be emailed when it is ready.');
        }

        return $reports->streamDownload($request->user(), $data['report_type'], $data['format'], $filters);
    }

    public function showExport(Request $request, ReportExport $reportExport, ReportExportService $reports): View
    {
        $this->authorizeExportWorkspace($request, $reportExport);
        abort_unless($reportExport->user_id === $request->user()->id, 404);
        abort_unless(in_array($reportExport->report_type, $reports->availableTypes($request->user()), true), 403);
        $downloadUrl = $reportExport->status === 'ready'
            ? URL::temporarySignedRoute(
                'reports.exports.download',
                now()->addMinutes((int) config('reports.download_link_minutes', 1440)),
                ['reportExport' => $reportExport->id],
            )
            : null;

        return view('reports.export', compact('reportExport', 'downloadUrl'));
    }

    public function download(Request $request, ReportExport $reportExport, AuditService $audit, ReportExportService $reports): StreamedResponse
    {
        $this->authorizeExportWorkspace($request, $reportExport);
        abort_unless($reportExport->user_id === $request->user()->id, 404);
        abort_unless(in_array($reportExport->report_type, $reports->availableTypes($request->user()), true), 403);
        abort_unless($reportExport->status === 'ready' && $reportExport->file_path, 404);
        abort_unless(Storage::disk('local')->exists($reportExport->file_path), 404);

        $audit->logAudit([
            'actorId' => $request->user()->id,
            'action' => 'report.export_downloaded',
            'entity' => ReportExport::class,
            'entityId' => $reportExport->id,
            'ip' => $request->ip(),
            'metadata' => ['report_type' => $reportExport->report_type, 'format' => $reportExport->format],
        ]);

        return Storage::disk('local')->download(
            $reportExport->file_path,
            $reportExport->report_type.'-'.$reportExport->id.'.'.$reportExport->format,
            ['Content-Type' => match ($reportExport->format) {
                'pdf' => 'application/pdf',
                'xls' => 'application/vnd.ms-excel; charset=UTF-8',
                default => 'text/csv; charset=UTF-8',
            }],
        );
    }

    public function retry(Request $request, ReportExport $reportExport, AuditService $audit, ReportExportService $reports): RedirectResponse
    {
        $this->authorizeExportWorkspace($request, $reportExport);
        abort_unless($reportExport->user_id === $request->user()->id, 404);
        abort_unless(in_array($reportExport->report_type, $reports->availableTypes($request->user()), true), 403);
        abort_unless($reportExport->status === 'failed', 409);

        $reportExport->update([
            'status' => 'queued',
            'failure_reason' => null,
            'completed_at' => null,
        ]);
        GenerateReportExport::dispatch($reportExport->id)->afterCommit();
        $audit->logAudit([
            'actorId' => $request->user()->id,
            'action' => 'report.export_retry_requested',
            'entity' => ReportExport::class,
            'entityId' => $reportExport->id,
            'ip' => $request->ip(),
            'metadata' => ['report_type' => $reportExport->report_type, 'format' => $reportExport->format],
        ]);

        return redirect()->route('reports.exports.show', $reportExport)
            ->with('status', 'Report export retry was queued.');
    }

    private function authorizeExportWorkspace(Request $request, ReportExport $reportExport): void
    {
        if ($request->user()->role !== 'office') {
            return;
        }

        $workspace = $request->attributes->get('officeWorkspace');
        abort_unless($workspace && (int) ($reportExport->filters['office_id'] ?? 0) === $workspace->id, 404);
    }
}
