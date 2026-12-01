<?php

namespace App\Http\Controllers;

use App\Models\Laboratory;
use App\Models\LaboratoryActivityLog;
use App\Models\LaboratoryAttendance;
use App\Services\AuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LaboratoryController extends Controller
{
    public function dashboard(Request $request, string $laboratoryCode): View
    {
        $laboratory = $request->attributes->get('laboratoryWorkspace');
        abort_unless($laboratory && strcasecmp($laboratory->code, $laboratoryCode) === 0, 404);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'type' => ['nullable', 'in:student,faculty,staff,visitor'],
            'status' => ['nullable', 'in:inside,outside'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $records = $laboratory->attendanceRecords()
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where(fn ($matches) => $matches->where('full_name', 'like', '%'.$search.'%')->orWhere('person_id_number', 'like', '%'.$search.'%')))
            ->when($filters['type'] ?? null, fn ($query, string $type) => $query->where('identification_type', $type))
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->when($filters['from'] ?? null, fn ($query, string $from) => $query->whereDate('entered_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, string $to) => $query->whereDate('entered_at', '<=', $to))
            ->latest('entered_at')->paginate(20)->withQueryString();
        $today = $laboratory->attendanceRecords()->whereDate('entered_at', today());
        $types = [];
        foreach (['student', 'faculty', 'staff', 'visitor'] as $type) {
            $types[$type] = (clone $today)->where('identification_type', $type)->count();
        }
        $metrics = [
            'total_today' => (clone $today)->count(),
            'inside' => $laboratory->attendanceRecords()->where('status', 'inside')->count(),
            'entries_today' => (clone $today)->count(),
            'exits_today' => $laboratory->attendanceRecords()->whereDate('exited_at', today())->count(),
            'types' => $types,
        ];
        $activities = $laboratory->activityLogs()->with('performer:id,name')->latest('created_at')->limit(12)->get();

        return view('laboratory.dashboard', compact('laboratory', 'records', 'metrics', 'activities', 'filters'));
    }

    public function currentDashboard(Request $request): RedirectResponse
    {
        $laboratory = $request->attributes->get('laboratoryWorkspace');
        abort_unless($laboratory, 404);

        return redirect()->route('laboratory.dashboard', ['laboratoryCode' => $laboratory->code]);
    }

    public function createEntry(Request $request): View
    {
        return view('laboratory.entry', ['laboratory' => $request->attributes->get('laboratoryWorkspace')]);
    }

    public function storeEntry(Request $request, AuditService $audit): RedirectResponse
    {
        $data = $request->validate([
            'identification_type' => ['required', 'in:student,faculty,staff,visitor'],
            'full_name' => ['required', 'string', 'max:255'],
            'purpose' => ['required', 'string', 'max:500'],
            'person_id_number' => ['required_if:identification_type,student,faculty,staff', 'nullable', 'string', 'max:120'],
            'course_or_program' => ['required_if:identification_type,student', 'nullable', 'string', 'max:255'],
            'year_level' => ['required_if:identification_type,student', 'nullable', 'string', 'max:40'],
            'section' => ['nullable', 'string', 'max:80'],
            'person_department' => ['required_if:identification_type,faculty,staff', 'nullable', 'string', 'max:255'],
            'contact_number' => ['required_if:identification_type,visitor', 'nullable', 'string', 'max:40'],
            'organization' => ['nullable', 'string', 'max:255'],
            'person_to_visit' => ['nullable', 'string', 'max:255'],
        ]);
        $laboratory = $request->attributes->get('laboratoryWorkspace');
        $record = DB::transaction(function () use ($data, $laboratory, $request): LaboratoryAttendance {
            Laboratory::query()->whereKey($laboratory->id)->lockForUpdate()->firstOrFail();
            $duplicate = $laboratory->attendanceRecords()->where('status', 'inside')->where('identification_type', $data['identification_type']);
            if (! empty($data['person_id_number'])) {
                $duplicate->where('person_id_number', $data['person_id_number']);
            } else {
                $duplicate->whereRaw('LOWER(full_name) = ?', [mb_strtolower(trim($data['full_name']))]);
            }
            if ($duplicate->exists()) {
                throw ValidationException::withMessages(['full_name' => 'This person already has an active entry in this laboratory.']);
            }
            $record = $laboratory->attendanceRecords()->create($data + ['entered_at' => now(), 'status' => 'inside']);
            LaboratoryActivityLog::query()->create([
                'laboratory_id' => $laboratory->id,
                'laboratory_attendance_id' => $record->id,
                'performed_by' => $request->user()->id,
                'action' => 'entry',
                'description' => $record->full_name.' entered as '.ucfirst($record->identification_type).'.',
                'created_at' => now(),
            ]);

            return $record;
        });
        $audit->logAudit(['actorId' => $request->user()->id, 'action' => 'laboratory.attendance_entry', 'entity' => LaboratoryAttendance::class, 'entityId' => $record->id, 'ip' => $request->ip(), 'metadata' => ['laboratory_id' => $laboratory->id, 'identification_type' => $record->identification_type]]);

        return redirect()->route('laboratory.dashboard', ['laboratoryCode' => $laboratory->code])->with('status', 'Entry recorded for '.$record->full_name.'.');
    }

    public function exits(Request $request): View
    {
        $laboratory = $request->attributes->get('laboratoryWorkspace');
        $search = $request->validate(['search' => ['nullable', 'string', 'max:120']])['search'] ?? null;
        $records = $laboratory->attendanceRecords()->where('status', 'inside')
            ->when($search, fn ($query, string $term) => $query->where(fn ($matches) => $matches->where('full_name', 'like', '%'.$term.'%')->orWhere('person_id_number', 'like', '%'.$term.'%')))
            ->latest('entered_at')->paginate(20)->withQueryString();

        return view('laboratory.exits', compact('laboratory', 'records', 'search'));
    }

    public function confirmExit(Request $request, string $laboratoryCode, LaboratoryAttendance $attendance, AuditService $audit): RedirectResponse
    {
        $data = $request->validate(['identity_confirmation' => ['required', 'string', 'max:255']]);
        $laboratory = $request->attributes->get('laboratoryWorkspace');
        abort_unless($laboratory && $laboratory->code === $laboratoryCode, 404);
        $record = DB::transaction(function () use ($attendance, $laboratory, $data, $request): LaboratoryAttendance {
            $record = LaboratoryAttendance::query()->whereKey($attendance->id)->lockForUpdate()->firstOrFail();
            abort_unless($record->laboratory_id === $laboratory->id, 404);
            abort_unless($record->status === 'inside', 409, 'This person is already marked outside.');
            $confirmed = $record->person_id_number
                ? hash_equals(mb_strtolower($record->person_id_number), mb_strtolower(trim($data['identity_confirmation'])))
                : hash_equals(mb_strtolower($record->full_name), mb_strtolower(trim($data['identity_confirmation'])));
            if (! $confirmed) {
                throw ValidationException::withMessages(['identity_confirmation' => 'The ID number or full name does not match this entry.']);
            }
            $exitedAt = now();
            $record->forceFill(['exited_at' => $exitedAt, 'duration_minutes' => max(0, (int) $record->entered_at->diffInMinutes($exitedAt)), 'status' => 'outside'])->save();
            LaboratoryActivityLog::query()->create([
                'laboratory_id' => $laboratory->id, 'laboratory_attendance_id' => $record->id,
                'performed_by' => $request->user()->id, 'action' => 'exit',
                'description' => $record->full_name.' exited the laboratory.', 'created_at' => $exitedAt,
            ]);

            return $record;
        });
        $audit->logAudit(['actorId' => $request->user()->id, 'action' => 'laboratory.attendance_exit', 'entity' => LaboratoryAttendance::class, 'entityId' => $record->id, 'ip' => $request->ip(), 'metadata' => ['laboratory_id' => $laboratory->id, 'duration_minutes' => $record->duration_minutes]]);

        return back()->with('status', 'Exit recorded for '.$record->full_name.'.');
    }
}
