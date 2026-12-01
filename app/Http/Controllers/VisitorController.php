<?php

namespace App\Http\Controllers;

use App\Models\Gate;
use App\Models\GatePass;
use App\Models\Office;
use App\Models\User;
use App\Models\Visitor;
use App\Models\VisitorRegistration;
use App\Services\CredentialTokenService;
use App\Services\VisitorPassService;
use App\Services\VisitorRegistrationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class VisitorController extends Controller
{
    public function create(): View
    {
        return view('visitors.register', [
            'offices' => Office::query()
                ->whereIn('code', config('visitor_pass.destination_office_codes', []))
                ->orderByRaw("CASE code WHEN 'EXEC' THEN 1 WHEN 'REG' THEN 2 WHEN 'GUIDE' THEN 3 WHEN 'OSAS' THEN 4 WHEN 'LIB' THEN 5 WHEN 'DEAN' THEN 6 WHEN 'ALUMNI' THEN 7 WHEN 'LABS' THEN 8 END")
                ->get(['id', 'name', 'status']),
        ]);
    }

    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'contact_number' => ['required', 'string', 'max:40'],
        ]);
        $visitor = Visitor::query()
            ->where('contact_number', $data['contact_number'])
            ->latest('updated_at')
            ->first(['name', 'id_type', 'id_number']);

        if (! $visitor) {
            return response()->json(['message' => 'No matching visitor was found.'], 404);
        }

        return response()->json([
            'visitor' => [
                'name' => $visitor->name,
                'id_type' => $visitor->id_type,
                'id_number' => $visitor->id_number,
            ],
        ]);
    }

    public function store(Request $request, VisitorRegistrationService $registrations): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'contact_number' => ['required', 'string', 'max:40'],
            'id_type' => ['required', 'in:government,school,passport,other'],
            'id_number' => ['required', 'string', 'max:100'],
            'purpose' => ['required', 'string', 'max:500'],
            'destination_office_id' => ['required', 'integer', Rule::exists('offices', 'id')],
            'visit_date' => ['required', 'date', 'after_or_equal:today', 'before_or_equal:'.today()->addDays(30)->toDateString()],
            'party_size' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $office = Office::query()->findOrFail($data['destination_office_id']);
        $officeIsClosed = $registrations->destinationOfficeIsClosed($office, $data['visit_date']);
        $registration = $registrations->register($data, $request->ip());
        $response = redirect()->route('visitor.status', ['reference' => $registration->tracking_code]);

        return $officeIsClosed
            ? $response->with('warning', 'The selected office may be closed for this visit date and time. Security will review your request.')
            : $response;
    }

    public function status(Request $request): View
    {
        $data = $request->validate(['reference' => ['required', 'uuid']]);
        $registration = VisitorRegistration::query()
            ->with(['gatePass.allowedGate', 'destinationOffice'])
            ->where('tracking_code', $data['reference'])
            ->firstOrFail();

        return view('visitors.status', compact('registration'));
    }

    public function passToken(Request $request, CredentialTokenService $tokens): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'uuid']]);
        $pass = GatePass::query()
            ->with('registration')
            ->whereHas('registration', fn (Builder $query) => $query->where('tracking_code', $data['reference'])->whereIn('status', ['approved', 'ongoing_processing', 'on_process', 'done']))
            ->where('status', 'active')
            ->firstOrFail();
        $tokenExpiry = $pass->expires_at->copy()->addDays((int) config('visitor_pass.qr_grace_days'));

        abort_if($tokenExpiry->isPast(), 410, 'This gate pass is no longer available.');

        $qrExpiry = min($tokenExpiry->getTimestamp(), now()->addSeconds(30)->getTimestamp());

        return response()->json([
            'token' => $tokens->forGatePass($pass->id, now()->setTimestamp($qrExpiry)),
            'expires_in' => max(0, $qrExpiry - now()->getTimestamp()),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request): View
    {
        $query = VisitorRegistration::query()
            ->with(['reviewer:id,name', 'host:id,name', 'destinationOffice:id,name,status', 'gatePass.allowedGate:id,name'])
            ->latest('id');

        if ($request->user()->role === 'office') {
            $workspace = $request->attributes->get('officeWorkspace');
            abort_unless($workspace, 403);
            $query->where('destination_office_id', $workspace->id);
        } elseif ($request->user()->role === 'security') {
            $query->where('created_at', '>=', now()->subDays(30));
        }

        if ($request->filled('status') && in_array($request->input('status'), ['pending', 'approved', 'ongoing_processing', 'on_process', 'done', 'completed', 'rejected', 'archived'], true)) {
            $query->where('status', $request->input('status'));
        }

        return view('visitors.index', [
            'registrations' => $query->paginate(20)->withQueryString(),
            'gates' => Gate::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'hosts' => User::query()->where('role', 'office')->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function decide(
        Request $request,
        VisitorRegistration $visitorRegistration,
        VisitorRegistrationService $registrations,
        VisitorPassService $passes,
    ): RedirectResponse|JsonResponse {
        abort_unless($visitorRegistration->status === 'pending' && $visitorRegistration->created_at->gte(now()->subHours(2)), 409, 'This request is no longer pending.');

        $extended = $request->boolean('extended_validity');
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'remarks' => ['nullable', 'required_if:decision,rejected', 'string', 'max:1000'],
            'allowed_gate_id' => ['required_if:decision,approved', 'integer', Rule::exists('gates', 'id')->where('status', 'active')],
            'usage' => ['nullable', 'in:single,multi'],
            'extended_validity' => ['sometimes', 'boolean'],
            'extended_until' => [
                Rule::requiredIf($extended),
                'nullable',
                'date',
                'after:'.$visitorRegistration->visit_date->toDateString(),
                'before_or_equal:'.$visitorRegistration->visit_date->copy()->addDays((int) config('visitor_pass.maximum_extension_days'))->toDateString(),
            ],
            'validity_reason' => [Rule::requiredIf($extended), 'nullable', 'string', 'min:8', 'max:1000'],
        ]);

        if ($data['decision'] === 'rejected') {
            $registration = $registrations->reject($visitorRegistration, $request->user(), $data['remarks'], $request->ip());

            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['data' => ['id' => $registration->id, 'status' => $registration->status]]);
            }

            return back()->with('status', 'Visitor request rejected.');
        }

        if ($extended && $request->user()->role !== 'security') {
            throw ValidationException::withMessages([
                'extended_validity' => 'Only SECURITY may issue an extended multi-day pass.',
            ]);
        }

        $result = $passes->approve($visitorRegistration, $request->user(), [
            'allowed_gate_id' => (int) $data['allowed_gate_id'],
            'usage' => $data['usage'] ?? 'single',
            'extended_validity' => $extended,
            'extended_until' => $data['extended_until'] ?? null,
            'validity_reason' => $data['validity_reason'] ?? null,
        ], $request->ip());

        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json([
                'data' => [
                    'registration_id' => $result['pass']->visitor_registration_id,
                    'status' => $result['pass']->registration()->value('status'),
                    'pass_id' => $result['pass']->id,
                    'pass_status' => $result['pass']->status,
                    'valid_from' => $result['pass']->valid_from->toIso8601String(),
                    'expires_at' => $result['pass']->expires_at->toIso8601String(),
                    'delivered' => $result['delivered'],
                ],
            ], 201);
        }

        return $result['delivered']
            ? back()->with('status', 'Visitor request approved and pass issued.')
            : back()->with('warning', 'Visitor request approved, but delivery failed. Print the pass slip from the visitor status page.');
    }

    public function escalate(
        Request $request,
        VisitorRegistration $visitorRegistration,
        VisitorRegistrationService $registrations,
    ): RedirectResponse {
        $data = $request->validate([
            'host_user_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where('role', 'office')->where('is_active', true),
            ],
        ]);
        $host = User::query()->findOrFail($data['host_user_id']);
        $registrations->escalate($visitorRegistration, $host, $request->user(), $request->ip());

        return back()->with('status', 'Visitor request escalated to the selected office host.');
    }

    public function hostDecision(
        Request $request,
        VisitorRegistration $visitorRegistration,
        VisitorRegistrationService $registrations,
        VisitorPassService $passes,
    ): RedirectResponse {
        if ($request->user()->role === 'office') {
            $workspace = $request->attributes->get('officeWorkspace');
            abort_unless($workspace && $visitorRegistration->destination_office_id === $workspace->id, 404);
            abort_unless(! $visitorRegistration->host_user_id || $visitorRegistration->host_user_id === $request->user()->id, 403);
        } else {
            abort_unless($visitorRegistration->host_user_id === $request->user()->id, 403);
        }
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'remarks' => ['nullable', 'required_if:decision,rejected', 'string', 'max:1000'],
            'allowed_gate_id' => ['required_if:decision,approved', 'integer', Rule::exists('gates', 'id')->where('status', 'active')],
        ]);

        if ($data['decision'] === 'rejected') {
            $registrations->reject($visitorRegistration, $request->user(), $data['remarks'], $request->ip(), true);

            return back()->with('status', 'Visitor request rejected by the office host.');
        }

        $result = $passes->approve($visitorRegistration, $request->user(), [
            'allowed_gate_id' => (int) $data['allowed_gate_id'],
            'usage' => 'single',
        ], $request->ip());

        return $result['delivered']
            ? back()->with('status', 'Visitor request approved by the office host and pass issued.')
            : back()->with('warning', 'Visitor request approved, but delivery failed. Print the pass slip from the visitor status page.');
    }

    public function cancelPass(Request $request, GatePass $gatePass, VisitorPassService $passes): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ]);
        $passes->cancel($gatePass, $request->user(), $data['reason'], $request->ip());

        return back()->with('status', 'Visitor pass cancelled.');
    }
}
