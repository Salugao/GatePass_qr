<?php

namespace App\Services;

use App\Enums\GateTransactionDirection;
use App\Enums\GateTransactionSubjectType;
use App\Models\AccessEvent;
use App\Models\Gate;
use App\Models\GateAlert;
use App\Models\GateTransaction;
use App\Models\Member;
use App\Models\OccupancyClosure;
use App\Models\OccupancyPresence;
use App\Models\OccupancyState;
use App\Models\ScannerTerminal;
use App\Models\VisitorRegistration;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class OccupancyService
{
    public function __construct(private AuditService $audit) {}

    /**
     * @param  array{member_type?: string|null, department?: string|null, gate_id?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function dashboard(array $filters = []): array
    {
        $present = $this->presentQuery($filters)->get();
        $exited = $this->exitedQuery($filters)->get();
        $occupancyState = OccupancyState::query()->findOrFail(1);
        $populationPresent = $filters === [] ? $present : $this->presentQuery()->get();

        return [
            'headcount' => $occupancyState->current_count,
            'capacityThreshold' => (int) config('gate_access.capacity_threshold'),
            'populationBreakdown' => $this->populationBreakdown($occupancyState, $populationPresent),
            'present' => $present,
            'exited' => $exited,
            'gates' => Gate::query()->where('status', 'active')->orderBy('name')->get(['id', 'name', 'code']),
            'departments' => Member::query()
                ->whereNotNull('department')
                ->where('department', '!=', '')
                ->distinct()
                ->orderBy('department')
                ->pluck('department'),
            'filters' => $filters,
            'alerts' => GateAlert::query()->whereNull('resolved_at')->latest()->limit(20)->get(),
            'terminals' => ScannerTerminal::query()
                ->with(['actor:id,name', 'gate:id,name'])
                ->where(function (Builder $query): void {
                    $query->where('last_seen_at', '<=', now()->subMinutes((int) config('gate_access.terminal_stale_after_minutes')))
                        ->orWhere('pending_scan_count', '>', 0);
                })
                ->orderByDesc('pending_scan_count')
                ->orderBy('last_seen_at')
                ->get(),
            'closures' => OccupancyClosure::query()->latest('campus_date')->limit(10)->get(),
        ];
    }

    /**
     * @param  array{member_type?: string|null, department?: string|null, gate_id?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function snapshot(array $filters = []): array
    {
        $dashboard = $this->dashboard($filters);

        return [
            'headcount' => $dashboard['headcount'],
            'capacityThreshold' => $dashboard['capacityThreshold'],
            'populationBreakdown' => $dashboard['populationBreakdown'],
            'presentCount' => $dashboard['present']->sum(fn (OccupancyPresence $presence): int => $presence->occupancyUnits()),
            'exitedCount' => $dashboard['exited']->sum(fn (OccupancyPresence $presence): int => $presence->occupancyUnits()),
            'present' => $dashboard['present']->map(fn (OccupancyPresence $presence): array => $this->presenceData($presence))->values(),
            'exited' => $dashboard['exited']->map(fn (OccupancyPresence $presence): array => $this->presenceData($presence))->values(),
            'alerts' => $dashboard['alerts']->map(fn (GateAlert $alert): array => [
                'id' => $alert->id,
                'type' => $alert->type,
                'priority' => $alert->priority,
                'message' => $alert->message,
                'createdAt' => $alert->created_at->toIso8601String(),
            ])->values(),
            'terminals' => $dashboard['terminals']->map(fn (ScannerTerminal $terminal): array => [
                'gate' => $terminal->gate?->name ?? 'Unassigned terminal',
                'actor' => $terminal->actor?->name ?? 'Unknown operator',
                'lastSeenAt' => $terminal->last_seen_at?->toIso8601String(),
                'pendingScanCount' => $terminal->pending_scan_count,
            ])->values(),
            'closures' => $dashboard['closures']->map(fn (OccupancyClosure $closure): array => [
                'campusDate' => $closure->campus_date->toDateString(),
                'checkedAt' => $closure->checked_at->toIso8601String(),
                'resetAt' => $closure->reset_at?->toIso8601String(),
                'pendingCount' => $closure->pending_count,
                'occupants' => $closure->occupants ?? [],
            ])->values(),
        ];
    }

    public function emergencyReset(int $actorId, string $reason, ?string $ip): int
    {
        return DB::transaction(function () use ($actorId, $reason, $ip): int {
            $state = OccupancyState::query()->lockForUpdate()->findOrFail(1);
            $present = OccupancyPresence::query()
                ->with('lastTransaction:id,flags')
                ->where('direction', GateTransactionDirection::Entry->value)
                ->lockForUpdate()
                ->get();
            $resetAt = now();
            $transactionIds = [];
            $clearedCount = $present->sum(fn (OccupancyPresence $presence): int => $presence->occupancyUnits());

            foreach ($present as $presence) {
                $occupancyUnits = $presence->occupancyUnits();
                $transaction = GateTransaction::query()->create([
                    'subject_type' => $presence->subject_type,
                    'subject_id' => $presence->subject_id,
                    'direction' => GateTransactionDirection::Exit,
                    'gate_id' => $presence->gate_id,
                    'at' => $resetAt,
                    'flags' => [
                        'emergency_reset' => true,
                        'reason' => $reason,
                        ...($occupancyUnits > 1 ? ['occupancy_units' => $occupancyUnits] : []),
                    ],
                    'actor_id' => $actorId,
                ]);
                $transactionIds[] = $transaction->id;

                $presence->update([
                    'direction' => GateTransactionDirection::Exit,
                    'last_transaction_id' => $transaction->id,
                    'last_at' => $resetAt,
                ]);

                AccessEvent::query()->create([
                    'actor_id' => $actorId,
                    'credential_type' => 'occupancy_reset',
                    'zone' => 'campus',
                    'direction' => 'exit',
                    'location' => $presence->gate()->value('name'),
                    'result' => 'allowed',
                    'anomaly' => 'emergency_reset',
                    'scanned_at' => $resetAt,
                ]);
            }

            $state->update(['current_count' => 0, 'last_reset_at' => $resetAt]);
            OccupancyClosure::query()
                ->whereNull('reset_at')
                ->update(['reset_at' => $resetAt, 'pending_count' => 0, 'updated_at' => $resetAt]);
            GateAlert::query()
                ->whereIn('type', ['capacity', 'overnight_occupancy'])
                ->whereNull('resolved_at')
                ->update(['resolved_at' => $resetAt, 'updated_at' => $resetAt]);

            $this->audit->logAudit([
                'actorId' => $actorId,
                'action' => 'occupancy.emergency_reset',
                'entity' => OccupancyState::class,
                'entityId' => $state->id,
                'ip' => $ip,
                'metadata' => [
                    'reason' => $reason,
                    'cleared_count' => $clearedCount,
                    'exit_transaction_ids' => $transactionIds,
                ],
            ]);

            return $clearedCount;
        });
    }

    public function checkClosing(?DateTimeInterface $at = null): void
    {
        $now = CarbonImmutable::instance($at ?? now())->timezone(config('app.timezone'));
        $pendingClosure = OccupancyClosure::query()->whereNull('reset_at')->oldest('campus_date')->first();
        $closingTime = config('gate_access.closing_time');
        $campusDate = $pendingClosure?->campus_date ?? $now->toDateString();

        if ($pendingClosure === null && $now->format('H:i') < $closingTime) {
            return;
        }

        $existingClosure = OccupancyClosure::query()->whereDate('campus_date', $campusDate)->first();

        if ($existingClosure?->reset_at !== null) {
            return;
        }

        DB::transaction(function () use ($now, $campusDate): void {
            $state = OccupancyState::query()->lockForUpdate()->findOrFail(1);
            $closure = OccupancyClosure::query()
                ->whereDate('campus_date', $campusDate)
                ->lockForUpdate()
                ->first();

            if ($closure?->reset_at !== null) {
                return;
            }

            $isNewClosure = $closure === null;
            $occupants = $this->presentQuery()->get()->map(fn (OccupancyPresence $presence): array => $this->presenceData($presence))->values();
            $closure ??= new OccupancyClosure(['campus_date' => $campusDate]);
            $closure->fill([
                'checked_at' => $now,
                'pending_count' => $occupants->sum('groupSize'),
                'occupants' => $occupants->all(),
            ])->save();

            if ($isNewClosure) {
                $this->audit->logAudit([
                    'actorId' => null,
                    'action' => 'occupancy.closing_audit',
                    'entity' => OccupancyClosure::class,
                    'entityId' => $closure->id,
                    'ip' => null,
                    'metadata' => [
                        'campus_date' => $campusDate,
                        'pending_count' => $occupants->sum('groupSize'),
                        'occupants' => $occupants->all(),
                    ],
                ]);
            }

            if ($occupants->isEmpty()) {
                $state->update(['current_count' => 0, 'last_reset_at' => $now]);
                $closure->update(['reset_at' => $now, 'pending_count' => 0]);
                GateAlert::query()
                    ->whereIn('type', ['overnight_occupancy', 'capacity'])
                    ->whereNull('resolved_at')
                    ->update(['resolved_at' => $now, 'updated_at' => $now]);

                $this->audit->logAudit([
                    'actorId' => null,
                    'action' => 'occupancy.auto_reset',
                    'entity' => OccupancyClosure::class,
                    'entityId' => $closure->id,
                    'ip' => null,
                    'metadata' => ['campus_date' => $campusDate],
                ]);

                return;
            }

            $alert = GateAlert::query()->firstOrCreate(
                ['type' => 'overnight_occupancy', 'resolved_at' => null],
                [
                    'priority' => 'high',
                    'message' => 'Closing-time check found people still marked on campus. Automatic reset is deferred.',
                    'metadata' => ['campus_date' => $campusDate, 'pending_count' => $occupants->sum('groupSize')],
                ],
            );
            $alert->update(['metadata' => ['campus_date' => $campusDate, 'pending_count' => $occupants->sum('groupSize')]]);
        });
    }

    /**
     * @param  array{member_type?: string|null, department?: string|null, gate_id?: int|null}  $filters
     * @return Builder<OccupancyPresence>
     */
    private function presentQuery(array $filters = []): Builder
    {
        return $this->applyFilters(
            OccupancyPresence::query()
                ->with(['member:id,name,institutional_id,type,department', 'visitor:id,name,id_number', 'gate:id,name,code', 'lastTransaction:id,flags'])
                ->where('direction', GateTransactionDirection::Entry->value),
            $filters,
        )->orderBy('last_at');
    }

    /**
     * @param  array{member_type?: string|null, department?: string|null, gate_id?: int|null}  $filters
     * @return Builder<OccupancyPresence>
     */
    private function exitedQuery(array $filters = []): Builder
    {
        return $this->applyFilters(
            OccupancyPresence::query()
                ->with(['member:id,name,institutional_id,type,department', 'visitor:id,name,id_number', 'gate:id,name,code', 'lastTransaction:id,flags'])
                ->where('direction', GateTransactionDirection::Exit->value)
                ->where('last_at', '>=', today()->startOfDay()),
            $filters,
        )->latest('last_at');
    }

    /**
     * @param  Builder<OccupancyPresence>  $query
     * @param  array{member_type?: string|null, department?: string|null, gate_id?: int|null}  $filters
     * @return Builder<OccupancyPresence>
     */
    private function applyFilters(Builder $query, array $filters): Builder
    {
        if (! empty($filters['gate_id'])) {
            $query->where('gate_id', $filters['gate_id']);
        }

        if (! empty($filters['member_type'])) {
            $query->where('subject_type', GateTransactionSubjectType::Member->value)
                ->whereHas('member', fn (Builder $members) => $members->where('type', $filters['member_type']));
        }

        if (! empty($filters['department'])) {
            $query->where('subject_type', GateTransactionSubjectType::Member->value)
                ->whereHas('member', fn (Builder $members) => $members->where('department', $filters['department']));
        }

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function presenceData(OccupancyPresence $presence): array
    {
        $member = $presence->subject_type === GateTransactionSubjectType::Member
            ? $presence->member
            : null;
        $visitor = $presence->subject_type === GateTransactionSubjectType::Visitor
            ? $presence->visitor
            : null;

        return [
            'subjectType' => $presence->subject_type->value,
            'subjectId' => $presence->subject_id,
            'name' => $member?->name ?? $visitor?->name ?? 'Unknown subject',
            'institutionalId' => $member?->institutional_id ?? $visitor?->id_number,
            'memberType' => $member?->type?->value,
            'department' => $member?->department,
            'gate' => $presence->gate?->name,
            'direction' => $presence->direction->value,
            'lastAt' => $presence->last_at?->toIso8601String(),
            'flags' => $presence->lastTransaction?->flags ?? [],
            'groupSize' => $presence->occupancyUnits(),
        ];
    }

    /**
     * @param  Collection<int, OccupancyPresence>  $present
     * @return list<array{key: string, label: string, count: int, capacity: int, caption: string, icon: string}>
     */
    private function populationBreakdown(OccupancyState $state, Collection $present): array
    {
        $memberCounts = ['student' => 0, 'faculty' => 0, 'staff' => 0];

        foreach ($present as $presence) {
            if ($presence->subject_type !== GateTransactionSubjectType::Member) {
                continue;
            }

            $memberType = $presence->member?->type?->value;
            if ($memberType !== null && array_key_exists($memberType, $memberCounts)) {
                $memberCounts[$memberType] += $presence->occupancyUnits();
            }
        }

        $visitorCount = (int) VisitorRegistration::query()
            ->whereDate('visit_date', today())
            ->whereIn('status', ['pending', 'approved'])
            ->sum('party_size');

        return [
            ['key' => 'student', 'label' => 'Students', 'count' => $memberCounts['student'], 'capacity' => $state->student_capacity, 'caption' => 'Currently on campus', 'icon' => 'graduation-cap'],
            ['key' => 'faculty', 'label' => 'Faculty', 'count' => $memberCounts['faculty'], 'capacity' => $state->faculty_capacity, 'caption' => 'Currently on campus', 'icon' => 'book-open-check'],
            ['key' => 'staff', 'label' => 'Staff', 'count' => $memberCounts['staff'], 'capacity' => $state->staff_capacity, 'caption' => 'Currently on campus', 'icon' => 'briefcase-business'],
            ['key' => 'visitor', 'label' => 'Visitors today', 'count' => $visitorCount, 'capacity' => $state->visitor_daily_capacity, 'caption' => 'Registered for today', 'icon' => 'contact-round'],
        ];
    }
}
