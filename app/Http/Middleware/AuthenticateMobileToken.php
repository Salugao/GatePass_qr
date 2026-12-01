<?php

namespace App\Http\Middleware;

use App\Models\MobileAccessToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMobileToken
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $bearerToken = $request->bearerToken();
        if (! is_string($bearerToken) || ! preg_match('/^(\d+)\|([A-Za-z0-9]+)$/', $bearerToken, $matches)) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $token = MobileAccessToken::query()->with(['user', 'laboratory', 'office'])->find((int) $matches[1]);
        if (! $token || $token->revoked_at || $token->expires_at->isPast() || ! hash_equals($token->token_hash, hash('sha256', $matches[2]))) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if (! $token->user->is_active) {
            $token->forceFill(['revoked_at' => now()])->save();

            return response()->json(['message' => 'Account Disabled.'], 403);
        }

        if ($token->user->must_change_password && ! $request->is('api/mobile/user', 'api/mobile/logout', 'api/mobile/password')) {
            return response()->json(['message' => 'Change the temporary password before using mobile features.'], 403);
        }

        $token->forceFill(['last_used_at' => now()])->save();
        $request->setUserResolver(fn () => $token->user);
        $request->attributes->set('mobileAccessToken', $token);
        if ($token->laboratory) {
            $request->attributes->set('laboratoryWorkspace', $token->laboratory);
        }
        if ($token->office) {
            $request->attributes->set('officeWorkspace', $token->office);
        }

        return $next($request);
    }
}
