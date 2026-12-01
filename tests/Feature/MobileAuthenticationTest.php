<?php

use App\Models\Laboratory;
use App\Models\MobileAccessToken;
use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('provides only active scanner workspaces for mobile sign in', function () {
    $laboratory = Laboratory::factory()->create(['status' => 'active']);
    $inactiveLaboratory = Laboratory::factory()->create(['status' => 'inactive']);
    $office = Office::query()->where('code', 'GUIDE')->firstOrFail();
    $inactiveOffice = Office::query()->where('code', 'DEAN')->firstOrFail();
    $inactiveOffice->forceFill(['status' => 'inactive'])->save();

    $this->getJson('/api/mobile/workspaces')
        ->assertOk()
        ->assertJsonFragment(['id' => $laboratory->id, 'code' => $laboratory->code, 'name' => $laboratory->name])
        ->assertJsonMissing(['id' => $inactiveLaboratory->id])
        ->assertJsonFragment(['id' => $office->id, 'code' => $office->code, 'name' => $office->name])
        ->assertJsonMissing(['id' => $inactiveOffice->id]);
});

it('issues a hashed bearer token and supports authenticated profile and logout', function () {
    $user = User::factory()->create([
        'name' => 'Mobile Student',
        'email' => 'student@campus.test',
        'password' => 'StrongPassword!123',
        'role' => 'student',
    ]);

    $response = $this->postJson('/api/mobile/login', [
        'login' => $user->email,
        'password' => 'StrongPassword!123',
    ])->assertCreated()
        ->assertJsonPath('data.role', 'student')
        ->assertJsonPath('data.workspace', null);

    $plainToken = $response->json('access_token');
    [$tokenId, $secret] = explode('|', $plainToken, 2);
    $token = MobileAccessToken::query()->findOrFail($tokenId);

    expect($token->token_hash)->toBe(hash('sha256', $secret))
        ->and($token->token_hash)->not->toBe($secret)
        ->and($token->expires_at->isFuture())->toBeTrue();

    $this->withToken($plainToken)->getJson('/api/mobile/user')
        ->assertOk()
        ->assertJsonPath('data.id', $user->id);

    $this->withToken($plainToken)->postJson('/api/mobile/logout')->assertOk();
    $this->withToken($plainToken)->getJson('/api/mobile/user')->assertUnauthorized();
});

it('rejects invalid credentials and expired bearer tokens', function () {
    $user = User::factory()->create([
        'email' => 'mobile@campus.test',
        'password' => 'StrongPassword!123',
        'role' => 'faculty',
    ]);

    $this->postJson('/api/mobile/login', [
        'login' => $user->email,
        'password' => 'incorrect',
    ])->assertUnauthorized();

    $token = MobileAccessToken::query()->create([
        'user_id' => $user->id,
        'token_hash' => hash('sha256', 'expired-secret'),
        'expires_at' => now()->subMinute(),
    ]);

    $this->withToken($token->id.'|expired-secret')->getJson('/api/mobile/user')->assertUnauthorized();
});

it('scopes laboratory credentials to their existing laboratory account', function () {
    $laboratory = Laboratory::factory()->create(['password_hash' => Hash::make('LabPassword!123')]);
    $user = User::factory()->create([
        'role' => 'laboratory',
        'laboratory_id' => $laboratory->id,
        'email' => 'lab@campus.test',
    ]);

    $response = $this->postJson('/api/mobile/login', [
        'laboratory_id' => $laboratory->id,
        'password' => 'LabPassword!123',
    ])->assertCreated()
        ->assertJsonPath('data.workspace.type', 'laboratory')
        ->assertJsonPath('data.workspace.id', $laboratory->id);

    $token = MobileAccessToken::query()->findOrFail(explode('|', $response->json('access_token'))[0]);
    expect($token->user_id)->toBe($user->id)->and($token->laboratory_id)->toBe($laboratory->id);
});

it('requires both office account and workspace passwords for office tokens', function () {
    $office = Office::query()->where('code', 'GUIDE')->firstOrFail();
    $office->forceFill(['password_hash' => Hash::make('WorkspacePassword!123')])->save();
    $user = User::factory()->create([
        'role' => 'office',
        'email' => 'office@campus.test',
        'password' => 'AccountPassword!123',
    ]);

    $response = $this->postJson('/api/mobile/login', [
        'login' => $user->email,
        'password' => 'AccountPassword!123',
        'office_id' => $office->id,
        'office_password' => 'WorkspacePassword!123',
    ])->assertCreated()
        ->assertJsonPath('data.workspace.type', 'office')
        ->assertJsonPath('data.workspace.id', $office->id);

    $token = MobileAccessToken::query()->findOrFail(explode('|', $response->json('access_token'))[0]);
    expect($token->office_id)->toBe($office->id)->and($token->laboratory_id)->toBeNull();
});
