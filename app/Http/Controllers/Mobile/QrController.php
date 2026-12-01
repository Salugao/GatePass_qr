<?php

namespace App\Http\Controllers\Mobile;

use App\Enums\EnrollmentStatus;
use App\Http\Controllers\Controller;
use App\Models\GatePass;
use App\Models\User;
use App\Services\AuditService;
use App\Services\CredentialTokenService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QrController extends Controller
{
    public function show(Request $request, CredentialTokenService $tokens): JsonResponse
    {
        $user = $request->user();
        if ($user->role === 'visitor') {
            $visitor = $user->visitor;
            abort_unless($user->is_active && $visitor, 403, 'An active visitor account is required.');
            $graceDays = (int) config('visitor_pass.qr_grace_days');
            $pass = GatePass::query()
                ->with('registration.destinationOffice')
                ->where('status', 'active')
                ->where('expires_at', '>=', now()->subDays($graceDays))
                ->whereHas('registration', fn (Builder $registration) => $registration
                    ->where('visitor_id', $visitor->id)
                    ->whereIn('status', ['approved', 'ongoing_processing', 'on_process', 'done']))
                ->latest('id')
                ->first();
            abort_unless($pass, 409, 'No approved visitor pass is currently available.');

            $tokenExpiry = $pass->expires_at->copy()->addDays($graceDays);
            $qrExpiry = min($tokenExpiry->getTimestamp(), now()->addSeconds(30)->getTimestamp());

            return response()->json([
                'data' => [
                    'token' => $tokens->forGatePass($pass->id, now()->setTimestamp($qrExpiry)),
                    'expires_at' => now()->setTimestamp($qrExpiry)->toIso8601String(),
                    'valid_for_seconds' => max(0, $qrExpiry - now()->getTimestamp()),
                    'visitor' => [
                        'name' => $visitor->name,
                        'user_type' => 'visitor',
                        'pass_status' => $pass->registration->status,
                        'destination' => $pass->registration->destinationOffice?->name ?? $pass->registration->destination,
                    ],
                ],
            ])->header('Cache-Control', 'private, no-store');
        }

        abort_unless(in_array($user->role, ['student', 'faculty', 'staff'], true), 403);
        $user->loadMissing('member');
        abort_unless($user->is_active && $user->member?->enrollment_status === EnrollmentStatus::Active, 403, 'An active campus member record is required.');

        return response()->json([
            'data' => [
                'token' => $tokens->forMobileAccount($user->id),
                'expires_at' => now()->addSeconds(30)->toIso8601String(),
                'valid_for_seconds' => 30,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function validateToken(Request $request, CredentialTokenService $tokens, AuditService $audit): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:4096']]);
        $scanner = $request->user();
        abort_unless(in_array($scanner->role, ['security', 'laboratory', 'office'], true), 403);

        $payload = $tokens->decode($data['token']);
        if (! $payload) {
            $this->auditValidation($audit, $request, 'mobile.qr_validation_failed', null);

            return response()->json(['valid' => false, 'message' => 'QR code is invalid or expired.'], 422);
        }

        if ($payload['type'] === 'member_account') {
            $user = User::query()->with('member')->find($payload['id']);
            if (! $user || ! $user->is_active || ! in_array($user->role, ['student', 'faculty', 'staff'], true)
                || $user->member?->type->value !== $user->role
                || $user->member?->enrollment_status !== EnrollmentStatus::Active || $scanner->role === 'office') {
                $this->auditValidation($audit, $request, 'mobile.qr_validation_failed', 'member_account');

                return response()->json(['valid' => false, 'message' => 'QR code is invalid or not authorized for this scanner.'], 422);
            }

            $this->auditValidation($audit, $request, 'mobile.qr_validation_succeeded', 'member_account');

            return response()->json([
                'valid' => true,
                'credential_type' => 'member_account',
                'person' => [
                    'name' => $user->name,
                    'id_number' => $user->id_number,
                    'user_type' => $user->role,
                    'department' => $user->member->department,
                ],
            ]);
        }

        if ($payload['type'] === 'gate_pass') {
            $pass = GatePass::query()->with('registration.destinationOffice')->find($payload['id']);
            $registration = $pass?->registration;
            $isValid = $pass
                && $pass->status === 'active'
                && $pass->valid_from->isPast()
                && $pass->expires_at->isFuture()
                && in_array($registration?->status, ['approved', 'ongoing_processing', 'on_process', 'done'], true);
            $officeWorkspace = $request->attributes->get('officeWorkspace');
            $destinationMatches = $registration && $officeWorkspace && (
                $registration->destination_office_id
                    ? (int) $registration->destination_office_id === (int) $officeWorkspace->id
                    : mb_strtolower($registration->destination) === mb_strtolower($officeWorkspace->name)
            );
            if ($scanner->role === 'laboratory'
                || ($scanner->role === 'office' && (
                    ! $destinationMatches
                    || ! $pass?->entered_at
                    || $pass->exited_at !== null
                ))) {
                $isValid = false;
            }

            if (! $isValid) {
                $this->auditValidation($audit, $request, 'mobile.qr_validation_failed', 'gate_pass');

                return response()->json(['valid' => false, 'message' => 'Visitor pass is invalid, expired, or outside this workspace.'], 422);
            }

            $this->auditValidation($audit, $request, 'mobile.qr_validation_succeeded', 'gate_pass');

            return response()->json([
                'valid' => true,
                'credential_type' => 'gate_pass',
                'person' => [
                    'name' => $registration->name,
                    'user_type' => 'visitor',
                    'purpose' => $registration->purpose,
                    'destination' => $registration->destinationOffice?->name ?? $registration->destination,
                    'status' => $registration->status,
                    'gate_status' => $pass->exited_at !== null
                        ? 'exited'
                        : ($pass->entered_at !== null ? 'inside' : 'not_entered'),
                    'office_status' => $registration->office_status ?? 'pending',
                ],
            ]);
        }

        $this->auditValidation($audit, $request, 'mobile.qr_validation_failed', $payload['type']);

        return response()->json(['valid' => false, 'message' => 'This QR credential type is no longer accepted.'], 422);
    }

    private function auditValidation(AuditService $audit, Request $request, string $action, ?string $credentialType): void
    {
        $audit->logAudit([
            'actorId' => $request->user()->id,
            'action' => $action,
            'entity' => User::class,
            'entityId' => $request->user()->id,
            'ip' => $request->ip(),
            'metadata' => ['credential_type' => $credentialType],
        ]);
    }
}
