<?php

use App\Enums\EnrollmentStatus;
use App\Enums\MemberType;
use App\Models\AuditLog;
use App\Models\DigitalId;
use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['digital_id.encryption_key' => base64_encode(str_repeat('d', 32))]);
});

it('creates institutional members and stores uploaded photos on the private disk', function () {
    Storage::fake('local');
    Storage::fake('public');
    $admin = User::factory()->create(['role' => 'administrator']);

    $response = $this->actingAs($admin)->post(route('institutional-members.store'), [
        'name' => 'Avery Member',
        'institutional_id' => 'ST-501',
        'type' => MemberType::Student->value,
        'department' => 'Engineering',
        'enrollment_status' => EnrollmentStatus::Active->value,
        'photo' => UploadedFile::fake()->createWithContent('identity.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/Dq0AAAAASUVORK5CYII=')),
    ]);

    $member = Member::where('institutional_id', 'ST-501')->firstOrFail();
    $this->get(route('institutional-members.index'))->assertOk()->assertSee('Avery Member');
    $response->assertRedirect(route('institutional-members.show', $member));
    Storage::disk('local')->assertExists($member->photo_url);
    Storage::disk('public')->assertMissing($member->photo_url);
    $this->get(route('institutional-members.photo', $member))
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    $holder = User::factory()->create(['role' => 'student', 'id_number' => 'ST-501']);
    $this->actingAs($holder)->get(route('institutional-members.photo', $member))->assertOk();

    expect(AuditLog::where('action', 'member.created')->where('subject_id', $member->id)->exists())->toBeTrue();
});

it('replaces member photos privately and synchronizes linked profile details', function () {
    Storage::fake('local');
    $admin = User::factory()->create(['role' => 'administrator']);
    $holder = User::factory()->create(['role' => 'student', 'id_number' => 'ST-506']);
    $member = Member::factory()->create([
        'institutional_id' => 'ST-506',
        'type' => MemberType::Student,
        'name' => $holder->name,
        'photo_url' => 'institutional-members/photos/previous.png',
    ]);
    Storage::disk('local')->put($member->photo_url, 'previous-photo');
    $previousPath = $member->photo_url;

    $this->actingAs($admin)->put(route('institutional-members.update', $member), [
        'name' => 'Updated Member Name',
        'type' => MemberType::Student->value,
        'department' => 'Updated Department',
        'enrollment_status' => EnrollmentStatus::Active->value,
        'photo' => UploadedFile::fake()->createWithContent('replacement.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/Dq0AAAAASUVORK5CYII=')),
    ])->assertRedirect();

    $member->refresh();
    Storage::disk('local')->assertMissing($previousPath);
    Storage::disk('local')->assertExists($member->photo_url);

    expect($holder->fresh()->name)->toBe('Updated Member Name')
        ->and($holder->fresh()->department)->toBe('Updated Department')
        ->and(AuditLog::where('action', 'member.photo_updated')->where('subject_id', $member->id)->exists())->toBeTrue();
});

it('rejects invalid photo types and files larger than two megabytes', function (UploadedFile $photo) {
    Storage::fake('local');
    $admin = User::factory()->create(['role' => 'administrator']);

    $this->actingAs($admin)->post(route('institutional-members.store'), [
        'name' => 'Avery Member',
        'institutional_id' => 'ST-502',
        'type' => MemberType::Student->value,
        'enrollment_status' => EnrollmentStatus::Active->value,
        'photo' => $photo,
    ])->assertSessionHasErrors('photo');

    expect(Member::where('institutional_id', 'ST-502')->exists())->toBeFalse();
})->with([
    'non-image content' => fn () => UploadedFile::fake()->create('payload.jpg', 10, 'text/plain'),
    'oversized image' => fn () => UploadedFile::fake()->createWithContent(
        'large.png',
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/Dq0AAAAASUVORK5CYII=').str_repeat('x', 2 * 1024 * 1024),
    ),
]);

it('blocks member photo access for unrelated accounts', function () {
    Storage::fake('local');
    $member = Member::factory()->create(['photo_url' => 'institutional-members/photos/private.png']);
    Storage::disk('local')->put($member->photo_url, 'private-image');
    $unrelatedUser = User::factory()->create(['role' => 'student', 'id_number' => 'ST-UNRELATED']);

    $this->actingAs($unrelatedUser)->get(route('institutional-members.photo', $member))->assertForbidden();
});

it('retains historical Digital ID rows while removing issuance and key-management routes', function () {
    $member = Member::factory()->create();
    $user = User::factory()->create(['role' => 'faculty', 'id_number' => $member->institutional_id]);
    $digitalId = DigitalId::query()->create([
        'user_id' => $user->id,
        'member_id' => $member->id,
        'credential_uuid' => (string) Str::uuid(),
        'status' => 'active',
        'secret_encrypted' => 'preserved-historical-secret',
    ]);

    $routes = app('router')->getRoutes();
    expect(DB::table('digital_ids')->where('id', $digitalId->id)->exists())->toBeTrue()
        ->and($digitalId->toArray())->not->toHaveKey('secret_encrypted')
        ->and($routes->hasNamedRoute('institutional-members.digital-ids.issue'))->toBeFalse()
        ->and($routes->hasNamedRoute('digital-ids.update'))->toBeFalse()
        ->and($routes->hasNamedRoute('digital-ids.regenerate-key'))->toBeFalse()
        ->and($routes->hasNamedRoute('digital-ids.revoke'))->toBeFalse();
});
it('keeps the institutional member directory administrator-only', function () {
    $holder = User::factory()->create(['role' => 'student']);

    $this->actingAs($holder)->get(route('institutional-members.index'))->assertForbidden();
});
