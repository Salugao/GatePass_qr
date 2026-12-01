<?php

use App\Models\Gate;
use App\Models\GatePass;
use App\Models\Office;
use App\Models\User;
use App\Models\Visitor;
use App\Models\VisitorRegistration;
use App\Services\CredentialTokenService;
use Database\Seeders\SecurityPersonnelSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('seeds individual security accounts and authenticates only the selected account password', function () {
    $this->seed(SecurityPersonnelSeeder::class);

    $this->get(route('login'))->assertOk()->assertSee(route('security.login'));
    $this->get(route('security.login'))->assertOk()->assertSee('Arramei Demida')->assertSee('Sandy Solidarios')->assertSee('Step 1 of 2');

    $guards = User::query()->where('role', 'security')->where('name', 'like', '% %')->get();
    expect($guards)->toHaveCount(5);

    $arramei = User::query()->where('name', 'Arramei Demida')->firstOrFail();
    $this->post(route('login.store'), ['login' => $arramei->email, 'password' => 'security12026'])
        ->assertRedirect(route('security.login'));
    $this->assertGuest();

    $this->post(route('security.login.select'), ['security_user_id' => $arramei->id])
        ->assertRedirect(route('security.login.password'));
    $this->get(route('security.login.password'))->assertOk()->assertSee('Welcome, Arramei Demida')->assertSee('Step 2 of 2');
    $this->post(route('security.login.store'), ['password' => 'security22026'])
        ->assertSessionHasErrors('password');
    $this->post(route('security.login.store'), ['password' => 'security12026'])
        ->assertRedirect(route('security.dashboard'));
    $this->assertAuthenticatedAs($arramei);
    $this->get(route('security.dashboard'))
        ->assertOk()
        ->assertSee('id="sidebar"', false)
        ->assertSee('WORKSPACE')
        ->assertSee('Scan access');

    $this->post(route('logout'))
        ->assertRedirect(route('login'))
        ->assertDontSee(route('security.login'));
    $this->assertGuest();

    $administrator = User::factory()->create(['role' => 'administrator']);
    $this->actingAs($administrator)->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('id="sidebar"', false);
});

it('denies inactive guards and protects the security dashboard from other roles', function () {
    $guard = User::factory()->create(['role' => 'security', 'is_active' => false]);

    $this->post(route('security.login.select'), ['security_user_id' => $guard->id])
        ->assertSessionHasErrors('security_user_id');
    $this->actingAs(User::factory()->create(['role' => 'office']))
        ->get(route('security.dashboard'))
        ->assertForbidden();
});

it('tracks security entry, office arrival, office completion and confirmed exit as separate states', function () {
    $this->travelTo(now()->setTime(10, 0));
    $security = User::factory()->create(['role' => 'security']);
    $admin = User::factory()->create(['role' => 'administrator']);
    $office = Office::factory()->create(['name' => 'Registrar']);
    $gate = Gate::factory()->create(['name' => 'Main Gate']);
    $visitor = Visitor::factory()->create(['name' => 'Workflow Visitor']);
    $registration = VisitorRegistration::query()->create([
        'tracking_code' => (string) Str::uuid(),
        'visitor_id' => $visitor->id,
        'name' => $visitor->name,
        'contact_number' => $visitor->contact_number,
        'id_type' => $visitor->id_type,
        'id_number' => $visitor->id_number,
        'purpose' => 'Records request',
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
        'valid_from' => today()->startOfDay(),
        'expires_at' => today()->endOfDay(),
    ]);
    $tokens = app(CredentialTokenService::class);

    $this->actingAs($security)->postJson(route('scanner.verify'), [
        'token' => $tokens->forGatePass($pass->id), 'zone' => 'campus', 'location' => $gate->name,
        'gateId' => $gate->id, 'physical_id_check' => 'passed',
    ])->assertOk()->assertJsonPath('direction', 'entry');
    expect($registration->fresh()->status)->toBe('ongoing_processing')
        ->and($registration->fresh()->gate_status)->toBe('inside');

    $this->actingAs($admin)->postJson(route('scanner.verify'), [
        'token' => $tokens->forGatePass($pass->id), 'zone' => 'office', 'location' => $office->name, 'officeId' => $office->id,
    ])->assertOk()->assertJsonPath('direction', 'entry');
    expect($registration->fresh()->status)->toBe('on_process')
        ->and($registration->fresh()->office_status)->toBe('in_process');

    $this->postJson(route('scanner.verify'), [
        'token' => $tokens->forGatePass($pass->id), 'zone' => 'office', 'location' => $office->name, 'officeId' => $office->id,
    ])->assertOk()->assertJsonPath('direction', 'exit');
    expect($registration->fresh()->status)->toBe('done')
        ->and($registration->fresh()->office_status)->toBe('done');

    $this->actingAs($security)->postJson(route('scanner.verify'), [
        'token' => $tokens->forGatePass($pass->id), 'zone' => 'campus', 'location' => $gate->name, 'gateId' => $gate->id,
    ])->assertOk()->assertJsonPath('direction', 'exit');

    expect($registration->fresh()->status)->toBe('completed')
        ->and($registration->fresh()->gate_status)->toBe('exited')
        ->and($pass->fresh()->exited_at)->not->toBeNull();
    $this->assertDatabaseHas('gate_alerts', ['type' => 'visitor_ready_to_exit']);
});
