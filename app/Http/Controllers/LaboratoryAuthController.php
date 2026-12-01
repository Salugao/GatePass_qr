<?php

namespace App\Http\Controllers;

use App\Models\Laboratory;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LaboratoryAuthController extends Controller
{
    public function create(): View
    {
        $laboratories = Laboratory::query()
            ->with('department:id,code,name')
            ->where('status', 'active')
            ->orderBy('department_id')
            ->orderBy('name')
            ->get(['id', 'department_id', 'code', 'name']);

        return view('laboratory.login', compact('laboratories'));
    }

    public function store(Request $request, AuditService $audit): RedirectResponse
    {
        $data = $request->validate([
            'laboratory_id' => ['required', 'integer', 'exists:laboratories,id'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $laboratory = Laboratory::query()
            ->where('status', 'active')
            ->find($data['laboratory_id']);
        $account = $laboratory
            ? User::query()->where('laboratory_id', $laboratory->id)->where('role', 'laboratory')->first()
            : null;

        if (! $laboratory || ! $laboratory->password_hash || ! Hash::check($data['password'], $laboratory->password_hash) || ! $account?->is_active) {
            $audit->logAudit([
                'actorId' => $account?->id,
                'action' => 'laboratory.workspace_authentication_failed',
                'entity' => Laboratory::class,
                'entityId' => $laboratory?->id,
                'ip' => $request->ip(),
                'metadata' => ['laboratory_id' => (int) $data['laboratory_id']],
            ]);

            throw ValidationException::withMessages(['password' => 'The selected laboratory credentials are incorrect.']);
        }

        Auth::login($account);
        $request->session()->regenerate();
        $request->session()->put([
            'laboratory_workspace_id' => $laboratory->id,
            'auth.last_activity_at' => now()->timestamp,
        ]);
        $account->forceFill(['last_login_at' => now(), 'failed_attempts' => 0, 'locked_until' => null])->save();
        $audit->logAudit([
            'actorId' => $account->id,
            'action' => 'laboratory.workspace_authenticated',
            'entity' => Laboratory::class,
            'entityId' => $laboratory->id,
            'ip' => $request->ip(),
            'metadata' => ['laboratory_code' => $laboratory->code],
        ]);

        return redirect()->route('laboratory.dashboard', ['laboratoryCode' => $laboratory->code]);
    }
}
