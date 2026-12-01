<?php

use App\Models\Gate;
use App\Models\GatePass;
use App\Models\Office;
use App\Models\VisitorRegistration;
use App\Services\CredentialTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('submits a mobile visit request and reads the same pending registration record', function (): void {
    $office = Office::query()->where('code', 'GUIDE')->firstOrFail();
    $payload = [
        'name' => 'Mobile Visitor',
        'contact_number' => '09170001111',
        'id_type' => 'government',
        'id_number' => 'GOV-MOBILE-100',
        'purpose' => 'Request a transcript',
        'destination_office_id' => $office->id,
        'visit_date' => today()->toDateString(),
        'party_size' => 2,
    ];

    $this->getJson('/api/mobile/visitor/offices')
        ->assertOk()
        ->assertJsonFragment(['id' => $office->id, 'name' => $office->name]);

    $created = $this->postJson('/api/mobile/visitor-requests', $payload)
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending');
    $reference = $created->json('data.tracking_code');

    $this->getJson('/api/mobile/visitor-requests/'.$reference)
        ->assertOk()
        ->assertJsonPath('data.name', 'Mobile Visitor')
        ->assertJsonPath('data.destination', $office->name)
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.qr', null);

    expect(VisitorRegistration::query()->where('tracking_code', $reference)->count())->toBe(1);
});

it('provides a short-lived QR token after the existing approval workflow issues a pass', function (): void {
    $office = Office::query()->where('code', 'GUIDE')->firstOrFail();
    $gate = Gate::factory()->create();
    $registration = VisitorRegistration::query()->create([
        'tracking_code' => (string) Str::uuid(),
        'name' => 'Approved Mobile Visitor',
        'contact_number' => '09170002222',
        'id_type' => 'school',
        'id_number' => 'SCHOOL-MOBILE-200',
        'purpose' => 'Meet with an adviser',
        'destination' => $office->name,
        'destination_office_id' => $office->id,
        'visit_date' => today(),
        'status' => 'approved',
    ]);
    GatePass::query()->create([
        'visitor_registration_id' => $registration->id,
        'pass_uuid' => (string) Str::uuid(),
        'status' => 'active',
        'allowed_gate_id' => $gate->id,
        'allowed_gate' => $gate->name,
        'valid_from' => now()->subMinute(),
        'expires_at' => now()->addHour(),
    ]);

    $response = $this->getJson('/api/mobile/visitor-requests/'.$registration->tracking_code)
        ->assertOk()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.pass.gate', $gate->name)
        ->assertJsonStructure(['data' => ['qr' => ['token', 'expires_at']]]);

    $payload = app(CredentialTokenService::class)->decode($response->json('data.qr.token'));
    expect($payload['type'])->toBe('gate_pass');
});

it('rejects visitor requests for offices outside the current public destination list', function (): void {
    $office = Office::factory()->create(['code' => 'UNLISTED']);

    $this->postJson('/api/mobile/visitor-requests', [
        'name' => 'Unlisted Office Visitor',
        'contact_number' => '09170003333',
        'id_type' => 'other',
        'id_number' => 'OTHER-MOBILE-300',
        'purpose' => 'Visit',
        'destination_office_id' => $office->id,
        'visit_date' => today()->toDateString(),
        'party_size' => 1,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('destination_office_id');

    expect(VisitorRegistration::query()->count())->toBe(0);
});
