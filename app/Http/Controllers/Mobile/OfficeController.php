<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\OfficeAccessLog;
use App\Models\VisitorRegistration;
use App\Services\LabOfficeAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OfficeController extends Controller
{
    public function workspace(Request $request): JsonResponse
    {
        $office = $request->attributes->get('officeWorkspace');
        abort_unless($request->user()->role === 'office' && $office, 403);

        return response()->json([
            'data' => [
                'id' => $office->id,
                'code' => $office->code,
                'name' => $office->name,
                'building' => $office->building,
                'room' => $office->room,
            ],
        ]);
    }

    public function incomingVisitors(Request $request): JsonResponse
    {
        $office = $request->attributes->get('officeWorkspace');
        abort_unless($request->user()->role === 'office' && $office, 403);
        $registrations = VisitorRegistration::query()
            ->with('gatePass:id,visitor_registration_id,status,valid_from,expires_at,entered_at')
            ->where(fn (Builder $query) => $query->where('destination_office_id', $office->id)
                ->orWhere(fn (Builder $legacy) => $legacy->whereNull('destination_office_id')->whereRaw('LOWER(destination) = ?', [mb_strtolower($office->name)])))
            ->whereIn('status', ['approved', 'ongoing_processing', 'on_process', 'done'])
            ->where('created_at', '>=', now()->subDays(30))
            ->latest('id')
            ->paginate(30);

        $registrations->through(fn (VisitorRegistration $registration): array => [
            'id' => $registration->id,
            'name' => $registration->name,
            'contact_number' => $registration->contact_number,
            'purpose' => $registration->purpose,
            'visit_date' => $registration->visit_date->toDateString(),
            'status' => $registration->status,
            'gate_status' => $registration->gate_status,
            'office_status' => $registration->office_status,
            'office_arrived_at' => $registration->office_arrived_at?->toIso8601String(),
            'office_completed_at' => $registration->office_completed_at?->toIso8601String(),
            'gate_pass' => $registration->gatePass ? [
                'status' => $registration->gatePass->status,
                'valid_from' => $registration->gatePass->valid_from->toIso8601String(),
                'expires_at' => $registration->gatePass->expires_at->toIso8601String(),
                'entered_at' => $registration->gatePass->entered_at?->toIso8601String(),
            ] : null,
        ]);

        return response()->json($registrations);
    }

    public function scanHistory(Request $request): JsonResponse
    {
        $office = $request->attributes->get('officeWorkspace');
        abort_unless($request->user()->role === 'office' && $office, 403);
        $logs = OfficeAccessLog::query()
            ->with(['member:id,institutional_id,name', 'visitorRegistration:id,name,purpose,contact_number', 'actor:id,name'])
            ->where('office_id', $office->id)
            ->latest('accessed_at')
            ->paginate(30);

        $logs->through(fn (OfficeAccessLog $log): array => [
            'id' => $log->id,
            'person' => $log->member?->name ?? $log->visitorRegistration?->name,
            'id_number' => $log->member?->institutional_id,
            'contact_number' => $log->visitorRegistration?->contact_number,
            'purpose' => $log->visitorRegistration?->purpose,
            'scanner' => $log->actor?->name,
            'direction' => $log->direction,
            'result' => $log->result,
            'scanned_at' => $log->accessed_at->toIso8601String(),
        ]);

        return response()->json($logs);
    }

    public function completeVisitor(
        Request $request,
        VisitorRegistration $visitorRegistration,
        LabOfficeAccessService $access,
    ): JsonResponse {
        $office = $request->attributes->get('officeWorkspace');
        abort_unless($request->user()->role === 'office' && $office, 403);
        $data = $request->validate([
            'deviceId' => ['required', 'uuid'],
            'scanId' => ['required', 'uuid'],
        ]);
        $result = $access->completeOfficeVisitor(
            $request->user(),
            $office,
            $visitorRegistration,
            $data['deviceId'],
            $data['scanId'],
            $request->ip(),
        );

        return response()->json($result['data'], $result['status']);
    }
}
