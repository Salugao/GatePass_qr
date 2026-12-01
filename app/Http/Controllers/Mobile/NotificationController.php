<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\GateAlert;
use App\Models\SecurityNotificationRead;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    private const SECURITY_ALERT_TYPES = [
        'visitor_request',
        'visitor_pass_approved',
        'visitor_office_arrived',
        'visitor_ready_to_exit',
        'visitor_exit_confirmed',
    ];

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(in_array($user->role, ['security', 'office'], true), 403);

        $alertsQuery = GateAlert::query()
            ->whereIn('type', $user->role === 'security'
                ? self::SECURITY_ALERT_TYPES
                : ['visitor_office_arrived', 'visitor_ready_to_exit'])
            ->when($user->role === 'office', function ($query) use ($request): void {
                $office = $request->attributes->get('officeWorkspace');
                abort_unless($office, 403);
                $query->where('metadata->office_id', $office->id);
            });
        $unreadCount = (clone $alertsQuery)
            ->whereDoesntHave('reads', fn ($query) => $query->where('user_id', $user->id))
            ->count();
        $alerts = $alertsQuery
            ->with(['reads' => fn ($query) => $query->where('user_id', $user->id)])
            ->latest('id')
            ->paginate(30);

        $alerts->through(fn (GateAlert $alert): array => [
            'id' => $alert->id,
            'type' => $alert->type,
            'priority' => $alert->priority,
            'message' => $alert->message,
            'metadata' => $alert->metadata,
            'read_at' => $alert->reads->first()?->read_at?->toIso8601String(),
            'created_at' => $alert->created_at->toIso8601String(),
        ]);

        return response()->json([
            ...$alerts->toArray(),
            'unread_count' => $unreadCount,
        ]);
    }

    public function markRead(Request $request, GateAlert $gateAlert, AuditService $audit): JsonResponse
    {
        $user = $request->user();
        abort_unless(in_array($user->role, ['security', 'office'], true), 403);

        $allowedTypes = $user->role === 'security'
            ? self::SECURITY_ALERT_TYPES
            : ['visitor_office_arrived', 'visitor_ready_to_exit'];
        abort_unless(in_array($gateAlert->type, $allowedTypes, true), 404);

        if ($user->role === 'office') {
            $office = $request->attributes->get('officeWorkspace');
            abort_unless($office && (int) ($gateAlert->metadata['office_id'] ?? 0) === (int) $office->id, 404);
        }

        SecurityNotificationRead::query()->updateOrCreate(
            ['gate_alert_id' => $gateAlert->id, 'user_id' => $user->id],
            ['read_at' => now()],
        );
        $audit->logAudit([
            'actorId' => $user->id,
            'action' => 'notification.mobile_read',
            'entity' => GateAlert::class,
            'entityId' => $gateAlert->id,
            'ip' => $request->ip(),
            'metadata' => ['type' => $gateAlert->type],
        ]);

        return response()->json(['read' => true, 'read_at' => now()->toIso8601String()]);
    }
}
