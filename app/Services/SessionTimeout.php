<?php

namespace App\Services;

class SessionTimeout
{
    public const IDLE_SECONDS = 30 * 60;

    public function hasExpired(int $lastActivityAt, int $currentTimestamp): bool
    {
        return $currentTimestamp - $lastActivityAt >= self::IDLE_SECONDS;
    }
}
