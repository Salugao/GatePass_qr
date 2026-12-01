<?php

use App\Models\AuditLog;
use App\Models\LabAccessLog;
use App\Models\Laboratory;
use App\Models\LaboratoryAttendance;
use App\Models\User;
use App\Services\ReportExportService;
use Database\Seeders\LaboratoryAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['lab_access.initial_passwords' => array_replace(
        array_fill_keys(['room1', 'room2', 'room3', 'room4', 'room6', 'crimlab1', 'crimlab2', 'crimlab3', 'smartroom', 'caplab-gf', 'caplab-sea', 'caplab-oceano', 'aqualab01', 'aqualab02'], 'TestingLaboratoryPass#2026'),
        ['room1' => 'room12026'],
    )]);
    config(['lab_access.main_account' => [
        'email' => 'laboratory.main@example.test',
        'password' => 'MainLaboratoryPass#2026',
    ]]);
    $this->seed(LaboratoryAccessSeeder::class);
});

it('seeds the requested department and isolated laboratory accounts', function (): void {
    expect(Laboratory::query()->where('status', 'active')->count())->toBe(14)
        ->and(Laboratory::query()->whereHas('department', fn ($query) => $query->where('code', 'CCS'))->count())->toBe(5)
        ->and(Laboratory::query()->whereHas('department', fn ($query) => $query->where('code', 'CCJ'))->count())->toBe(3)
        ->and(Laboratory::query()->whereHas('department', fn ($query) => $query->where('code', 'CBMA'))->count())->toBe(1)
        ->and(Laboratory::query()->whereHas('department', fn ($query) => $query->where('code', 'COF'))->count())->toBe(5)
        ->and(Laboratory::query()->where('code', 'room1')->firstOrFail()->account)->toBeInstanceOf(User::class);
});

it('shows every active laboratory in one selector without a department selector', function (): void {
    $mainAccount = User::query()->where('email', 'laboratory.main@example.test')->firstOrFail();
    $this->get(route('laboratory.login'))->assertRedirect(route('login'));

    $response = $this->actingAs($mainAccount)->get(route('laboratory.login'))->assertOk();

    $response->assertSee('name="laboratory_id"', false)
        ->assertDontSee('name="department_id"', false)
        ->assertSee('CCS - Room 1')
        ->assertSee('CCJ - Crimlab 1')
        ->assertSee('CBMA - Smartroom')
        ->assertSee('COF - Aqualab 01');
});

it('requires only the selected laboratory credentials and redirects directly to its dashboard', function (): void {
    $room1 = Laboratory::query()->where('code', 'room1')->firstOrFail();
    $mainAccount = User::query()->where('email', 'laboratory.main@example.test')->firstOrFail();
    $this->actingAs($mainAccount)->from(route('laboratory.login'))->post(route('laboratory.login.store'), [
        'laboratory_id' => $room1->id,
        'password' => 'wrong-password',
    ])->assertRedirect(route('laboratory.login'));

    $this->actingAs($mainAccount)->post(route('laboratory.login.store'), [
        'laboratory_id' => $room1->id,
        'password' => 'room12026',
    ])->assertRedirect(route('laboratory.dashboard', $room1->code));

    $this->assertAuthenticatedAs($room1->account);
    $this->assertSame($room1->id, session('laboratory_workspace_id'));
    $this->get('/laboratory/dashboard')->assertRedirect(route('laboratory.dashboard', $room1->code));
    $this->get(route('laboratory.dashboard', strtoupper($room1->code)))->assertOk();
    expect($room1->fresh()->must_change_password)->toBeFalse();
});

it('keeps the main laboratory account enabled for campus sign-in and workspace selection', function (): void {
    $mainAccount = User::query()->where('email', 'laboratory.main@example.test')->firstOrFail();

    expect($mainAccount->role)->toBe('laboratory')
        ->and($mainAccount->is_active)->toBeTrue()
        ->and($mainAccount->laboratory_id)->toBeNull()
        ->and(Hash::check('MainLaboratoryPass#2026', $mainAccount->password))->toBeTrue();

    $this->post(route('login.store'), [
        'login' => 'laboratory.main@example.test',
        'password' => 'MainLaboratoryPass#2026',
    ])->assertRedirect(route('dashboard'));
    $this->get(route('dashboard'))->assertRedirect(route('laboratory.login'));
});

