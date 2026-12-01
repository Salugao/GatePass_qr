<?php

namespace App\Http\Middleware;

use App\Services\AuditService;
use App\Services\SessionTimeout;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforcePasswordChange
{
    public function __construct(
        private AuditService $auditService,
        private SessionTimeout $sessionTimeout,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user) {
            $lastActivity = (int) $request->session()->get('auth.last_activity_at', now()->timestamp);

            if ($this->sessionTimeout->hasExpired($lastActivity, now()->timestamp)) {
                $this->auditService->logAudit([
                    'actorId' => $user->id,
                    'action' => 'auth.session_expired',
                    'entity' => $user::class,
                    'entityId' => $user->id,
                    'ip' => $request->ip(),
                    'metadata' => null,
                ]);
                auth()->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                if ($request->is('api/*') || $request->expectsJson()) {
                    return response()->json(['message' => 'Your session expired after 30 minutes of inactivity.'], 401);
                }

                return redirect()->route('login')->withErrors([
                    'login' => 'Your session expired after 30 minutes of inactivity.',
                ]);
            }

            $request->session()->put('auth.last_activity_at', now()->timestamp);
        }

        if ($user?->must_change_password && ! $request->routeIs('password.*', 'api.password.update', 'logout', 'api.logout', 'local-assets.*')) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => 'A password change is required before accessing this resource.',
                    'password_change_url' => route('password.edit'),
                ], 403);
            }

            return redirect()->route('password.edit');
        }

        return $next($request);
    }
}
