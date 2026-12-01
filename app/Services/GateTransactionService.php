<?php

namespace App\Services;

use App\Enums\GateTransactionDirection;
use App\Enums\GateTransactionSubjectType;
use App\Models\Gate;
use App\Models\GateAlert;
use App\Models\GateTransaction;
use App\Models\OccupancyPresence;
use App\Models\OccupancyState;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;

class GateTransactionService
{
    public function __construct(private AuditService $audit) {}

    /**
     * @param  array{email?: string|null, password?: string|null, reason?: string|null}  $supervisor
     * @param  array<string, mixed>  $flags
     * @return array{
     *     allowed: bool,
     *     direction: string|null,
     *     occupancy: int,
     *     reason: string|null,
     *     message: string,
     *     anomaly: string|null,
     *     capacityAlert: bool,
     *     highPriorityAlert: bool
     * }
     */
    public function record(
        User $actor,
        Gate $gate,
        GateTransactionSubjectType $subjectType,
        int $subjectId,
        ?string $scanUuid,
        ?string $requestedDirection = null,
        array $flags = [],
        ?DateTimeInterface $at = null,
        array $supervisor = [],
        ?string $ip = null,
        int $occupancyUnits = 1,
    ): array {
        if ($occupancyUnits < 1 || $occupancyUnits > 50) {
            throw new InvalidArgumentException('Occupancy units must be between 1 and 50.');
        }

        $at = CarbonImmutable::instance($at ?? now())->timezone(config('app.timezone'));
        $scanUuid ??= (string) Str::uuid();

        return DB::transaction(function () use ($actor, $gate, $subjectType, $subjectId, $scanUuid, $requestedDirection, $flags, $at, $supervisor, $ip, $occupancyUnits): array {
            $occupancy = OccupancyState::query()->lockForUpdate()->findOrFail(1);
            $duplicate = GateTransaction::query()->where('scan_uuid', $scanUuid)->first();

            if ($duplicate) {
                return $this->result(
                    true,
                    $duplicate->direction->value,
                    (int) $occupancy->current_count,
                    null,
                    'Transaction already recorded.',
                    null,
                    false,
                    false,
                );
            }

            $presence = OccupancyPresence::query()
                ->where('subject_type', $subjectType->value)
                ->where('subject_id', $subjectId)
                ->lockForUpdate()
                ->first();

            $previousOccupancyUnits = $presence?->occupancyUnits() ?? 1;
            $lastDirection = $presence?->direction->value;
            $direction = $requestedDirection ?? (
                $lastDirection === GateTransactionDirection::Entry->value
                    ? GateTransactionDirection::Exit->value
                    : GateTransactionDirection::Entry->value
            );
            $anomaly = null;

            if ($direction === GateTransactionDirection::Exit->value && $lastDirection !== GateTransactionDirection::Entry->value) {
                return $this->result(
                    false,
                    null,
                    (int) $occupancy->current_count,
                    'unmatched_exit',
                    'No active campus entry exists for this person.',
                    null,
                    false,
                    false,
                );
            }

            if ($direction === GateTransactionDirection::Entry->value && $lastDirection === GateTransactionDirection::Entry->value) {
                $anomaly = 'missing_exit';
            }

            if ($direction === GateTransactionDirection::Entry->value && $this->isAfterHours($at)) {
                $supervisorUser = $this->validSupervisor($actor, $supervisor);

                if (! $supervisorUser || ! is_string($supervisor['reason'] ?? null) || trim($supervisor['reason']) === '') {
                    return $this->result(
                        false,
                        null,
                        (int) $occupancy->current_count,
                        'supervisor_override_required',
                        'After-hours entry requires a different active ADMIN or SECURITY supervisor and a reason.',
                        $anomaly,
                        false,
                        false,
                    );
                }

                $flags['after_hours_override'] = [
                    'supervisor_id' => $supervisorUser->id,
                    'reason' => trim($supervisor['reason']),
                ];
            } else {
                $supervisorUser = null;
            }

            if ($anomaly === 'missing_exit') {
                $repairExit = GateTransaction::query()->create([
                    'subject_type' => $subjectType,
                    'subject_id' => $subjectId,
                    'direction' => GateTransactionDirection::Exit,
                    'gate_id' => $presence->gate_id,
                    'at' => $at,
                    'flags' => [
                        'anomaly' => $anomaly,
                        'system_repair' => true,
                        ...($previousOccupancyUnits > 1 ? ['occupancy_units' => $previousOccupancyUnits] : []),
                    ],
                    'actor_id' => $actor->id,
                ]);
                $presence->update([
                    'direction' => GateTransactionDirection::Exit,
                    'last_transaction_id' => $repairExit->id,
                    'last_at' => $at,
                ]);
                $occupancy->current_count = max(0, $occupancy->current_count - $previousOccupancyUnits);
                $occupancy->save();
                $this->audit->logAudit([
                    'actorId' => $actor->id,
                    'action' => 'gate.double_entry_anomaly',
                    'entity' => $subjectType->value,
                    'entityId' => $subjectId,
                    'ip' => $ip,
                    'metadata' => [
                        'gate_id' => $gate->id,
                        'repaired_transaction_id' => $repairExit->id,
                        'reason' => 'A prior entry had no matching exit; a balancing exit was recorded before this entry.',
                    ],
                ]);
            }

            if ($direction === GateTransactionDirection::Exit->value
                && $presence?->last_at?->toDateString() !== $at->toDateString()) {
                $anomaly ??= 'missing_exit_after_close';
            }

            unset($flags['occupancy_units']);
            $transactionOccupancyUnits = $direction === GateTransactionDirection::Entry->value
                ? $occupancyUnits
                : $previousOccupancyUnits;

            if ($transactionOccupancyUnits > 1) {
                $flags['occupancy_units'] = $transactionOccupancyUnits;
            }

            $flags = array_filter([...$flags, 'anomaly' => $anomaly], static fn (mixed $value): bool => $value !== null);
            $transaction = GateTransaction::query()->create([
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'direction' => $direction,
                'gate_id' => $gate->id,
                'at' => $at,
                'flags' => $flags,
                'actor_id' => $actor->id,
                'scan_uuid' => $scanUuid,
            ]);

            $presence ??= new OccupancyPresence([
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
            ]);
            $presence->fill([
                'direction' => $direction,
                'gate_id' => $gate->id,
                'last_transaction_id' => $transaction->id,
                'last_at' => $at,
            ])->save();

            $previousCount = (int) $occupancy->current_count;
            $occupancy->current_count = max(
                0,
                $previousCount + ($direction === GateTransactionDirection::Entry->value ? $transactionOccupancyUnits : -$transactionOccupancyUnits),
            );
            $occupancy->save();

            if ($anomaly === 'missing_exit_after_close') {
                $this->audit->logAudit([
                    'actorId' => $actor->id,
                    'action' => 'gate.missing_exit',
                    'entity' => $subjectType->value,
                    'entityId' => $subjectId,
                    'ip' => $ip,
                    'metadata' => ['gate_id' => $gate->id, 'transaction_id' => $transaction->id],
                ]);
            }

            if ($supervisorUser) {
                $this->audit->logAudit([
                    'actorId' => $actor->id,
                    'action' => 'gate.after_hours_override',
                    'entity' => $subjectType->value,
                    'entityId' => $subjectId,
                    'ip' => $ip,
                    'metadata' => [
                        'supervisor_id' => $supervisorUser->id,
                        'gate_id' => $gate->id,
                        'reason' => trim($supervisor['reason']),
                        'transaction_id' => $transaction->id,
                    ],
                ]);
            }

            $capacityAlert = $this->updateCapacityAlert($actor, $gate, $previousCount, (int) $occupancy->current_count);

            return $this->result(
                true,
                $direction,
                (int) $occupancy->current_count,
                null,
                $direction === GateTransactionDirection::Entry->value ? 'Campus entry recorded.' : 'Campus exit recorded.',
                $anomaly,
                $capacityAlert,
                false,
            );
        });
    }

