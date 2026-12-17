<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Authentication;

use App\Domains\Ulip\Enums\UlipEnvironment;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

/**
 * Redis-backed ULIP bearer token cache with a distributed login lock.
 */
final class UlipTokenManager
{
    private const TTL_SECONDS = 1500;

    private const LOCK_SECONDS = 50;

    public function get(UlipEnvironment $environment): ?string
    {
        $value = Redis::get($this->cacheKey($environment));

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function put(UlipEnvironment $environment, string $token): void
    {
        Redis::setex($this->cacheKey($environment), self::TTL_SECONDS, $token);
    }

    public function forget(UlipEnvironment $environment): void
    {
        Redis::del($this->cacheKey($environment));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withLoginLock(UlipEnvironment $environment, callable $callback): mixed
    {
        $lock = Cache::lock($this->lockKey($environment), self::LOCK_SECONDS);

        try {
            return $lock->block(20, $callback);
        } catch (LockTimeoutException $e) {
            throw new RuntimeException('ULIP authentication lock unavailable; concurrent login in progress.', 0, $e);
        }
    }

    public function loginLockSeconds(): int
    {
        return self::LOCK_SECONDS;
    }

    private function cacheKey(UlipEnvironment $environment): string
    {
        return 'ulip:'.$environment->value.':token';
    }

    private function lockKey(UlipEnvironment $environment): string
    {
        return 'ulip:'.$environment->value.':login-lock';
    }
}