it('records student and visitor entries and rejects duplicate active identities', function (): void {
    $laboratory = Laboratory::query()->where('code', 'room1')->firstOrFail();
    $laboratory->forceFill(['must_change_password' => false])->save();
    $account = $laboratory->account;
    $this->actingAs($account)->withSession(['laboratory_workspace_id' => $laboratory->id]);

    $student = [
        'identification_type' => 'student', 'full_name' => 'Jamie Student',
        'person_id_number' => '2026-00101', 'course_or_program' => 'Computer Science',
        'year_level' => '1', 'purpose' => 'Scheduled class',
    ];
    $this->post(route('laboratory.entry.store', $laboratory->code), $student)
        ->assertRedirect(route('laboratory.dashboard', $laboratory->code));
    $this->from(route('laboratory.entry.create', $laboratory->code))
        ->post(route('laboratory.entry.store', $laboratory->code), $student)
        ->assertSessionHasErrors('full_name');

    $this->post(route('laboratory.entry.store', $laboratory->code), [
        'identification_type' => 'visitor', 'full_name' => 'Alex Visitor',
        'contact_number' => '09171234567', 'purpose' => 'Research interview',
    ])->assertRedirect();

    expect(LaboratoryAttendance::query()->where('laboratory_id', $laboratory->id)->count())->toBe(2)
        ->and(LaboratoryAttendance::query()->where('full_name', 'Alex Visitor')->value('status'))->toBe('inside');
});

it('requires identity confirmation for exits and records elapsed duration', function (): void {
    $laboratory = Laboratory::query()->where('code', 'room1')->firstOrFail();
    $laboratory->forceFill(['must_change_password' => false])->save();
    $record = LaboratoryAttendance::factory()->create([
        'laboratory_id' => $laboratory->id,
        'person_id_number' => '2026-00101',
        'entered_at' => now()->subMinutes(47),
        'status' => 'inside',
    ]);
    $this->actingAs($laboratory->account)->withSession(['laboratory_workspace_id' => $laboratory->id]);

    $this->post(route('laboratory.exits.confirm', [$laboratory->code, $record->id]), ['identity_confirmation' => 'wrong'])
        ->assertSessionHasErrors('identity_confirmation');
    $this->post(route('laboratory.exits.confirm', [$laboratory->code, $record->id]), ['identity_confirmation' => '2026-00101'])
        ->assertRedirect();

    expect($record->fresh()->status)->toBe('outside')
        ->and($record->fresh()->duration_minutes)->toBeGreaterThanOrEqual(47);
});

it('prevents a laboratory account from opening another laboratory dashboard or attendance record', function (): void {
    $room1 = Laboratory::query()->where('code', 'room1')->firstOrFail();
    $room2 = Laboratory::query()->where('code', 'room2')->firstOrFail();
    $room1->forceFill(['must_change_password' => false])->save();
    $record = LaboratoryAttendance::factory()->create(['laboratory_id' => $room2->id]);
    $this->actingAs($room1->account)->withSession(['laboratory_workspace_id' => $room1->id]);

    $this->get(route('laboratory.dashboard', $room2->code))->assertNotFound();
    $this->post(route('laboratory.exits.confirm', [$room1->code, $record->id]), ['identity_confirmation' => $record->full_name])->assertNotFound();
});

it('stores seeded laboratory passwords as hashes without forcing a password change', function (): void {
    $laboratory = Laboratory::query()->where('code', 'room1')->firstOrFail();
    expect(Hash::check('room12026', $laboratory->password_hash))->toBeTrue()
        ->and($laboratory->must_change_password)->toBeFalse()
        ->and($laboratory->password_hash)->not->toBe('room12026');
});

it('restricts cross-laboratory reporting to administrators and records report exports', function (): void {
    $room1 = Laboratory::query()->where('code', 'room1')->firstOrFail();
    $room2 = Laboratory::query()->where('code', 'room2')->firstOrFail();
    LaboratoryAttendance::factory()->create(['laboratory_id' => $room1->id, 'full_name' => 'Room One Student']);
    LaboratoryAttendance::factory()->create(['laboratory_id' => $room2->id, 'full_name' => 'Room Two Student']);
    LabAccessLog::factory()->create(['laboratory_id' => $room1->id]);
    LabAccessLog::factory()->create(['laboratory_id' => $room2->id]);
    $administrator = User::factory()->create(['role' => 'administrator']);

    $this->actingAs($administrator)->get(route('admin.laboratories.reports'))
        ->assertOk()->assertSee('Room One Student')->assertSee('Room Two Student');
    $this->get(route('admin.laboratories.reports.export', ['format' => 'csv']))->assertDownload();
    expect(AuditLog::query()->where('action', 'laboratory.report_exported')->exists())->toBeTrue();

    $laboratoryAccount = $room1->account;
    $room1->forceFill(['must_change_password' => false])->save();
    $laboratoryLogs = app(ReportExportService::class)->query($laboratoryAccount, 'occupancy', [
        'from' => today()->toDateString(),
        'to' => today()->toDateString(),
    ]);
    expect($laboratoryLogs->count())->toBe(1);
    $this->actingAs($laboratoryAccount)->withSession(['laboratory_workspace_id' => $room1->id])
        ->get(route('admin.laboratories.reports'))->assertForbidden();
});
