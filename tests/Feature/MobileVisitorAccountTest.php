<?php

use App\Models\Gate;
use App\Models\GatePass;
use App\Models\MobileAccessToken;
use App\Models\Office;
use App\Models\User;
use App\Models\Visitor;
use App\Models\VisitorRegistration;
use App\Services\CredentialTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('creates a visitor login linked to the existing visitor record and registration history', function () {
    $admin = User::factory()->create(['role' => 'administrator']);
    $visitor = Visitor::factory()->create([
        'name' => 'Returning Visitor',
        'contact_number' => '555-0100',
        'id_type' => 'passport',
        'id_number' => 'P-12345',
    ]);
    $registration = VisitorRegistration::query()->create([
        'tracking_code' => (string) Str::uuid(),
        'visitor_id' => $visitor->id,
        'name' => $visitor->name,
        'contact_number' => $visitor->contact_number,
        'id_type' => $visitor->id_type,
        'id_number' => $visitor->id_number,
        'purpose' => 'Meeting',
        'destination' => 'Guidance Services Office',
        'visit_date' => today(),
        'status' => 'pending',
    ]);

    $response = $this->actingAs($admin)->postJson(route('api.users.store'), [
        'name' => 'Returning Visitor',
        'email' => 'visitor@campus.test',
        'temporary_password' => 'TemporaryVisitor!123',
        'role' => 'visitor',
        'status' => 'active',
        'visitor_contact_number' => '555-0100',
        'visitor_id_type' => 'passport',
        'visitor_id_number' => 'P-12345',
    ])->assertCreated()
        ->assertJsonPath('data.role', 'visitor')
        ->assertJsonPath('data.visitor.id_number', 'P-12345');

    $account = User::query()->findOrFail($response->json('data.id'));
    expect($account->visitor_id)->toBe($visitor->id)
        ->and($registration->fresh()->visitor_id)->toBe($visitor->id)
        ->and(Visitor::query()->where('id_type', 'passport')->where('id_number', 'P-12345')->count())->toBe(1);
});

it('requires visitors to use the mobile login and change their temporary password before using QR features', function () {
    $visitor = Visitor::factory()->create([
        'id_type' => 'government',
        'id_number' => 'V-100',
    ]);
    $account = User::factory()->create([
        'role' => 'visitor',
        'visitor_id' => $visitor->id,
        'email' => 'mobile-visitor@campus.test',
        'password' => 'TemporaryVisitor!123',
        'must_change_password' => true,
    ]);

    $this->postJson('/login', [
        'login' => $account->email,
        'password' => 'TemporaryVisitor!123',
    ])->assertForbidden();

    $login = $this->postJson('/api/mobile/login', [
        'login' => $account->email,
        'password' => 'TemporaryVisitor!123',
    ])->assertCreated()
        ->assertJsonPath('data.role', 'visitor')
        ->assertJsonPath('data.must_change_password', true);

    $token = $login->json('access_token');
    $this->withToken($token)->getJson('/api/mobile/qr-code')->assertForbidden();
    $this->withToken($token)->putJson('/api/mobile/password', [
        'current_password' => 'TemporaryVisitor!123',
        'password' => 'PermanentVisitor!123',
        'password_confirmation' => 'PermanentVisitor!123',
    ])->assertOk()->assertJsonPath('relogin_required', true);

    $this->withToken($token)->getJson('/api/mobile/user')->assertUnauthorized();
    $account->refresh();
    expect($account->must_change_password)->toBeFalse();
});

