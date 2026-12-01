<?php

namespace App\Services;

use App\Enums\LabPermitStatus;
use App\Models\AccessEvent;
use App\Models\DigitalId;
use App\Models\GateAlert;
use App\Models\GatePass;
use App\Models\LabAccessLog;
use App\Models\LabClassSchedule;
use App\Models\Laboratory;
use App\Models\LaboratoryActivityLog;
use App\Models\LaboratoryAttendance;
use App\Models\Member;
use App\Models\Office;
use App\Models\OfficeAccessLog;
use App\Models\User;
use App\Models\Visitor;
use App\Models\VisitorRegistration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LabOfficeAccessService
{
    public function __construct(private AuditService $audit) {}

    /**
     * @param  array<int, string>  $safetyChecklist
     * @return array{status: int, data: array<string, mixed>}
     */
    public function scanLaboratory(
        User $actor,
        User $holder,
        Member $member,
        ?DigitalId $digitalId,
        Laboratory $laboratory,
        array $safetyChecklist,
        string $deviceId,
        string $scanId,
        ?string $ip,
    ): array {
        $lastDirection = LabAccessLog::query()
            ->where('member_id', $member->id)
            ->where('laboratory_id', $laboratory->id)
            ->where('result', 'allowed')
            ->latest('id')
            ->value('direction');
        $direction = $lastDirection === 'entry' ? 'exit' : 'entry';
        $authorization = $this->labAuthorization($member, $laboratory);

        if ($direction === 'entry' && $authorization === null) {
            return $this->recordLab(
                $actor,
                $holder,
                $member,
                $digitalId,
                $laboratory,
                $direction,
                $deviceId,
                $scanId,
                'denied',
                'no_lab_permit',
                ['allowed' => false, 'message' => 'No Lab Permit: no active class schedule or approved permit covers this lab and time.'],
                $ip,
            );
        }

        $requiredChecklist = $laboratory->safety_checklist ?: array_keys(config('lab_access.safety_checklist', [
            'lab_coat' => 'Lab coat',
            'safety_goggles' => 'Safety goggles',
        ]));
        $missingChecklist = $direction === 'entry'
            ? array_values(array_diff($requiredChecklist, $safetyChecklist))
            : [];

        if ($missingChecklist !== []) {
            return $this->recordLab(
                $actor,
                $holder,
                $member,
                $digitalId,
                $laboratory,
                $direction,
                $deviceId,
                $scanId,
                'denied',
                'safety_checklist_incomplete',
                [
                    'allowed' => false,
                    'message' => 'Confirm all required safety equipment before entering the laboratory.',
                    'missingSafetyChecklist' => $missingChecklist,
                ],
                $ip,
                ['safety_checklist' => $safetyChecklist],
            );
        }

        $occupancy = $this->laboratoryOccupancy($laboratory);

        if ($direction === 'entry' && $laboratory->capacity !== null && $occupancy >= $laboratory->capacity) {
            GateAlert::query()->create([
                'type' => 'lab_capacity',
                'priority' => 'high',
                'message' => $laboratory->name.' is at capacity ('.$occupancy.'/'.$laboratory->capacity.').',
                'metadata' => ['laboratory_id' => $laboratory->id, 'occupancy' => $occupancy, 'capacity' => $laboratory->capacity],
                'created_by' => $actor->id,
            ]);

            return $this->recordLab(
                $actor,
                $holder,
                $member,
                $digitalId,
                $laboratory,
                $direction,
                $deviceId,
                $scanId,
                'denied',
                'lab_capacity_full',
                [
                    'allowed' => false,
                    'message' => 'Room capacity full. Notify the laboratory officer.',
                    'capacityAlert' => true,
                    'occupancy' => $occupancy,
                    'capacity' => $laboratory->capacity,
                ],
                $ip,
            );
        }

        return $this->recordLab(
            $actor,
            $holder,
            $member,
            $digitalId,
            $laboratory,
            $direction,
            $deviceId,
            $scanId,
            'allowed',
            null,
            [
                'allowed' => true,
                'message' => 'Laboratory '.$direction.' verified and recorded.',
                'person' => $member->name,
                'id_number' => $member->institutional_id,
                'memberType' => $member->type->value,
                'department' => $member->department,
                'direction' => $direction,
                'authorization' => $authorization,
                'occupancy' => $direction === 'entry' ? $occupancy + 1 : max(0, $occupancy - 1),
            ],
            $ip,
            ['authorization' => $authorization, 'safety_checklist' => $safetyChecklist],
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{status: int, data: array<string, mixed>}
     */
    public function scanOfficeMember(
        User $actor,
        User $holder,
        Member $member,
        ?DigitalId $digitalId,
        Office $office,
        array $data,
        string $deviceId,
        string $scanId,
        ?string $ip,
    ): array {
        $direction = $this->officeDirection($office, $member, null);
        $afterHoursReason = trim((string) ($data['after_hours_reason'] ?? ''));
        $afterHoursEntry = $direction === 'entry' && $holder->role === 'staff' && $this->isAfterHours();

        if ($office->is_confidential && in_array($holder->role, $office->restricted_roles ?? [], true)) {
            $this->alertConfidentialAttempt($actor, $office, 'member', $member->id, $ip);

            return $this->recordOffice(
                $actor,
                $office,
                $direction,
                $deviceId,
                $scanId,
                'denied',
                'confidential_office_restricted_role',
                ['allowed' => false, 'message' => 'Access flagged: your role is restricted from this confidential office.', 'flagged' => true],
                $ip,
                member: $member,
                digitalId: $digitalId,
                holder: $holder,
            );
        }

        if ($afterHoursEntry && mb_strlen($afterHoursReason) < 8) {
            return $this->recordOffice(
                $actor,
                $office,
                $direction,
                $deviceId,
                $scanId,
                'denied',
                'after_hours_reason_required',
                ['allowed' => false, 'message' => 'A reason of at least 8 characters is required for after-hours staff entry.'],
                $ip,
                member: $member,
                digitalId: $digitalId,
                holder: $holder,
            );
        }

        $flags = $afterHoursEntry ? ['after_hours_reason' => $afterHoursReason] : [];
        $result = $this->recordOffice(
            $actor,
            $office,
            $direction,
            $deviceId,
            $scanId,
            'allowed',
            null,
            [
                'allowed' => true,
                'message' => 'Office '.$direction.' verified.',
                'person' => $member->name,
                'id_number' => $member->institutional_id,
                'direction' => $direction,
            ],
            $ip,
            $flags,
            member: $member,
            digitalId: $digitalId,
            holder: $holder,
        );

        if ($afterHoursEntry) {
            $this->audit->logAudit([
                'actorId' => $actor->id,
                'action' => 'office.after_hours_entry',
                'entity' => OfficeAccessLog::class,
                'entityId' => null,
                'ip' => $ip,
                'metadata' => ['office_id' => $office->id, 'member_id' => $member->id, 'reason' => $afterHoursReason],
            ]);
        }

        return $result;
    }

    /**
     * @return array{status: int, data: array<string, mixed>}
     */
    public function scanOfficeVisitor(
        User $actor,
        Office $office,
        VisitorRegistration $registration,
        GatePass $pass,
        string $deviceId,
        string $scanId,
        ?string $ip,
    ): array {
        $direction = $this->officeDirection($office, null, $registration);

        if ($direction === 'entry' && ($registration->gate_status !== 'inside' || $registration->office_status !== 'pending')) {
            return ['status' => 409, 'data' => ['allowed' => false, 'message' => 'This visitor is not waiting for office arrival confirmation.']];
        }

        if ($direction === 'exit' && $registration->office_status !== 'in_process') {
            return ['status' => 409, 'data' => ['allowed' => false, 'message' => 'The visitor is not currently being processed by this office.']];
        }

        if ($direction === 'entry' && ($pass->valid_from->isFuture() || $pass->expires_at->isPast())) {
            return $this->recordOffice(
                $actor,
                $office,
                $direction,
                $deviceId,
                $scanId,
                'denied',
                'visitor_pass_expired',
                ['allowed' => false, 'message' => 'Access denied: visitor pass is outside its validity window.'],
                $ip,
                registration: $registration,
                pass: $pass,
            );
        }

        $destinationMatches = $registration->destination_office_id
            ? $registration->destination_office_id === $office->id
            : mb_strtolower($registration->destination) === mb_strtolower($office->name);

        if (! $destinationMatches) {
            return $this->recordOffice(
                $actor,
                $office,
                $direction,
                $deviceId,
                $scanId,
                'denied',
                'destination_mismatch',
                [
                    'allowed' => false,
                    'message' => 'This pass is restricted to '.$registration->destination.'.',
                    'warning' => true,
                ],
                $ip,
                registration: $registration,
                pass: $pass,
            );
        }

        if ($office->is_confidential && in_array('visitor', $office->restricted_roles ?? [], true)) {
            $this->alertConfidentialAttempt($actor, $office, 'visitor', $registration->id, $ip);

            return $this->recordOffice(
                $actor,
                $office,
                $direction,
                $deviceId,
                $scanId,
                'denied',
                'confidential_office_restricted_visitor',
                ['allowed' => false, 'message' => 'Access flagged: visitors are restricted from this confidential office.', 'flagged' => true],
                $ip,
                registration: $registration,
                pass: $pass,
            );
        }

        $result = $this->recordOffice(
            $actor,
            $office,
            $direction,
            $deviceId,
            $scanId,
            'allowed',
            null,
            [
                'allowed' => true,
                'message' => 'Visitor office '.$direction.' verified.',
                'person' => $registration->name,
                'direction' => $direction,
            ],
            $ip,
            ['visitor_pass' => true],
            registration: $registration,
            pass: $pass,
        );

        if (($result['data']['allowed'] ?? false) === true) {
            if ($direction === 'entry') {
                $registration->update(['status' => 'on_process', 'office_status' => 'in_process', 'office_arrived_at' => now()]);
                GateAlert::query()->create([
                    'type' => 'visitor_office_arrived',
                    'priority' => 'normal',
                    'message' => $registration->name.' arrived at '.$office->name.'. Confirmed by '.$actor->name.'.',
                    'metadata' => ['visitor_registration_id' => $registration->id, 'office_id' => $office->id],
                    'created_by' => $actor->id,
                ]);
            } else {
                $registration->update(['status' => 'done', 'office_status' => 'done', 'office_completed_at' => now()]);
                GateAlert::query()->create([
                    'type' => 'visitor_ready_to_exit',
                    'priority' => 'normal',
                    'message' => $registration->name.' completed processing at '.$office->name.' and is ready to exit. Confirmed by '.$actor->name.'.',
                    'metadata' => ['visitor_registration_id' => $registration->id, 'office_id' => $office->id],
                    'created_by' => $actor->id,
                ]);
            }
        }

        return $result;
    }

    /**
     * @return array{status: int, data: array<string, mixed>}
     */
    public function completeOfficeVisitor(
        User $actor,
        Office $office,
        VisitorRegistration $registration,
        string $deviceId,
        string $scanId,
        ?string $ip,
    ): array {
        return DB::transaction(function () use ($actor, $office, $registration, $deviceId, $scanId, $ip): array {
            $existingEvent = AccessEvent::query()->where('scan_uuid', $scanId)->first();
            if ($existingEvent) {
                abort_unless($existingEvent->actor_id === $actor->id
                    && $existingEvent->visitor_registration_id === $registration->id
                    && $existingEvent->credential_type === 'office_completion', 409, 'This completion scan ID has already been used.');

                return ['status' => 200, 'data' => [
                    'allowed' => true,
                    'duplicate' => true,
                    'message' => 'Office transaction completion already recorded.',
                    'registration_id' => $registration->id,
                    'status' => 'done',
                ]];
            }

            $registration = VisitorRegistration::query()->lockForUpdate()->findOrFail($registration->id);
            $destinationMatches = $registration->destination_office_id
                ? (int) $registration->destination_office_id === (int) $office->id
                : mb_strtolower($registration->destination) === mb_strtolower($office->name);
            abort_unless($destinationMatches, 404);

            if ($registration->office_status === 'done' && $registration->status === 'done') {
                return ['status' => 200, 'data' => [
                    'allowed' => true,
                    'already_completed' => true,
                    'message' => 'This office transaction is already complete.',
                    'registration_id' => $registration->id,
                    'status' => $registration->status,
                ]];
            }

            abort_unless($registration->gate_status === 'inside'
                && $registration->office_status === 'in_process'
                && $registration->status === 'on_process', 409, 'Only an arrived visitor currently being processed may be marked done.');

            $completedAt = now();
            $registration->update([
                'status' => 'done',
                'office_status' => 'done',
                'office_completed_at' => $completedAt,
            ]);
            OfficeAccessLog::query()->create([
                'visitor_registration_id' => $registration->id,
                'office_id' => $office->id,
                'actor_id' => $actor->id,
                'accessed_at' => $completedAt,
                'result' => 'allowed',
                'direction' => 'completion',
                'flags' => ['mobile_confirmation' => true],
            ]);
            AccessEvent::query()->create([
                'visitor_registration_id' => $registration->id,
                'actor_id' => $actor->id,
                'credential_type' => 'office_completion',
                'device_id' => $deviceId,
                'scan_uuid' => $scanId,
                'offline_verified' => false,
                'zone' => 'office',
                'direction' => 'completion',
                'location' => trim($office->name.' '.$office->room),
                'result' => 'allowed',
                'scanned_at' => $completedAt,
            ]);
            GateAlert::query()->create([
                'type' => 'visitor_ready_to_exit',
                'priority' => 'normal',
                'message' => $registration->name.' completed processing at '.$office->name.' and is ready to exit. Confirmed by '.$actor->name.'.',
                'metadata' => ['visitor_registration_id' => $registration->id, 'office_id' => $office->id],
                'created_by' => $actor->id,
            ]);
            $this->audit->logAudit([
                'actorId' => $actor->id,
                'action' => 'office.visitor_completed',
                'entity' => VisitorRegistration::class,
                'entityId' => $registration->id,
                'ip' => $ip,
                'metadata' => ['office_id' => $office->id, 'scan_uuid' => $scanId],
            ]);

            return ['status' => 200, 'data' => [
                'allowed' => true,
                'message' => 'Visitor transaction marked done and security notified.',
                'registration_id' => $registration->id,
                'status' => $registration->status,
                'completed_at' => $completedAt->toIso8601String(),
            ]];
        });
    }

    /**
     * @param  array{name: string, contact_number: string, id_type: string, id_number: string, purpose: string}  $data
     * @return array{status: int, data: array<string, mixed>}
     */
    public function approveWalkIn(User $actor, Office $office, array $data, ?string $ip): array
    {
        $visitor = Visitor::query()->firstOrCreate(
            ['id_type' => $data['id_type'], 'id_number' => $data['id_number']],
            ['name' => $data['name'], 'contact_number' => $data['contact_number']],
        );

        $registration = VisitorRegistration::query()->create([
            'tracking_code' => (string) Str::uuid(),
            'visitor_id' => $visitor->id,
            'name' => $visitor->name,
            'contact_number' => $visitor->contact_number,
            'id_type' => $visitor->id_type,
            'id_number' => $visitor->id_number,
            'purpose' => $data['purpose'],
            'destination' => $office->name,
            'destination_office_id' => $office->id,
            'decision_reason' => 'Approved as an office walk-in.',
            'visit_date' => today(),
            'status' => 'approved',
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
        ]);
        $scanId = (string) Str::uuid();
        $result = $this->recordOffice(
            $actor,
            $office,
            'entry',
            'manual',
            $scanId,
            'allowed',
            null,
            ['allowed' => true, 'message' => 'Walk-in visitor approved and logged.', 'person' => $visitor->name, 'direction' => 'entry', 'manual' => true],
            $ip,
            ['manual_walk_in' => true],
            registration: $registration,
        );

        $this->audit->logAudit([
            'actorId' => $actor->id,
            'action' => 'office.walk_in_approved',
            'entity' => VisitorRegistration::class,
            'entityId' => $registration->id,
            'ip' => $ip,
            'metadata' => ['office_id' => $office->id, 'visitor_id' => $visitor->id],
        ]);

        $result['status'] = 201;

        return $result;
    }

    /**
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $flags
     * @return array{status: int, data: array<string, mixed>}
     */
    private function recordLab(
        User $actor,
        User $holder,
        Member $member,
        ?DigitalId $digitalId,
        Laboratory $laboratory,
        string $direction,
        string $deviceId,
        string $scanId,
        string $result,
        ?string $reason,
        array $response,
        ?string $ip,
        array $flags = [],
    ): array {
        $flags = array_filter([...$flags, 'reason' => $reason], fn ($value) => $value !== null);
        $accessedAt = now();
        LabAccessLog::query()->create([
            'member_id' => $member->id,
            'laboratory_id' => $laboratory->id,
            'actor_id' => $actor->id,
            'accessed_at' => $accessedAt,
            'result' => $result,
            'direction' => $direction,
            'flags' => $flags,
        ]);
        AccessEvent::query()->create([
            'user_id' => $holder->id,
            'actor_id' => $actor->id,
            'credential_type' => $digitalId ? 'digital_id' : 'member_account',
            'digital_id_id' => $digitalId?->id,
            'device_id' => $deviceId,
            'scan_uuid' => $scanId,
            'zone' => 'laboratory',
            'direction' => $direction,
            'location' => trim($laboratory->name.' '.$laboratory->room),
            'result' => $result,
            'anomaly' => $reason,
            'offline_verified' => false,
            'scanned_at' => $accessedAt,
        ]);

        if ($result === 'allowed') {
            $this->recordLaboratoryAttendance($actor, $member, $laboratory, $direction, $accessedAt);
        }

        return ['status' => $result === 'allowed' ? 200 : 422, 'data' => $response];
    }

    private function recordLaboratoryAttendance(
        User $actor,
        Member $member,
        Laboratory $laboratory,
        string $direction,
        Carbon $accessedAt,
    ): void {
        $activeAttendance = LaboratoryAttendance::query()
            ->where('laboratory_id', $laboratory->id)
            ->where('person_id_number', $member->institutional_id)
            ->where('status', 'inside')
            ->lockForUpdate()
            ->latest('entered_at')
            ->first();

        if ($direction === 'entry' && ! $activeAttendance) {
            $attendance = LaboratoryAttendance::query()->create([
                'laboratory_id' => $laboratory->id,
                'identification_type' => $member->type->value,
                'person_id_number' => $member->institutional_id,
                'full_name' => $member->name,
                'person_department' => $member->department,
                'purpose' => 'QR-verified laboratory entry',
                'entered_at' => $accessedAt,
                'status' => 'inside',
            ]);
            $action = 'entry';
            $description = $member->name.' entered through a verified QR scan.';
        } elseif ($direction === 'exit' && $activeAttendance) {
            $activeAttendance->forceFill([
                'exited_at' => $accessedAt,
                'duration_minutes' => max(0, (int) $activeAttendance->entered_at->diffInMinutes($accessedAt)),
                'status' => 'outside',
            ])->save();
            $attendance = $activeAttendance;
            $action = 'exit';
            $description = $member->name.' exited through a verified QR scan.';
        } else {
            return;
        }

        LaboratoryActivityLog::query()->create([
            'laboratory_id' => $laboratory->id,
            'laboratory_attendance_id' => $attendance->id,
            'performed_by' => $actor->id,
            'action' => $action,
            'description' => $description,
            'created_at' => $accessedAt,
        ]);
    }

    /**
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $flags
     * @return array{status: int, data: array<string, mixed>}
     */
    private function recordOffice(
        User $actor,
        Office $office,
        string $direction,
        string $deviceId,
        string $scanId,
        string $result,
        ?string $reason,
        array $response,
        ?string $ip,
        array $flags = [],
        ?Member $member = null,
        ?DigitalId $digitalId = null,
        ?User $holder = null,
        ?VisitorRegistration $registration = null,
        ?GatePass $pass = null,
    ): array {
        $flags = array_filter([...$flags, 'reason' => $reason], fn ($value) => $value !== null);
        OfficeAccessLog::query()->create([
            'member_id' => $member?->id,
            'visitor_registration_id' => $registration?->id,
            'gate_pass_id' => $pass?->id,
            'office_id' => $office->id,
            'actor_id' => $actor->id,
            'accessed_at' => now(),
            'result' => $result,
            'direction' => $direction,
            'flags' => $flags,
        ]);
        AccessEvent::query()->create([
            'user_id' => $holder?->id,
            'visitor_registration_id' => $registration?->id,
            'gate_pass_id' => $pass?->id,
            'actor_id' => $actor->id,
            'credential_type' => $pass ? 'gate_pass' : ($registration ? 'manual_visitor' : ($digitalId ? 'digital_id' : 'member_account')),
            'digital_id_id' => $digitalId?->id,
            'device_id' => $deviceId,
            'scan_uuid' => $scanId,
            'zone' => 'office',
            'direction' => $direction,
            'location' => trim($office->name.' '.$office->room),
            'result' => $result,
            'anomaly' => $reason,
            'offline_verified' => false,
            'scanned_at' => now(),
        ]);

        return ['status' => $result === 'allowed' ? 200 : 422, 'data' => $response];
    }

    private function labAuthorization(Member $member, Laboratory $laboratory): ?string
    {
        $weekday = now()->dayOfWeekIso;
        $time = now()->format('H:i:s');
        $schedules = LabClassSchedule::query()
            ->where('member_id', $member->id)
            ->where('laboratory_id', $laboratory->id)
            ->where('day_of_week', $weekday)
            ->where('is_active', true)
            ->get(['starts_at', 'ends_at']);

        foreach ($schedules as $schedule) {
            $startsAt = (string) $schedule->starts_at;
            $endsAt = (string) $schedule->ends_at;
            $withinWindow = $startsAt <= $endsAt
                ? $time >= $startsAt && $time <= $endsAt
                : $time >= $startsAt || $time <= $endsAt;

            if ($withinWindow) {
                return 'class_schedule';
            }
        }

        $hasPermit = $member->labPermits()
            ->where('laboratory_id', $laboratory->id)
            ->where('status', LabPermitStatus::Approved->value)
            ->where(fn ($query) => $query->whereNull('valid_from')->orWhere('valid_from', '<=', now()))
            ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', now()))
            ->exists();

        return $hasPermit ? 'permit' : null;
    }

    private function laboratoryOccupancy(Laboratory $laboratory): int
    {
        $latestLogIds = LabAccessLog::query()
            ->selectRaw('MAX(id)')
            ->where('laboratory_id', $laboratory->id)
            ->where('result', 'allowed')
            ->groupBy('member_id');

        return LabAccessLog::query()
            ->whereIn('id', $latestLogIds)
            ->where('direction', 'entry')
            ->count();
    }

    private function officeDirection(Office $office, ?Member $member, ?VisitorRegistration $registration): string
    {
        if (! config('office_access.exit_logging_enabled', true)) {
            return 'entry';
        }

        $query = OfficeAccessLog::query()
            ->where('office_id', $office->id)
            ->where('result', 'allowed');

        if ($registration) {
            $query->where('visitor_registration_id', $registration->id);
        } elseif ($member) {
            $query->where('member_id', $member->id);
        } else {
            return 'entry';
        }

        return $query->latest('id')->value('direction') === 'entry' ? 'exit' : 'entry';
    }

    private function isAfterHours(): bool
    {
        $time = now()->format('H:i:s');
        $openingTime = config('office_access.opening_time', '08:00:00');
        $closingTime = config('office_access.closing_time', '17:00:00');
        $withinHours = $openingTime <= $closingTime
            ? $time >= $openingTime && $time <= $closingTime
            : $time >= $openingTime || $time <= $closingTime;

        return ! $withinHours;
    }

    private function alertConfidentialAttempt(User $actor, Office $office, string $subjectType, int $subjectId, ?string $ip): void
    {
        GateAlert::query()->create([
            'type' => 'confidential_office_restricted_access',
            'priority' => 'high',
            'message' => 'Restricted '.$subjectType.' attempted access to '.$office->name.'.',
            'metadata' => ['office_id' => $office->id, 'subject_id' => $subjectId, 'subject_type' => $subjectType],
            'created_by' => $actor->id,
        ]);
        $this->audit->logAudit([
            'actorId' => $actor->id,
            'action' => 'office.confidential_access_flagged',
            'entity' => Office::class,
            'entityId' => $office->id,
            'ip' => $ip,
            'metadata' => ['subject_id' => $subjectId, 'subject_type' => $subjectType],
        ]);
    }
}
