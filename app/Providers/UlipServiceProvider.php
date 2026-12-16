<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domains\Ulip\Access\UlipAccessService;
use App\Domains\Ulip\Adapters\Mca\Mca03CompanyAdapter;
use App\Domains\Ulip\Adapters\Mca\Mca04DirectorsAdapter;
use App\Domains\Ulip\Adapters\Mca\Mca05DirectorAdapter;
use App\Domains\Ulip\Audit\UlipAuditService;
use App\Domains\Ulip\Authentication\UlipAuthenticationService;
use App\Domains\Ulip\Authentication\UlipTokenManager;
use App\Domains\Ulip\Client\LiveUlipTransport;
use App\Domains\Ulip\Client\MockUlipTransport;
use App\Domains\Ulip\Client\UlipHttpClient;
use App\Domains\Ulip\Contracts\UlipTransport;
use App\Domains\Ulip\Gateway\UlipGateway;
use App\Domains\Ulip\Registry\UlipApiRegistry;
use App\Domains\Ulip\Usage\UlipUsageService;
use Illuminate\Support\ServiceProvider;

final class UlipServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(UlipHttpClient::class);
        $this->app->singleton(UlipTokenManager::class);
        $this->app->singleton(UlipAuditService::class);
        $this->app->singleton(UlipAccessService::class);
        $this->app->singleton(UlipUsageService::class);

        $this->app->singleton(UlipTransport::class, function ($app): UlipTransport {
            $forceMock = (bool) config('ulip.force_mock', false);
            $environment = (string) config('ulip.environment', 'mock');

            // Production must never serve mock responses as genuine verification outside automated tests.
            if ($environment === 'production') {
                if ($forceMock && ! $app->environment('testing')) {
                    throw new \RuntimeException('ULIP_FORCE_MOCK cannot be enabled when ULIP_ENVIRONMENT=production.');
                }

                if ($forceMock && $app->environment('testing')) {
                    return new MockUlipTransport;
                }

                return new LiveUlipTransport($app->make(UlipHttpClient::class));
            }

            if ($forceMock || $environment === 'mock') {
                return new MockUlipTransport;
            }

            return new LiveUlipTransport($app->make(UlipHttpClient::class));
        });

        $this->app->singleton(UlipAuthenticationService::class);
        $this->app->singleton(UlipApiRegistry::class, function ($app): UlipApiRegistry {
            $registry = new UlipApiRegistry($app);
            $registry->registerAdapters([
                Mca03CompanyAdapter::class,
                Mca04DirectorsAdapter::class,
                Mca05DirectorAdapter::class,
            ]);

            return $registry;
        });

        $this->app->singleton(UlipGateway::class);
    }
}
