<?php

namespace App\Http\Controllers;

use App\Models\AccessEvent;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class AccessLogController extends Controller
{
    public function index(Request $request): View
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'id_number' => ['nullable', 'string', 'max:120'],
            'location' => ['nullable', 'string', 'max:120'],
            'zone' => ['nullable', 'in:campus,laboratory,office'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'result' => ['nullable', 'in:allowed,denied'],
        ]);

        $query = AccessEvent::query()
            ->with([
                'user:id,name,id_number',
                'visitorRegistration:id,name,id_number',
                'digitalId.member:id,name,institutional_id',
                'actor:id,name',
            ])
            ->orderByDesc('scanned_at')
            ->orderByDesc('id');
        $roleZone = match ($request->user()->role) {
            'security' => 'campus',
            'laboratory' => 'laboratory',
            'office' => 'office',
            default => null,
        };

        if ($roleZone) {
            $query->where('zone', $roleZone);
        } elseif (! empty($data['zone'])) {
            $query->where('zone', $data['zone']);
        }

        if ($request->user()->role === 'office') {
            $workspace = $request->attributes->get('officeWorkspace');
            abort_unless($workspace, 403);
            $query->whereIn('location', array_filter([
                $workspace->name,
                trim($workspace->name.' '.$workspace->room),
            ]));
        }

        if ($request->user()->role === 'laboratory') {
            $workspace = $request->attributes->get('laboratoryWorkspace');
            abort_unless($workspace, 403);
            $query->where('zone', 'laboratory')->where('actor_id', $request->user()->id);
        }

        if (! empty($data['from'])) {
            $query->where('scanned_at', '>=', Carbon::parse($data['from'])->startOfDay());
        }
        if (! empty($data['to'])) {
            $query->where('scanned_at', '<=', Carbon::parse($data['to'])->endOfDay());
        }
        if (! empty($data['result'])) {
            $query->where('result', $data['result']);
        }
        if (! empty($data['name'])) {
            $name = $data['name'];
            $query->where(function ($events) use ($name): void {
                $events->whereHas('user', fn ($users) => $users->where('name', 'like', '%'.$name.'%'))
                    ->orWhereHas('visitorRegistration', fn ($visitors) => $visitors->where('name', 'like', '%'.$name.'%'))
                    ->orWhereHas('digitalId.member', fn ($members) => $members->where('name', 'like', '%'.$name.'%'));
            });
        }

        if (! empty($data['id_number'])) {
            $idNumber = $data['id_number'];
            $query->where(function ($events) use ($idNumber): void {
                $events->whereHas('user', fn ($users) => $users->where('id_number', 'like', '%'.$idNumber.'%'))
                    ->orWhereHas('visitorRegistration', fn ($visitors) => $visitors->where('id_number', 'like', '%'.$idNumber.'%'))
                    ->orWhereHas('digitalId.member', fn ($members) => $members->where('institutional_id', 'like', '%'.$idNumber.'%'));
            });
        }

        if (! empty($data['location'])) {
            $location = $data['location'];
            $query->where('location', 'like', '%'.$location.'%');
        }

        $matchedCount = (clone $query)->count();
        $capped = $matchedCount > 1000;
        $total = min($matchedCount, 1000);
        $perPage = 50;
        $page = max(1, (int) $request->input('page', 1));
        $offset = ($page - 1) * $perPage;
        $remaining = max(0, 1000 - $offset);
        $items = $remaining > 0
            ? (clone $query)->offset($offset)->limit(min($perPage, $remaining))->get()
            : collect();
        $events = new LengthAwarePaginator($items, $total, $perPage, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);

        return view('logs.index', [
            'events' => $events,
            'capped' => $capped,
            'matchedCount' => $matchedCount,
            'activeZone' => $roleZone ?? ($data['zone'] ?? ''),
        ]);
    }
}
