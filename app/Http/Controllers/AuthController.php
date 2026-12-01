<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditService;
use App\Services\LoginAttemptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthController extends Controller
{
    private const INVALID_CREDENTIALS = 'The provided credentials are incorrect.';

    public function create(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('dashboard');
        }

        return view('auth.login');
    }

    public function store(
        Request $request,
        AuditService $auditService,
        LoginAttemptService $loginAttempts,
    ): RedirectResponse|JsonResponse {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $login = mb_strtolower(trim($data['login']));
        $user = User::query()
            ->where('email', $login)
            ->orWhere('id_number', trim($data['login']))
            ->first();

        if (! $user) {
            $auditService->logAudit([
                'actorId' => null,
                'action' => 'auth.login_failed',
                'entity' => User::class,
                'entityId' => null,
                'ip' => $request->ip(),
                'metadata' => null,
            ]);

            return $this->loginFailure($request, self::INVALID_CREDENTIALS, 401);
        }

        if ($user->role === 'security') {
            if ($this->wantsJson($request)) {
                return response()->json([
                    'message' => 'Campus Security accounts must use the guard selection sign-in flow.',
                    'redirect' => route('security.login'),
                ], 403);
            }

            return redirect()->route('security.login')->with('status', 'Choose your guard name to continue signing in.');
        }

        if ($user->role === 'visitor') {
            if ($this->wantsJson($request)) {
                return response()->json(['message' => 'Visitor accounts must sign in through the mobile application.'], 403);
            }

            return $this->loginFailure($request, 'Visitor accounts must sign in through the mobile application.', 403);
        }

        if (! $user->is_active) {
            $auditService->logAudit([
                'actorId' => null,
                'action' => 'auth.disabled_login_attempt',
                'entity' => User::class,
                'entityId' => $user->id,
                'ip' => $request->ip(),
                'metadata' => null,
            ]);

            return $this->loginFailure($request, 'Account Disabled', 403);
        }

        if ($loginAttempts->isLocked($user->id)) {
            $auditService->logAudit([
                'actorId' => null,
                'action' => 'auth.account_lock_rejected',
                'entity' => User::class,
                'entityId' => $user->id,
                'ip' => $request->ip(),
                'metadata' => null,
            ]);

            return $this->loginFailure(
                $request,
                'Account Locked. Try again in '.$loginAttempts->secondsUntilUnlocked($user->id).' seconds.',
                429,
                $loginAttempts->secondsUntilUnlocked($user->id),
            );
        }

        if (! Auth::attempt(['email' => $user->email, 'password' => $data['password']])) {
            $isLocked = $loginAttempts->recordFailure($user->id);

            $auditService->logAudit([
                'actorId' => null,
                'action' => $isLocked ? 'auth.account_locked' : 'auth.login_failed',
                'entity' => User::class,
                'entityId' => $user->id,
                'ip' => $request->ip(),
                'metadata' => $isLocked ? ['lockout_seconds' => 900] : null,
            ]);

            return $this->loginFailure(
                $request,
                $isLocked ? 'Account Locked. Try again in 15 minutes.' : self::INVALID_CREDENTIALS,
                $isLocked ? 429 : 401,
                $isLocked ? 900 : null,
            );
        }

        $loginAttempts->clear($user->id);
        $user->forceFill([
            'failed_attempts' => 0,
            'locked_until' => null,
            'last_login_at' => now(),
        ])->save();
        $request->session()->regenerate();
        $request->session()->put('auth.last_activity_at', now()->timestamp);
        $auditService->logAudit([
            'actorId' => $user->id,
            'action' => 'auth.login_succeeded',
            'entity' => User::class,
            'entityId' => $user->id,
            'ip' => $request->ip(),
            'metadata' => null,
        ]);

        if ($user->must_change_password) {
            if ($this->wantsJson($request)) {
                return response()->json([
                    'data' => $this->userSummary($user),
                    'redirect' => route('password.edit'),
                    'must_change_password' => true,
                ]);
            }

            return redirect()->route('password.edit');
        }

        $redirect = match ($user->role) {
            'student', 'faculty', 'staff' => route('dashboard'),
            'office' => route('office.select'),
            default => route('dashboard'),
        };

        if ($this->wantsJson($request)) {
            return response()->json([
                'data' => $this->userSummary($user),
                'redirect' => $redirect,
                'must_change_password' => false,
            ]);
        }

        return redirect()->to($redirect);
    }

    public function destroy(Request $request, AuditService $auditService): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        $auditService->logAudit([
            'actorId' => $user->id,
            'action' => 'auth.logout',
            'entity' => User::class,
            'entityId' => $user->id,
            'ip' => $request->ip(),
            'metadata' => null,
        ]);
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($this->wantsJson($request)) {
            return response()->json(['message' => 'Logged out.']);
        }

        return redirect()->route('login');
    }

    public function editPassword(): View
    {
        return view('auth.password');
    }

    public function updatePassword(Request $request, AuditService $auditService): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', 'string', 'min:12', 'max:255', 'different:current_password'],
        ]);

        $user = $request->user();
        $user->update(['password' => $data['password'], 'must_change_password' => false]);
        $user->mobileAccessTokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $request->session()->regenerate();
        $auditService->logAudit([
            'actorId' => $user->id,
            'action' => 'auth.password_changed',
            'entity' => User::class,
            'entityId' => $user->id,
            'ip' => $request->ip(),
            'metadata' => null,
        ]);

        if ($this->wantsJson($request)) {
            return response()->json([
                'message' => 'Your password has been updated.',
                'redirect' => route('dashboard'),
            ]);
        }

        return redirect()->route('dashboard')->with('status', 'Your password has been updated.');
    }

    private function loginFailure(
        Request $request,
        string $message,
        int $status,
        ?int $retryAfter = null,
    ): RedirectResponse|JsonResponse {
        if ($this->wantsJson($request)) {
            $headers = $retryAfter === null ? [] : ['Retry-After' => (string) $retryAfter];

            return response()->json([
                'message' => $message,
                'errors' => ['login' => [$message]],
            ], $status, $headers);
        }

        return back()->withErrors(['login' => $message])->onlyInput('login');
    }

    /**
     * @return array{id: int, name: string, role: string, email: string, status: string}
     */
    private function userSummary(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'role' => $user->role,
            'email' => $user->email,
            'status' => $user->status->value,
        ];
    }

    private function wantsJson(Request $request): bool
    {
        return $request->is('api/*') || $request->expectsJson();
    }
}
