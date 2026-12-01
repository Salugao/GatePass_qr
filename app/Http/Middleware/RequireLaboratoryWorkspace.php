<?php

namespace App\Http\Middleware;

use App\Models\Laboratory;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireLaboratoryWorkspace
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || $user->role !== 'laboratory') {
            return $next($request);
        }

        $laboratory = Laboratory::query()
            ->where('status', 'active')
            ->find($user->laboratory_id);

        if (! $laboratory || (int) $request->session()->get('laboratory_workspace_id') !== $laboratory->id) {
            $request->session()->forget('laboratory_workspace_id');

            return redirect()->route('laboratory.login')->with('warning', 'Select and authenticate your laboratory workspace to continue.');
        }

        $request->attributes->set('laboratoryWorkspace', $laboratory);

        return $next($request);
    }
}
