<?php

namespace App\Http\Controllers;

use App\Services\OccupancyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class OccupancyController extends Controller
{
    public function index(Request $request, OccupancyService $occupancy): View
    {
        $filters = $request->validate([
            'member_type' => ['nullable', Rule::in(['student', 'faculty', 'staff'])],
            'department' => ['nullable', 'string', 'max:120'],
            'gate_id' => ['nullable', 'integer', 'exists:gates,id'],
        ]);

        return view('occupancy.index', $occupancy->dashboard($filters));
    }

    public function data(Request $request, OccupancyService $occupancy): JsonResponse
    {
        $filters = $request->validate([
            'member_type' => ['nullable', Rule::in(['student', 'faculty', 'staff'])],
            'department' => ['nullable', 'string', 'max:120'],
            'gate_id' => ['nullable', 'integer', 'exists:gates,id'],
        ]);

        return response()
            ->json($occupancy->snapshot($filters))
            ->header('Cache-Control', 'private, no-store');
    }

    public function reset(Request $request, OccupancyService $occupancy): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ]);

        $clearedCount = $occupancy->emergencyReset(
            $request->user()->id,
            trim($data['reason']),
            $request->ip(),
        );

        return back()->with('status', "Occupancy reset recorded; {$clearedCount} on-campus record(s) were closed.");
    }
}
