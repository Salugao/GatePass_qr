<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Office;
use App\Models\User;
use App\Services\ReportExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ReportController extends Controller
{
    public function index(Request $request, ReportExportService $reports): JsonResponse
    {
        $data = $request->validate([
            'report_type' => ['required', 'string', 'max:40'],
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'location' => ['nullable', 'string', 'max:120'],
            'visitor' => ['nullable', 'string', 'max:120'],
            'office_id' => ['nullable', 'integer', 'exists:offices,id'],
            'status' => ['nullable', 'in:pending,approved,ongoing_processing,on_process,done,completed,rejected,archived'],
            'security_personnel_id' => ['nullable', 'integer', 'exists:users,id'],
            'office_personnel_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $user = $request->user();
        $reportTypes = $reports->availableTypes($user);
        if (! in_array($data['report_type'], $reportTypes, true)) {
            throw ValidationException::withMessages(['report_type' => 'This report is not available for your account.']);
        }

        $filters = array_filter($data, fn (mixed $value): bool => $value !== null && $value !== '');
        foreach (['office_id', 'security_personnel_id', 'office_personnel_id'] as $identifier) {
            if (isset($filters[$identifier])) {
                $filters[$identifier] = (int) $filters[$identifier];
            }
        }
        if ($user->role === 'office') {
            $workspace = $request->attributes->get('officeWorkspace');
            abort_unless($workspace && $workspace->status === 'active', 403);
            $filters['office_id'] = $workspace->id;
        }
        if ($user->role === 'laboratory') {
            $workspace = $request->attributes->get('laboratoryWorkspace');
            abort_unless($workspace && $workspace->status === 'active', 403);
            $filters['location'] = trim($workspace->name.' '.$workspace->room);
        }

        return response()->json([
            'report_types' => $reportTypes,
            'filter_options' => $user->role === 'administrator' ? [
                'offices' => Office::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']),
                'security_personnel' => User::query()->where('role', 'security')->where('is_active', true)->orderBy('name')->get(['id', 'name']),
                'office_personnel' => User::query()->where('role', 'office')->where('is_active', true)->orderBy('name')->get(['id', 'name']),
                'statuses' => ['pending', 'approved', 'ongoing_processing', 'on_process', 'done', 'completed', 'rejected', 'archived'],
            ] : [],
            'filters' => $filters,
            'data' => $reports->preview($user, $data['report_type'], $filters),
        ])->header('Cache-Control', 'private, no-store');
    }
}
