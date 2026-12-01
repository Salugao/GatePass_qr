<?php

use App\Services\LoginAttemptService;
use Tests\TestCase;

uses(TestCase::class);

it('locks the account on the fifth consecutive failure', function () {
    $loginAttempts = app(LoginAttemptService::class);
    $userId = 723;

    foreach (range(1, 4) as $attempt) {
        expect($loginAttempts->recordFailure($userId))->toBeFalse();
    }

    expect($loginAttempts->recordFailure($userId))->toBeTrue()
        ->and($loginAttempts->isLocked($userId))->toBeTrue();
});

it('expires the lockout fifteen minutes after the fifth failure', function () {
    $this->travelTo(now()->startOfSecond());
    $loginAttempts = app(LoginAttemptService::class);
    $userId = 724;

    foreach (range(1, 5) as $attempt) {
        $loginAttempts->recordFailure($userId);
    }

    expect($loginAttempts->secondsUntilUnlocked($userId))->toBe(900);

    $this->travel(15)->minutes();

    expect($loginAttempts->isLocked($userId))->toBeFalse();
});
