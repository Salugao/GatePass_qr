<?php

namespace App\Http\Controllers;

use App\Models\AccessEvent;
use App\Models\GateAlert;
use App\Models\LabAccessLog;
use App\Models\Office;
use App\Models\OfficeAccessLog;
use App\Services\LabOfficeAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class LabOfficeAccessController extends Controller
{
    public function laboratoryVisitors(Request $request): View
    {
        abort_unless(in_array($request->user()->role, ['administrator', 'laboratory'], true), 403);

        $visitorAttempts = AccessEvent::query()
            ->with(['visitorRegistration:id,name,id_number,tracking_code', 'actor:id,name'])
            ->where('zone', 'laboratory')
            ->whereNotNull('visitor_registration_id')
            ->when($request->user()->role === 'laboratory', function ($query) use ($request): void {
                $workspace = $request->attributes->get('laboratoryWorkspace');
                abort_unless($workspace, 403);
                $query->where('actor_id', $request->user()->id);
            })
            ->latest('scanned_at')
            ->paginate(20)
            ->withQueryString();

        return view('laboratory.visitors', compact('visitorAttempts'));
    }

    public function laboratoryLogs(Request $request): JsonResponse
    {
        abort_unless(in_array($request->user()->role, ['administrator', 'laboratory'], true), 403);

        $filters = $request->validate([
            'laboratory_id' => ['nullable', 'integer', Rule::exists('laboratories', 'id')->where('status', 'active')],
        ]);
        $query = LabAccessLog::query()
            ->with(['member:id,name,institutional_id,type', 'laboratory:id,name,room', 'actor:id,name'])
            ->latest('id');

        if ($request->user()->role === 'laboratory') {
            $workspace = $request->attributes->get('laboratoryWorkspace');
            abort_unless($workspace, 403);
            $query->where('laboratory_id', $workspace->id);
        }

        if (isset($filters['laboratory_id'])) {
            $query->where('laboratory_id', $filters['laboratory_id']);
        }

        $logs = $query->limit(50)->get()->map(fn (LabAccessLog $log): array => [
            'id' => $log->id,
            'name' => $log->member?->name ?? 'Unknown member',
            'institutionalId' => $log->member?->institutional_id,
            'memberType' => $log->member?->type?->value,
            'laboratory' => $log->laboratory?->name,
            'room' => $log->laboratory?->room,
            'direction' => $log->direction,
            'result' => $log->result,
            'reason' => $log->flags['reason'] ?? null,
            'at' => $log->accessed_at?->toIso8601String(),
        ]);
        $alertQuery = GateAlert::query()
            ->where('type', 'lab_capacity')
            ->whereNull('resolved_at')
            ->latest()
            ->limit(20);
        if ($request->user()->role === 'laboratory') {
            $workspace = $request->attributes->get('laboratoryWorkspace');
            $alertQuery->where('metadata->laboratory_id', $workspace->id);
        } elseif (isset($filters['laboratory_id'])) {
            $alertQuery->where('metadata->laboratory_id', $filters['laboratory_id']);
        }
        $alerts = $alertQuery->get(['id', 'message', 'metadata', 'created_at'])
            ->map(fn (GateAlert $alert): array => [
                'id' => $alert->id,
                'message' => $alert->message,
                'createdAt' => $alert->created_at?->toIso8601String(),
            ]);

        return response()->json(['logs' => $logs, 'alerts' => $alerts])
            ->header('Cache-Control', 'private, no-store');
    }

    public function officeLogs(Request $request): JsonResponse
    {
        abort_unless(in_array($request->user()->role, ['administrator', 'office'], true), 403);

        $filters = $request->validate([
            'office_id' => ['nullable', 'integer', Rule::exists('offices', 'id')->where('status', 'active')],
        ]);
        $query = OfficeAccessLog::query()
            ->with([
                'member:id,name,institutional_id,type',
                'visitorRegistration:id,name,id_number',
                'office:id,name,room',
                'actor:id,name',
            ])
            ->latest('id');

        if (isset($filters['office_id'])) {
            $query->where('office_id', $filters['office_id']);
        }

        if ($request->user()->role === 'office') {
            $workspace = $request->attributes->get('officeWorkspace');
            abort_unless($workspace, 403);
            $query->where('office_id', $workspace->id);
        }

        $logs = $query->limit(50)->get()->map(fn (OfficeAccessLog $log): array => [
            'id' => $log->id,
            'name' => $log->member?->name ?? $log->visitorRegistration?->name ?? 'Unknown person',
            'identifier' => $log->member?->institutional_id ?? $log->visitorRegistration?->id_number,
            'office' => $log->office?->name,
            'room' => $log->office?->room,
            'direction' => $log->direction,
            'result' => $log->result,
            'reason' => $log->flags['reason'] ?? null,
            'at' => $log->accessed_at?->toIso8601String(),
        ]);

        return response()->json(['logs' => $logs])
            ->header('Cache-Control', 'private, no-store');
    }

    public function walkIn(Request $request, LabOfficeAccessService $access): JsonResponse
    {
        abort_unless(in_array($request->user()->role, ['administrator', 'office'], true), 403);

        $data = $request->validate([
            'office_id' => ['required', 'integer', Rule::exists('offices', 'id')->where('status', 'active')],
            'name' => ['required', 'string', 'max:255'],
            'contact_number' => ['required', 'string', 'max:40'],
            'id_type' => ['required', 'string', 'max:80'],
            'id_number' => ['required', 'string', 'max:120'],
            'purpose' => ['required', 'string', 'max:255'],
        ]);
        if ($request->user()->role === 'office') {
            $workspace = $request->attributes->get('officeWorkspace');
            abort_unless($workspace && (int) $data['office_id'] === $workspace->id, 403);
        }
        $office = Office::query()->where('status', 'active')->findOrFail($data['office_id']);
        $result = $access->approveWalkIn(
            $request->user(),
            $office,
            $data,
            $request->ip(),
        );

        return response()->json($result['data'], $result['status']);
    }
}
