<?php

namespace App\Providers;

use App\Auth\Passwords\PasswordBrokerManager;
use App\Database\MySqlConnection;
use App\Database\PostgresConnection;
use App\Domains\Auth\Listeners\HandleWebSessionOnLogout;
use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\LorryHire\LorryHireLrDependencyGuard;
use App\Domains\Consignment\Dependency\CompositeLrDependencyGuard;
use App\Domains\OwnFleet\Trip\TripLrDependencyGuard;
use App\Domains\Partload\Challan\PartloadChallanLrDependencyGuard;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Subscription\Payments\Gateway\PaymentGateway;
use App\Domains\Subscription\Payments\Gateway\PaymentGatewayAuthorization;
use App\Domains\Subscription\Payments\Gateway\RazorpayClient;
use App\Domains\Subscription\Payments\Gateway\RazorpaySdkClient;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\Branch;
use App\Models\BranchRoleAssignment;
use App\Models\CompanyMembership;
use App\Models\Invitation;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Cache\RequestScopedMemo;
use App\Support\Files\Scanning\MalwareScanner;
use App\Support\Files\Scanning\MalwareScannerFactory;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Logout;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Razorpay\Api\Api;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Connection::resolverFor('pgsql', function ($connection, $database, $prefix, $config): PostgresConnection {
            return new PostgresConnection($connection, $database, $prefix, $config);
        });
        Connection::resolverFor('mysql', function ($connection, $database, $prefix, $config): MySqlConnection {
            return new MySqlConnection($connection, $database, $prefix, $config);
        });

        $this->app->singleton(MalwareScannerFactory::class, function ($app): MalwareScannerFactory {
            return new MalwareScannerFactory(isProduction: $app->isProduction());
        });

        $this->app->bind(MalwareScanner::class, function ($app): MalwareScanner {
            return $app->make(MalwareScannerFactory::class)->make();
        });

        $this->app->singleton(PermissionAuthorizer::class);
        $this->app->scoped(RequestScopedMemo::class);
        $this->app->singleton(WebSessionService::class);
        $this->app->singleton(SubscriptionClock::class);
        $this->app->singleton(CompositeLrDependencyGuard::class, function (): CompositeLrDependencyGuard {
            return new CompositeLrDependencyGuard([
                new TripLrDependencyGuard,
                new LorryHireLrDependencyGuard,
                new PartloadChallanLrDependencyGuard,
            ]);
        });

        $this->app->singleton(PaymentGatewayAuthorization::class);

        // Official Razorpay SDK client (PO-P1-DEPS). Bound only when live Razorpay is authorized.
        $this->app->bind(RazorpayClient::class, function ($app): RazorpayClient {
            /** @var PaymentGatewayAuthorization $auth */
            $auth = $app->make(PaymentGatewayAuthorization::class);
            $auth->assertGatewayAllowed('razorpay');

            return new RazorpaySdkClient(new Api($auth->keyId(), $auth->keySecret()));
        });

        // Razorpay when Administration enables complete credentials; otherwise DisabledPaymentGateway.
        // Direct Payment uses DirectPaymentGateway explicitly and does not depend on this binding.
        // Automated tests may rebind PaymentGateway to Tests\Support\Payments\HarnessPaymentGateway.
        $this->app->bind(PaymentGateway::class, function ($app): PaymentGateway {
            /** @var PaymentGatewayAuthorization $auth */
            $auth = $app->make(PaymentGatewayAuthorization::class);
            $class = $auth->resolveBindingClass();

            return $app->make($class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureWebSessionListeners();
        $this->configureParallelTestIsolation();
        $this->app->make('auth.password');
        $this->app->forgetInstance('auth.password');
        $this->app->forgetInstance('auth.password.broker');
        $this->app->singleton('auth.password', fn ($app): PasswordBrokerManager => new PasswordBrokerManager($app));

        Gate::policy(User::class, UserPolicy::class);

        Route::bind('membership', fn (string $value): CompanyMembership => CompanyMembership::query()
            ->whereKey($value)
            ->firstOrFail());

        Route::bind('branch', fn (string $value): Branch => Branch::query()
            ->whereKey($value)
            ->firstOrFail());

        Route::bind('invitation', fn (string $value): Invitation => Invitation::query()
            ->whereKey($value)
            ->firstOrFail());

        Route::bind('roleAssignment', fn (string $value): BranchRoleAssignment => BranchRoleAssignment::query()
            ->whereKey($value)
            ->firstOrFail());

        // Super Admin is a protected system privilege, independent of Permission Master.
        // Owner designation remains a company-level designation and is never granted here.
        Gate::before(function (?User $user, string $ability): ?bool {
            if (! $user instanceof User || ! $user->isSuperAdmin()) {
                return null;
            }

            if ($ability === 'actAsCompanyOwner') {
                return null;
            }

            return true;
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        if (app()->isProduction() && str_starts_with((string) config('app.url', ''), 'https://')) {
            URL::forceScheme('https');
        }

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    protected function configureWebSessionListeners(): void
    {
        Event::listen(Logout::class, HandleWebSessionOnLogout::class);
    }

    /**
     * Isolate cache prefixes, Redis key prefixes, file stores, sessions, and
     * storage roots per parallel test worker token.
     */
    protected function configureParallelTestIsolation(): void
    {
        if (! $this->app->runningUnitTests()) {
            return;
        }

        ParallelTesting::setUpProcess(function (int $token): void {
            $base = storage_path('framework/testing/w'.$token);
            foreach ([
                $base.'/cache/data',
                $base.'/cache/locks',
                $base.'/sessions',
                $base.'/app/private/files',
                $base.'/app/public',
                $base.'/tmp',
            ] as $dir) {
                File::ensureDirectoryExists($dir);
            }
        });

        ParallelTesting::setUpTestCase(function ($testCase): void {
            $token = ParallelTesting::token();
            if (! is_string($token) || $token === '') {
                return;
            }

            $base = storage_path('framework/testing/w'.$token);
            $redisPrefix = (string) config('database.redis.options.prefix', 'nexus-database-');
            if (! str_ends_with($redisPrefix, 'w'.$token.'_')) {
                $redisPrefix .= 'w'.$token.'_';
            }

            config([
                'cache.prefix' => 'nexus_test_w'.$token.'_',
                'database.redis.options.prefix' => $redisPrefix,
                'cache.stores.file.path' => $base.'/cache/data',
                'cache.stores.file.lock_path' => $base.'/cache/locks',
                'session.files' => $base.'/sessions',
                'filesystems.disks.local.root' => $base.'/app/private',
                'filesystems.disks.private_files.root' => $base.'/app/private/files',
                'filesystems.disks.public.root' => $base.'/app/public',
            ]);
        });

        ParallelTesting::tearDownProcess(function (int $token): void {
            $base = storage_path('framework/testing/w'.$token);
            if (File::isDirectory($base)) {
                File::deleteDirectory($base);
            }
        });
    }
}
