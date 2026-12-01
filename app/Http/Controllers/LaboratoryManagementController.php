<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\Laboratory;
use App\Models\LaboratoryActivityLog;
use App\Models\LaboratoryAttendance;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LaboratoryManagementController extends Controller
{
    public function index(): View
    {
        $departments = Department::query()->with(['laboratories' => function ($query): void {
            $query->withCount([
                'attendanceRecords as users_today_count' => fn ($records) => $records->whereDate('entered_at', today()),
                'attendanceRecords as inside_count' => fn ($records) => $records->where('status', 'inside'),
            ])->orderBy('name');
        }])->withCount('laboratories')->orderBy('code')->get();
        $laboratoryCount = Laboratory::query()->count();
        $activity = LaboratoryActivityLog::query()->with(['laboratory:id,name', 'performer:id,name'])->latest('created_at')->limit(30)->get();

        return view('admin.laboratories.index', compact('departments', 'laboratoryCount', 'activity'));
    }

    public function store(Request $request, AuditService $audit): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:80', 'alpha_dash', 'unique:laboratories,code'],
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'building' => ['nullable', 'string', 'max:120'],
            'room' => ['nullable', 'string', 'max:120'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'password' => ['required', 'string', 'min:12', 'max:255'],
        ]);
        $laboratory = Laboratory::query()->create([
            'name' => $data['name'], 'code' => strtolower($data['code']),
            'department_id' => $data['department_id'], 'building' => $data['building'] ?? null,
            'room' => $data['room'] ?? null, 'capacity' => $data['capacity'] ?? null,
            'status' => 'active', 'password_hash' => Hash::make($data['password']), 'must_change_password' => false,
        ]);
        User::query()->create([
            'laboratory_id' => $laboratory->id,
            'name' => $laboratory->name.' Laboratory Account',
            'email' => strtolower($laboratory->code).'@laboratory.gatepassqr.local',
            'password' => Hash::make(Str::random(64)),
            'role' => 'laboratory', 'is_active' => true, 'status' => 'active',
        ]);
        $audit->logAudit(['actorId' => $request->user()->id, 'action' => 'laboratory.created', 'entity' => Laboratory::class, 'entityId' => $laboratory->id, 'ip' => $request->ip(), 'metadata' => ['laboratory_code' => $laboratory->code, 'department_id' => $laboratory->department_id]]);

        return back()->with('status', 'Laboratory account created.');
    }

    public function update(Request $request, Laboratory $laboratory, AuditService $audit): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:80', 'alpha_dash', Rule::unique('laboratories', 'code')->ignore($laboratory->id)],
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'building' => ['nullable', 'string', 'max:120'],
            'room' => ['nullable', 'string', 'max:120'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'status' => ['required', 'in:active,inactive'],
        ]);
        $before = $laboratory->only(['name', 'code', 'department_id', 'building', 'room', 'capacity', 'status']);
        $data['code'] = strtolower($data['code']);
        $laboratory->update($data);
        $laboratory->account()->update([
            'name' => $laboratory->name.' Laboratory Account',
            'email' => $laboratory->code.'@laboratory.gatepassqr.local',
            'is_active' => $laboratory->status === 'active',
            'status' => $laboratory->status === 'active' ? 'active' : 'disabled',
        ]);
        $audit->logAudit(['actorId' => $request->user()->id, 'action' => 'laboratory.updated', 'entity' => Laboratory::class, 'entityId' => $laboratory->id, 'ip' => $request->ip(), 'metadata' => ['before' => $before, 'after' => $data]]);

        return back()->with('status', 'Laboratory details updated.');
    }

    public function resetPassword(Request $request, Laboratory $laboratory, AuditService $audit): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'min:12', 'max:255', 'confirmed']]);
        $laboratory->forceFill(['password_hash' => Hash::make($data['password']), 'must_change_password' => false])->save();
        $audit->logAudit(['actorId' => $request->user()->id, 'action' => 'laboratory.password_reset', 'entity' => Laboratory::class, 'entityId' => $laboratory->id, 'ip' => $request->ip(), 'metadata' => ['laboratory_code' => $laboratory->code]]);

        return back()->with('status', 'Laboratory password reset.');
    }

    public function reports(Request $request): View
    {
        $filters = $request->validate([
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'laboratory_id' => ['nullable', 'integer', 'exists:laboratories,id'],
            'identification_type' => ['nullable', 'in:student,faculty,staff,visitor'],
            'status' => ['nullable', 'in:inside,outside'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);
        $query = $this->reportQuery($filters);
        $records = (clone $query)->latest('entered_at')->paginate(30)->withQueryString();
        $summary = [
            'total' => (clone $query)->count(),
            'inside' => (clone $query)->where('status', 'inside')->count(),
            'students' => (clone $query)->where('identification_type', 'student')->count(),
            'faculty' => (clone $query)->where('identification_type', 'faculty')->count(),
            'staff' => (clone $query)->where('identification_type', 'staff')->count(),
            'visitors' => (clone $query)->where('identification_type', 'visitor')->count(),
        ];
        $departments = Department::query()->with('laboratories:id,department_id,name,code')->orderBy('code')->get(['id', 'code', 'name']);

        return view('admin.laboratories.reports', compact('records', 'summary', 'filters', 'departments'));
    }

    public function export(Request $request, AuditService $audit): StreamedResponse
    {
        $filters = $request->validate([
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'laboratory_id' => ['nullable', 'integer', 'exists:laboratories,id'],
            'identification_type' => ['nullable', 'in:student,faculty,staff,visitor'],
            'status' => ['nullable', 'in:inside,outside'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:120'],
            'format' => ['required', 'in:csv,excel,pdf'],
        ]);
        $query = $this->reportQuery($filters)->with(['laboratory.department'])->latest('entered_at');
        $audit->logAudit([
            'actorId' => $request->user()->id,
            'action' => 'laboratory.report_exported',
            'entity' => LaboratoryAttendance::class,
            'entityId' => null,
            'ip' => $request->ip(),
            'metadata' => ['format' => $filters['format'], 'filters' => collect($filters)->except('format')->all(), 'rows' => (clone $query)->count()],
        ]);
        $rows = fn (): iterable => $query->lazy(250);
        $headers = ['Record ID', 'Full Name', 'Identification Type', 'ID Number', 'Department', 'Laboratory', 'Purpose', 'Entry Time', 'Exit Time', 'Duration Minutes', 'Status'];

        if ($filters['format'] === 'pdf') {
            $lines = [implode(' | ', $headers)];
            foreach ($rows() as $record) {
                $lines[] = implode(' | ', $this->reportRow($record));
            }

            return response()->streamDownload(fn () => print $this->makePdf($lines), 'laboratory-report-'.now()->format('Ymd-His').'.pdf', ['Content-Type' => 'application/pdf']);
        }

        $excel = $filters['format'] === 'excel';

        return response()->streamDownload(function () use ($headers, $rows, $excel): void {
            $output = fopen('php://output', 'wb');
            if ($excel) {
                fwrite($output, "\xEF\xBB\xBF");
            }
            fputcsv($output, $headers);
            foreach ($rows() as $record) {
                fputcsv($output, $this->reportRow($record));
            }
            fclose($output);
        }, 'laboratory-report-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function reportQuery(array $filters): Builder
    {
        return LaboratoryAttendance::query()
            ->with(['laboratory.department'])
            ->when($filters['department_id'] ?? null, fn ($query, $departmentId) => $query->whereHas('laboratory', fn ($labs) => $labs->where('department_id', $departmentId)))
            ->when($filters['laboratory_id'] ?? null, fn ($query, $laboratoryId) => $query->where('laboratory_id', $laboratoryId))
            ->when($filters['identification_type'] ?? null, fn ($query, $type) => $query->where('identification_type', $type))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->whereDate('entered_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->whereDate('entered_at', '<=', $to))
            ->when($filters['search'] ?? null, fn ($query, $search) => $query->where(fn ($matches) => $matches->where('full_name', 'like', '%'.$search.'%')->orWhere('person_id_number', 'like', '%'.$search.'%')));
    }

    /** @return array<int, string> */
    private function reportRow(LaboratoryAttendance $record): array
    {
        $row = [
            (string) $record->id, $record->full_name, ucfirst($record->identification_type),
            $record->person_id_number ?? '', $record->laboratory?->department?->name ?? '',
            $record->laboratory?->name ?? '', $record->purpose, $record->entered_at?->toDateTimeString() ?? '',
            $record->exited_at?->toDateTimeString() ?? '', (string) ($record->duration_minutes ?? ''), ucfirst($record->status),
        ];

        return array_map(static fn (string $value): string => preg_match('/^\s*[=+\-@\t\r]/u', $value) === 1 ? "'".$value : $value, $row);
    }

    /** @param array<int, string> $lines */
    private function makePdf(array $lines): string
    {
        $pages = array_chunk($lines, 60);
        if ($pages === []) {
            $pages = [[]];
        }
        $fontObject = 3 + count($pages) * 2;
        $pageReferences = [];
        $objects = [null, null];
        foreach ($pages as $pageIndex => $pageLines) {
            $pageObject = 3 + $pageIndex * 2;
            $contentObject = $pageObject + 1;
            $pageReferences[] = $pageObject.' 0 R';
            $content = "BT\n/F1 8 Tf\n36 756 Td\n10 TL\n";
            foreach ($pageLines as $line) {
                $line = substr(preg_replace('/[^\x20-\x7E]/', '', $line) ?? '', 0, 130);
                $content .= '('.str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line).") Tj\nT*\n";
            }
            $content .= 'ET';
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 '.$fontObject.' 0 R >> >> /Contents '.$contentObject.' 0 R >>';
            $objects[] = '<< /Length '.strlen($content).">>\nstream\n".$content."\nendstream";
        }
        $objects[0] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[1] = '<< /Type /Pages /Kids ['.implode(' ', $pageReferences).'] /Count '.count($pages).' >>';
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf('%010d 00000 n ', $offset)."\n";
        }

        return $pdf."trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF";
    }
}