    public function alertBlacklistedAttempt(
        User $actor,
        GateTransactionSubjectType $subjectType,
        int $subjectId,
        ?Gate $gate,
        ?string $ip,
    ): GateAlert {
        $alert = GateAlert::query()->create([
            'type' => 'blacklisted_access',
            'priority' => 'critical',
            'message' => 'Blacklisted individual denied at '.($gate?->name ?? 'a campus terminal').'. Notify the supervisor.',
            'metadata' => [
                'subject_type' => $subjectType->value,
                'subject_id' => $subjectId,
                'gate_id' => $gate?->id,
            ],
            'created_by' => $actor->id,
        ]);

        $this->audit->logAudit([
            'actorId' => $actor->id,
            'action' => 'gate.blacklist_denied',
            'entity' => $subjectType->value,
            'entityId' => $subjectId,
            'ip' => $ip,
            'metadata' => [
                'gate_id' => $gate?->id,
                'alert_id' => $alert->id,
            ],
        ]);

        return $alert;
    }

    /**
     * @param  array{email?: string|null, password?: string|null, reason?: string|null}  $supervisor
     */
    public function validSupervisor(User $actor, array $supervisor): ?User
    {
        $email = $supervisor['email'] ?? null;
        $password = $supervisor['password'] ?? null;

        if (! is_string($email) || ! is_string($password)) {
            return null;
        }

        $user = User::query()->where('email', $email)->first();

        if (! $user
            || $user->id === $actor->id
            || ! $user->is_active
            || $user->must_change_password
            || ($user->locked_until && $user->locked_until->isFuture())
            || ! in_array($user->role, ['administrator', 'security'], true)
            || ! Hash::check($password, $user->password)) {
            return null;
        }

        return $user;
    }

