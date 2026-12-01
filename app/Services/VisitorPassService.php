<?php

namespace App\Services;

use App\Contracts\VisitorPassDelivery;
use App\Models\AccessEvent;
use App\Models\Gate;
use App\Models\GateAlert;
use App\Models\GatePass;
use App\Models\OccupancyPresence;
use App\Models\User;
use App\Models\VisitorRegistration;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VisitorPassService
{
    public function __construct(
        private AuditService $audit,
        private VisitorPassDelivery $delivery,
    ) {}

    /**
     * @param  array{
     *     allowed_gate_id: int,
     *     usage?: string,
     *     extended_validity?: bool,
     *     extended_until?: string,
     *     validity_reason?: string
     * }  $data
     * @return array{pass: GatePass, delivered: bool}
     */
    public function approve(VisitorRegistration $registration, User $actor, array $data, ?string $ip): array
    {
        [$registration, $pass] = DB::transaction(function () use ($registration, $actor, $data, $ip): array {
            $registration = VisitorRegistration::query()->lockForUpdate()->findOrFail($registration->id);
            abort_unless($registration->status === 'pending' && $registration->created_at->gte(now()->subHours(2)), 409, 'This request is no longer pending.');
            abort_if($actor->role === 'security' && $registration->host_user_id !== null, 409, 'This request is awaiting its assigned office host.');

            if ($actor->role === 'office') {
                abort_if($registration->host_user_id !== $actor->id, 403);
            }

            $gate = Gate::query()->where('status', 'active')->findOrFail($data['allowed_gate_id']);
            $validFrom = $this->validFrom($registration);
            $expiresAt = $this->defaultExpiry($registration, $validFrom);
            $validityReason = null;

            if (($data['extended_validity'] ?? false) === true) {
                if ($actor->role !== 'security') {
                    throw ValidationException::withMessages([
                        'extended_validity' => 'Only SECURITY may issue an extended multi-day pass.',
                    ]);
                }

                $validityReason = trim((string) ($data['validity_reason'] ?? ''));
                $extendedUntil = $data['extended_until'] ?? null;

                if ($validityReason === '' || ! is_string($extendedUntil)) {
                    throw ValidationException::withMessages([
                        'validity_reason' => 'An extended pass requires a reason and end date.',
                    ]);
                }

                $extendedExpiry = CarbonImmutable::parse($extendedUntil, config('app.timezone'))->endOfDay();
                $visitDate = CarbonImmutable::parse($registration->visit_date->toDateString(), config('app.timezone'));

                if ($extendedExpiry->toDateString() <= $visitDate->toDateString()
                    || $extendedExpiry->greaterThan($visitDate->addDays((int) config('visitor_pass.maximum_extension_days'))->endOfDay())) {
                    throw ValidationException::withMessages([
                        'extended_until' => 'The extended end date must be after the visit date and within the configured maximum.',
                    ]);
                }

                $expiresAt = $extendedExpiry;
            }

            if ($expiresAt->lessThanOrEqualTo(now())) {
                throw ValidationException::withMessages([
                    'visit_date' => 'The visit window has already ended. Choose a future visit date.',
                ]);
            }

            $registration->update([
                'status' => 'approved',
                'remarks' => null,
                'decision_reason' => $validityReason,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
            ]);

            $pass = GatePass::query()->create([
                'visitor_registration_id' => $registration->id,
                'pass_uuid' => (string) Str::uuid(),
                'pass_code' => Str::upper(Str::random(10)),
                'status' => 'active',
                'usage' => $data['usage'] ?? 'single',
                'allowed_gate' => $gate->name,
                'allowed_gate_id' => $gate->id,
                'valid_from' => $validFrom,
                'expires_at' => $expiresAt,
                'group_size' => $registration->party_size,
                'delivery_status' => 'pending',
                'validity_reason' => $validityReason,
            ]);

            $this->audit->logAudit([
                'actorId' => $actor->id,
                'action' => 'visitor.pass_issued',
                'entity' => GatePass::class,
                'entityId' => $pass->id,
                'ip' => $ip,
                'metadata' => [
                    'registration_id' => $registration->id,
                    'gate_id' => $gate->id,
                    'destination_office_id' => $registration->destination_office_id,
                    'usage' => $pass->usage->value,
                    'group_size' => $pass->group_size,
                    'valid_from' => $pass->valid_from->toIso8601String(),
                    'expires_at' => $pass->expires_at->toIso8601String(),
                    'validity_reason' => $validityReason,
                ],
            ]);

            GateAlert::query()->create([
                'type' => 'visitor_pass_approved',
                'priority' => 'normal',
                'message' => $registration->name.' was approved at the gate and is on the way to '.$registration->destination.'.',
                'metadata' => ['visitor_registration_id' => $registration->id, 'gate_pass_id' => $pass->id, 'destination_office_id' => $registration->destination_office_id],
                'created_by' => $actor->id,
            ]);

            return [$registration, $pass];
        });

        $delivered = $this->delivery->deliver($registration, $pass);

        if ($delivered) {
            $pass->update(['delivery_status' => 'delivered']);

            return ['pass' => $pass->fresh(), 'delivered' => true];
        }

        DB::transaction(function () use ($registration, $pass, $actor, $ip): void {
            $pass->update(['delivery_status' => 'failed']);
            GateAlert::query()->create([
                'type' => 'visitor_pass_delivery_failed',
                'priority' => 'high',
                'message' => 'Visitor pass delivery failed. Print the pass slip before allowing campus access.',
                'metadata' => [
                    'visitor_registration_id' => $registration->id,
                    'gate_pass_id' => $pass->id,
                ],
                'created_by' => $actor->id,
            ]);
            $this->audit->logAudit([
                'actorId' => $actor->id,
                'action' => 'visitor.pass_delivery_failed',
                'entity' => GatePass::class,
                'entityId' => $pass->id,
                'ip' => $ip,
                'metadata' => ['registration_id' => $registration->id],
            ]);
        });

        Log::warning('Visitor pass delivery failed; printable pass remains available.', [
            'visitor_registration_id' => $registration->id,
            'gate_pass_id' => $pass->id,
        ]);

        return ['pass' => $pass->fresh(), 'delivered' => false];
    }

    public function cancel(GatePass $pass, User $actor, string $reason, ?string $ip): GatePass
    {
        return DB::transaction(function () use ($pass, $actor, $reason, $ip): GatePass {
            $pass = GatePass::query()->lockForUpdate()->findOrFail($pass->id);
            abort_unless($pass->status === 'active' && $pass->entered_at === null, 409, 'A pass may only be cancelled before use.');

            $pass->update([
                'status' => 'cancelled',
                'cancellation_reason' => $reason,
            ]);

            $this->audit->logAudit([
                'actorId' => $actor->id,
                'action' => 'visitor.pass_cancelled',
                'entity' => GatePass::class,
                'entityId' => $pass->id,
                'ip' => $ip,
                'metadata' => ['reason' => $reason],
            ]);

            return $pass;
        });
    }

    public function rejectForPhysicalIdFailure(
        GatePass $pass,
        User $actor,
        Gate $gate,
        string $reason,
        ?string $ip,
        ?string $deviceId,
        ?string $scanId,
    ): void {
        DB::transaction(function () use ($pass, $actor, $gate, $reason, $ip, $deviceId, $scanId): void {
            $pass = GatePass::query()->with('registration')->lockForUpdate()->findOrFail($pass->id);
            $registration = $pass->registration;
            abort_unless($registration && $registration->status === 'approved' && $pass->status === 'active', 409, 'This pass is no longer eligible for physical ID review.');

            $visitorId = $registration->visitor_id;
            abort_if($visitorId !== null && OccupancyPresence::query()
                ->where('subject_type', 'visitor')
                ->where('subject_id', $visitorId)
                ->where('direction', 'entry')
                ->exists(), 409, 'A failed check cannot block a visitor who is already on campus.');

            $registration->update([
                'status' => 'rejected',
                'remarks' => 'Physical ID check failed at the gate.',
                'decision_reason' => $reason,
                'physical_id_failure_reason' => $reason,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
            ]);
            $pass->update([
                'status' => 'cancelled',
                'cancellation_reason' => 'Physical ID check failed at the gate.',
            ]);

            AccessEvent::query()->create([
                'visitor_registration_id' => $registration->id,
                'gate_pass_id' => $pass->id,
                'actor_id' => $actor->id,
                'credential_type' => 'gate_pass',
                'zone' => 'campus',
                'direction' => 'denied',
                'location' => $gate->name,
                'result' => 'denied',
                'anomaly' => mb_substr('physical_id_check_failed: '.$reason, 0, 250),
                'device_id' => $deviceId,
                'scan_uuid' => $scanId,
                'offline_verified' => false,
                'scanned_at' => now(),
            ]);

            GateAlert::query()->create([
                'type' => 'visitor_physical_id_check_failed',
                'priority' => 'high',
                'message' => 'A visitor pass was rejected after a failed physical ID check.',
                'metadata' => [
                    'visitor_registration_id' => $registration->id,
                    'gate_pass_id' => $pass->id,
                    'gate_id' => $gate->id,
                ],
                'created_by' => $actor->id,
            ]);

            $this->audit->logAudit([
                'actorId' => $actor->id,
                'action' => 'visitor.physical_id_check_failed',
                'entity' => GatePass::class,
                'entityId' => $pass->id,
                'ip' => $ip,
                'metadata' => [
                    'registration_id' => $registration->id,
                    'gate_id' => $gate->id,
                    'reason' => $reason,
                ],
            ]);
        });
    }

    private function validFrom(VisitorRegistration $registration): CarbonImmutable
    {
        $visitStart = CarbonImmutable::parse($registration->visit_date->toDateString(), config('app.timezone'))
            ->setTimeFromTimeString(config('visitor_pass.office_open_time'));

        if ($registration->visit_date->toDateString() !== today()->toDateString()) {
            return $visitStart;
        }

        $currentTime = CarbonImmutable::instance(now());

        return $currentTime->greaterThan($visitStart) ? $currentTime : $visitStart;
    }

    private function defaultExpiry(VisitorRegistration $registration, CarbonImmutable $validFrom): CarbonImmutable
    {
        $dayEnd = CarbonImmutable::parse($registration->visit_date->toDateString(), config('app.timezone'))->endOfDay();
        $defaultEnd = $validFrom->addHours((int) config('visitor_pass.default_hours'));

        return $defaultEnd->lessThan($dayEnd) ? $defaultEnd : $dayEnd;
    }
}
