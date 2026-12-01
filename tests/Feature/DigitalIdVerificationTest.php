<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Services\CredentialTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('does not register the retired Digital ID or offline verification endpoints', function () {
    $routes = app('router')->getRoutes();

    expect($routes->hasNamedRoute('api.verify'))->toBeFalse()
        ->and($routes->hasNamedRoute('api.verify.cache'))->toBeFalse()
        ->and($routes->hasNamedRoute('api.verify.offline-scans'))->toBeFalse()
        ->and($routes->hasNamedRoute('digital-ids.update'))->toBeFalse()
        ->and($routes->hasNamedRoute('digital-ids.regenerate-key'))->toBeFalse();

    $this->postJson('/api/verify', [])->assertNotFound();
    $this->getJson('/api/verify/cache')->assertNotFound();
    $this->postJson('/api/verify/offline-scans', [])->assertNotFound();
});

it('rejects legacy credential payloads in QR validation and records the rejection', function () {
    $security = User::factory()->create(['role' => 'security']);
    $holder = User::factory()->create(['role' => 'faculty', 'id_number' => 'FAC-LEGACY-VERIFY']);
    $holder->member()->create([
        'institutional_id' => $holder->id_number,
        'name' => $holder->name,
        'type' => 'faculty',
        'enrollment_status' => 'active',
    ]);
    $token = app(CredentialTokenService::class)->forDigitalId(987654, 1);
    $sessionToken = $this->postJson('/api/mobile/login', [
        'login' => $security->email,
        'password' => 'password',
    ])->assertCreated()->json('access_token');

    $this->withToken($sessionToken)->postJson('/api/mobile/qr/validate', ['token' => $token])
        ->assertUnprocessable()
        ->assertJsonPath('valid', false)
        ->assertJsonPath('message', 'This QR credential type is no longer accepted.');

    expect(AuditLog::query()->where('action', 'mobile.qr_validation_failed')->where('actor_id', $security->id)->exists())
        ->toBeTrue();
});
