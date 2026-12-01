<?php

namespace App\Http\Controllers;

use App\Models\ScannerTerminal;
use App\Services\DigitalIdVerificationService;
use App\Services\OfflineVerificationCacheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DigitalIdVerificationController extends Controller
{
    public function verify(Request $request, DigitalIdVerificationService $verification): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:4096'],
            'zone' => ['required', Rule::in(['campus', 'laboratory', 'office'])],
            'location' => ['required', 'string', 'max:120'],
            'deviceId' => ['required', 'uuid'],
            'scanId' => ['required', 'uuid'],
            'gateId' => ['required_if:zone,campus', 'nullable', 'integer', Rule::exists('gates', 'id')->where('status', 'active')],
            'requestedDirection' => ['nullable', Rule::in(['entry', 'exit'])],
            'supervisor_email' => ['nullable', 'email', 'max:255'],
            'supervisor_password' => ['nullable', 'string', 'max:255'],
            'override_reason' => ['nullable', 'string', 'min:8', 'max:1000'],
        ]);

        $result = $verification->verifyOnline(
            $request->user(),
            $data['token'],
            $data['zone'],
            $data['location'],
            $data['deviceId'],
            $data['scanId'],
            $data['gateId'] ?? null,
            $data['requestedDirection'] ?? null,
            [
                'email' => $data['supervisor_email'] ?? null,
                'password' => $data['supervisor_password'] ?? null,
                'reason' => $data['override_reason'] ?? null,
            ],
            $request->ip(),
        );

        return response()->json($result, $result['result'] === 'verified' ? 200 : 422);
    }

    public function cache(Request $request, OfflineVerificationCacheService $cache): JsonResponse
    {
        $data = $request->validate([
            'deviceId' => ['required', 'uuid'],
            'gateId' => ['nullable', 'integer', Rule::exists('gates', 'id')->where('status', 'active')],
            'pendingScans' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);
        $pendingScans = (int) ($data['pendingScans'] ?? 0);
        $terminal = ScannerTerminal::query()->firstOrNew(['device_id' => $data['deviceId']]);
        $terminal->fill([
            'actor_id' => $request->user()->id,
            'gate_id' => $data['gateId'] ?? null,
            'last_seen_at' => now(),
            'pending_scan_count' => $pendingScans,
        ]);
        if ($pendingScans === 0) {
            $terminal->last_synced_at = now();
        }
        $terminal->save();

        return response()
            ->json($cache->createSnapshot($request->user()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function syncOfflineScans(Request $request, DigitalIdVerificationService $verification): JsonResponse
    {
        $data = $request->validate([
            'events' => ['required', 'array', 'max:100'],
            'events.*.scanId' => ['required', 'uuid'],
            'events.*.deviceId' => ['required', 'uuid'],
            'events.*.actorId' => ['required', 'integer'],
            'events.*.idRef' => ['nullable', 'string', 'max:80'],
            'events.*.token' => ['nullable', 'string', 'max:4096'],
            'events.*.gateId' => ['nullable', 'integer', 'exists:gates,id'],
            'events.*.direction' => ['nullable', Rule::in(['entry', 'exit'])],
            'events.*.result' => ['required', Rule::in(['verified', 'denied'])],
            'events.*.reason' => ['nullable', 'string', 'max:80'],
            'events.*.zone' => ['required', Rule::in(['campus', 'laboratory', 'office'])],
            'events.*.location' => ['required', 'string', 'max:120'],
            'events.*.scannedAt' => ['required', 'date'],
        ]);

        $stored = $verification->storeOfflineScans($request->user(), $data['events']);

        return response()->json(['stored' => $stored]);
    }
}