    public function isAfterHours(?DateTimeInterface $at = null): bool
    {
        $localTime = CarbonImmutable::instance($at ?? now())
            ->timezone(config('app.timezone'))
            ->format('H:i');

        return $localTime >= config('gate_access.closing_time')
            || $localTime < config('gate_access.opening_time');
    }

    /**
     * @return array{
     *     allowed: bool,
     *     direction: string|null,
     *     occupancy: int,
     *     reason: string|null,
     *     message: string,
     *     anomaly: string|null,
     *     capacityAlert: bool,
     *     highPriorityAlert: bool
     * }
     */
    public function result(
        bool $allowed,
        ?string $direction,
        int $occupancy,
        ?string $reason,
        string $message,
        ?string $anomaly,
        bool $capacityAlert,
        bool $highPriorityAlert,
    ): array {
        return compact('allowed', 'direction', 'occupancy', 'reason', 'message', 'anomaly', 'capacityAlert', 'highPriorityAlert');
    }

    private function updateCapacityAlert(User $actor, Gate $gate, int $previousCount, int $currentCount): bool
    {
        $threshold = (int) config('gate_access.capacity_threshold');

        if ($threshold < 1) {
            return false;
        }

        if ($currentCount < $threshold) {
            GateAlert::query()
                ->where('type', 'capacity')
                ->whereNull('resolved_at')
                ->update(['resolved_at' => now(), 'updated_at' => now()]);

            return false;
        }

        $crossedThreshold = $previousCount < $threshold && $currentCount >= $threshold;
        $activeAlert = GateAlert::query()->where('type', 'capacity')->whereNull('resolved_at')->exists();

        if ($crossedThreshold && ! $activeAlert) {
            GateAlert::query()->create([
                'type' => 'capacity',
                'priority' => 'high',
                'message' => 'Campus occupancy reached its configured capacity threshold.',
                'metadata' => ['occupancy' => $currentCount, 'threshold' => $threshold, 'gate_id' => $gate->id],
                'created_by' => $actor->id,
            ]);

            return true;
        }

        return false;
    }
}
