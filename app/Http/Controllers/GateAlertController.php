<?php

namespace App\Http\Controllers;

use App\Models\GateAlert;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class GateAlertController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'alerts' => GateAlert::query()
                ->whereNull('resolved_at')
                ->latest()
                ->limit(20)
                ->get(['id', 'type', 'priority', 'message', 'created_at']),
        ]);
    }

    public function resolve(Request $request, GateAlert $gateAlert, AuditService $audit): JsonResponse|RedirectResponse
    {
        if ($gateAlert->resolved_at === null) {
            $gateAlert->update(['resolved_at' => now()]);
            $audit->logAudit([
                'actorId' => $request->user()->id,
                'action' => 'gate.alert_resolved',
                'entity' => GateAlert::class,
                'entityId' => $gateAlert->id,
                'ip' => $request->ip(),
                'metadata' => ['type' => $gateAlert->type],
            ]);
        }

        if ($request->expectsJson()) {
            return response()->json(['resolved' => true]);
        }

        return back()->with('status', 'Gate alert resolved.');
    }
}
