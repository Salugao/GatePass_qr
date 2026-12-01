<?php

namespace App\Services;

use Illuminate\Cache\RateLimiter;

class LoginAttemptService
{
    private const MAX_ATTEMPTS = 5;

    private const COUNTER_DECAY_SECONDS = 900;

    private const LOCKOUT_SECONDS = 900;

    public function __construct(private RateLimiter $rateLimiter) {}

    public function isLocked(int $userId): bool
    {
        return $this->rateLimiter->tooManyAttempts($this->lockoutKey($userId), 1);
    }

    public function recordFailure(int $userId): bool
    {
        if ($this->isLocked($userId)) {
            return true;
        }

        $attempts = $this->rateLimiter->hit($this->attemptsKey($userId), self::COUNTER_DECAY_SECONDS);

        if ($attempts < self::MAX_ATTEMPTS) {
            return false;
        }

        $this->rateLimiter->clear($this->attemptsKey($userId));
        $this->rateLimiter->hit($this->lockoutKey($userId), self::LOCKOUT_SECONDS);

        return true;
    }

    public function secondsUntilUnlocked(int $userId): int
    {
        return $this->rateLimiter->availableIn($this->lockoutKey($userId));
    }

    public function clear(int $userId): void
    {
        $this->rateLimiter->clear($this->attemptsKey($userId));
        $this->rateLimiter->clear($this->lockoutKey($userId));
    }

    private function attemptsKey(int $userId): string
    {
        return 'auth.failed_attempts.user.'.$userId;
    }

    private function lockoutKey(int $userId): string
    {
        return 'auth.lockout.user.'.$userId;
    }
}
