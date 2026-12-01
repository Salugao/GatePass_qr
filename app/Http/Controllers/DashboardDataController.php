<?php

namespace App\Http\Controllers;

use App\Models\AccessEvent;
use App\Models\GateAlert;
use App\Models\OccupancyState;
use App\Models\VisitorRegistration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DashboardDataController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        abort_unless(in_array($request->user()->role, ['administrator', 'security'], true), 403);

        $eventsQuery = AccessEvent::query()
            ->with(['user:id,name,id_number', 'visitorRegistration:id,name'])
            ->latest('scanned_at');

        if ($request->user()->role === 'security') {
            $eventsQuery->where('zone', 'campus');
        }

        return response()->json([
            'presentCount' => (int) OccupancyState::query()->whereKey(1)->value('current_count'),
            'visitorCount' => VisitorRegistration::query()->whereDate('visit_date', today())->count(),
            'pendingCount' => VisitorRegistration::query()->where('status', 'pending')->where('created_at', '>=', now()->subHours(2))->count(),
            'recentEvents' => $eventsQuery->limit(8)->get()->map(fn (AccessEvent $event): array => [
                'name' => $event->user?->name ?? $event->visitorRegistration?->name ?? 'Unknown credential',
                'identifier' => $event->user?->id_number ?? ucfirst(str_replace('_', ' ', $event->credential_type)),
                'zone' => $event->zone,
                'location' => $event->location,
                'at' => $event->scanned_at?->toIso8601String(),
                'result' => $event->result,
            ]),
            'emergency' => GateAlert::query()
                ->where('type', 'emergency')
                ->whereNull('resolved_at')
                ->latest()
                ->first(['id', 'message', 'created_at']),
            'updatedAt' => now()->toIso8601String(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        abort_unless(in_array($request->user()->role, ['administrator', 'security'], true), 403);

        $data = $request->validate([
            'widgets' => ['required', 'array', 'size:3'],
            'widgets.*' => ['required', 'string', 'distinct', Rule::in(['metrics', 'activity', 'quick_access'])],
        ]);

        $request->user()->forceFill(['dashboard_widget_order' => array_values($data['widgets'])])->save();

        return response()->json(['saved' => true, 'widgets' => $request->user()->dashboard_widget_order]);
    }
}
