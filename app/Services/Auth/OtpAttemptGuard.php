<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Guards emailed OTP codes against brute force.
 *
 * Codes are 4 digits, so the per-code counter alone is not enough: an attacker
 * could keep requesting fresh codes and guess against each one. The per-email
 * budget below is keyed on the address, not the code, so it survives code
 * regeneration.
 */
class OtpAttemptGuard
{
    public const MAX_FAILURES_PER_HOUR = 10;

    public const MAX_FAILURES_PER_DAY = 30;

    public function isLocked(string $scope, string $email): bool
    {
        return RateLimiter::tooManyAttempts($this->hourKey($scope, $email), self::MAX_FAILURES_PER_HOUR)
            || RateLimiter::tooManyAttempts($this->dayKey($scope, $email), self::MAX_FAILURES_PER_DAY);
    }

    public function recordFailure(string $scope, string $email): void
    {
        RateLimiter::hit($this->hourKey($scope, $email), 3600);
        RateLimiter::hit($this->dayKey($scope, $email), 86400);
    }

    public function clear(string $scope, string $email): void
    {
        RateLimiter::clear($this->hourKey($scope, $email));
        RateLimiter::clear($this->dayKey($scope, $email));
    }

    /**
     * Increment a per-code attempt counter and return the new count.
     *
     * The database cache store returns false when incrementing a missing key,
     * which made the first failure count as zero; seeding with add() first fixes that.
     */
    public function incrementCounter(string $key, int $ttlSeconds): int
    {
        Cache::add($key, 0, $ttlSeconds);

        return (int) Cache::increment($key);
    }

    public function lockedMessage(): string
    {
        return 'Too many invalid verification attempts for this email. Please try again later.';
    }

    private function hourKey(string $scope, string $email): string
    {
        return "otp_budget:{$scope}:hour:".$this->emailHash($email);
    }

    private function dayKey(string $scope, string $email): string
    {
        return "otp_budget:{$scope}:day:".$this->emailHash($email);
    }

    private function emailHash(string $email): string
    {
        return hash('sha256', strtolower(trim($email)));
    }
}
