<?php

use App\Models\AccessEvent;
use App\Models\DigitalId;
use App\Models\Gate;
use App\Models\Member;
use App\Models\Office;
use App\Models\User;
use App\Services\CredentialTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('issues an expiring encrypted QR credential for an active campus member', function () {
    $member = Member::factory()->create([
        'type' => 'student',
        'institutional_id' => 'STU-001',
        'name' => 'Student Private Name',
    ]);
    $user = User::factory()->create([
        'name' => $member->name,
        'email' => 'student@campus.test',
        'id_number' => $member->institutional_id,
        'role' => 'student',
    ]);
    $tokenResponse = $this->postJson('/api/mobile/login', [
        'login' => $user->email,
        'password' => 'password',
    ])->assertCreated();

    $response = $this->withToken($tokenResponse->json('access_token'))->getJson('/api/mobile/qr-code')->assertOk();
    $qrToken = $response->json('data.token');
    $payload = app(CredentialTokenService::class)->decode($qrToken);

    expect($payload['type'])->toBe('member_account')
        ->and($payload['id'])->toBe($user->id)
        ->and($payload['expires'])->toBeGreaterThan(now()->timestamp)
        ->and($qrToken)->not->toContain($user->name)
        ->and($qrToken)->not->toContain($user->id_number)
        ->and($response->json('data.valid_for_seconds'))->toBe(30);
});

it('allows security to validate the member QR and rejects office cross-role scans', function () {
    $member = Member::factory()->create([
        'type' => 'faculty',
        'institutional_id' => 'FAC-001',
        'name' => 'Faculty Person',
        'department' => 'Science',
    ]);
    $user = User::factory()->create([
        'name' => $member->name,
        'email' => 'faculty@campus.test',
        'id_number' => $member->institutional_id,
        'role' => 'faculty',
    ]);
    $security = User::factory()->create([
        'email' => 'security@campus.test',
        'role' => 'security',
    ]);
    $office = User::factory()->create([
        'email' => 'office@campus.test',
        'role' => 'office',
    ]);
    $workspace = Office::query()->where('code', 'GUIDE')->firstOrFail();
    $workspace->forceFill(['password_hash' => Hash::make('WorkspacePassword!123')])->save();
    $qrToken = app(CredentialTokenService::class)->forMobileAccount($user->id);
    $securityLogin = $this->postJson('/api/mobile/login', [
        'login' => $security->email,
        'password' => 'password',
    ])->assertCreated();

    $this->withToken($securityLogin->json('access_token'))->postJson('/api/mobile/qr/validate', [
        'token' => $qrToken,
    ])->assertOk()
        ->assertJsonPath('valid', true)
        ->assertJsonPath('person.id_number', $user->id_number)
        ->assertJsonPath('person.department', 'Science');

    $officeLogin = $this->postJson('/api/mobile/login', [
        'login' => $office->email,
        'password' => 'password',
        'office_id' => $workspace->id,
        'office_password' => 'WorkspacePassword!123',
    ])->assertCreated();

    $this->withToken($officeLogin->json('access_token'))->postJson('/api/mobile/qr/validate', [
        'token' => $qrToken,
    ])->assertUnprocessable()
        ->assertJsonPath('valid', false);
});

it('rejects inactive member records when issuing a QR credential', function () {
    $member = Member::factory()->create([
        'institutional_id' => 'STU-002',
        'enrollment_status' => 'inactive',
    ]);
    $user = User::factory()->create([
        'email' => 'inactive@campus.test',
        'id_number' => $member->institutional_id,
        'role' => 'student',
    ]);
    $login = $this->postJson('/api/mobile/login', [
        'login' => $user->email,
        'password' => 'password',
    ])->assertCreated();

    $this->withToken($login->json('access_token'))->getJson('/api/mobile/qr-code')->assertForbidden();
});

it('rejects legacy Digital ID QR codes while retaining their historical rows', function () {
    $holder = User::factory()->create(['role' => 'faculty', 'id_number' => 'FAC-LEGACY-01']);
    $member = Member::factory()->create([
        'institutional_id' => $holder->id_number,
        'type' => 'faculty',
    ]);
    $legacyId = DigitalId::query()->create([
        'user_id' => $holder->id,
        'member_id' => $member->id,
        'credential_uuid' => (string) Str::uuid(),
        'status' => 'active',
    ]);
    $security = User::factory()->create(['role' => 'security']);
    $gate = Gate::factory()->create();
    $legacyToken = Crypt::encryptString(json_encode([
        'type' => 'digital_id',
        'id' => $legacyId->id,
        'version' => 1,
        'expires' => now()->addSeconds(30)->timestamp,
        'nonce' => Str::random(24),
    ], JSON_THROW_ON_ERROR));

    $this->actingAs($security)->postJson(route('scanner.verify'), [
        'token' => $legacyToken,
        'zone' => 'campus',
        'location' => $gate->name,
        'gateId' => $gate->id,
        'deviceId' => (string) Str::uuid(),
        'scanId' => (string) Str::uuid(),
    ])->assertUnprocessable()
        ->assertJsonPath('message', 'Digital ID QR codes are no longer accepted. Scan a visitor pass.');

    expect($legacyId->fresh()->status)->toBe('active')
        ->and(AccessEvent::query()->where('credential_type', 'digital_id')->where('anomaly', 'digital_id_removed')->exists())->toBeTrue()
        ->and(app('router')->getRoutes()->hasNamedRoute('api.verify'))->toBeFalse();
});
