<?php

declare(strict_types=1);

namespace App\Auth\Passwords;

use Illuminate\Auth\Passwords\CacheTokenRepository;
use Illuminate\Auth\Passwords\PasswordBrokerManager as BasePasswordBrokerManager;
use Illuminate\Auth\Passwords\TokenRepositoryInterface;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

class PasswordBrokerManager extends BasePasswordBrokerManager
{
    /**
     * @param  array<string, mixed>  $config
     */
    protected function createTokenRepository(array $config): TokenRepositoryInterface
    {
        $key = (string) $this->config()->get('app.key');

        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7), true) ?: '';
        }

        $expire = ((int) ($config['expire'] ?? 60)) * 60;
        $throttle = (int) ($config['throttle'] ?? 0);

        if (($config['driver'] ?? null) === 'cache') {
            $store = $this->cache()->store(isset($config['store']) ? (string) $config['store'] : null);
            if (! $store instanceof CacheRepository) {
                throw new RuntimeException('Password reset cache store must be an Illuminate cache repository.');
            }

            return new CacheTokenRepository(
                $store,
                $this->hasher(),
                $key,
                $expire,
                $throttle,
            );
        }

        return new UtcDatabaseTokenRepository(
            $this->database()->connection(isset($config['connection']) ? (string) $config['connection'] : null),
            $this->hasher(),
            (string) $config['table'],
            $key,
            $expire,
            $throttle,
        );
    }

    private function config(): ConfigRepository
    {
        return $this->app->make(ConfigRepository::class);
    }

    private function cache(): CacheFactory
    {
        return $this->app->make(CacheFactory::class);
    }

    private function hasher(): Hasher
    {
        return $this->app->make(Hasher::class);
    }

    private function database(): DatabaseManager
    {
        return $this->app->make(DatabaseManager::class);
    }
}
