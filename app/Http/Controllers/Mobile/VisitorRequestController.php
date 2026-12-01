<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Office;
use App\Models\VisitorRegistration;
use App\Services\CredentialTokenService;
use App\Services\VisitorRegistrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VisitorRequestController extends Controller
{
    public function offices(): JsonResponse
    {
        return response()->json([
            'data' => Office::query()
                ->whereIn('code', config('visitor_pass.destination_office_codes', []))
                ->orderBy('name')
                ->get(['id', 'name', 'status']),
        ])->header('Cache-Control', 'public, max-age=300');
    }

    public function store(Request $request, VisitorRegistrationService $registrations): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'contact_number' => ['required', 'string', 'max:40'],
            'id_type' => ['required', 'in:government,school,passport,other'],
            'id_number' => ['required', 'string', 'max:100'],
            'purpose' => ['required', 'string', 'max:500'],
            'destination_office_id' => [
                'required',
                'integer',
                Rule::exists('offices', 'id')->where(fn ($query) => $query->whereIn('code', config('visitor_pass.destination_office_codes', []))),
            ],
            'visit_date' => ['required', 'date', 'after_or_equal:today', 'before_or_equal:'.today()->addDays(30)->toDateString()],
            'party_size' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $office = Office::query()->findOrFail($data['destination_office_id']);
        $officeIsClosed = $registrations->destinationOfficeIsClosed($office, $data['visit_date']);
        $registration = $registrations->register($data, $request->ip());

        return response()->json([
            'data' => [
                'tracking_code' => $registration->tracking_code,
                'status' => $registration->status,
                'visit_date' => $registration->visit_date->toDateString(),
                'office_warning' => $officeIsClosed,
            ],
        ], 201)->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $reference, CredentialTokenService $tokens): JsonResponse
    {
        $request->merge(['reference' => $reference]);
        $data = $request->validate(['reference' => ['required', 'uuid']]);
        $registration = VisitorRegistration::query()
            ->with(['destinationOffice:id,name', 'gatePass.allowedGate:id,name'])
            ->where('tracking_code', $data['reference'])
            ->firstOrFail();
        $pass = $registration->gatePass;
        $qr = null;

        if ($pass
            && $pass->status === 'active'
            && in_array($registration->status, ['approved', 'ongoing_processing', 'on_process', 'done'], true)
            && $pass->valid_from->lessThanOrEqualTo(now())
            && $pass->expires_at->isFuture()) {
            $tokenExpiresAt = min(
                $pass->expires_at->getTimestamp() + ((int) config('visitor_pass.qr_grace_days') * 86400),
                now()->addSeconds(30)->getTimestamp(),
            );
            $expiresAt = now()->setTimestamp($tokenExpiresAt);
            $qr = [
                'token' => $tokens->forGatePass($pass->id, $expiresAt),
                'expires_at' => $expiresAt->toIso8601String(),
            ];
        }

        return response()->json([
            'data' => [
                'tracking_code' => $registration->tracking_code,
                'name' => $registration->name,
                'purpose' => $registration->purpose,
                'destination' => $registration->destinationOffice?->name ?? $registration->destination,
                'visit_date' => $registration->visit_date->toDateString(),
                'status' => $registration->status,
                'remarks' => $registration->remarks,
                'gate_status' => $registration->gate_status,
                'office_status' => $registration->office_status,
                'pass' => $pass ? [
                    'status' => $pass->status,
                    'valid_from' => $pass->valid_from->toIso8601String(),
                    'expires_at' => $pass->expires_at->toIso8601String(),
                    'gate' => $pass->allowedGate?->name,
                ] : null,
                'qr' => $qr,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }
}
