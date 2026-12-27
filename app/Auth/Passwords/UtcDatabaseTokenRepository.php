<?php

declare(strict_types=1);

namespace App\Auth\Passwords;

use Illuminate\Auth\Passwords\DatabaseTokenRepository;
use Illuminate\Support\Carbon;

/**
 * Password reset tokens persist as UTC wall clocks.
 *
 * Laravel parses the naive created_at value in the application timezone.
 * With Asia/Kolkata as the application clock, a UTC timestamp would look
 * 5 hours 30 minutes old and fail the 60-minute expiry window.
 */
class UtcDatabaseTokenRepository extends DatabaseTokenRepository
{
    /**
     * @param  string  $createdAt
     */
    protected function tokenExpired($createdAt): bool
    {
        return Carbon::parse($createdAt, 'UTC')->addSeconds($this->expires)->isPast();
    }

    /**
     * @param  string  $createdAt
     */
    protected function tokenRecentlyCreated($createdAt): bool
    {
        if ($this->throttle <= 0) {
            return false;
        }

        return Carbon::parse($createdAt, 'UTC')->addSeconds($this->throttle)->isFuture();
    }

    public function deleteExpired(): void
    {
        $expiredAt = Carbon::now('UTC')->subSeconds($this->expires);

        $this->getTable()->where('created_at', '<', $expiredAt)->delete();
    }
}
