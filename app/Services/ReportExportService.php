<?php

namespace App\Services;

use App\Mail\ReportExportReady;
use App\Models\AccessEvent;
use App\Models\GateAlert;
use App\Models\GateTransaction;
use App\Models\LabAccessLog;
use App\Models\OfficeAccessLog;
use App\Models\ReportExport;
use App\Models\User;
use App\Models\VisitorRegistration;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportExportService
{
    /**
     * @param  array{from: string, to: string, location?: string, office_id?: int}  $filters
     * @return Builder<Model>
     */
    public function query(User $user, string $reportType, array $filters): Builder
    {
        abort_unless(in_array($reportType, $this->availableTypes($user), true), 403);

        $from = Carbon::parse($filters['from'])->startOfDay();
        $to = Carbon::parse($filters['to'])->endOfDay();
        $query = match ($reportType) {
            'occupancy' => $this->occupancyQuery($user, $from, $to),
            'visitor_summary' => $this->visitorSummaryQuery($user, $from, $to, $filters),
            'gate_report' => $this->gateReportQuery($from, $to),
            'office_report' => $this->officeReportQuery($from, $to),
            'visitor_journey' => $this->visitorJourneyQuery($from, $to),
            'incident_log' => AccessEvent::query()
                ->with(['user:id,name,id_number', 'visitorRegistration:id,name,id_number', 'actor:id,name'])
                ->whereBetween('scanned_at', [$from, $to])
                ->where(fn (Builder $events) => $events->where('result', 'denied')->orWhereNotNull('anomaly'))
                ->orderBy('id'),
        };

        if (! empty($filters['location'])) {
            $location = $filters['location'];
            if ($reportType === 'occupancy') {
                $this->filterOccupancyLocation($query, $user, $location);
            } elseif ($reportType === 'visitor_summary') {
                $this->filterVisitorLocation($query, $user, $location);
            } elseif ($reportType === 'office_report') {
                $query->whereHas('office', fn (Builder $offices) => $offices->where('name', 'like', '%'.$location.'%'));
            } elseif ($reportType === 'visitor_journey') {
                $this->filterVisitorLocation($query, $user, $location);
            } else {
                $query->where('location', 'like', '%'.$location.'%');
            }
        }

        if (in_array($reportType, ['gate_report', 'office_report', 'visitor_journey'], true)
            || ($reportType === 'visitor_summary' && $user->role === 'administrator')) {
            $this->filterVisitorReport($query, $reportType, $filters);
        }

        return $query;
    }

    /**
     * @return array<int, string>
     */
    public function availableTypes(User $user): array
    {
        return match ($user->role) {
            'administrator' => ['occupancy', 'visitor_summary', 'gate_report', 'office_report', 'visitor_journey', 'incident_log'],
            'security' => ['occupancy', 'visitor_summary'],
            'laboratory' => ['occupancy'],
            'office' => ['visitor_summary'],
            default => [],
        };
    }

    /**
     * @param  array{from: string, to: string, location?: string, office_id?: int}  $filters
     * @return array{headers: array<int, string>, rows: array<int, array<int, string>>, total: int}
     */
    public function preview(User $user, string $reportType, array $filters): array
    {
        $query = $this->query($user, $reportType, $filters);
        $records = (clone $query)->limit((int) config('reports.preview_limit', 100))->get();
        $this->loadJourneyAlerts($records, $reportType);

        return [
            'headers' => $this->headers($reportType, $user),
            'rows' => $records->map(fn (Model $record): array => $this->row($record, $reportType, $user))->all(),
            'total' => $query->count(),
        ];
    }

    /**
     * @param  array{from: string, to: string, location?: string, office_id?: int}  $filters
     */
    public function streamDownload(User $user, string $reportType, string $format, array $filters): StreamedResponse
    {
        $query = $this->query($user, $reportType, $filters);
        $rows = fn (): iterable => $this->rows($query, $reportType);
        $total = $query->count();
        $filename = $reportType.'-'.now()->format('Ymd-His').'.'.$format;

        if ($format === 'csv') {
            return response()->streamDownload(function () use ($rows, $reportType, $user, $total): void {
                $output = fopen('php://output', 'wb');
                fputcsv($output, $this->headers($reportType, $user));
                foreach ($rows() as $record) {
                    fputcsv($output, $this->row($record, $reportType, $user));
                }
                fputcsv($output, ['Total records', (string) $total]);
                fclose($output);
            }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        if ($format === 'xls') {
            return response()->streamDownload(function () use ($rows, $reportType, $user, $total): void {
                $output = fopen('php://output', 'wb');
                $this->writeExcelStart($output, $this->label($reportType));
                $this->writeExcelRow($output, $this->headers($reportType, $user));
                foreach ($rows() as $record) {
                    $this->writeExcelRow($output, $this->row($record, $reportType, $user));
                }
                $this->writeExcelRow($output, ['Total records', (string) $total]);
                fwrite($output, '</Table></Worksheet></Workbook>');
                fclose($output);
            }, $filename, ['Content-Type' => 'application/vnd.ms-excel; charset=UTF-8']);
        }

        $lines = [$this->label($reportType).' · Generated '.now()->format('Y-m-d H:i:s'), implode(' | ', $this->headers($reportType, $user))];
        foreach ($rows() as $record) {
            $lines[] = implode(' | ', $this->row($record, $reportType, $user));
        }
        $lines[] = 'Total records: '.$total;

        return response()->streamDownload(
            fn () => print $this->pdf($lines),
            $filename,
            ['Content-Type' => 'application/pdf'],
        );
    }

    public function generateQueued(ReportExport $reportExport): void
    {
        $user = $reportExport->user()->firstOrFail();
        $query = $this->query($user, $reportExport->report_type, $reportExport->filters);
        $rowCount = $query->count();

        if ($rowCount === 0) {
            $reportExport->update(['status' => 'empty', 'row_count' => 0, 'completed_at' => now()]);

            return;
        }

        $path = 'report-exports/'.$reportExport->id.'.'.$reportExport->format;
        Storage::disk('local')->makeDirectory('report-exports');
        $absolutePath = Storage::disk('local')->path($path);

        if ($reportExport->format === 'xls') {
            $output = fopen($absolutePath, 'wb');
            $this->writeExcelStart($output, $this->label($reportExport->report_type));
            $this->writeExcelRow($output, $this->headers($reportExport->report_type, $user));
            foreach ($this->rows($query, $reportExport->report_type) as $record) {
                $this->writeExcelRow($output, $this->row($record, $reportExport->report_type, $user));
            }
            $this->writeExcelRow($output, ['Total records', (string) $rowCount]);
            fwrite($output, '</Table></Worksheet></Workbook>');
            fclose($output);
        } elseif ($reportExport->format === 'csv') {
            $output = fopen($absolutePath, 'wb');
            fputcsv($output, $this->headers($reportExport->report_type, $user));
            foreach ($this->rows($query, $reportExport->report_type) as $record) {
                fputcsv($output, $this->row($record, $reportExport->report_type, $user));
            }
            fputcsv($output, ['Total records', (string) $rowCount]);
            fclose($output);
        } else {
            $lines = [
                $this->label($reportExport->report_type).' · Generated '.now()->format('Y-m-d H:i:s'),
                implode(' | ', $this->headers($reportExport->report_type, $user)),
            ];
            foreach ($this->rows($query, $reportExport->report_type) as $record) {
                $lines[] = implode(' | ', $this->row($record, $reportExport->report_type, $user));
            }
            $lines[] = 'Total records: '.$rowCount;
            file_put_contents($absolutePath, $this->pdf($lines));
        }

        $reportExport->update([
            'status' => 'ready',
            'file_path' => $path,
            'row_count' => $rowCount,
            'failure_reason' => null,
            'completed_at' => now(),
        ]);
        app(AuditService::class)->logAudit([
            'actorId' => $user->id,
            'action' => 'report.export_completed',
            'entity' => ReportExport::class,
            'entityId' => $reportExport->id,
            'ip' => $reportExport->ip_address,
            'metadata' => ['report_type' => $reportExport->report_type, 'format' => $reportExport->format, 'rows' => $rowCount],
        ]);

        $downloadUrl = URL::temporarySignedRoute(
            'reports.exports.download',
            now()->addMinutes((int) config('reports.download_link_minutes', 1440)),
            ['reportExport' => $reportExport->id],
        );
        Mail::to($user)->send(new ReportExportReady(
            $this->label($reportExport->report_type),
            $downloadUrl,
        ));
    }

    /**
     * @return array<int, string>
     */
    private function headers(string $reportType, User $user): array
    {
        return match ($reportType) {
            'occupancy' => $user->role === 'laboratory'
                ? ['Time', 'Member', 'ID number', 'Laboratory', 'Room', 'Direction', 'Result']
                : ['Time', 'Subject type', 'Subject ID', 'Gate', 'Direction'],
            'visitor_summary' => $user->role === 'office'
                ? ['Time', 'Visitor', 'ID number', 'Office', 'Direction', 'Result']
                : ['Visit date', 'Visitor', 'Contact', 'Destination', 'Purpose', 'Status'],
            'gate_report' => ['Visitor', 'Visitor ID', 'Date and time', 'Gate', 'Direction', 'Security personnel', 'Visit status'],
            'office_report' => ['Visitor', 'Visitor ID', 'Office', 'Purpose', 'Date and time', 'Direction', 'Office personnel', 'Office status'],
            'visitor_journey' => [
                'Visitor', 'Visitor ID', 'Destination office', 'Purpose', 'Visit date', 'Registered at',
                'Gate entry', 'Entry security', 'Office notified', 'Office arrival', 'Arrival personnel',
                'Security notified of arrival', 'Office completion', 'Completion personnel',
                'Security notified of completion', 'Gate exit', 'Exit security', 'Gate status', 'Office status', 'Overall status',
            ],
            default => ['Time', 'Name', 'ID number', 'Zone', 'Location', 'Result', 'Incident'],
        };
    }

    /**
     * @return array<int, string>
     */
    private function row(Model $record, string $reportType, User $user): array
    {
        if ($record instanceof GateTransaction) {
            return [
                $record->at?->toDateTimeString() ?? '',
                (string) $record->subject_type,
                (string) $record->subject_id,
                $record->gate?->name ?? '',
                $record->direction->value,
            ];
        }

        if ($record instanceof LabAccessLog) {
            return [
                $record->accessed_at?->toDateTimeString() ?? '',
                $record->member?->name ?? '',
                $record->member?->institutional_id ?? '',
                $record->laboratory?->name ?? '',
                $record->laboratory?->room ?? '',
                $record->direction ?? '',
                $record->result,
            ];
        }

        if ($record instanceof OfficeAccessLog) {
            if ($reportType === 'office_report') {
                return [
                    $record->visitorRegistration?->name ?? '',
                    $record->visitorRegistration?->id_number ?? '',
                    $record->office?->name ?? '',
                    $record->visitorRegistration?->purpose ?? '',
                    $record->accessed_at?->toDateTimeString() ?? '',
                    $record->direction ?? '',
                    $record->actor?->name ?? '',
                    $record->visitorRegistration?->office_status ?? '',
                ];
            }

            return [
                $record->accessed_at?->toDateTimeString() ?? '',
                $record->visitorRegistration?->name ?? $record->member?->name ?? '',
                $record->visitorRegistration?->id_number ?? $record->member?->institutional_id ?? '',
                $record->office?->name ?? '',
                $record->direction ?? '',
                $record->result,
            ];
        }

        if ($record instanceof VisitorRegistration) {
            if ($reportType === 'visitor_journey') {
                $gateEvents = $record->accessEvents
                    ->where('zone', 'campus')
                    ->where('result', 'allowed');
                $officeLogs = $record->officeAccessLogs->where('result', 'allowed');
                $entry = $gateEvents->firstWhere('direction', 'entry');
                $exit = $gateEvents->last(fn (AccessEvent $event): bool => $event->direction === 'exit');
                $arrival = $officeLogs->firstWhere('direction', 'entry');
                $completion = $officeLogs->last(fn (OfficeAccessLog $log): bool => in_array($log->direction, ['exit', 'completion'], true));
                $alerts = $record->getRelation('journeyAlerts');

                return [
                    $record->name,
                    $record->id_number,
                    $record->destinationOffice?->name ?? $record->destination,
                    $record->purpose,
                    $record->visit_date?->toDateString() ?? '',
                    $record->created_at?->toDateTimeString() ?? '',
                    $entry?->scanned_at?->toDateTimeString() ?? '',
                    $entry?->actor?->name ?? '',
                    $alerts->firstWhere('type', 'visitor_pass_approved')?->created_at?->toDateTimeString() ?? '',
                    $record->office_arrived_at?->toDateTimeString() ?? $arrival?->accessed_at?->toDateTimeString() ?? '',
                    $arrival?->actor?->name ?? '',
                    $alerts->firstWhere('type', 'visitor_office_arrived')?->created_at?->toDateTimeString() ?? '',
                    $record->office_completed_at?->toDateTimeString() ?? $completion?->accessed_at?->toDateTimeString() ?? '',
                    $completion?->actor?->name ?? '',
                    $alerts->last(fn (GateAlert $alert): bool => $alert->type === 'visitor_ready_to_exit')?->created_at?->toDateTimeString() ?? '',
                    $exit?->scanned_at?->toDateTimeString() ?? '',
                    $exit?->actor?->name ?? '',
                    $record->gate_status,
                    $record->office_status,
                    $record->status,
                ];
            }

            return [
                $record->visit_date?->toDateString() ?? '',
                $record->name,
                $record->contact_number,
                $record->destinationOffice?->name ?? $record->destination,
                $record->purpose,
                $record->status,
            ];
        }

        if ($record instanceof AccessEvent) {
            if ($reportType === 'gate_report') {
                return [
                    $record->visitorRegistration?->name ?? '',
                    $record->visitorRegistration?->id_number ?? '',
                    $record->scanned_at?->toDateTimeString() ?? '',
                    $record->location ?? '',
                    $record->direction ?? '',
                    $record->actor?->name ?? '',
                    $record->visitorRegistration?->status ?? '',
                ];
            }

            return [
                $record->scanned_at?->toDateTimeString() ?? '',
                $record->user?->name ?? $record->visitorRegistration?->name ?? '',
                $record->user?->id_number ?? $record->visitorRegistration?->id_number ?? '',
                $record->zone,
                $record->location ?? '',
                $record->result,
                $record->anomaly ?? '',
            ];
        }

        return [];
    }

    private function occupancyQuery(User $user, Carbon $from, Carbon $to): Builder
    {
        if ($user->role === 'laboratory') {
            abort_unless($user->laboratory_id, 403);

            return LabAccessLog::query()
                ->with(['member:id,name,institutional_id', 'laboratory:id,name,room'])
                ->where('laboratory_id', $user->laboratory_id)
                ->whereBetween('accessed_at', [$from, $to])
                ->orderBy('id');
        }

        return GateTransaction::query()
            ->with('gate:id,name')
            ->whereBetween('at', [$from, $to])
            ->orderBy('id');
    }

    /**
     * @param  array{office_id?: int}  $filters
     */
    private function visitorSummaryQuery(User $user, Carbon $from, Carbon $to, array $filters): Builder
    {
        if ($user->role === 'office') {
            $officeId = $filters['office_id'] ?? null;
            abort_unless(is_numeric($officeId), 403);

            return OfficeAccessLog::query()
                ->with(['visitorRegistration:id,name,id_number', 'office:id,name', 'member:id,name,institutional_id'])
                ->whereNotNull('visitor_registration_id')
                ->where('office_id', (int) $officeId)
                ->whereBetween('accessed_at', [$from, $to])
                ->orderBy('id');
        }

        return VisitorRegistration::query()
            ->with('destinationOffice:id,name')
            ->whereDate('visit_date', '>=', $from->toDateString())
            ->whereDate('visit_date', '<=', $to->toDateString())
            ->orderBy('id');
    }

    private function gateReportQuery(Carbon $from, Carbon $to): Builder
    {
        return AccessEvent::query()
            ->with(['visitorRegistration:id,name,id_number,status,destination_office_id', 'actor:id,name'])
            ->whereNotNull('visitor_registration_id')
            ->where('zone', 'campus')
            ->where('result', 'allowed')
            ->whereIn('direction', ['entry', 'exit'])
            ->whereBetween('scanned_at', [$from, $to])
            ->orderBy('scanned_at')
            ->orderBy('id');
    }

    private function officeReportQuery(Carbon $from, Carbon $to): Builder
    {
        return OfficeAccessLog::query()
            ->with([
                'visitorRegistration:id,name,id_number,purpose,status,office_status,destination_office_id',
                'office:id,name',
                'actor:id,name',
            ])
            ->whereNotNull('visitor_registration_id')
            ->where('result', 'allowed')
            ->whereBetween('accessed_at', [$from, $to])
            ->orderBy('accessed_at')
            ->orderBy('id');
    }

    private function visitorJourneyQuery(Carbon $from, Carbon $to): Builder
    {
        return VisitorRegistration::query()
            ->with([
                'destinationOffice:id,name',
                'accessEvents' => fn ($events) => $events
                    ->with('actor:id,name')
                    ->where('zone', 'campus')
                    ->where('result', 'allowed')
                    ->orderBy('scanned_at'),
                'officeAccessLogs' => fn ($logs) => $logs
                    ->with('actor:id,name')
                    ->where('result', 'allowed')
                    ->orderBy('accessed_at'),
            ])
            ->whereDate('visit_date', '>=', $from->toDateString())
            ->whereDate('visit_date', '<=', $to->toDateString())
            ->orderBy('visit_date')
            ->orderBy('id');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function filterVisitorReport(Builder $query, string $reportType, array $filters): void
    {
        $registrationRelation = in_array($reportType, ['gate_report', 'office_report'], true)
            ? 'visitorRegistration'
            : null;

        if (! empty($filters['visitor'])) {
            $visitorFilter = fn (Builder $registrations) => $registrations
                ->where('name', 'like', '%'.$filters['visitor'].'%')
                ->orWhere('id_number', 'like', '%'.$filters['visitor'].'%');
            if ($registrationRelation) {
                $query->whereHas($registrationRelation, $visitorFilter);
            } else {
                $query->where($visitorFilter);
            }
        }

        if (! empty($filters['status'])) {
            $statusField = $reportType === 'office_report' ? 'office_status' : 'status';
            if ($registrationRelation) {
                $query->whereHas($registrationRelation, fn (Builder $registrations) => $registrations->where($statusField, $filters['status']));
            } else {
                $query->where($statusField, $filters['status']);
            }
        }

        if (! empty($filters['office_id'])) {
            $officeId = (int) $filters['office_id'];
            if ($reportType === 'office_report') {
                $query->where('office_id', $officeId);
            } elseif ($registrationRelation) {
                $query->whereHas($registrationRelation, fn (Builder $registrations) => $registrations->where('destination_office_id', $officeId));
            } else {
                $query->where('destination_office_id', $officeId);
            }
        }

        if (! empty($filters['security_personnel_id'])) {
            $actorId = (int) $filters['security_personnel_id'];
            $relation = in_array($reportType, ['visitor_journey', 'visitor_summary'], true)
                ? 'accessEvents'
                : 'visitorRegistration.accessEvents';
            $query->whereHas($relation, fn (Builder $events) => $events
                ->where('actor_id', $actorId)
                ->where('zone', 'campus'));
        }

        if (! empty($filters['office_personnel_id'])) {
            $actorId = (int) $filters['office_personnel_id'];
            if ($reportType === 'office_report') {
                $query->where('actor_id', $actorId);
            } else {
                $relation = in_array($reportType, ['visitor_journey', 'visitor_summary'], true)
                    ? 'officeAccessLogs'
                    : 'visitorRegistration.officeAccessLogs';
                $query->whereHas($relation, fn (Builder $logs) => $logs->where('actor_id', $actorId));
            }
        }
    }

    private function filterOccupancyLocation(Builder $query, User $user, string $location): void
    {
        if ($user->role === 'laboratory') {
            abort_unless($user->laboratory_id, 403);
            $query->where('laboratory_id', $user->laboratory_id);

            return;
        }

        $query->whereHas('gate', fn (Builder $gates) => $gates->where('name', 'like', '%'.$location.'%'));
    }

    private function filterVisitorLocation(Builder $query, User $user, string $location): void
    {
        if ($user->role === 'office') {
            $query->whereHas('office', fn (Builder $offices) => $offices
                ->where('name', 'like', '%'.$location.'%')
                ->orWhere('room', 'like', '%'.$location.'%'));

            return;
        }

        $query->where(function (Builder $registrations) use ($location): void {
            $registrations->where('destination', 'like', '%'.$location.'%')
                ->orWhereHas('destinationOffice', fn (Builder $offices) => $offices
                    ->where('name', 'like', '%'.$location.'%')
                    ->orWhere('room', 'like', '%'.$location.'%'));
        });
    }

    private function label(string $reportType): string
    {
        return match ($reportType) {
            'occupancy' => 'Occupancy report',
            'visitor_summary' => 'Visitor summary',
            'gate_report' => 'Gate entry and exit report',
            'office_report' => 'Office visit report',
            'visitor_journey' => 'Complete visitor journey',
            'incident_log' => 'Incident log',
            default => 'Report',
        };
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function pdf(array $lines): string
    {
        $wrappedLines = [];
        foreach ($lines as $line) {
            foreach (explode("\n", wordwrap($line, 100, "\n", true)) as $wrappedLine) {
                $wrappedLines[] = $wrappedLine;
            }
        }
        $pages = array_chunk($wrappedLines, 54);
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        ];
        $pageReferences = [];

        foreach ($pages as $index => $pageLines) {
            $pageId = 4 + ($index * 2);
            $contentId = $pageId + 1;
            $pageReferences[] = $pageId.' 0 R';
            $content = "BT\n/F1 9 Tf\n40 752 Td\n12 TL\n";
            foreach ($pageLines as $line) {
                $content .= '('.$this->escapePdfText($line).") Tj\nT*\n";
            }
            $content .= "ET\n";
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents '.$contentId.' 0 R >>';
            $objects[$contentId] = '<< /Length '.strlen($content)." >>\nstream\n".$content.'endstream';
        }

        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $pageReferences).'] /Count '.count($pages).' >>';
        ksort($objects);
        $document = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $id => $object) {
            $offsets[$id] = strlen($document);
            $document .= $id." 0 obj\n".$object."\nendobj\n";
        }

        $xrefOffset = strlen($document);
        $size = count($objects) + 1;
        $document .= "xref\n0 ".$size."\n0000000000 65535 f \n";
        for ($id = 1; $id < $size; $id++) {
            $document .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }
        $document .= "trailer\n<< /Size ".$size." /Root 1 0 R >>\nstartxref\n".$xrefOffset."\n%%EOF";

        return $document;
    }

    /**
     * @param  resource  $output
     */
    private function writeExcelStart(mixed $output, string $sheetName): void
    {
        fwrite($output, '<?xml version="1.0" encoding="UTF-8"?><?mso-application progid="Excel.Sheet"?>');
        fwrite($output, '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">');
        fwrite($output, '<Worksheet ss:Name="'.htmlspecialchars(mb_substr($sheetName, 0, 31), ENT_XML1 | ENT_QUOTES, 'UTF-8').'">');
        fwrite($output, '<Table>');
    }

    /**
     * @param  resource  $output
     * @param  array<int, string>  $cells
     */
    private function writeExcelRow(mixed $output, array $cells): void
    {
        fwrite($output, '<Row>');
        foreach ($cells as $cell) {
            fwrite($output, '<Cell><Data ss:Type="String">'.htmlspecialchars($cell, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</Data></Cell>');
        }
        fwrite($output, '</Row>');
    }

    /**
     * @param  Collection<int, Model>  $registrations
     */
    private function loadJourneyAlerts(Collection $registrations, string $reportType): void
    {
        if ($reportType !== 'visitor_journey' || $registrations->isEmpty()) {
            return;
        }

        $alerts = GateAlert::query()
            ->whereIn('metadata->visitor_registration_id', $registrations->map(fn (Model $registration): int => (int) $registration->getKey())->all())
            ->whereIn('type', ['visitor_pass_approved', 'visitor_office_arrived', 'visitor_ready_to_exit'])
            ->orderBy('created_at')
            ->get();
        $alertsByRegistration = $alerts->groupBy(fn (GateAlert $alert): string => (string) data_get($alert->metadata, 'visitor_registration_id'));

        foreach ($registrations as $registration) {
            $registration->setRelation('journeyAlerts', $alertsByRegistration->get((string) $registration->getKey(), collect()));
        }
    }

    /**
     * @return iterable<Model>
     */
    private function rows(Builder $query, string $reportType): iterable
    {
        if ($reportType !== 'visitor_journey') {
            yield from $query->lazy(250);

            return;
        }

        $batch = collect();
        foreach ($query->lazy(250) as $record) {
            $batch->push($record);
            if ($batch->count() === 250) {
                $this->loadJourneyAlerts($batch, $reportType);
                foreach ($batch as $batchedRecord) {
                    yield $batchedRecord;
                }
                $batch = collect();
            }
        }

        if ($batch->isNotEmpty()) {
            $this->loadJourneyAlerts($batch, $reportType);
            yield from $batch;
        }
    }

    private function escapePdfText(string $text): string
    {
        $encoded = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        $text = $encoded === false ? preg_replace('/[^\x20-\x7E]/', '?', $text) : $encoded;

        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\(', '\)', '', ''], $text);
    }
}
