<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domains\Ulip\Access\UlipAccessService;
use App\Domains\Ulip\Audit\UlipAuditService;
use App\Domains\Ulip\UlipService;
use Illuminate\Support\ServiceProvider;

final class UlipServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(UlipAuditService::class);
        $this->app->singleton(UlipAccessService::class);
        $this->app->singleton(UlipService::class);
    }
}