it('returns the visitor active pass as a short-lived mobile QR token', function () {
    $visitor = Visitor::factory()->create([
        'name' => 'Pass Holder',
        'id_type' => 'school',
        'id_number' => 'SCH-200',
    ]);
    $account = User::factory()->create([
        'role' => 'visitor',
        'visitor_id' => $visitor->id,
        'email' => 'pass-holder@campus.test',
    ]);
    $login = $this->postJson('/api/mobile/login', [
        'login' => $account->email,
        'password' => 'password',
    ])->assertCreated();
    $this->withToken($login->json('access_token'))->getJson('/api/mobile/qr-code')->assertConflict();

    $office = Office::query()->where('code', 'GUIDE')->firstOrFail();
    $gate = Gate::factory()->create();
    $registration = VisitorRegistration::query()->create([
        'tracking_code' => (string) Str::uuid(),
        'visitor_id' => $visitor->id,
        'name' => $visitor->name,
        'contact_number' => $visitor->contact_number,
        'id_type' => $visitor->id_type,
        'id_number' => $visitor->id_number,
        'purpose' => 'Appointment',
        'destination' => $office->name,
        'destination_office_id' => $office->id,
        'visit_date' => today(),
        'status' => 'approved',
    ]);
    $pass = GatePass::query()->create([
        'visitor_registration_id' => $registration->id,
        'pass_uuid' => (string) Str::uuid(),
        'status' => 'active',
        'allowed_gate_id' => $gate->id,
        'allowed_gate' => $gate->name,
        'valid_from' => now()->subMinute(),
        'expires_at' => now()->addHour(),
    ]);

    $response = $this->withToken($login->json('access_token'))->getJson('/api/mobile/qr-code')->assertOk();
    $payload = app(CredentialTokenService::class)->decode($response->json('data.token'));
    $security = User::factory()->create(['role' => 'security']);
    $securityLogin = $this->postJson('/api/mobile/login', [
        'login' => $security->email,
        'password' => 'password',
    ])->assertCreated();

    $this->withToken($securityLogin->json('access_token'))->postJson('/api/mobile/qr/validate', [
        'token' => $response->json('data.token'),
    ])->assertOk()
        ->assertJsonPath('valid', true)
        ->assertJsonPath('person.user_type', 'visitor')
        ->assertJsonPath('person.purpose', 'Appointment')
        ->assertJsonPath('person.gate_status', 'not_entered')
        ->assertJsonPath('person.office_status', 'pending');

    $pass->forceFill(['entered_at' => now()])->save();
    $this->withToken($securityLogin->json('access_token'))->postJson('/api/mobile/qr/validate', [
        'token' => $response->json('data.token'),
    ])->assertOk()
        ->assertJsonPath('person.gate_status', 'inside')
        ->assertJsonPath('person.office_status', 'pending');

    $registration->forceFill(['office_status' => 'done'])->save();
    $this->withToken($securityLogin->json('access_token'))->postJson('/api/mobile/qr/validate', [
        'token' => $response->json('data.token'),
    ])->assertOk()
        ->assertJsonPath('person.gate_status', 'inside')
        ->assertJsonPath('person.office_status', 'done');

    $pass->forceFill(['exited_at' => now()])->save();
    $this->withToken($securityLogin->json('access_token'))->postJson('/api/mobile/qr/validate', [
        'token' => $response->json('data.token'),
    ])->assertOk()->assertJsonPath('person.gate_status', 'exited');

    expect($payload['type'])->toBe('gate_pass')
        ->and($payload['id'])->toBe($pass->id)
        ->and($response->json('data.visitor.user_type'))->toBe('visitor');
});

it('revokes mobile tokens when an administrator deactivates the account', function () {
    $admin = User::factory()->create(['role' => 'administrator']);
    $visitor = Visitor::factory()->create();
    $account = User::factory()->create(['role' => 'visitor', 'visitor_id' => $visitor->id]);
    $login = $this->postJson('/api/mobile/login', [
        'login' => $account->email,
        'password' => 'password',
    ])->assertCreated();

    $this->actingAs($admin)->patchJson(route('api.users.deactivate', $account))->assertOk();
    $this->withToken($login->json('access_token'))->getJson('/api/mobile/user')->assertUnauthorized();
    expect(MobileAccessToken::query()->where('user_id', $account->id)->whereNotNull('revoked_at')->exists())->toBeTrue();
});

it('lets administrators reset visitor passwords and requires a new password before QR access', function () {
    $admin = User::factory()->create(['role' => 'administrator']);
    $visitor = Visitor::factory()->create();
    $account = User::factory()->create(['role' => 'visitor', 'visitor_id' => $visitor->id]);
    $login = $this->postJson('/api/mobile/login', [
        'login' => $account->email,
        'password' => 'password',
    ])->assertCreated();

    $this->actingAs($admin)->putJson(route('api.users.password', $account), [
        'temporary_password' => 'ResetVisitor!123',
        'temporary_password_confirmation' => 'ResetVisitor!123',
    ])->assertOk()->assertJsonPath('must_change_password', true);
    $this->withToken($login->json('access_token'))->getJson('/api/mobile/user')->assertUnauthorized();

    $newLogin = $this->postJson('/api/mobile/login', [
        'login' => $account->email,
        'password' => 'ResetVisitor!123',
    ])->assertCreated()->assertJsonPath('data.must_change_password', true);
    $this->withToken($newLogin->json('access_token'))->getJson('/api/mobile/qr-code')->assertForbidden();
});
