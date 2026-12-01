<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\AccessEvent;
use App\Models\Gate;
use App\Models\VisitorRegistration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SecurityController extends Controller
{
    public function gates(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'security', 403);

        return response()->json([
            'data' => Gate::query()->where('status', 'active')->orderBy('name')->get(['id', 'code', 'name', 'location']),
        ]);
    }

    public function visitorRequests(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'security', 403);
        $registrations = VisitorRegistration::query()
            ->with('destinationOffice:id,name')
            ->where('status', 'pending')
            ->whereNull('host_user_id')
            ->where('created_at', '>=', now()->subHours(2))
            ->latest('id')
            ->paginate(20);

        $registrations->through(fn (VisitorRegistration $registration): array => [
            'id' => $registration->id,
            'name' => $registration->name,
            'contact_number' => $registration->contact_number,
            'id_type' => $registration->id_type,
            'purpose' => $registration->purpose,
            'destination' => $registration->destinationOffice?->name ?? $registration->destination,
            'visit_date' => $registration->visit_date->toDateString(),
            'party_size' => $registration->party_size,
            'created_at' => $registration->created_at->toIso8601String(),
        ]);

        return response()->json($registrations);
    }

    public function scanHistory(Request $request): JsonResponse
    {
        $scanner = $request->user();
        abort_unless($scanner->role === 'security', 403);
        $events = AccessEvent::query()
            ->with(['user:id,name,id_number,role', 'visitorRegistration:id,name,contact_number,purpose'])
            ->where('actor_id', $scanner->id)
            ->where('zone', 'campus')
            ->latest('scanned_at')
            ->paginate(30);

        $events->through(fn (AccessEvent $event): array => [
            'id' => $event->id,
            'person' => $event->user?->name ?? $event->visitorRegistration?->name,
            'id_number' => $event->user?->id_number,
            'user_type' => $event->user?->role ?? ($event->visitorRegistration ? 'visitor' : null),
            'purpose' => $event->visitorRegistration?->purpose,
            'credential_type' => $event->credential_type,
            'direction' => $event->direction,
            'location' => $event->location,
            'result' => $event->result,
            'anomaly' => $event->anomaly,
            'scanned_at' => $event->scanned_at->toIso8601String(),
        ]);

        return response()->json($events);
    }
}
