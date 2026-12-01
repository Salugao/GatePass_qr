<?php

namespace App\Http\Controllers;

use App\Enums\EnrollmentStatus;
use App\Enums\MemberType;
use App\Models\Member;
use App\Services\AuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class InstitutionalMemberController extends Controller
{
    public function index(Request $request): View
    {
        $members = Member::query()
            ->when($request->filled('q'), function ($query) use ($request): void {
                $term = $request->string('q')->trim()->toString();
                $query->where(fn ($members) => $members
                    ->where('name', 'like', '%'.$term.'%')
                    ->orWhere('institutional_id', 'like', '%'.$term.'%')
                    ->orWhere('department', 'like', '%'.$term.'%'));
            })
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(20)
            ->withQueryString();

        return view('institutional-members.index', compact('members'));
    }

    public function store(Request $request, AuditService $auditService): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'institutional_id' => ['required', 'string', 'max:80', 'unique:members,institutional_id'],
            'type' => ['required', Rule::enum(MemberType::class)],
            'department' => ['nullable', 'string', 'max:160'],
            'enrollment_status' => ['required', Rule::enum(EnrollmentStatus::class)],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $photoPath = $request->hasFile('photo') ? $this->storePhoto($request) : null;
        $member = DB::transaction(function () use ($data, $photoPath, $request, $auditService): Member {
            $member = Member::create([
                'name' => $data['name'],
                'institutional_id' => $data['institutional_id'],
                'type' => $data['type'],
                'department' => $data['department'] ?? null,
                'enrollment_status' => $data['enrollment_status'],
                'photo_url' => $photoPath,
            ]);

            $auditService->logAudit([
                'actorId' => $request->user()->id,
                'action' => 'member.created',
                'entity' => Member::class,
                'entityId' => $member->id,
                'ip' => $request->ip(),
                'metadata' => ['institutional_id' => $member->institutional_id, 'type' => $member->type->value],
            ]);

            return $member;
        });

        return redirect()->route('institutional-members.show', $member)->with('status', 'Institutional member created.');
    }

    public function show(Member $member): View
    {
        $member->load('user');
        $photoExists = is_string($member->photo_url) && Storage::disk('local')->exists($member->photo_url);

        return view('institutional-members.show', compact('member', 'photoExists'));
    }

    public function update(Request $request, Member $member, AuditService $auditService): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'type' => ['required', Rule::enum(MemberType::class)],
            'department' => ['nullable', 'string', 'max:160'],
            'enrollment_status' => ['required', Rule::enum(EnrollmentStatus::class)],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $linkedUser = $member->user;
        if ($linkedUser && $data['type'] !== $member->type->value) {
            throw ValidationException::withMessages([
                'type' => 'Update the linked account role before changing the member type.',
            ]);
        }

        $previousPhotoPath = $member->photo_url;
        $photoWasUploaded = $request->hasFile('photo');
        $photoPath = $photoWasUploaded ? $this->storePhoto($request) : $previousPhotoPath;

        DB::transaction(function () use ($member, $linkedUser, $data, $photoPath, $photoWasUploaded, $request, $auditService): void {
            $member->update([
                'name' => $data['name'],
                'type' => $data['type'],
                'department' => $data['department'] ?? null,
                'enrollment_status' => $data['enrollment_status'],
                'photo_url' => $photoPath,
            ]);

            if ($linkedUser) {
                $linkedUser->update(['name' => $data['name'], 'department' => $data['department'] ?? null]);
            }

            $auditService->logAudit([
                'actorId' => $request->user()->id,
                'action' => 'member.updated',
                'entity' => Member::class,
                'entityId' => $member->id,
                'ip' => $request->ip(),
                'metadata' => ['enrollment_status' => $member->enrollment_status->value],
            ]);

            if ($photoWasUploaded) {
                $auditService->logAudit([
                    'actorId' => $request->user()->id,
                    'action' => 'member.photo_updated',
                    'entity' => Member::class,
                    'entityId' => $member->id,
                    'ip' => $request->ip(),
                    'metadata' => null,
                ]);
            }
        });

        if ($previousPhotoPath && $photoPath !== $previousPhotoPath) {
            Storage::disk('local')->delete($previousPhotoPath);
        }

        return back()->with('status', 'Institutional member updated.');
    }

    public function photo(Request $request, Member $member): BinaryFileResponse
    {
        abort_unless(
            in_array($request->user()->role, ['administrator', 'security', 'laboratory', 'office'], true)
                || $request->user()->member?->is($member),
            403,
        );
        abort_if(! $member->photo_url || ! Storage::disk('local')->exists($member->photo_url), 404);

        $response = response()->file(Storage::disk('local')->path($member->photo_url));
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private function storePhoto(Request $request): string
    {
        $photoPath = $request->file('photo')->store('institutional-members/photos', 'local');

        if (! is_string($photoPath)) {
            throw new RuntimeException('The institutional photo could not be stored.');
        }

        return $photoPath;
    }
}
