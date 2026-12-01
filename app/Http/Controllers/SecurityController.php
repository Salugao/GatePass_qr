<?php

namespace App\Http\Controllers;

use App\Enums\GateTransactionSubjectType;
use App\Enums\UserRole;
use App\Models\GateAlert;
use App\Models\GateTransaction;
use App\Models\SecurityNotificationRead;
use App\Models\User;
use App\Models\Visitor;
use App\Models\VisitorRegistration;
use App\Services\AuditService;
use App\Services\LoginAttemptService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SecurityController extends Controller
{
    public function login(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('dashboard');
        }

        session()->forget('security.login_user_id');

        return view('security.login', [
            'personnel' => User::query()->where('role', UserRole::Security->value)->where('department', 'Campus Security')->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function selectGuard(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'security_user_id' => ['required', 'integer', Rule::exists('users', 'id')],
        ]);
        $user = User::query()
            ->where('role', UserRole::Security->value)
            ->where('department', 'Campus Security')
            ->where('is_active', true)
            ->find($data['security_user_id']);

        if (! $user) {
            return back()->withErrors(['security_user_id' => 'Select an active Campus Security account.']);
        }

        $request->session()->put('security.login_user_id', $user->id);

        return redirect()->route('security.login.password');
    }

    public function password(Request $request): View|RedirectResponse
    {
        $user = User::query()
            ->where('role', UserRole::Security->value)
            ->where('department', 'Campus Security')
            ->where('is_active', true)
            ->find($request->session()->get('security.login_user_id'));

        if (! $user) {
            $request->session()->forget('security.login_user_id');

            return redirect()->route('security.login');
        }

        return view('security.password', compact('user'));
    }

    public function authenticate(Request $request, AuditService $audit, LoginAttemptService $attempts): RedirectResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string', 'max:255'],
        ]);
        $user = User::query()
            ->where('role', UserRole::Security->value)
            ->where('department', 'Campus Security')
            ->where('is_active', true)
            ->find($request->session()->get('security.login_user_id'));
        $locked = $user && $attempts->isLocked($user->id);

        if (! $user) {
            $request->session()->forget('security.login_user_id');

            return redirect()->route('security.login')->withErrors(['security_user_id' => 'Choose your security account first.']);
        }

        if ($locked || ! Hash::check($data['password'], $user->password)) {
            if (! $locked) {
                $locked = $attempts->recordFailure($user->id);
            }
            $audit->logAudit(['actorId' => null, 'action' => 'security.login_failed', 'entity' => User::class, 'entityId' => $user->id, 'ip' => $request->ip()]);

            return back()->withErrors(['password' => $locked ? 'Account locked. Try again in 15 minutes.' : 'The password is incorrect for the selected account.']);
        }

        $attempts->clear($user->id);
        $user->forceFill(['failed_attempts' => 0, 'locked_until' => null, 'last_login_at' => now()])->save();
        $request->session()->forget('security.login_user_id');
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('auth.last_activity_at', now()->timestamp);
        $audit->logAudit(['actorId' => $user->id, 'action' => 'security.login_succeeded', 'entity' => User::class, 'entityId' => $user->id, 'ip' => $request->ip()]);

        return redirect()->intended(route('security.dashboard'));
    }

    public function dashboard(): View
    {
        $inside = fn () => VisitorRegistration::query()->where('gate_status', 'inside');

        return view('security.dashboard', [
            'totalToday' => VisitorRegistration::query()->whereDate('visit_date', today())->count(),
            'insideCount' => $inside()->count(),
            'waitingOfficeCount' => $inside()->where('status', 'ongoing_processing')->where('office_status', 'pending')->count(),
            'processingCount' => $inside()->where('office_status', 'in_process')->count(),
            'readyToExitCount' => $inside()->where('office_status', 'done')->count(),
            'exitedCount' => VisitorRegistration::query()->where('gate_status', 'exited')->whereDate('updated_at', today())->count(),
            'pendingVisitors' => VisitorRegistration::query()->with('destinationOffice')->where('status', 'pending')->where('created_at', '>=', now()->subHours(2))->latest()->limit(8)->get(),
            'notifications' => GateAlert::query()->whereIn('type', ['visitor_request', 'visitor_pass_approved', 'visitor_office_arrived', 'visitor_ready_to_exit', 'visitor_exit_confirmed'])->with(['reads' => fn ($query) => $query->where('user_id', auth()->id())])->latest()->limit(8)->get(),
            'unreadNotificationCount' => GateAlert::query()->whereIn('type', ['visitor_request', 'visitor_pass_approved', 'visitor_office_arrived', 'visitor_ready_to_exit', 'visitor_exit_confirmed'])->whereDoesntHave('reads', fn ($query) => $query->where('user_id', auth()->id()))->count(),
        ]);
    }

    public function notifications(Request $request): View
    {
        abort_unless($request->user()->role === UserRole::Security->value, 403);
        $notifications = GateAlert::query()
            ->whereIn('type', ['visitor_request', 'visitor_pass_approved', 'visitor_office_arrived', 'visitor_ready_to_exit', 'visitor_exit_confirmed'])
            ->with(['reads' => fn ($query) => $query->where('user_id', $request->user()->id)])
            ->latest()->paginate(30);

        return view('security.notifications', compact('notifications'));
    }

    public function markNotificationRead(Request $request, GateAlert $gateAlert): RedirectResponse
    {
        abort_unless($request->user()->role === UserRole::Security->value
            && in_array($gateAlert->type, ['visitor_request', 'visitor_pass_approved', 'visitor_office_arrived', 'visitor_ready_to_exit', 'visitor_exit_confirmed'], true), 404);
        SecurityNotificationRead::query()->updateOrCreate(
            ['gate_alert_id' => $gateAlert->id, 'user_id' => $request->user()->id],
            ['read_at' => now()],
        );

        return back()->with('status', 'Notification marked as read.');
    }

    public function personnel(Request $request): View
    {
        abort_unless($request->user()->role === UserRole::Admin->value, 403);
        $securityUsers = User::query()->where('role', UserRole::Security->value)->where('department', 'Campus Security')->orderBy('name')->get();
        $transactions = $this->reportQuery($request)->with(['actor:id,name', 'gate:id,name'])->latest('at')->paginate(25)->withQueryString();
        $visitors = Visitor::query()->whereIn('id', $transactions->pluck('subject_id')->unique())->get()->keyBy('id');

        return view('admin.security.index', compact('securityUsers', 'transactions', 'visitors'));
    }

    public function storePersonnel(Request $request, AuditService $audit): RedirectResponse
    {
        abort_unless($request->user()->role === UserRole::Admin->value, 403);
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'email' => ['required', 'email', 'max:255', 'unique:users,email'], 'password' => ['required', 'string', 'min:12', 'max:255']]);
        $user = User::query()->create($data + ['role' => UserRole::Security->value, 'department' => 'Campus Security', 'is_active' => true]);
        $audit->logAudit(['actorId' => $request->user()->id, 'action' => 'security.personnel_created', 'entity' => User::class, 'entityId' => $user->id, 'ip' => $request->ip()]);

        return back()->with('status', 'Security account created.');
    }

    public function updatePersonnel(Request $request, User $user, AuditService $audit): RedirectResponse
    {
        abort_unless($request->user()->role === UserRole::Admin->value && $user->role === UserRole::Security->value && $user->department === 'Campus Security', 404);
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'is_active' => ['required', 'boolean']]);
        $user->update($data);
        $audit->logAudit(['actorId' => $request->user()->id, 'action' => 'security.personnel_updated', 'entity' => User::class, 'entityId' => $user->id, 'ip' => $request->ip()]);

        return back()->with('status', 'Security account updated.');
    }

    public function resetPassword(Request $request, User $user, AuditService $audit): RedirectResponse
    {
        abort_unless($request->user()->role === UserRole::Admin->value && $user->role === UserRole::Security->value && $user->department === 'Campus Security', 404);
        $data = $request->validate(['password' => ['required', 'string', 'min:12', 'max:255', 'confirmed']]);
        $user->update(['password' => Hash::make($data['password'])]);
        $audit->logAudit(['actorId' => $request->user()->id, 'action' => 'security.password_reset', 'entity' => User::class, 'entityId' => $user->id, 'ip' => $request->ip()]);

        return back()->with('status', 'Security password reset.');
    }

    public function export(Request $request)
    {
        abort_unless($request->user()->role === UserRole::Admin->value, 403);
        $rows = $this->reportQuery($request)->with(['actor:id,name', 'gate:id,name'])->orderBy('at')->get();
        $visitors = Visitor::query()->whereIn('id', $rows->pluck('subject_id')->unique())->get()->keyBy('id');

        return response()->streamDownload(function () use ($rows, $visitors): void {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, ['Visitor', 'Visitor ID', 'Gate', 'Direction', 'Date/time', 'Security personnel']);
            foreach ($rows as $row) {
                $visitor = $visitors->get($row->subject_id);
                fputcsv($stream, [$visitor?->name, $visitor?->id_number, $row->gate?->name, $row->direction->value, $row->at->toDateTimeString(), $row->actor?->name]);
            }
            fclose($stream);
        }, 'security-activity-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }

    private function reportQuery(Request $request)
    {
        return GateTransaction::query()
            ->where('subject_type', GateTransactionSubjectType::Visitor->value)
            ->when($request->filled('security_user_id'), fn ($query) => $query->where('actor_id', $request->integer('security_user_id')))
            ->when($request->filled('direction'), fn ($query) => $query->where('direction', $request->input('direction')))
            ->when($request->filled('from'), fn ($query) => $query->whereDate('at', '>=', $request->input('from')))
            ->when($request->filled('to'), fn ($query) => $query->whereDate('at', '<=', $request->input('to')))
            ->when($request->filled('visitor_name'), fn ($query) => $query->whereHas('visitor', fn ($visitorQuery) => $visitorQuery->where('name', 'like', '%'.$request->input('visitor_name').'%')))
            ->when($request->filled('visitor_id'), fn ($query) => $query->whereHas('visitor', fn ($visitorQuery) => $visitorQuery->where('id_number', 'like', '%'.$request->input('visitor_id').'%')))
            ->when(in_array($request->input('gate_status'), ['inside', 'exited', 'pending'], true), fn ($query) => $query->whereHas('visitor.registrations', fn ($registrationQuery) => $registrationQuery->where('gate_status', $request->input('gate_status'))))
            ->when(in_array($request->input('visit_status'), ['pending', 'ongoing_processing', 'on_process', 'done', 'completed'], true), fn ($query) => $query->whereHas('visitor.registrations', fn ($registrationQuery) => $registrationQuery->where('status', $request->input('visit_status'))));
    }
}
