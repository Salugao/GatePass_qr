<?php

namespace App\Http\Controllers;

use App\Enums\EnrollmentStatus;
use App\Enums\MemberType;
use App\Enums\UserStatus;
use App\Models\Member;
use App\Models\User;
use App\Models\Visitor;
use App\Services\AuditService;
use App\Services\DigitalIdManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MemberController extends Controller
{
    public function index(Request $request, AuditService $auditService): View|JsonResponse
    {
        $query = User::query()->with(['member', 'visitor', 'digitalIds' => fn ($ids) => $ids->latest()->limit(1), 'zoneAuthorizations'])
            ->whereIn('role', ['administrator', 'security', 'laboratory', 'office', 'student', 'faculty', 'staff', 'visitor'])
            ->latest();

        if ($request->filled('q')) {
            $term = $request->string('q')->trim()->toString();
            $query->where(fn ($users) => $users->where('name', 'like', '%'.$term.'%')
                ->orWhere('email', 'like', '%'.$term.'%')
                ->orWhere('id_number', 'like', '%'.$term.'%')
                ->orWhereHas('visitor', fn ($visitors) => $visitors->where('contact_number', 'like', '%'.$term.'%')->orWhere('id_number', 'like', '%'.$term.'%')));
        }

        $accounts = $query->paginate(20)->withQueryString();

        $auditService->logAudit([
            'actorId' => $request->user()->id,
            'action' => 'account.listed',
            'entity' => User::class,
            'entityId' => null,
            'ip' => $request->ip(),
            'metadata' => null,
        ]);

        if ($this->wantsJson($request)) {
            $accounts->through(fn (User $user) => $this->accountData($user));

            return response()->json($accounts);
        }

        return view('members.index', ['members' => $accounts]);
    }

    public function show(Request $request, User $user, AuditService $auditService): JsonResponse
    {
        $auditService->logAudit([
            'actorId' => $request->user()->id,
            'action' => 'account.viewed',
            'entity' => User::class,
            'entityId' => $user->id,
            'ip' => $request->ip(),
            'metadata' => null,
        ]);

        return response()->json(['data' => $this->accountData($user)]);
    }

    public function store(Request $request, AuditService $auditService): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'temporary_password' => ['required', 'string', 'min:12', 'max:128'],
            'id_number' => ['nullable', 'required_if:role,student,faculty,staff', 'string', 'max:80', 'unique:users,id_number'],
            'role' => ['required', 'in:administrator,security,laboratory,office,student,faculty,staff,visitor'],
            'status' => ['nullable', 'in:active,suspended,disabled'],
            'department' => ['nullable', 'required_if:role,student,faculty,staff', 'string', 'max:160'],
            'photo' => ['nullable', 'required_if:role,student,faculty,staff', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'visitor_contact_number' => ['nullable', 'required_if:role,visitor', 'string', 'max:40'],
            'visitor_id_type' => ['nullable', 'required_if:role,visitor', 'in:government,school,passport,other'],
            'visitor_id_number' => ['nullable', 'required_if:role,visitor', 'string', 'max:100'],
            'zones' => ['nullable', 'array'],
            'zones.*' => ['in:laboratory,office'],
        ]);

        $status = UserStatus::from($data['status'] ?? UserStatus::Active->value);
        $user = DB::transaction(function () use ($request, $data, $status, $auditService): User {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'id_number' => $data['id_number'] ?? null,
                'role' => $data['role'],
                'department' => $data['department'] ?? null,
                'photo_path' => $request->hasFile('photo') ? $request->file('photo')->storePublicly('member-photos', 'public') : null,
                'password' => $data['temporary_password'],
                'must_change_password' => true,
                'status' => $status,
                'is_active' => $status === UserStatus::Active,
            ]);

            foreach (in_array($data['role'], ['student', 'faculty', 'staff'], true) ? ($data['zones'] ?? []) : [] as $zone) {
                $user->zoneAuthorizations()->create(['zone' => $zone, 'granted_by' => $request->user()->id]);
            }

            $this->syncInstitutionalMember($user);
            $this->syncVisitorAccount($user, $data);

            $auditService->logAudit([
                'actorId' => $request->user()->id,
                'action' => 'account.created',
                'entity' => User::class,
                'entityId' => $user->id,
                'ip' => $request->ip(),
                'metadata' => ['role' => $user->role, 'status' => $user->status->value],
            ]);

            return $user;
        });

        if ($this->wantsJson($request)) {
            return response()->json(['data' => $this->accountData($user)], 201);
        }

        return back()->with('status', 'Account created. Set a temporary password with the user before their first sign-in.');
    }

    public function update(
        Request $request,
        User $user,
        AuditService $auditService,
        DigitalIdManagementService $digitalIds,
    ): RedirectResponse|JsonResponse {
        $institutionalMember = $user->member;
        $institutionalIdRule = Rule::unique('members', 'institutional_id');
        if ($institutionalMember) {
            $institutionalIdRule->ignore($institutionalMember->id);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,'.$user->id],
            'id_number' => ['nullable', 'required_if:role,student,faculty,staff', 'string', 'max:80', 'unique:users,id_number,'.$user->id, $institutionalIdRule],
            'role' => ['required', 'in:administrator,security,laboratory,office,student,faculty,staff,visitor'],
            'status' => ['required', 'in:active,suspended,disabled'],
            'department' => ['nullable', 'required_if:role,student,faculty,staff', 'string', 'max:160'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'visitor_contact_number' => ['nullable', 'required_if:role,visitor', 'string', 'max:40'],
            'visitor_id_type' => ['nullable', 'required_if:role,visitor', 'in:government,school,passport,other'],
            'visitor_id_number' => ['nullable', 'required_if:role,visitor', 'string', 'max:100'],
            'zones' => ['nullable', 'array'],
            'zones.*' => ['in:laboratory,office'],
        ]);

        $status = UserStatus::from($data['status']);
        $deactivatesLastAdmin = $user->role === 'administrator'
            && ($data['role'] !== 'administrator' || $status !== UserStatus::Active)
            && User::query()->where('role', 'administrator')->where('is_active', true)->count() <= 1;

        abort_if($deactivatesLastAdmin, 422, 'The last active administrator cannot be deactivated or reassigned.');
        abort_if(
            $request->user()->is($user) && ($data['role'] !== 'administrator' || $status !== UserStatus::Active),
            422,
            'You cannot deactivate or reassign your own administrator account.',
        );

        if ($user->role !== $data['role'] && $this->hasActiveAuthenticatedSession($user)) {
            $auditService->logAudit([
                'actorId' => $request->user()->id,
                'action' => 'account.role_change_blocked',
                'entity' => User::class,
                'entityId' => $user->id,
                'ip' => $request->ip(),
                'metadata' => ['requested_role' => $data['role']],
            ]);

            abort(409, 'Role changes are blocked while the account has an active authenticated session.');
        }

        DB::transaction(function () use ($request, $user, $data, $status, $auditService, $institutionalMember, $digitalIds): void {
            $user->update([
                'name' => $data['name'],
                'email' => $data['email'],
                'id_number' => $data['id_number'] ?? null,
                'role' => $data['role'],
                'department' => $data['department'] ?? null,
                'status' => $status,
                'is_active' => $status === UserStatus::Active,
                'photo_path' => $request->hasFile('photo') ? $request->file('photo')->storePublicly('member-photos', 'public') : ($data['role'] === $user->role ? $user->photo_path : null),
            ]);

            $user->zoneAuthorizations()->delete();
            foreach (in_array($user->role, ['student', 'faculty', 'staff'], true) ? ($data['zones'] ?? []) : [] as $zone) {
                $user->zoneAuthorizations()->create(['zone' => $zone, 'granted_by' => $request->user()->id]);
            }

            $this->syncInstitutionalMember($user, $institutionalMember);
            $this->syncVisitorAccount($user, $data);

            if (! $user->is_active || ! in_array($user->role, ['student', 'faculty', 'staff'], true)) {
                foreach ($user->digitalIds()->where('status', 'active')->get() as $digitalId) {
                    $digitalIds->update($digitalId, [
                        'status' => 'revoked',
                        'valid_until' => $digitalId->valid_until?->toDateTimeString(),
                    ], $request->user(), $request->ip());
                }
            }

            if (! $user->is_active) {
                $this->invalidateAuthenticatedSessions($user);
            }

            $auditService->logAudit([
                'actorId' => $request->user()->id,
                'action' => 'account.updated',
                'entity' => User::class,
                'entityId' => $user->id,
                'ip' => $request->ip(),
                'metadata' => ['role' => $user->role, 'status' => $user->status->value],
            ]);
        });

        if ($this->wantsJson($request)) {
            return response()->json(['data' => $this->accountData($user->fresh())]);
        }

        return back()->with('status', 'Account updated.');
    }

    public function deactivate(
        Request $request,
        User $user,
        AuditService $auditService,
        DigitalIdManagementService $digitalIds,
    ): RedirectResponse|JsonResponse {
        abort_if($request->user()->is($user), 422, 'You cannot deactivate your own administrator account.');

        $isLastAdministrator = $user->role === 'administrator'
            && $user->is_active
            && User::query()->where('role', 'administrator')->where('is_active', true)->count() <= 1;
        abort_if($isLastAdministrator, 422, 'The last active administrator cannot be deactivated.');

        DB::transaction(function () use ($request, $user, $auditService, $digitalIds): void {
            $user->update(['status' => UserStatus::Disabled]);
            foreach ($user->digitalIds()->where('status', 'active')->get() as $digitalId) {
                $digitalIds->update($digitalId, [
                    'status' => 'revoked',
                    'valid_until' => $digitalId->valid_until?->toDateTimeString(),
                ], $request->user(), $request->ip());
            }
            $this->invalidateAuthenticatedSessions($user);

            $auditService->logAudit([
                'actorId' => $request->user()->id,
                'action' => 'account.deactivated',
                'entity' => User::class,
                'entityId' => $user->id,
                'ip' => $request->ip(),
                'metadata' => ['status' => UserStatus::Disabled->value],
            ]);
        });

        if ($this->wantsJson($request)) {
            return response()->json(['data' => $this->accountData($user->fresh())]);
        }

        return back()->with('status', 'Account deactivated.');
    }

    public function resetPassword(Request $request, User $user, AuditService $auditService): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'temporary_password' => ['required', 'string', 'min:12', 'max:128', 'confirmed'],
        ]);

        DB::transaction(function () use ($request, $user, $data, $auditService): void {
            $user->forceFill([
                'password' => $data['temporary_password'],
                'must_change_password' => true,
                'failed_attempts' => 0,
                'locked_until' => null,
            ])->save();
            $this->invalidateAuthenticatedSessions($user);
            $auditService->logAudit([
                'actorId' => $request->user()->id,
                'action' => 'account.password_reset',
                'entity' => User::class,
                'entityId' => $user->id,
                'ip' => $request->ip(),
                'metadata' => ['role' => $user->role],
            ]);
        });

        if ($this->wantsJson($request)) {
            return response()->json(['data' => $this->accountData($user->fresh()), 'must_change_password' => true]);
        }

        return back()->with('status', 'Temporary password reset. The account must set a new password at next sign-in.');
    }

    private function hasActiveAuthenticatedSession(User $user): bool
    {
        $lastActivityCutoff = now()->subMinutes((int) config('session.lifetime'))->timestamp;

        $hasWebSession = DB::connection(config('session.connection'))
            ->table(config('session.table'))
            ->where('user_id', $user->id)
            ->where('last_activity', '>=', $lastActivityCutoff)
            ->exists();

        return $hasWebSession || $user->mobileAccessTokens()
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->exists();
    }

    private function invalidateAuthenticatedSessions(User $user): void
    {
        DB::connection(config('session.connection'))
            ->table(config('session.table'))
            ->where('user_id', $user->id)
            ->delete();

        $user->mobileAccessTokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    /** @param array<string, mixed> $data */
    private function syncVisitorAccount(User $user, array $data): void
    {
        if ($user->role !== 'visitor') {
            if ($user->visitor_id !== null) {
                $user->forceFill(['visitor_id' => null])->save();
            }

            return;
        }

        $matchingVisitors = Visitor::query()
            ->where('id_type', $data['visitor_id_type'])
            ->where('id_number', $data['visitor_id_number'])
            ->lockForUpdate()
            ->get();

        if ($matchingVisitors->isNotEmpty() && User::query()
            ->whereIn('visitor_id', $matchingVisitors->modelKeys())
            ->where('id', '!=', $user->id)
            ->exists()) {
            throw ValidationException::withMessages(['visitor_id_number' => 'A visitor account already exists for this identification document.']);
        }

        $visitor = $matchingVisitors->first();
        if ($visitor) {
            $visitor->update([
                'name' => $user->name,
                'contact_number' => $data['visitor_contact_number'],
            ]);
        } else {
            $visitor = Visitor::query()->create([
                'name' => $user->name,
                'contact_number' => $data['visitor_contact_number'],
                'id_type' => $data['visitor_id_type'],
                'id_number' => $data['visitor_id_number'],
            ]);
        }

        $user->forceFill(['visitor_id' => $visitor->id])->save();
    }

    private function syncInstitutionalMember(User $user, ?Member $institutionalMember = null): void
    {
        if (! in_array($user->role, ['student', 'faculty', 'staff'], true) || ! $user->id_number) {
            return;
        }

        $institutionalMember ??= Member::query()->firstOrNew(['institutional_id' => $user->id_number]);
        $isNewMember = ! $institutionalMember->exists;
        $institutionalMember->fill([
            'institutional_id' => $user->id_number,
            'type' => MemberType::from($user->role),
            'name' => $user->name,
            'department' => $user->department,
        ]);

        if ($isNewMember) {
            $institutionalMember->enrollment_status = EnrollmentStatus::Active;
        }

        $institutionalMember->save();
    }

    private function wantsJson(Request $request): bool
    {
        return $request->is('api/*') || $request->expectsJson();
    }

    /**
     * @return array{id: int, name: string, role: string, email: string, status: string, created_at: string|null, updated_at: string|null}
     */
    private function accountData(User $user): array
    {
        $visitor = $user->visitor;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'role' => $user->role,
            'email' => $user->email,
            'status' => $user->status->value,
            'visitor' => $visitor ? [
                'contact_number' => $visitor->contact_number,
                'id_type' => $visitor->id_type,
                'id_number' => $visitor->id_number,
            ] : null,
            'created_at' => $user->created_at?->toIso8601String(),
            'updated_at' => $user->updated_at?->toIso8601String(),
        ];
    }
}
