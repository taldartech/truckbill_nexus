<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Authentication;

use App\Domains\Ulip\Enums\UlipEnvironment;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

final class UlipTokenManager
{
    public function get(UlipEnvironment $environment): ?string
    {
        $value = Redis::get($this->cacheKey($environment));

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function put(UlipEnvironment $environment, string $token, ?string $ownerToken = null): void
    {
        $ttl = max(60, (int) config('ulip.token_ttl_seconds', 1500));
        Redis::setex($this->cacheKey($environment), $ttl, $token);

        if ($ownerToken !== null) {
            Redis::setex($this->ownerKey($environment), $ttl, $ownerToken);
        }
    }

    public function forget(UlipEnvironment $environment, ?string $ownerToken = null): void
    {
        if ($ownerToken !== null) {
            $currentOwner = Redis::get($this->ownerKey($environment));
            if (is_string($currentOwner) && $currentOwner !== '' && ! hash_equals($currentOwner, $ownerToken)) {
                // A newer login owns the cache entry; do not invalidate it.
                return;
            }
        }

        Redis::del($this->cacheKey($environment));
        Redis::del($this->ownerKey($environment));
    }

    public function refreshTtl(UlipEnvironment $environment): void
    {
        if (! (bool) config('ulip.token_sliding_refresh', true)) {
            return;
        }

        $key = $this->cacheKey($environment);
        $ttl = max(60, (int) config('ulip.token_ttl_seconds', 1500));
        if (Redis::exists($key) > 0) {
            Redis::expire($key, $ttl);
            if (Redis::exists($this->ownerKey($environment)) > 0) {
                Redis::expire($this->ownerKey($environment), $ttl);
            }
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withLoginLock(UlipEnvironment $environment, callable $callback): mixed
    {
        $lockSeconds = $this->loginLockSeconds();
        $blockSeconds = min(60, max(10, (int) ceil($lockSeconds / 2)));
        $lock = Cache::lock($this->lockKey($environment), $lockSeconds);

        try {
            return $lock->block($blockSeconds, $callback);
        } catch (LockTimeoutException $e) {
            throw new RuntimeException('ULIP authentication lock unavailable; concurrent login in progress.', 0, $e);
        }
    }

    public function loginLockSeconds(): int
    {
        $connect = (float) config('ulip.connect_timeout', 5);
        $request = (float) config('ulip.request_timeout', 30);
        $configured = (int) config('ulip.auth_lock_seconds', 0);

        if ($configured > 0) {
            return max(30, $configured);
        }

        // Lock must outlive connect + request + scheduling buffer.
        return max(45, (int) ceil($connect + $request + 15));
    }

    private function cacheKey(UlipEnvironment $environment): string
    {
        $prefix = trim((string) config('ulip.redis_prefix', 'ulip'), ':');

        return "{$prefix}:{$environment->value}:token";
    }

    private function ownerKey(UlipEnvironment $environment): string
    {
        $prefix = trim((string) config('ulip.redis_prefix', 'ulip'), ':');

        return "{$prefix}:{$environment->value}:token-owner";
    }

    private function lockKey(UlipEnvironment $environment): string
    {
        $prefix = trim((string) config('ulip.redis_prefix', 'ulip'), ':');

        return "{$prefix}:{$environment->value}:login-lock";
    }
}
