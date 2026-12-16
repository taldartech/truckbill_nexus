<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Authentication;

use App\Domains\Ulip\Enums\UlipEnvironment;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

final class UlipTokenManager
{
    public function get(UlipEnvironment $environment): ?string
    {
        $value = Redis::get($this->cacheKey($environment));

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function put(UlipEnvironment $environment, string $token): void
    {
        $ttl = max(60, (int) config('ulip.token_ttl_seconds', 1500));
        Redis::setex($this->cacheKey($environment), $ttl, $token);
    }

    public function forget(UlipEnvironment $environment): void
    {
        Redis::del($this->cacheKey($environment));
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
        $lock = Cache::lock($this->lockKey($environment), 15);

        return $lock->block(10, $callback);
    }

    private function cacheKey(UlipEnvironment $environment): string
    {
        $prefix = trim((string) config('ulip.redis_prefix', 'ulip'), ':');

        return "{$prefix}:{$environment->value}:token";
    }

    private function lockKey(UlipEnvironment $environment): string
    {
        $prefix = trim((string) config('ulip.redis_prefix', 'ulip'), ':');

        return "{$prefix}:{$environment->value}:login-lock";
    }
}
