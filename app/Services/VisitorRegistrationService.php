<?php

namespace App\Services;

use App\Models\GateAlert;
use App\Models\Office;
use App\Models\User;
use App\Models\Visitor;
use App\Models\VisitorRegistration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class VisitorRegistrationService
{
    public function __construct(private AuditService $audit) {}

    /**
     * @param  array{
     *     name: string,
     *     contact_number: string,
     *     id_type: string,
     *     id_number: string,
     *     purpose: string,
     *     destination_office_id: int,
     *     visit_date: string,
     *     party_size?: int
     * }  $data
     */
    public function register(array $data, ?string $ip): VisitorRegistration
    {
        return DB::transaction(function () use ($data, $ip): VisitorRegistration {
            $visitor = Visitor::query()
                ->where('id_type', $data['id_type'])
                ->where('id_number', $data['id_number'])
                ->lockForUpdate()
                ->first();

            if ($visitor) {
                $visitor->update([
                    'name' => $data['name'],
                    'contact_number' => $data['contact_number'],
                ]);
            } else {
                $visitor = Visitor::query()->create([
                    'name' => $data['name'],
                    'contact_number' => $data['contact_number'],
                    'id_type' => $data['id_type'],
                    'id_number' => $data['id_number'],
                ]);
            }

            $blacklist = $visitor->blacklists()
                ->where('is_active', true)
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->first();
            $office = Office::query()->findOrFail($data['destination_office_id']);
            $registration = VisitorRegistration::query()->create([
                'tracking_code' => (string) Str::uuid(),
                'visitor_id' => $visitor->id,
                'name' => $data['name'],
                'contact_number' => $data['contact_number'],
                'id_type' => $data['id_type'],
                'id_number' => $data['id_number'],
                'purpose' => $data['purpose'],
                'destination' => $office->name,
                'destination_office_id' => $office->id,
                'visit_date' => $data['visit_date'],
                'party_size' => $data['party_size'] ?? 1,
                'status' => 'pending',
                'blacklist_flagged' => $blacklist !== null,
            ]);

            GateAlert::query()->create([
                'type' => 'visitor_request',
                'priority' => $blacklist ? 'high' : 'normal',
                'message' => $registration->name.' submitted a visitor request for '.$office->name.'.',
                'metadata' => ['visitor_registration_id' => $registration->id, 'destination_office_id' => $office->id],
            ]);

            $this->audit->logAudit([
                'actorId' => null,
                'action' => 'visitor.registered',
                'entity' => VisitorRegistration::class,
                'entityId' => $registration->id,
                'ip' => $ip,
                'metadata' => [
                    'destination_office_id' => $office->id,
                    'visit_date' => $registration->visit_date->toDateString(),
                    'party_size' => $registration->party_size,
                ],
            ]);

            if ($blacklist) {
                GateAlert::query()->create([
                    'type' => 'visitor_blacklist_match',
                    'priority' => 'critical',
                    'message' => 'A visitor registration matched an active blacklist entry. Review before approval.',
                    'metadata' => [
                        'visitor_registration_id' => $registration->id,
                        'visitor_id' => $visitor->id,
                        'blacklist_id' => $blacklist->id,
                    ],
                ]);

                $this->audit->logAudit([
                    'actorId' => null,
                    'action' => 'visitor.blacklist_match',
                    'entity' => VisitorRegistration::class,
                    'entityId' => $registration->id,
                    'ip' => $ip,
                    'metadata' => ['blacklist_id' => $blacklist->id],
                ]);
            }

            return $registration;
        });
    }

    public function escalate(VisitorRegistration $registration, User $host, User $actor, ?string $ip): VisitorRegistration
    {
        return DB::transaction(function () use ($registration, $host, $actor, $ip): VisitorRegistration {
            $registration = VisitorRegistration::query()->lockForUpdate()->findOrFail($registration->id);
            abort_unless($registration->status === 'pending' && $registration->created_at->gte(now()->subHours(2)), 409, 'This request is no longer pending.');
            abort_unless($host->role === 'office' && $host->is_active, 404);

            $registration->update(['host_user_id' => $host->id]);
            $this->audit->logAudit([
                'actorId' => $actor->id,
                'action' => 'visitor.host_escalated',
                'entity' => VisitorRegistration::class,
                'entityId' => $registration->id,
                'ip' => $ip,
                'metadata' => ['host_user_id' => $host->id, 'destination_office_id' => $registration->destination_office_id],
            ]);

            return $registration;
        });
    }

    public function reject(VisitorRegistration $registration, User $actor, string $reason, ?string $ip, bool $hostDecision = false): VisitorRegistration
    {
        return DB::transaction(function () use ($registration, $actor, $reason, $ip, $hostDecision): VisitorRegistration {
            $registration = VisitorRegistration::query()->lockForUpdate()->findOrFail($registration->id);
            abort_unless($registration->status === 'pending' && $registration->created_at->gte(now()->subHours(2)), 409, 'This request is no longer pending.');
            abort_if(! $hostDecision && $actor->role === 'security' && $registration->host_user_id !== null, 409, 'This request is awaiting its assigned office host.');
            abort_if($hostDecision && $registration->host_user_id !== $actor->id, 403);

            $registration->update([
                'status' => 'rejected',
                'remarks' => $reason,
                'decision_reason' => $reason,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
            ]);

            $this->audit->logAudit([
                'actorId' => $actor->id,
                'action' => $hostDecision ? 'visitor.host_rejected' : 'visitor.rejected',
                'entity' => VisitorRegistration::class,
                'entityId' => $registration->id,
                'ip' => $ip,
                'metadata' => ['reason' => $reason],
            ]);

            return $registration;
        });
    }

    public function destinationOfficeIsClosed(Office $office, string $visitDate): bool
    {
        if ($office->status !== 'active') {
            return true;
        }

        if ($visitDate !== today()->toDateString()) {
            return false;
        }

        $localTime = now()->format('H:i');

        return $localTime < config('visitor_pass.office_open_time')
            || $localTime >= config('visitor_pass.office_close_time');
    }

    public function archiveStalePending(): int
    {
        $archivedCount = 0;

        VisitorRegistration::query()
            ->where('status', 'pending')
            ->where('created_at', '<=', now()->subHours(2))
            ->orderBy('id')
            ->chunkById(100, function ($registrations) use (&$archivedCount): void {
                DB::transaction(function () use ($registrations, &$archivedCount): void {
                    foreach ($registrations as $candidate) {
                        $registration = VisitorRegistration::query()->lockForUpdate()->findOrFail($candidate->id);

                        if ($registration->status !== 'pending' || $registration->created_at->gt(now()->subHours(2))) {
                            continue;
                        }

                        $registration->update(['status' => 'archived']);
                        $this->audit->logAudit([
                            'actorId' => null,
                            'action' => 'visitor.registration_archived',
                            'entity' => VisitorRegistration::class,
                            'entityId' => $registration->id,
                            'ip' => null,
                            'metadata' => ['reason' => 'Pending request exceeded the two-hour review window.'],
                        ]);
                        $archivedCount++;
                    }
                });
            });

        return $archivedCount;
    }
}
