<?php

use App\Models\MobileAccessToken;
use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('lets a mobile administrator preview the existing visitor journey report', function (): void {
    $administrator = User::factory()->create([
        'role' => 'administrator',
        'email' => 'mobile.admin@campus.test',
        'password' => 'StrongPassword!123',
    ]);

    $login = $this->postJson('/api/mobile/login', [
        'login' => $administrator->email,
        'password' => 'StrongPassword!123',
    ])->assertCreated();

    $this->withToken($login->json('access_token'))
        ->getJson('/api/mobile/reports?report_type=visitor_journey&from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk()
        ->assertJsonPath('report_types.0', 'occupancy')
        ->assertJsonPath('data.headers.0', 'Visitor')
        ->assertJsonPath('data.total', 0)
        ->assertJsonStructure([
            'filter_options' => ['offices', 'security_personnel', 'office_personnel', 'statuses'],
        ]);

    expect(MobileAccessToken::query()->where('user_id', $administrator->id)->exists())->toBeTrue();
});

it('pins a mobile office report to the office authenticated in the bearer token', function (): void {
    $office = Office::query()->where('code', 'GUIDE')->firstOrFail();
    $otherOffice = Office::query()->where('code', 'DEAN')->firstOrFail();
    $office->forceFill(['password_hash' => Hash::make('OfficeWorkspace!123')])->save();
    $user = User::factory()->create([
        'role' => 'office',
        'email' => 'mobile.office@campus.test',
        'password' => 'OfficeAccount!123',
    ]);

    $login = $this->postJson('/api/mobile/login', [
        'login' => $user->email,
        'password' => 'OfficeAccount!123',
        'office_id' => $office->id,
        'office_password' => 'OfficeWorkspace!123',
    ])->assertCreated();

    $this->withToken($login->json('access_token'))
        ->getJson('/api/mobile/reports?report_type=visitor_summary&from='.today()->toDateString().'&to='.today()->toDateString().'&office_id='.$otherOffice->id)
        ->assertOk()
        ->assertJsonPath('report_types', ['visitor_summary'])
        ->assertJsonPath('filters.office_id', $office->id);
});

it('does not allow a member account to access mobile reports', function (): void {
    $member = User::factory()->create([
        'role' => 'student',
        'email' => 'mobile.member@campus.test',
        'password' => 'StrongPassword!123',
    ]);
    $login = $this->postJson('/api/mobile/login', [
        'login' => $member->email,
        'password' => 'StrongPassword!123',
    ])->assertCreated();

    $this->withToken($login->json('access_token'))
        ->getJson('/api/mobile/reports?report_type=visitor_journey&from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertForbidden();
});
