<?php

namespace App\Http\Controllers;

use App\Models\AccessEvent;
use App\Models\OccupancyState;
use App\Models\Office;
use App\Models\OfficeAccessLog;
use App\Models\User;
use App\Models\VisitorRegistration;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request): View|RedirectResponse
    {
        $user = Auth::user();

        if ($user->must_change_password) {
            return redirect()->route('password.edit');
        }

        if (in_array($user->role, ['student', 'faculty', 'staff'], true)) {
            return view('account.dashboard');
        }

        if ($user->role === 'laboratory') {
            if (! $user->laboratory_id) {
                return redirect()->route('laboratory.login');
            }

            $laboratory = $user->laboratory;

            return $laboratory && $laboratory->status === 'active'
                ? redirect()->route('laboratory.dashboard', ['laboratoryCode' => $laboratory->code])
                : redirect()->route('laboratory.login')->with('warning', 'This laboratory account is inactive. Contact an administrator.');
        }

        if ($user->role === 'security') {
            return redirect()->route('security.dashboard');
        }

        if ($user->role === 'office') {
            $workspace = Office::query()
                ->where('status', 'active')
                ->whereIn('code', array_keys(config('office_access.offices', [])))
                ->find($request->session()->get('office_workspace_id'));

            if (! $workspace) {
                return redirect()->route('office.select');
            }

            return redirect()->route('office.dashboard', ['officeCode' => strtolower($workspace->code)]);
        }

        abort_unless(in_array($user->role, ['administrator', 'security'], true), 403);

        $eventsQuery = AccessEvent::query()
            ->with(['user:id,name,id_number', 'visitorRegistration:id,name'])
            ->latest('scanned_at');

        if ($user->role === 'security') {
            $eventsQuery->where('zone', 'campus');
        }

        $widgets = ['metrics', 'activity', 'quick_access'];
        $widgetOrder = array_values(array_intersect($user->dashboard_widget_order ?? [], $widgets));
        $widgetOrder = array_values(array_unique([...$widgetOrder, ...array_diff($widgets, $widgetOrder)]));

        return view('dashboard', [
            'presentCount' => (int) OccupancyState::query()->whereKey(1)->value('current_count'),
            'visitorCount' => VisitorRegistration::query()->whereDate('visit_date', today())->count(),
            'pendingCount' => VisitorRegistration::query()->where('status', 'pending')->where('created_at', '>=', now()->subHours(2))->count(),
            'recentEvents' => $eventsQuery->limit(8)->get(),
            'widgetOrder' => $widgetOrder,
        ]);
    }

    public function officeDashboard(Request $request, string $officeCode): View|RedirectResponse
    {
        abort_unless($request->user()->role === 'office', 403);
        $workspace = $request->attributes->get('officeWorkspace');
        $workspaceCode = match (strtolower($officeCode)) {
            'alumni' => 'ALUMNI',
            'dean' => 'DEAN',
            'guidance' => 'GUIDE',
            'osas' => 'OSAS',
            'director' => 'EXEC',
            'research' => 'RESEARCH',
            default => null,
        };

        abort_unless($workspace && $workspace->code === $workspaceCode, 404);

        return $this->operatorOverview($request, $request->user());
    }

    private function operatorOverview(Request $request, User $user): View|RedirectResponse
    {
        $zone = $user->role === 'laboratory' ? 'laboratory' : 'office';
        $office = null;

        if ($zone === 'office') {
            $office = Office::query()
                ->where('status', 'active')
                ->whereIn('code', array_keys(config('office_access.offices', [])))
                ->find($request->session()->get('office_workspace_id'));

            if (! $office) {
                $request->session()->forget(['office_workspace_id', 'office_workspace_label']);

                return redirect()->route('office.select');
            }

            $eventsToday = OfficeAccessLog::query()->where('office_id', $office->id)->whereDate('accessed_at', today());
            $recentEvents = OfficeAccessLog::query()
                ->with(['member:id,name,institutional_id', 'visitorRegistration:id,name,id_number', 'office:id,name'])
                ->where('office_id', $office->id)
                ->latest('accessed_at')
                ->limit(8)
                ->get();
        } else {
            $eventsToday = AccessEvent::query()->where('zone', $zone)->whereDate('scanned_at', today());
            $recentEvents = AccessEvent::query()
                ->with(['user:id,name,id_number', 'visitorRegistration:id,name,id_number'])
                ->where('zone', $zone)
                ->latest('scanned_at')
                ->limit(8)
                ->get();
        }

        return view('operator-dashboard', [
            'zone' => $zone,
            'officeName' => $office
                ? config('office_access.offices.'.$office->code.'.label', $office->name)
                : null,
            'totalScansToday' => (clone $eventsToday)->count(),
            'allowedScansToday' => (clone $eventsToday)->where('result', 'allowed')->count(),
            'deniedScansToday' => (clone $eventsToday)->where('result', 'denied')->count(),
            'visitorAttemptsToday' => $user->role === 'laboratory'
                ? (clone $eventsToday)->whereNotNull('visitor_registration_id')->count()
                : null,
            'pendingHostReviews' => $user->role === 'office'
                ? VisitorRegistration::query()->where('destination_office_id', $office->id)->where('host_user_id', $user->id)->where('status', 'pending')->where('created_at', '>=', now()->subHours(2))->count()
                : null,
            'recentEvents' => $recentEvents,
        ]);
    }
}
