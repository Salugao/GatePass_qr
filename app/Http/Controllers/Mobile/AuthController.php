<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Laboratory;
use App\Models\MobileAccessToken;
use App\Models\Office;
use App\Models\User;
use App\Services\AuditService;
use App\Services\LoginAttemptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function workspaces(): JsonResponse
    {
        return response()->json([
            'laboratories' => Laboratory::query()
                ->where('status', 'active')
                ->orderBy('name')
                ->get(['id', 'code', 'name']),
            'offices' => Office::query()
                ->where('status', 'active')
                ->whereIn('code', array_keys(config('office_access.offices', [])))
                ->orderBy('name')
                ->get(['id', 'code', 'name']),
        ])->header('Cache-Control', 'public, max-age=300');
    }

    public function login(Request $request, AuditService $audit, LoginAttemptService $loginAttempts): JsonResponse
    {
        $data = $request->validate([
            'login' => ['nullable', 'required_without:laboratory_id', 'string', 'max:255'],
            'laboratory_id' => ['nullable', 'required_without:login', 'integer'],
            'password' => ['required', 'string', 'max:255'],
            'office_id' => ['nullable', 'integer'],
            'office_password' => ['nullable', 'required_with:office_id', 'string', 'max:255'],
        ]);

        if (isset($data['laboratory_id']) && (isset($data['login']) || isset($data['office_id']) || isset($data['office_password']))) {
            throw ValidationException::withMessages(['login' => 'Use either a laboratory account or a personal account login.']);
        }

        $laboratory = null;
        $office = null;
        if (isset($data['laboratory_id'])) {
            $laboratory = Laboratory::query()->where('status', 'active')->find($data['laboratory_id']);
            $user = $laboratory?->account;
            $credentialsAreValid = $user?->role === 'laboratory'
                && $user->is_active
                && is_string($laboratory->password_hash)
                && Hash::check($data['password'], $laboratory->password_hash);
        } else {
            $login = trim($data['login']);
            $user = User::query()
                ->where('email', mb_strtolower($login))
                ->orWhere('id_number', $login)
                ->first();
            $credentialsAreValid = $user && Hash::check($data['password'], $user->password);

            if ($user?->role === 'office') {
                $office = isset($data['office_id'])
                    ? Office::query()->where('status', 'active')->whereIn('code', array_keys(config('office_access.offices', [])))->find($data['office_id'])
                    : null;
                $credentialsAreValid = $credentialsAreValid
                    && $office
                    && is_string($office->password_hash)
                    && Hash::check($data['office_password'] ?? '', $office->password_hash);
            } elseif (isset($data['office_id'])) {
                $credentialsAreValid = false;
            }
        }

        if (! $user) {
            throw ValidationException::withMessages(['login' => 'The provided credentials are incorrect.']);
        }

        if (! $user->is_active) {
            $audit->logAudit([
                'actorId' => null,
                'action' => 'auth.disabled_login_attempt',
                'entity' => User::class,
                'entityId' => $user->id,
                'ip' => $request->ip(),
                'metadata' => ['client' => 'mobile'],
            ]);

            return response()->json(['message' => 'Account Disabled.'], 403);
        }

        if ($loginAttempts->isLocked($user->id)) {
            $retryAfter = $loginAttempts->secondsUntilUnlocked($user->id);

            return response()->json([
                'message' => 'Account Locked. Try again in '.$retryAfter.' seconds.',
            ], 429, ['Retry-After' => (string) $retryAfter]);
        }

        if (! $credentialsAreValid || ! in_array($user->role, ['administrator', 'student', 'faculty', 'staff', 'visitor', 'security', 'laboratory', 'office'], true)) {
            $locked = $loginAttempts->recordFailure($user->id);
            $audit->logAudit([
                'actorId' => null,
                'action' => $locked ? 'auth.account_locked' : 'auth.login_failed',
                'entity' => User::class,
                'entityId' => $user->id,
                'ip' => $request->ip(),
                'metadata' => ['client' => 'mobile'],
            ]);

            return response()->json([
                'message' => $locked ? 'Account Locked. Try again in 15 minutes.' : 'The provided credentials are incorrect.',
            ], $locked ? 429 : 401);
        }

        $loginAttempts->clear($user->id);
        $secret = Str::random(64);
        $token = MobileAccessToken::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $secret),
            'laboratory_id' => $laboratory?->id,
            'office_id' => $office?->id,
            'expires_at' => now()->addDays(30),
        ]);
        $user->forceFill(['last_login_at' => now(), 'failed_attempts' => 0, 'locked_until' => null])->save();
        $audit->logAudit([
            'actorId' => $user->id,
            'action' => 'auth.mobile_login_succeeded',
            'entity' => User::class,
            'entityId' => $user->id,
            'ip' => $request->ip(),
            'metadata' => ['role' => $user->role, 'laboratory_id' => $laboratory?->id, 'office_id' => $office?->id],
        ]);

        return response()->json([
            'data' => $this->userSummary($user, $laboratory, $office),
            'token_type' => 'Bearer',
            'access_token' => $token->id.'|'.$secret,
            'expires_at' => $token->expires_at->toIso8601String(),
        ], 201);
    }

    public function user(Request $request): JsonResponse
    {
        /** @var MobileAccessToken $token */
        $token = $request->attributes->get('mobileAccessToken');

        return response()->json(['data' => $this->userSummary($request->user(), $token->laboratory, $token->office)]);
    }

    public function logout(Request $request, AuditService $audit): JsonResponse
    {
        /** @var MobileAccessToken $token */
        $token = $request->attributes->get('mobileAccessToken');
        $token->forceFill(['revoked_at' => now()])->save();
        $audit->logAudit([
            'actorId' => $request->user()->id,
            'action' => 'auth.mobile_logout',
            'entity' => User::class,
            'entityId' => $request->user()->id,
            'ip' => $request->ip(),
            'metadata' => null,
        ]);

        return response()->json(['message' => 'Logged out.']);
    }

    public function updatePassword(Request $request, AuditService $audit): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'password' => ['required', 'confirmed', 'string', 'min:12', 'max:255', 'different:current_password'],
        ]);
        $user = $request->user();

        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
        }

        $user->forceFill(['password' => $data['password'], 'must_change_password' => false])->save();
        $user->mobileAccessTokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $audit->logAudit([
            'actorId' => $user->id,
            'action' => 'auth.mobile_password_changed',
            'entity' => User::class,
            'entityId' => $user->id,
            'ip' => $request->ip(),
            'metadata' => null,
        ]);

        return response()->json(['message' => 'Password updated. Sign in again with the new password.', 'relogin_required' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function userSummary(User $user, ?Laboratory $laboratory, ?Office $office): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'id_number' => $user->id_number,
            'role' => $user->role,
            'status' => $user->status->value,
            'must_change_password' => $user->must_change_password,
            'workspace' => $laboratory ? [
                'type' => 'laboratory', 'id' => $laboratory->id, 'code' => $laboratory->code, 'name' => $laboratory->name,
            ] : ($office ? [
                'type' => 'office', 'id' => $office->id, 'code' => $office->code, 'name' => $office->name,
            ] : null),
        ];
    }
}
