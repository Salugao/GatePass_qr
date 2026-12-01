<?php

use App\Models\AccessEvent;
use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('sets browser security headers and redirects to HTTPS when enforcement is enabled', function () {
    $administrator = User::factory()->create(['role' => 'administrator']);
    $this->actingAs($administrator)->get(route('audit.index'))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Content-Security-Policy');

    config(['app.force_https' => true]);
    $this->get(route('login'))->assertStatus(308)->assertRedirect('https://localhost:8000/login');
    config(['app.force_https' => false]);
    $this->actingAs($administrator)->get('https://localhost:8000/audit')
        ->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
});

it('blocks request forgery when the session token is missing', function () {
    $middleware = new class(app(), app('encrypter')) extends PreventRequestForgery
    {
        protected function runningUnitTests(): bool
        {
            return false;
        }
    };
    $session = app('session')->driver();
    $session->start();
    $request = Request::create('/account', 'POST');
    $request->setLaravelSession($session);

    expect(fn () => $middleware->handle($request, fn () => response('accepted')))
        ->toThrow(TokenMismatchException::class);
});

it('blocks role escalation, member and log IDOR, and rejects executable uploads', function () {
    Storage::fake('local');
    $holder = User::factory()->create(['role' => 'student']);
    $anotherMember = Member::factory()->create();
    $this->actingAs($holder)->putJson(route('api.users.update', $holder), [
        'name' => $holder->name,
        'email' => $holder->email,
        'role' => 'administrator',
        'status' => 'active',
    ])->assertForbidden();

    $this->get(route('institutional-members.photo', $anotherMember))->assertForbidden();
    $this->get(route('institutional-members.show', $anotherMember))->assertForbidden();
    $this->get(route('logs.index'))->assertForbidden();

    $administrator = User::factory()->create(['role' => 'administrator']);
    $this->actingAs($administrator)->postJson(route('api.users.store'), [
        'name' => 'Upload Probe',
        'email' => 'upload-probe@example.test',
        'temporary_password' => 'CorrectHorseBattery!42',
        'role' => 'security',
        'photo' => UploadedFile::fake()->create('shell.php', 12, 'application/x-php'),
    ])->assertUnprocessable()->assertJsonValidationErrors('photo');
});

it('keeps log search parameterized and escapes stored markup in the audit-facing table', function () {
    $administrator = User::factory()->create(['role' => 'administrator']);
    $member = User::factory()->create(['role' => 'student', 'name' => '<img src=x onerror=alert(1)>']);
    AccessEvent::query()->create([
        'user_id' => $member->id,
        'actor_id' => $administrator->id,
        'credential_type' => 'digital_id',
        'zone' => 'campus',
        'direction' => 'entry',
        'location' => 'Main Gate',
        'result' => 'allowed',
        'scanned_at' => now(),
        'scan_uuid' => (string) Str::uuid(),
    ]);

    $this->actingAs($administrator)->get(route('logs.index', ['name' => "%' OR 1=1 --"]))
        ->assertOk()
        ->assertSee('No records match')
        ->assertDontSee('Main Gate');
    $this->get(route('logs.index'))
        ->assertOk()
        ->assertSee('&lt;img src=x onerror=alert(1)&gt;', false)
        ->assertDontSee('<img src=x onerror=alert(1)>', false);
});
