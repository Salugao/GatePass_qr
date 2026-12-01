<?php

use App\Models\AuditLog;
use App\Models\Office;
use App\Models\User;
use App\Models\VisitorRegistration;
use Database\Seeders\RepairSelectedOfficePasswordsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['office_access.offices' => ['ALUMNI' => ['label' => 'Alumni Office']]]);
    $this->office = Office::query()->where('code', 'ALUMNI')->firstOrFail();
    $this->office->forceFill(['password_hash' => Hash::make('alumni123')])->save();
    $this->personnel = User::factory()->create(['role' => 'office']);
});

it('redirects office personnel to office selection after account login', function () {
    $this->post(route('login.store'), [
        'login' => $this->personnel->email,
        'password' => 'password',
    ])->assertRedirect(route('office.select'));

    $this->assertAuthenticatedAs($this->personnel);
});

it('requires the selected office password and opens its designated dashboard', function () {
    $this->actingAs($this->personnel)
        ->post(route('office.select.store'), [
            'office_id' => $this->office->id,
            'office_password' => 'wrong-password',
        ])
        ->assertSessionHasErrors('office_password')
        ->assertSessionMissing('office_workspace_id');

    $this->actingAs($this->personnel)
        ->post(route('office.select.store'), [
            'office_id' => $this->office->id,
            'office_password' => 'alumni123',
        ])
        ->assertRedirect(route('office.dashboard', ['officeCode' => 'alumni']))
        ->assertSessionHas('office_workspace_id', $this->office->id);

    expect(AuditLog::query()->where('action', 'office.workspace_authenticated')->exists())->toBeTrue();
});

it('repairs and authenticates Guidance, Alumni, and Executive Director office passwords', function () {
    $officePasswords = [
        'GUIDE' => 'GuidanceFix!2026',
        'ALUMNI' => 'AlumniFix!2026',
        'EXEC' => 'ExecutiveFix!2026',
    ];
    config([
        'office_access.offices' => [
            'GUIDE' => ['label' => 'Guidance Office'],
            'ALUMNI' => ['label' => 'Alumni Office'],
            'EXEC' => ['label' => 'Executive Director'],
        ],
        'office_access.initial_passwords' => $officePasswords,
    ]);

    foreach (array_keys($officePasswords) as $officeCode) {
        Office::query()->where('code', $officeCode)->update(['password_hash' => Hash::make('OldIncorrectPassword!')]);
    }

    $this->seed(RepairSelectedOfficePasswordsSeeder::class);

    foreach ($officePasswords as $officeCode => $officePassword) {
        $office = Office::query()->where('code', $officeCode)->firstOrFail();

        expect(Hash::check($officePassword, $office->fresh()->password_hash))->toBeTrue();

        $this->actingAs($this->personnel)
            ->post(route('office.select.store'), [
                'office_id' => $office->id,
                'office_password' => $officePassword,
            ])
            ->assertRedirect(route('office.dashboard', ['officeCode' => strtolower($officeCode)]));
    }
});

it('blocks office data routes before office authentication and rejects a different office URL', function () {
    $this->actingAs($this->personnel)
        ->get(route('scanner'))
        ->assertRedirect(route('office.select'));

    $this->withSession(['office_workspace_id' => $this->office->id])
        ->get(route('office.dashboard', ['officeCode' => 'dean']))
        ->assertNotFound();
});

it('allows the selected office to preview only its visitor summary report', function () {
    $this->actingAs($this->personnel)
        ->withSession([
            'office_workspace_id' => $this->office->id,
            'office_workspace_label' => 'Alumni Office',
        ])
        ->get(route('reports.index'))
        ->assertOk()
        ->assertSee('WORKSPACE')
        ->assertSee('Visitor summary')
        ->assertDontSee('Incident log');
});

it('limits the office visitor queue to the authenticated office workspace', function () {
    $otherOffice = Office::query()->where('code', 'DEAN')->firstOrFail();
    VisitorRegistration::query()->create([
        'tracking_code' => (string) str()->uuid(),
        'name' => 'Alumni Visitor',
        'contact_number' => '09000000001',
        'id_type' => 'government',
        'id_number' => 'AL-100',
        'purpose' => 'Request alumni documents',
        'destination' => $this->office->name,
        'destination_office_id' => $this->office->id,
        'visit_date' => today(),
        'status' => 'pending',
    ]);
    VisitorRegistration::query()->create([
        'tracking_code' => (string) str()->uuid(),
        'name' => 'Dean Visitor',
        'contact_number' => '09000000002',
        'id_type' => 'government',
        'id_number' => 'DE-200',
        'purpose' => 'Meet dean',
        'destination' => $otherOffice->name,
        'destination_office_id' => $otherOffice->id,
        'visit_date' => today(),
        'status' => 'pending',
    ]);

    $this->actingAs($this->personnel)
        ->withSession(['office_workspace_id' => $this->office->id])
        ->get(route('visitors.index'))
        ->assertOk()
        ->assertSee('Alumni Visitor')
        ->assertDontSee('Dean Visitor');
});

it('allows the office personnel to change the selected office password', function () {
    $this->actingAs($this->personnel)
        ->withSession(['office_workspace_id' => $this->office->id, 'office_workspace_label' => 'Alumni Office'])
        ->put(route('office.password.update'), [
            'current_password' => 'alumni123',
            'password' => 'NewAlumniOffice!123',
            'password_confirmation' => 'NewAlumniOffice!123',
        ])
        ->assertRedirect();

    expect(Hash::check('NewAlumniOffice!123', $this->office->fresh()->password_hash))->toBeTrue()
        ->and(AuditLog::query()->where('action', 'office.workspace_password_changed')->exists())->toBeTrue();
});
