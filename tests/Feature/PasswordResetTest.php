<?php

use App\Models\MobileAccessToken;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

it('sends reset instructions without revealing whether an account email exists', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'member@campus.test']);
    $expectedMessage = 'If an account with that email exists, reset instructions have been sent.';

    $this->postJson('/api/mobile/password/forgot', ['email' => $user->email])
        ->assertOk()
        ->assertJsonPath('message', $expectedMessage);

    Notification::assertSentTo($user, ResetPassword::class);

    $this->postJson('/api/mobile/password/forgot', ['email' => 'unknown@campus.test'])
        ->assertOk()
        ->assertJsonPath('message', $expectedMessage);
});

it('resets the password through the email link and revokes mobile sessions', function () {
    Notification::fake();
    $user = User::factory()->create([
        'email' => 'member@campus.test',
        'password' => 'InitialPassword!123',
        'must_change_password' => true,
    ]);
    MobileAccessToken::query()->create([
        'user_id' => $user->id,
        'token_hash' => hash('sha256', 'active-mobile-token'),
        'expires_at' => now()->addDay(),
    ]);

    $this->postJson('/api/mobile/password/forgot', ['email' => $user->email])->assertOk();

    $token = null;
    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token): bool {
        $token = $notification->token;

        return true;
    });

    expect((new ResetPassword($token))->toMail($user)->actionUrl)
        ->toContain(route('password.reset', ['token' => $token, 'email' => $user->email], false));

    $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))
        ->assertOk()
        ->assertSee('Set a new password');

    $this->post(route('password.reset.store'), [
        'token' => $token,
        'email' => $user->email,
        'password' => 'ReplacementPassword!456',
        'password_confirmation' => 'ReplacementPassword!456',
    ])->assertRedirect(route('login'));

    $user->refresh();
    expect(Hash::check('ReplacementPassword!456', $user->password))->toBeTrue()
        ->and($user->must_change_password)->toBeFalse()
        ->and($user->mobileAccessTokens()->count())->toBe(0);

    $this->from(route('password.reset', ['token' => $token, 'email' => $user->email]))
        ->post(route('password.reset.store'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'AnotherPassword!789',
            'password_confirmation' => 'AnotherPassword!789',
        ])
        ->assertSessionHasErrors(['email']);
});

it('rejects invalid or previously used reset tokens and short passwords', function () {
    $user = User::factory()->create([
        'email' => 'member@campus.test',
        'password' => 'InitialPassword!123',
    ]);

    $this->from(route('password.reset', ['token' => 'invalid', 'email' => $user->email]))
        ->post(route('password.reset.store'), [
            'token' => 'invalid',
            'email' => $user->email,
            'password' => 'short',
            'password_confirmation' => 'short',
        ])
        ->assertSessionHasErrors(['password']);

    $this->from(route('password.reset', ['token' => 'invalid', 'email' => $user->email]))
        ->post(route('password.reset.store'), [
            'token' => 'invalid',
            'email' => $user->email,
            'password' => 'ReplacementPassword!456',
            'password_confirmation' => 'ReplacementPassword!456',
        ])
        ->assertSessionHasErrors(['email']);

    $user->refresh();
    expect(Hash::check('InitialPassword!123', $user->password))->toBeTrue();
});
