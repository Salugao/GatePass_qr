<?php

use App\Models\AuditLog;
use App\Models\DigitalId;
use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('authenticates through the API and returns an http only session cookie', function () {
    config(['session.secure' => true]);
    $user = User::factory()->create([
        'email' => 'security@campus.test',
        'password' => 'StrongPassword!123',
        'role' => 'staff',
    ]);

    $response = $this->postJson('/api/login', [
        'login' => $user->email,
        'password' => 'StrongPassword!123',
    ]);

    $response->assertOk()
        ->assertJsonPath('data.role', 'staff')
        ->assertJsonPath('redirect', route('dashboard'));

    $sessionCookie = collect($response->headers->getCookies())
        ->first(fn ($cookie) => $cookie->getName() === config('session.cookie'));

    expect($sessionCookie)->not->toBeNull()
        ->and($sessionCookie->isHttpOnly())->toBeTrue()
        ->and($sessionCookie->isSecure())->toBeTrue();

    $this->postJson('/api/logout')->assertOk()->assertJsonPath('message', 'Logged out.');
    $this->assertGuest();
});

it('returns the same generic API error for an unknown account and a wrong password', function () {
    $user = User::factory()->create([
        'email' => 'known@campus.test',
        'password' => 'StrongPassword!123',
    ]);

    $wrongPassword = $this->postJson('/api/login', [
        'login' => $user->email,
        'password' => 'WrongPassword!123',
    ])->assertUnauthorized();

    $unknownAccount = $this->postJson('/api/login', [
        'login' => 'unknown@campus.test',
        'password' => 'StrongPassword!123',
    ])->assertUnauthorized();

    expect($wrongPassword->json('message'))->toBe('The provided credentials are incorrect.')
        ->and($unknownAccount->json('message'))->toBe($wrongPassword->json('message'));
});

