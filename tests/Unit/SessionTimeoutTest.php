<?php

use App\Services\SessionTimeout;

it('expires a session at thirty minutes of inactivity', function () {
    $timeout = new SessionTimeout;
    $lastActivityAt = 1_800_000_000;

    expect($timeout->hasExpired($lastActivityAt, $lastActivityAt + 1_799))->toBeFalse()
        ->and($timeout->hasExpired($lastActivityAt, $lastActivityAt + 1_800))->toBeTrue();
});
