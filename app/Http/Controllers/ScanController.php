<?php

namespace App\Http\Controllers;

use App\Enums\EnrollmentStatus;
use App\Enums\GatePassUsage;
use App\Enums\GateTransactionSubjectType;
use App\Models\AccessEvent;
use App\Models\Gate;
use App\Models\GateAlert;
use App\Models\GatePass;
use App\Models\GateTransaction;
use App\Models\Laboratory;
use App\Models\OccupancyPresence;
use App\Models\OccupancyState;
use App\Models\Office;
use App\Models\User;
use App\Models\Visitor;
use App\Services\AuditService;
use App\Services\CredentialTokenService;
use App\Services\GateTransactionService;
use App\Services\LabOfficeAccessService;
use App\Services\VisitorPassService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ScanController extends Controller
{
    public function create(Request $request): View
    {
        $user = $request->user();
        $officeWorkspace = $request->attributes->get('officeWorkspace');

        return view('scanner.index', [
            'gates' => Gate::query()->where('status', 'active')->orderBy('name')->get(['id', 'name', 'code']),
            'laboratories' => $request->user()->role === 'administrator'
                ? Laboratory::query()->where('status', 'active')->orderBy('name')->get(['id', 'name', 'code', 'capacity', 'safety_checklist'])
                : ($request->user()->role === 'laboratory'
                    ? Laboratory::query()->whereKey($request->user()->laboratory_id)->where('status', 'active')->get(['id', 'name', 'code', 'capacity', 'safety_checklist'])
                    : collect()),
            'offices' => $user->role === 'administrator'
                ? Office::query()->where('status', 'active')->orderBy('name')->get(['id', 'name', 'code'])
                : ($officeWorkspace ? collect([$officeWorkspace]) : collect()),
            'safetyChecklist' => config('lab_access.safety_checklist'),
        ]);
    }

    public function store(
        Request $request,
        CredentialTokenService $tokens,
        GateTransactionService $transactions,
        LabOfficeAccessService $labOfficeAccess,
        VisitorPassService $visitorPasses,
        AuditService $audit,
    ): JsonResponse {
        if ($request->routeIs('api.mobile.laboratory.scan')) {
            $laboratory = $request->attributes->get('laboratoryWorkspace');
            abort_unless($laboratory && $request->user()->role === 'laboratory'
                && (int) $laboratory->id === (int) $request->user()->laboratory_id, 403);
            $request->merge(['zone' => 'laboratory', 'laboratoryId' => $laboratory->id, 'location' => $laboratory->name]);
        } elseif ($request->routeIs('api.mobile.office.scan')) {
            $office = $request->attributes->get('officeWorkspace');
            abort_unless($office && $request->user()->role === 'office', 403);
            $request->merge(['zone' => 'office', 'officeId' => $office->id, 'location' => $office->name]);
        }

        $data = $request->validate([
            'token' => ['required', 'string', 'max:4096'],
            'zone' => ['required', 'in:campus,laboratory,office'],
            'location' => ['required', 'string', 'max:120'],
            'deviceId' => ['nullable', 'uuid'],
            'scanId' => ['nullable', 'uuid'],
            'direction' => ['nullable', 'in:entry,exit'],
            'gateId' => ['required_if:zone,campus', 'nullable', 'integer', Rule::exists('gates', 'id')->where('status', 'active')],
            'laboratoryId' => ['required_if:zone,laboratory', 'nullable', 'integer', Rule::exists('laboratories', 'id')->where('status', 'active')],
            'officeId' => ['nullable', 'integer', Rule::exists('offices', 'id')->where('status', 'active')],
            'safety_checklist' => ['nullable', 'array'],
            'safety_checklist.*' => ['string', 'max:80'],
            'after_hours_reason' => ['nullable', 'string', 'max:1000'],
            'supervisor_email' => ['nullable', 'email', 'max:255'],
            'supervisor_password' => ['nullable', 'string', 'max:255'],
            'override_reason' => ['nullable', 'string', 'min:8', 'max:1000'],
            'manual_override' => ['nullable', 'boolean'],
            'physical_id_check' => ['nullable', 'in:passed,failed'],
            'physical_id_failure_reason' => ['required_if:physical_id_check,failed', 'nullable', 'string', 'min:8', 'max:1000'],
        ]);
        $data['scanId'] ??= (string) Str::uuid();

        if ($request->routeIs('api.mobile.*.scan') && (! $request->filled('scanId') || ! $request->filled('deviceId'))) {
            throw ValidationException::withMessages(['scanId' => 'A device ID and scan ID are required so the mobile client can safely retry this request.']);
        }

        abort_unless($this->canScanZone($request->user(), $data['zone']), 403);

        if ($request->routeIs('api.mobile.security.scan')) {
            abort_unless($data['zone'] === 'campus', 403);
            $data['location'] = Gate::query()->where('status', 'active')->findOrFail($data['gateId'])->name;
        }

        if ($request->user()->role === 'laboratory') {
            abort_unless($data['zone'] === 'laboratory' && (int) $data['laboratoryId'] === (int) $request->user()->laboratory_id, 403);
        }

        if ($request->user()->role === 'office') {
            $office = $request->attributes->get('officeWorkspace');
            abort_unless($office && $data['zone'] === 'office', 403);
            $data['officeId'] = $office->id;
            $data['location'] = $office->name;
        }

        $existingScan = AccessEvent::query()
            ->with(['user', 'visitorRegistration'])
            ->where('scan_uuid', $data['scanId'])
            ->first();
        if ($existingScan) {
            abort_unless($existingScan->actor_id === $request->user()->id, 409, 'This scan ID has already been used.');
            $wasAllowed = $existingScan->result === 'allowed';

            return response()->json([
                'allowed' => $wasAllowed,
                'message' => 'Transaction already recorded.',
                'person' => $existingScan->user?->name ?? $existingScan->visitorRegistration?->name,
                'id_number' => $existingScan->user?->id_number,
                'direction' => $existingScan->direction,
                'occupancy' => (int) OccupancyState::query()->value('current_count'),
                'anomaly' => $existingScan->anomaly,
                'duplicate' => true,
            ], $wasAllowed ? 200 : 422);
        }

        $payload = $tokens->decode($data['token']);

        if (! $payload) {
            $this->recordDenied($request, $data, 'invalid_or_expired_token');

            return response()->json(['allowed' => false, 'message' => 'Invalid, expired, or already scanned QR code.'], 422);
        }

        if ($payload['type'] === 'gate_pass'
            && $data['zone'] === 'campus'
            && $this->requiresPhysicalIdCheck((int) $payload['id'])
            && ! isset($data['physical_id_check'])) {
            return response()->json([
                'allowed' => false,
                'requiresPhysicalIdCheck' => true,
                'message' => 'Confirm the visitor’s physical ID before allowing entry.',
            ], 428);
        }

        if (! Cache::add('scan-nonce:'.$payload['nonce'], true, 45)) {
            $this->recordDenied($request, $data, 'replayed_token');

            return response()->json(['allowed' => false, 'message' => 'Invalid, expired, or already scanned QR code.'], 422);
        }

        return DB::transaction(function () use ($request, $data, $payload, $transactions, $labOfficeAccess, $visitorPasses, $audit): JsonResponse {
            $gate = $data['zone'] === 'campus'
                ? Gate::query()->where('status', 'active')->find($data['gateId'])
                : null;

            if ($payload['type'] === 'digital_id') {
                $this->recordDenied($request, $data, 'digital_id_removed', credentialType: 'digital_id');

                return response()->json(['allowed' => false, 'message' => 'Digital ID QR codes are no longer accepted. Scan a visitor pass.'], 422);
            }

            if ($payload['type'] === 'gate_pass') {
                return $this->scanGatePass($request, $data, $payload, $transactions, $labOfficeAccess, $visitorPasses, $audit, $gate);
            }

            if ($payload['type'] === 'member_account') {
                return $this->scanMobileMemberAccount($request, $data, $payload, $transactions, $labOfficeAccess, $gate);
            }

            $this->recordDenied($request, $data, 'unknown_credential_type');

            return response()->json(['allowed' => false, 'message' => 'Unrecognized credential.'], 422);
        });
    }

    /**
     * @param  array{zone: string, location: string, scanId: string}  $data
     * @param  array{type: string, id: int, expires: int, nonce: string}  $payload
     */
    private function scanMobileMemberAccount(
        Request $request,
        array $data,
        array $payload,
        GateTransactionService $transactions,
        LabOfficeAccessService $labOfficeAccess,
        ?Gate $gate,
    ): JsonResponse {
        $user = User::query()->with('member.blacklists')->lockForUpdate()->find($payload['id']);
        $member = $user?->member;

        if (! $user || ! $member || ! $user->is_active || ! in_array($user->role, ['student', 'faculty', 'staff'], true)
            || $member->type->value !== $user->role || $member->enrollment_status !== EnrollmentStatus::Active) {
            $this->recordEvent($request, $data, 'member_account', 'denied', 'denied', $user, anomaly: 'inactive_or_unlinked_member');

            return response()->json(['allowed' => false, 'message' => 'Access denied: inactive or unlinked campus account.'], 422);
        }

        $isCampusSecurityScan = $request->user()->role === 'security' && $data['zone'] === 'campus' && $gate;
        $isWorkspaceScan = in_array($request->user()->role, ['laboratory', 'office'], true)
            && $data['zone'] === $request->user()->role;

        if (! $isCampusSecurityScan && ! $isWorkspaceScan) {
            $this->recordEvent($request, $data, 'member_account', 'denied', 'denied', $user, anomaly: 'member_credential_not_allowed_in_zone');

            return response()->json(['allowed' => false, 'message' => 'This member QR is not authorized for the selected scanner.'], 422);
        }

        if ($this->isBlacklisted($member->blacklists)) {
            $transactions->alertBlacklistedAttempt(
                $request->user(),
                GateTransactionSubjectType::Member,
                $member->id,
                $gate,
                $request->ip(),
            );
            $this->recordEvent($request, $data, 'member_account', 'denied', 'denied', $user, anomaly: 'blacklisted');

            return response()->json([
                'allowed' => false,
                'message' => 'HIGH PRIORITY: Blacklisted individual. Deny access and notify the supervisor.',
                'highPriorityAlert' => true,
                'reason' => 'blacklisted',
            ], 422);
        }

        if ($request->user()->role === 'laboratory' && $data['zone'] === 'laboratory') {
            $laboratory = $request->attributes->get('laboratoryWorkspace');
            abort_unless($laboratory && (int) $laboratory->id === (int) $data['laboratoryId'], 403);
            $result = $labOfficeAccess->scanLaboratory(
                $request->user(),
                $user,
                $member,
                null,
                $laboratory,
                $data['safety_checklist'] ?? [],
                $data['deviceId'],
                $data['scanId'],
                $request->ip(),
            );

            return response()->json($result['data'], $result['status']);
        }

        if ($request->user()->role === 'office' && $data['zone'] === 'office') {
            $office = $request->attributes->get('officeWorkspace');
            abort_unless($office && (int) $office->id === (int) $data['officeId'], 403);
            $result = $labOfficeAccess->scanOfficeMember(
                $request->user(),
                $user,
                $member,
                null,
                $office,
                $data,
                $data['deviceId'],
                $data['scanId'],
                $request->ip(),
            );

            return response()->json($result['data'], $result['status']);
        }

        $transaction = $transactions->record(
            $request->user(),
            $gate,
            GateTransactionSubjectType::Member,
            $member->id,
            $data['scanId'],
            requestedDirection: $data['direction'] ?? null,
            supervisor: [
                'email' => $data['supervisor_email'] ?? null,
                'password' => $data['supervisor_password'] ?? null,
                'reason' => $data['override_reason'] ?? null,
            ],
            ip: $request->ip(),
        );

        $this->recordEvent(
            $request,
            [...$data, 'location' => $gate->name],
            'member_account',
            $transaction['direction'] ?? 'denied',
            $transaction['allowed'] ? 'allowed' : 'denied',
            $user,
            anomaly: $transaction['anomaly'] ?? $transaction['reason'],
        );

        if (! $transaction['allowed']) {
            return response()->json([
                'allowed' => false,
                'message' => $transaction['message'],
                'person' => $user->name,
                'reason' => $transaction['reason'],
            ], 422);
        }

        return response()->json([
            'allowed' => true,
            'message' => $transaction['message'],
            'person' => $user->name,
            'id_number' => $user->id_number,
            'user_type' => $user->role,
            'direction' => $transaction['direction'],
            'occupancy' => $transaction['occupancy'],
            'anomaly' => $transaction['anomaly'],
            'capacityAlert' => $transaction['capacityAlert'],
        ]);
    }

    private function requiresPhysicalIdCheck(int $passId): bool
    {
        $pass = GatePass::query()->with('registration')->find($passId);

        if (! $pass || $pass->status !== 'active' || $pass->registration?->status !== 'approved') {
            return false;
        }

        $visitorId = $pass->registration->visitor_id;

        return $visitorId === null || ! OccupancyPresence::query()
            ->where('subject_type', GateTransactionSubjectType::Visitor->value)
            ->where('subject_id', $visitorId)
            ->where('direction', 'entry')
            ->exists();
    }

    /** @param array{zone: string, location: string} $data
     * @param  array{type: string, id: int, expires: int, nonce: string}  $payload
     */
    private function scanGatePass(
        Request $request,
        array $data,
        array $payload,
        GateTransactionService $transactions,
        LabOfficeAccessService $labOfficeAccess,
        VisitorPassService $visitorPasses,
        AuditService $audit,
        ?Gate $gate,
    ): JsonResponse {
        $pass = GatePass::query()->with('registration.visitor.blacklists')->lockForUpdate()->find($payload['id']);
        $registration = $pass?->registration;

        if (! $pass || ! $registration || ! in_array($registration->status, ['approved', 'ongoing_processing', 'on_process', 'done'], true)) {
            $this->recordDenied($request, $data, 'inactive_pass', null, $registration?->id, $pass?->id);

            return response()->json(['allowed' => false, 'message' => 'This visitor pass is inactive.'], 422);
        }

        if ($pass->status === 'consumed') {
            $this->recordDenied($request, $data, 'pass_already_consumed', null, $registration->id, $pass->id);

            return response()->json([
                'allowed' => false,
                'message' => 'This single-use pass has already completed its entry and exit.',
                'reason' => 'pass_already_consumed',
            ], 422);
        }

        if ($pass->status !== 'active') {
            $this->recordDenied($request, $data, 'inactive_pass', null, $registration->id, $pass->id);

            return response()->json(['allowed' => false, 'message' => 'This visitor pass is inactive or cancelled.'], 422);
        }

        $visitor = $registration->visitor;
        if (! $visitor) {
            $visitor = Visitor::query()->create([
                'name' => $registration->name,
                'contact_number' => $registration->contact_number,
                'id_type' => $registration->id_type,
                'id_number' => $registration->id_number,
            ]);
            $registration->update(['visitor_id' => $visitor->id]);
        }

        if ($this->isBlacklisted($visitor->blacklists)) {
            $transactions->alertBlacklistedAttempt(
                $request->user(),
                GateTransactionSubjectType::Visitor,
                $visitor->id,
                $gate,
                $request->ip(),
            );
            $this->recordDenied($request, $data, 'blacklisted_visitor', null, $registration->id, $pass->id);

            return response()->json([
                'allowed' => false,
                'message' => 'HIGH PRIORITY: Blacklisted visitor. Deny access and notify the supervisor.',
                'highPriorityAlert' => true,
            ], 422);
        }

        if ($data['zone'] === 'laboratory') {
            $this->recordDenied($request, $data, 'visitor_pass_restricted_from_laboratories', null, $registration->id, $pass->id);

            return response()->json(['allowed' => false, 'message' => 'Visitor passes do not grant laboratory access.'], 422);
        }

        if ($data['zone'] === 'office') {
            if (! $pass->entered_at || $pass->exited_at) {
                $this->recordDenied($request, $data, 'visitor_not_checked_in', null, $registration->id, $pass->id);

                return response()->json(['allowed' => false, 'message' => 'Visitor must be checked in at campus before office access.'], 422);
            }

            $office = isset($data['officeId'])
                ? Office::query()->where('status', 'active')->find($data['officeId'])
                : Office::query()->where('status', 'active')->whereRaw('LOWER(name) = ?', [mb_strtolower($data['location'])])->first();

            if (! $office) {
                $this->recordDenied($request, $data, 'invalid_office', null, $registration->id, $pass->id);

                return response()->json(['allowed' => false, 'message' => 'Select an active office.'], 422);
            }

            $result = $labOfficeAccess->scanOfficeVisitor(
                $request->user(),
                $office,
                $registration,
                $pass,
                $data['deviceId'] ?? '',
                $data['scanId'] ?? (string) Str::uuid(),
                $request->ip(),
            );

            return response()->json($result['data'], $result['status']);
        }

        if ($data['zone'] !== 'campus' || ! $gate) {
            $this->recordDenied($request, $data, 'invalid_gate', null, $registration->id, $pass->id);

            return response()->json(['allowed' => false, 'message' => 'Select an active campus gate.'], 422);
        }

        $physicalIdCheckRequired = $this->requiresPhysicalIdCheck($pass->id);

        if ($physicalIdCheckRequired && ! isset($data['physical_id_check'])) {
            return response()->json([
                'allowed' => false,
                'requiresPhysicalIdCheck' => true,
                'message' => 'Confirm the visitor’s physical ID before allowing entry.',
            ], 428);
        }

        if ($physicalIdCheckRequired && $data['physical_id_check'] === 'failed') {
            $visitorPasses->rejectForPhysicalIdFailure(
                $pass,
                $request->user(),
                $gate,
                $data['physical_id_failure_reason'],
                $request->ip(),
                $data['deviceId'] ?? null,
                $data['scanId'] ?? null,
            );

            return response()->json([
                'allowed' => false,
                'message' => 'Access denied: the physical ID check failed. The pass was cancelled and the registration rejected.',
                'reason' => 'physical_id_check_failed',
            ], 422);
        }

        $mayCompleteCampusExit = $pass->entered_at !== null && $pass->exited_at === null;
        if ($mayCompleteCampusExit && $registration->office_status !== 'done') {
            $this->recordDenied($request, $data, 'office_transaction_not_complete', null, $registration->id, $pass->id);

            return response()->json([
                'allowed' => false,
                'message' => 'The designated office must mark the visitor transaction DONE before campus exit.',
                'person' => $registration->name,
                'reason' => 'office_transaction_not_complete',
            ], 409);
        }
        $expired = ! $mayCompleteCampusExit && ($pass->valid_from->isFuture() || $pass->expires_at->isPast());
        $wrongGate = ($pass->allowed_gate_id && (int) $pass->allowed_gate_id !== $gate->id)
            || ($pass->allowed_gate && ! in_array(mb_strtolower($pass->allowed_gate), [
                mb_strtolower($gate->name),
                mb_strtolower($gate->code),
            ], true));
        $overrideReason = trim((string) ($data['override_reason'] ?? ''));
        $supervisor = [
            'email' => $data['supervisor_email'] ?? null,
            'password' => $data['supervisor_password'] ?? null,
            'reason' => $overrideReason,
        ];
        $supervisorUser = null;
        $manualOverride = $expired || $wrongGate;

        if ($manualOverride) {
            $supervisorUser = ($data['manual_override'] ?? false) && mb_strlen($overrideReason) >= 8
                ? $transactions->validSupervisor($request->user(), $supervisor)
                : null;

            if (! $supervisorUser) {
                $reason = $expired ? 'expired_pass' : 'wrong_gate';
                $this->recordDenied($request, $data, $reason, null, $registration->id, $pass->id);

                return response()->json([
                    'allowed' => false,
                    'message' => $expired
                        ? 'Pass is outside its validity window. A supervisor must confirm a manual override.'
                        : 'This pass is restricted to '.$pass->allowed_gate.'. A supervisor must confirm a manual override.',
                    'person' => $registration->name,
                    'reason' => $reason,
                ], 422);
            }
        }

        $scanUuid = $data['scanId'] ?? (string) Str::uuid();
        $transaction = $transactions->record(
            $request->user(),
            $gate,
            GateTransactionSubjectType::Visitor,
            $visitor->id,
            $scanUuid,
            requestedDirection: $data['direction'] ?? null,
            flags: $manualOverride ? [
                'manual_override' => true,
                'manual_override_reason' => $overrideReason,
                'supervisor_id' => $supervisorUser->id,
            ] : [],
            supervisor: $supervisor,
            ip: $request->ip(),
            occupancyUnits: $pass->group_size,
        );

        $this->recordEvent(
            $request,
            [...$data, 'location' => $gate->name],
            'gate_pass',
            $transaction['direction'] ?? 'denied',
            $transaction['allowed'] ? 'allowed' : 'denied',
            null,
            $registration->id,
            $pass->id,
            $transaction['anomaly'] ?? $transaction['reason'],
        );

        if (! $transaction['allowed']) {
            return response()->json([
                'allowed' => false,
                'message' => $transaction['message'],
                'person' => $registration->name,
                'reason' => $transaction['reason'],
            ], 422);
        }

        if ($manualOverride) {
            $audit->logAudit([
                'actorId' => $request->user()->id,
                'action' => 'visitor.pass_manual_override',
                'entity' => GatePass::class,
                'entityId' => $pass->id,
                'ip' => $request->ip(),
                'metadata' => [
                    'gate_id' => $gate->id,
                    'supervisor_id' => $supervisorUser->id,
                    'reason' => $overrideReason,
                    'transaction_id' => GateTransaction::query()->where('scan_uuid', $scanUuid)->value('id'),
                    'override_reasons' => array_values(array_filter([
                        $expired ? 'expired_pass' : null,
                        $wrongGate ? 'wrong_gate' : null,
                    ])),
                ],
            ]);
        }

        if ($transaction['direction'] === 'entry') {
            $pass->update(['entered_at' => now(), 'exited_at' => null]);
            $registration->update(['status' => 'ongoing_processing', 'gate_status' => 'inside']);
        } elseif ($pass->usage === GatePassUsage::Single) {
            $pass->update(['exited_at' => now(), 'status' => 'consumed']);
            $registration->update(['status' => 'completed', 'gate_status' => 'exited']);
        } else {
            $pass->update(['exited_at' => now()]);
            $registration->update(['status' => 'completed', 'gate_status' => 'exited']);
        }

        if ($transaction['direction'] === 'exit') {
            GateAlert::query()->create([
                'type' => 'visitor_exit_confirmed',
                'priority' => 'normal',
                'message' => $registration->name.' exited campus. Confirmed by '.$request->user()->name.'.',
                'metadata' => ['visitor_registration_id' => $registration->id, 'gate_id' => $gate->id],
                'created_by' => $request->user()->id,
            ]);
        }

        return response()->json([
            'allowed' => true,
            'message' => $transaction['message'],
            'person' => $registration->name,
            'direction' => $transaction['direction'],
            'occupancy' => $transaction['occupancy'],
            'anomaly' => $transaction['anomaly'],
            'capacityAlert' => $transaction['capacityAlert'],
        ]);
    }

    private function canScanZone(User $user, string $zone): bool
    {
        return $user->role === 'administrator'
            || ($zone === 'campus' && $user->role === 'security')
            || ($zone === 'laboratory' && $user->role === 'laboratory')
            || ($zone === 'office' && $user->role === 'office');
    }

    private function nextVisitorDirection(int $registrationId, string $zone): string
    {
        $lastDirection = AccessEvent::query()
            ->where('visitor_registration_id', $registrationId)
            ->where('zone', $zone)
            ->where('result', 'allowed')
            ->latest('scanned_at')
            ->value('direction');

        return $lastDirection === 'entry' ? 'exit' : 'entry';
    }

    /** @param array{zone: string, location: string} $data */
    private function recordEvent(Request $request, array $data, string $type, string $direction, string $result, ?User $user = null, ?int $registrationId = null, ?int $passId = null, ?string $anomaly = null): void
    {
        AccessEvent::create([
            'user_id' => $user?->id,
            'visitor_registration_id' => $registrationId,
            'gate_pass_id' => $passId,
            'actor_id' => $request->user()->id,
            'credential_type' => $type,
            'zone' => $data['zone'],
            'direction' => $direction,
            'location' => $data['location'],
            'result' => $result,
            'anomaly' => $anomaly,
            'device_id' => $request->input('deviceId'),
            'scan_uuid' => $request->input('scanId'),
            'offline_verified' => false,
            'scanned_at' => now(),
        ]);
    }

    /** @param array{zone: string, location: string} $data */
    private function recordDenied(
        Request $request,
        array $data,
        string $reason,
        ?User $user = null,
        ?int $registrationId = null,
        ?int $passId = null,
        string $credentialType = 'unknown',
    ): void {
        $this->recordEvent($request, $data, $passId ? 'gate_pass' : $credentialType, 'denied', 'denied', $user, $registrationId, $passId, $reason);
    }

    private function isBlacklisted(Collection $blacklists): bool
    {
        return $blacklists->contains(
            fn ($blacklist): bool => $blacklist->is_active
                && (! $blacklist->expires_at || $blacklist->expires_at->isFuture()),
        );
    }
}
