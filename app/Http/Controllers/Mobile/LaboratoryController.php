<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\LabAccessLog;
use App\Models\LaboratoryAttendance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LaboratoryController extends Controller
{
    public function workspace(Request $request): JsonResponse
    {
        $laboratory = $request->attributes->get('laboratoryWorkspace');
        abort_unless($request->user()->role === 'laboratory' && $laboratory, 403);

        return response()->json([
            'data' => [
                'id' => $laboratory->id,
                'code' => $laboratory->code,
                'name' => $laboratory->name,
                'building' => $laboratory->building,
                'room' => $laboratory->room,
                'capacity' => $laboratory->capacity,
                'safety_checklist' => $laboratory->safety_checklist ?: config('lab_access.safety_checklist'),
            ],
        ]);
    }

    public function scanHistory(Request $request): JsonResponse
    {
        $laboratory = $request->attributes->get('laboratoryWorkspace');
        abort_unless($request->user()->role === 'laboratory' && $laboratory, 403);
        $logs = LabAccessLog::query()
            ->with(['member:id,institutional_id,name,type,department', 'actor:id,name'])
            ->where('laboratory_id', $laboratory->id)
            ->latest('accessed_at')
            ->paginate(30);

        $logs->through(fn (LabAccessLog $log): array => [
            'id' => $log->id,
            'person' => $log->member?->name,
            'id_number' => $log->member?->institutional_id,
            'user_type' => $log->member?->type->value,
            'department' => $log->member?->department,
            'scanner' => $log->actor?->name,
            'direction' => $log->direction,
            'result' => $log->result,
            'flags' => $log->flags,
            'scanned_at' => $log->accessed_at->toIso8601String(),
        ]);

        return response()->json($logs);
    }

    public function activeAttendance(Request $request): JsonResponse
    {
        $laboratory = $request->attributes->get('laboratoryWorkspace');
        abort_unless($request->user()->role === 'laboratory' && $laboratory, 403);
        $attendance = LaboratoryAttendance::query()
            ->where('laboratory_id', $laboratory->id)
            ->where('status', 'inside')
            ->latest('entered_at')
            ->paginate(30);

        return response()->json($attendance);
    }
}
