<?php

namespace App\Http\Middleware;

use App\Models\Office;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireOfficeWorkspace
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->role !== 'office') {
            return $next($request);
        }

        $office = Office::query()
            ->where('status', 'active')
            ->whereIn('code', array_keys(config('office_access.offices', [])))
            ->find($request->session()->get('office_workspace_id'));

        if (! $office) {
            $request->session()->forget(['office_workspace_id', 'office_workspace_label']);

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Select and authenticate an office workspace first.'], 403);
            }

            return redirect()->route('office.select')->with('warning', 'Choose an office and enter its access password to continue.');
        }

        $request->attributes->set('officeWorkspace', $office);

        return $next($request);
    }
}
