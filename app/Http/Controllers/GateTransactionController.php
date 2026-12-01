<?php

namespace App\Http\Controllers;

use App\Enums\EnrollmentStatus;
use App\Enums\GateTransactionSubjectType;
use App\Models\AccessEvent;
use App\Models\Blacklist;
use App\Models\DigitalId;
use App\Models\Gate;
use App\Models\Member;
use App\Models\OccupancyState;
use App\Services\AuditService;
use App\Services\GateTransactionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class GateTransactionController extends Controller
{
    public function manual(Request $request, GateTransactionService $transactions, AuditService $audit): JsonResponse
    {
        $data = $request->validate([
            'institutionalId' => ['required', 'string', 'max:100'],
            'gateId' => ['required', 'integer', Rule::exists('gates', 'id')->where('status', 'active')],
            'deviceId' => ['required', 'uuid'],
            'scanId' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:8', 'max:500'],
            'supervisor_email' => ['nullable', 'email', 'max:255'],
            'supervisor_password' => ['nullable', 'string', 'max:255'],
            'override_reason' => ['nullable', 'string', 'min:8', 'max:1000'],
        ]);
        $gate = Gate::query()->where('status', 'active')->findOrFail($data['gateId']);

        $member = Member::query()
            ->with(['user', 'digitalIds'])
            ->where('institutional_id', $data['institutionalId'])
            ->first();

        if (! $member
            || $member->enrollment_status !== EnrollmentStatus::Active
            || ($member->user && ! $member->user->is_active)) {
            DB::transaction(function () use ($request, $data, $gate, $audit): void {
                AccessEvent::query()->create([
                    'actor_id' => $request->user()->id,
                    'credential_type' => 'manual_id',
                    'zone' => 'campus',
                    'direction' => 'denied',
                    'location' => $gate->name,
                    'result' => 'denied',
                    'anomaly' => 'manual_identifier_not_found_or_inactive',
                    'device_id' => $data['deviceId'],
                    'scan_uuid' => $data['scanId'],
                    'offline_verified' => false,
                    'scanned_at' => now(),
                ]);
                $audit->logAudit([
                    'actorId' => $request->user()->id,
                    'action' => 'gate.manual_scan_denied',
                    'entity' => Member::class,
                    'entityId' => null,
                    'ip' => $request->ip(),
                    'metadata' => ['gate_id' => $gate->id, 'reason' => 'manual_identifier_not_found_or_inactive'],
                ]);
            });

            return response()->json([
                'result' => 'denied',
                'message' => 'Institutional ID was not found or is inactive.',
            ], 422);
        }

        $blacklisted = Blacklist::query()
            ->where('member_id', $member->id)
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->exists();
        $digitalId = $member->digitalIds->first(fn (DigitalId $id): bool => $id->status === 'active');
        $scanResult = null;

        DB::transaction(function () use ($request, $data, $member, $gate, $transactions, $audit, $blacklisted, $digitalId, &$scanResult): void {
            if ($blacklisted) {
                $transactions->alertBlacklistedAttempt(
                    $request->user(),
                    GateTransactionSubjectType::Member,
                    $member->id,
                    $gate,
                    $request->ip(),
                );
                $scanResult = [
                    'allowed' => false,
                    'direction' => null,
                    'occupancy' => (int) OccupancyState::query()->whereKey(1)->value('current_count'),
                    'reason' => 'blacklisted',
                    'message' => 'HIGH PRIORITY: Blacklisted individual. Deny access and notify the supervisor.',
                    'anomaly' => 'blacklisted',
                    'capacityAlert' => false,
                    'highPriorityAlert' => true,
                ];
            } else {
                $scanResult = $transactions->record(
                    $request->user(),
                    $gate,
                    GateTransactionSubjectType::Member,
                    $member->id,
                    $data['scanId'],
                    flags: ['manual' => true, 'manual_reason' => trim($data['reason'])],
                    supervisor: [
                        'email' => $data['supervisor_email'] ?? null,
                        'password' => $data['supervisor_password'] ?? null,
                        'reason' => $data['override_reason'] ?? null,
                    ],
                    ip: $request->ip(),
                );
            }

            AccessEvent::query()->create([
                'user_id' => $member->user?->id,
                'digital_id_id' => $digitalId?->id,
                'actor_id' => $request->user()->id,
                'credential_type' => 'manual_id',
                'zone' => 'campus',
                'direction' => $scanResult['direction'] ?? 'denied',
                'location' => $gate->name,
                'result' => $scanResult['allowed'] ? 'allowed' : 'denied',
                'anomaly' => $scanResult['anomaly'] ?? $scanResult['reason'] ?? 'manual_entry',
                'device_id' => $data['deviceId'],
                'scan_uuid' => $data['scanId'],
                'offline_verified' => false,
                'scanned_at' => now(),
            ]);

            $audit->logAudit([
                'actorId' => $request->user()->id,
                'action' => 'gate.manual_scan',
                'entity' => Member::class,
                'entityId' => $member->id,
                'ip' => $request->ip(),
                'metadata' => [
                    'gate_id' => $gate->id,
                    'reason' => trim($data['reason']),
                    'allowed' => $scanResult['allowed'],
                    'direction' => $scanResult['direction'],
                ],
            ]);
        });

        $response = [
            'result' => $scanResult['allowed'] ? 'verified' : 'denied',
            'message' => $scanResult['message'],
            'memberName' => $member->name,
            'photoUrl' => $member->photo_url && Storage::disk('local')->exists($member->photo_url)
                ? route('institutional-members.photo', $member)
                : null,
            'memberType' => $member->type->value,
            'direction' => $scanResult['direction'],
            'occupancy' => $scanResult['occupancy'],
            'anomaly' => $scanResult['anomaly'],
            'capacityAlert' => $scanResult['capacityAlert'],
            'highPriorityAlert' => $scanResult['highPriorityAlert'],
            'manual' => true,
        ];

        return response()->json($response, $scanResult['allowed'] ? 200 : 422);
    }
}