it('reports a disabled account without authenticating it', function () {
    $user = User::factory()->create([
        'email' => 'disabled@campus.test',
        'password' => 'StrongPassword!123',
        'is_active' => false,
    ]);

    $this->postJson('/api/login', [
        'login' => $user->email,
        'password' => 'StrongPassword!123',
    ])->assertForbidden()->assertJsonPath('message', 'Account Disabled');

    $this->assertGuest();
    expect(AuditLog::where('action', 'auth.disabled_login_attempt')->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('allows administrators to create view update and deactivate accounts with audit events', function () {
    $admin = User::factory()->create(['role' => 'administrator']);
    $this->actingAs($admin);

    $created = $this->postJson(route('api.users.store'), [
        'name' => 'Guard One',
        'email' => 'guard.one@campus.test',
        'temporary_password' => 'StrongPassword!123',
        'role' => 'security',
        'status' => 'active',
    ])->assertCreated()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonStructure(['data' => ['created_at', 'updated_at']]);

    $userId = $created->json('data.id');

    $this->getJson(route('api.users.index'))
        ->assertOk()
        ->assertJsonFragment(['email' => 'guard.one@campus.test']);

    $this->getJson(route('api.users.show', $userId))
        ->assertOk()
        ->assertJsonPath('data.name', 'Guard One');

    $this->putJson(route('api.users.update', $userId), [
        'name' => 'Guard One Updated',
        'email' => 'guard.one@campus.test',
        'role' => 'office',
        'status' => 'suspended',
    ])->assertOk()->assertJsonPath('data.status', 'suspended');

    DB::table('sessions')->insert([
        'id' => (string) Str::uuid(),
        'user_id' => $userId,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'test',
        'payload' => '',
        'last_activity' => now()->timestamp,
    ]);

    $this->patchJson(route('api.users.deactivate', $userId))
        ->assertOk()
        ->assertJsonPath('data.status', 'disabled');

    expect(User::findOrFail($userId)->is_active)->toBeFalse()
        ->and(DB::table('sessions')->where('user_id', $userId)->exists())->toBeFalse()
        ->and(AuditLog::whereIn('action', [
            'account.created',
            'account.listed',
            'account.viewed',
            'account.updated',
            'account.deactivated',
        ])->where('actor_id', $admin->id)->count())->toBe(5);
});

it('links new student accounts to institutional member records', function () {
    Storage::fake('public');
    $admin = User::factory()->create(['role' => 'administrator']);

    $response = $this->actingAs($admin)->postJson(route('api.users.store'), [
        'name' => 'Institutional Student',
        'email' => 'student.link@campus.test',
        'temporary_password' => 'StrongPassword!123',
        'role' => 'student',
        'status' => 'active',
        'id_number' => 'ST-LINK-01',
        'department' => 'Science',
        'photo' => UploadedFile::fake()->create('portrait.jpg', 10, 'image/jpeg'),
    ])->assertCreated();

    $member = Member::where('institutional_id', 'ST-LINK-01')->firstOrFail();

    expect($member->name)->toBe('Institutional Student')
        ->and($member->type->value)->toBe('student')
        ->and($member->user->id)->toBe($response->json('data.id'))
        ->and($member->photo_url)->toBeNull();
});

it('rejects duplicate email and institutional username with field errors', function () {
    $admin = User::factory()->create(['role' => 'administrator']);
    User::factory()->create([
        'email' => 'existing@campus.test',
        'id_number' => 'ST-0025',
    ]);

    $this->actingAs($admin)->postJson(route('api.users.store'), [
        'name' => 'Duplicate Account',
        'email' => 'existing@campus.test',
        'temporary_password' => 'StrongPassword!123',
        'role' => 'security',
        'id_number' => 'ST-0025',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['email', 'id_number'])
        ->assertJsonPath('errors.email.0', 'The email has already been taken.')
        ->assertJsonPath('errors.id_number.0', 'The id number has already been taken.');
});

it('returns required-field errors and highlights the account form fields', function () {
    $admin = User::factory()->create(['role' => 'administrator']);
    $this->actingAs($admin);

    $this->postJson(route('api.users.store'), [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name', 'email', 'temporary_password', 'role']);

    $this->followingRedirects()->from(route('members.index'))->post(route('members.store'), [])
        ->assertOk()
        ->assertSee('aria-invalid="true"', false)
        ->assertSee('The name field is required.');
});

it('prevents an administrator from deactivating their own account', function () {
    $admin = User::factory()->create(['role' => 'administrator']);

    $this->actingAs($admin)->patchJson(route('api.users.deactivate', $admin))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'You cannot deactivate your own administrator account.');

    $this->assertAuthenticatedAs($admin);
    expect($admin->fresh()->is_active)->toBeTrue();
});

it('denies existing sessions after account deactivation', function () {
    $user = User::factory()->create(['role' => 'security']);
    $this->actingAs($user);

    $user->update(['status' => 'disabled']);

    $this->getJson(route('api.users.index'))
        ->assertForbidden()
        ->assertJsonPath('message', 'Account Disabled');

    $this->assertGuest();
    expect(AuditLog::where('action', 'auth.disabled_session_rejected')->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('revokes a holder Digital ID when the holder account is deactivated', function () {
    $admin = User::factory()->create(['role' => 'administrator']);
    $holder = User::factory()->create(['role' => 'student', 'id_number' => 'ST-REVOKE']);
    $digitalId = DigitalId::create([
        'user_id' => $holder->id,
        'credential_uuid' => (string) Str::uuid(),
        'status' => 'active',
        'token_version' => 1,
    ]);

    $this->actingAs($admin)->patchJson(route('api.users.deactivate', $holder))->assertOk();

    expect($digitalId->fresh()->status)->toBe('revoked')
        ->and($digitalId->fresh()->token_version)->toBe(2)
        ->and(AuditLog::where('action', 'digital_id.revoked')->where('subject_id', $digitalId->id)->exists())->toBeTrue();
});

it('enforces and completes mandatory password changes through the API', function () {
    $user = User::factory()->create([
        'role' => 'security',
        'password' => 'TemporaryPassword!123',
        'must_change_password' => true,
    ]);

    $this->actingAs($user)->getJson(route('api.users.index'))
        ->assertForbidden()
        ->assertJsonPath('message', 'A password change is required before accessing this resource.');

    $this->putJson('/api/password/change', [
        'current_password' => 'TemporaryPassword!123',
        'password' => 'NewStrongPassword!123',
        'password_confirmation' => 'NewStrongPassword!123',
    ])->assertOk();

    expect($user->fresh()->must_change_password)->toBeFalse()
        ->and(Hash::check('NewStrongPassword!123', $user->fresh()->password))->toBeTrue();
});

it('blocks role changes while the account has an active authenticated session', function () {
    $admin = User::factory()->create(['role' => 'administrator']);
    $target = User::factory()->create(['role' => 'security']);
    DB::table('sessions')->insert([
        'id' => (string) Str::uuid(),
        'user_id' => $target->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'test',
        'payload' => '',
        'last_activity' => now()->timestamp,
    ]);

    $this->actingAs($admin)->putJson(route('api.users.update', $target), [
        'name' => $target->name,
        'email' => $target->email,
        'role' => 'office',
        'status' => 'active',
    ])->assertStatus(409);

    expect($target->fresh()->role)->toBe('security')
        ->and(AuditLog::where('action', 'account.role_change_blocked')->where('subject_id', $target->id)->exists())->toBeTrue();
});

it('restricts account APIs to administrators and exposes no delete endpoint', function () {
    $security = User::factory()->create(['role' => 'security']);
    $account = User::factory()->create(['role' => 'office']);

    $this->actingAs($security)->getJson(route('api.users.index'))->assertForbidden();

    $admin = User::factory()->create(['role' => 'administrator']);
    $this->actingAs($admin)->deleteJson('/api/users/'.$account->id)->assertMethodNotAllowed();
});
