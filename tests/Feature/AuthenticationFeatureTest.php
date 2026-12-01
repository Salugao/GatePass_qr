<?php

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('signs in with email and writes a successful authentication audit entry', function () {
    $user = User::factory()->create([
        'email' => 'personnel@campus.test',
        'password' => 'StrongPassword!123',
        'role' => 'staff',
    ]);

    $this->post(route('login.store'), [
        'login' => 'PERSONNEL@CAMPUS.TEST',
        'password' => 'StrongPassword!123',
    ])
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($user);
    expect(AuditLog::where('action', 'auth.login_succeeded')->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('rejects invalid credentials without changing authentication state', function () {
    $user = User::factory()->create([
        'email' => 'personnel@campus.test',
        'password' => 'StrongPassword!123',
    ]);

    $this->post(route('login.store'), [
        'login' => $user->email,
        'password' => 'WrongPassword!123',
    ])
        ->assertSessionHasErrors('login');

    $this->assertGuest();
    expect(AuditLog::where('action', 'auth.login_failed')->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('rejects an unknown login without revealing which accounts exist', function () {
    $this->post(route('login.store'), [
        'login' => 'unknown@campus.test',
        'password' => 'StrongPassword!123',
    ])
        ->assertSessionHasErrors(['login' => 'The provided credentials are incorrect.']);

    $this->assertGuest();
});

it('blocks disabled accounts', function () {
    $user = User::factory()->create([
        'email' => 'disabled@campus.test',
        'password' => 'StrongPassword!123',
        'is_active' => false,
    ]);

    $this->post(route('login.store'), [
        'login' => $user->email,
        'password' => 'StrongPassword!123',
    ])
        ->assertSessionHasErrors(['login' => 'Account Disabled']);

    $this->assertGuest();
    expect(AuditLog::where('action', 'auth.disabled_login_attempt')->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('locks an account for 15 minutes after five consecutive failed passwords', function () {
    $this->travelTo(now());
    $user = User::factory()->create([
        'email' => 'locked@campus.test',
        'password' => 'StrongPassword!123',
        'role' => 'staff',
    ]);

    foreach (range(1, 5) as $attempt) {
        $this->post(route('login.store'), [
            'login' => $user->email,
            'password' => 'WrongPassword!123',
        ])
            ->assertSessionHasErrors('login');
    }

    $this->post(route('login.store'), [
        'login' => $user->email,
        'password' => 'StrongPassword!123',
    ])
        ->assertSessionHasErrors(['login']);

    expect(AuditLog::where('action', 'auth.account_locked')->where('subject_id', $user->id)->exists())->toBeTrue();

    $this->travel(16)->minutes();

    $this->post(route('login.store'), [
        'login' => $user->email,
        'password' => 'StrongPassword!123',
    ])
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($user);
});

it('clears failed attempts after a successful login', function () {
    $user = User::factory()->create([
        'email' => 'recovered@campus.test',
        'password' => 'StrongPassword!123',
        'role' => 'staff',
    ]);

    $this->post(route('login.store'), [
        'login' => $user->email,
        'password' => 'WrongPassword!123',
    ])
        ->assertSessionHasErrors('login');

    $this->post(route('login.store'), [
        'login' => $user->email,
        'password' => 'StrongPassword!123',
    ])
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($user);
});

it('expires an authenticated session after 30 minutes of inactivity', function () {
    $this->travelTo(now());
    $user = User::factory()->create(['role' => 'security']);

    $this->actingAs($user);
    $this->withSession(['auth.last_activity_at' => now()->subMinutes(31)->timestamp])
        ->get(route('dashboard'))
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('login');

    $this->assertGuest();
    expect(AuditLog::where('action', 'auth.session_expired')->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('forces a password change before granting dashboard access', function () {
    $user = User::factory()->create([
        'role' => 'security',
        'password' => 'TemporaryPassword!123',
        'must_change_password' => true,
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertRedirect(route('password.edit'));

    $this->put(route('password.update'), [
        'current_password' => 'TemporaryPassword!123',
        'password' => 'NewStrongPassword!123',
        'password_confirmation' => 'NewStrongPassword!123',
    ])
        ->assertRedirect(route('dashboard'));

    expect($user->fresh()->must_change_password)->toBeFalse()
        ->and(Hash::check('NewStrongPassword!123', $user->fresh()->password))->toBeTrue()
        ->and(AuditLog::where('action', 'auth.password_changed')->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('logs out and audits the logout action', function () {
    $user = User::factory()->create(['role' => 'security']);

    $this->actingAs($user)
        ->post(route('logout'))
        ->assertRedirect(route('login'));

    $this->assertGuest();
    expect(AuditLog::where('action', 'auth.logout')->where('subject_id', $user->id)->exists())->toBeTrue();
});
