<?php

namespace App\Http\Controllers;

use App\Models\Office;
use App\Services\AuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class OfficeWorkspaceController extends Controller
{
    public function create(Request $request): View
    {
        abort_unless($request->user()->role === 'office', 403);

        $officeCodes = array_keys(config('office_access.offices', []));
        $offices = Office::query()
            ->where('status', 'active')
            ->whereIn('code', $officeCodes)
            ->orderBy('name')
            ->get()
            ->each(fn (Office $office) => $office->setAttribute(
                'workspace_label',
                config('office_access.offices.'.$office->code.'.label', $office->name),
            ));

        return view('auth.office-select', compact('offices'));
    }

    public function store(Request $request, AuditService $audit): RedirectResponse
    {
        abort_unless($request->user()->role === 'office', 403);

        $data = $request->validate([
            'office_id' => ['required', 'integer'],
            'office_password' => ['required', 'string', 'max:255'],
        ]);
        $office = Office::query()
            ->where('status', 'active')
            ->whereIn('code', array_keys(config('office_access.offices', [])))
            ->find($data['office_id']);

        if (! $office) {
            throw ValidationException::withMessages(['office_id' => 'Select one of the available offices.']);
        }

        if (! is_string($office->password_hash) || ! Hash::check($data['office_password'], $office->password_hash)) {
            $audit->logAudit([
                'actorId' => $request->user()->id,
                'action' => 'office.workspace_authentication_failed',
                'entity' => Office::class,
                'entityId' => $office->id,
                'ip' => $request->ip(),
                'metadata' => ['office_code' => $office->code],
            ]);

            throw ValidationException::withMessages(['office_password' => 'The office password is incorrect.']);
        }

        $request->session()->put([
            'office_workspace_id' => $office->id,
            'office_workspace_label' => config('office_access.offices.'.$office->code.'.label', $office->name),
        ]);
        $request->session()->regenerate();
        $audit->logAudit([
            'actorId' => $request->user()->id,
            'action' => 'office.workspace_authenticated',
            'entity' => Office::class,
            'entityId' => $office->id,
            'ip' => $request->ip(),
            'metadata' => ['office_code' => $office->code],
        ]);

        return redirect()->route('office.dashboard', ['officeCode' => strtolower($office->code)])
            ->with('status', 'Signed in to '.$request->session()->get('office_workspace_label').'.');
    }

    public function switch(Request $request, AuditService $audit): RedirectResponse
    {
        abort_unless($request->user()->role === 'office', 403);
        $officeId = $request->session()->get('office_workspace_id');

        if ($officeId) {
            $audit->logAudit([
                'actorId' => $request->user()->id,
                'action' => 'office.workspace_switched',
                'entity' => Office::class,
                'entityId' => $officeId,
                'ip' => $request->ip(),
                'metadata' => null,
            ]);
        }

        $request->session()->forget(['office_workspace_id', 'office_workspace_label']);
        $request->session()->regenerate();

        return redirect()->route('office.select');
    }

    public function editPassword(Request $request): View
    {
        abort_unless($request->user()->role === 'office', 403);

        return view('office.password', [
            'officeName' => $request->session()->get('office_workspace_label'),
        ]);
    }

    public function updatePassword(Request $request, AuditService $audit): RedirectResponse
    {
        abort_unless($request->user()->role === 'office', 403);

        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:12', 'confirmed', 'max:255'],
        ]);
        $office = Office::query()
            ->where('status', 'active')
            ->whereIn('code', array_keys(config('office_access.offices', [])))
            ->findOrFail($request->session()->get('office_workspace_id'));

        if (! is_string($office->password_hash) || ! Hash::check($data['current_password'], $office->password_hash)) {
            throw ValidationException::withMessages(['current_password' => 'The current office password is incorrect.']);
        }

        $office->forceFill(['password_hash' => Hash::make($data['password'])])->save();
        $audit->logAudit([
            'actorId' => $request->user()->id,
            'action' => 'office.workspace_password_changed',
            'entity' => Office::class,
            'entityId' => $office->id,
            'ip' => $request->ip(),
            'metadata' => ['office_code' => $office->code],
        ]);

        return back()->with('status', 'Office password updated.');
    }
}
