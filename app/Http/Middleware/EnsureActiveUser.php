<?php

namespace App\Http\Middleware;

use App\Services\AuditService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveUser
{
    public function __construct(private AuditService $auditService) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->is_active) {
            return $next($request);
        }

        $this->auditService->logAudit([
            'actorId' => $user->id,
            'action' => 'auth.disabled_session_rejected',
            'entity' => $user::class,
            'entityId' => $user->id,
            'ip' => $request->ip(),
            'metadata' => null,
        ]);
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->routeIs('login', 'login.store', 'api.login', 'visitor.*', 'local-assets.*')) {
            return $next($request);
        }

        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json(['message' => 'Account Disabled'], 403);
        }

        return redirect()->route('login')->withErrors(['login' => 'Account Disabled']);

    }
}
