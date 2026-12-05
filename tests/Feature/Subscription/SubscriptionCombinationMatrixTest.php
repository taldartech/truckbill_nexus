<?php

declare(strict_types=1);

use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\CustomerWebSession;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    app()->forgetInstance(SubscriptionClock::class);
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    test()->withoutMiddleware(PreventRequestForgery::class);
});

/**
 * @return array<string, array{modules: list<string>, addons: list<string>}>
 */
function subscriptionCombinationDatasets(): array
{
    return [
        'SUB-01 broker only' => [
            'modules' => [SubscriptionModule::Broker->value],
            'addons' => [],
        ],
        'SUB-01b broker + lorry hire voucher' => [
            'modules' => [SubscriptionModule::Broker->value],
            'addons' => ['lorry_hire_voucher'],
        ],
        'SUB-02 ownfleet only' => [
            'modules' => [SubscriptionModule::OwnFleet->value],
            'addons' => [],
        ],
        'SUB-03 partload only' => [
            'modules' => [SubscriptionModule::Partload->value],
            'addons' => [],
        ],
        'SUB-03b partload + challan' => [
            'modules' => [SubscriptionModule::Partload->value],
            'addons' => ['challan_main_challan'],
        ],
        'SUB-04 broker + ownfleet' => [
            'modules' => [SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value],
            'addons' => [],
        ],
        'SUB-05 broker + partload' => [
            'modules' => [SubscriptionModule::Broker->value, SubscriptionModule::Partload->value],
            'addons' => [],
        ],
        'SUB-06 ownfleet + partload' => [
            'modules' => [SubscriptionModule::OwnFleet->value, SubscriptionModule::Partload->value],
            'addons' => [],
        ],
        'SUB-07 all operational modules' => [
            'modules' => [
                SubscriptionModule::Broker->value,
                SubscriptionModule::OwnFleet->value,
                SubscriptionModule::Partload->value,
            ],
            'addons' => [],
        ],
        'SUB-08 broker + accounting' => [
            'modules' => [SubscriptionModule::Broker->value],
            'addons' => ['accounting'],
        ],
        'SUB-09 ownfleet + accounting' => [
            'modules' => [SubscriptionModule::OwnFleet->value],
            'addons' => ['accounting'],
        ],
        'SUB-10 partload + accounting' => [
            'modules' => [SubscriptionModule::Partload->value],
            'addons' => ['accounting'],
        ],
        'SUB-11 all operational + accounting' => [
            'modules' => [
                SubscriptionModule::Broker->value,
                SubscriptionModule::OwnFleet->value,
                SubscriptionModule::Partload->value,
            ],
            'addons' => ['accounting'],
        ],
    ];
}

/**
 * @param  list<string>  $modules
 * @param  list<string>  $addons
 * @return array<string, bool>
 */
function expectedNavigationFlags(array $modules, array $addons = []): array
{
    $set = array_flip($modules);
    $addonSet = array_flip($addons);

    $hasFtl = isset($set['broker']) || isset($set['ownfleet']);
    $hasHire = isset($set['broker']) && isset($addonSet['lorry_hire_voucher']);
    $hasChallan = isset($set['partload']) && isset($addonSet['challan_main_challan']);

    return [
        'bilty_register' => $hasFtl,
        'broker_lorry_hires' => $hasHire,
        'broker_vouchers' => $hasHire,
        'partload_bilties' => isset($set['partload']),
        'partload_challans' => $hasChallan,
        'ownfleet_vehicle_drivers' => isset($set['ownfleet']),
        'masters_truck_types' => isset($set['ownfleet']),
        'accounting' => false,
    ];
}

dataset('subscription_combinations', subscriptionCombinationDatasets());

test('subscription combination matrix aligns navigation flags and blocks cross-module direct URLs', function (array $modules, array $addons): void {
    $ctx = tripWorkspace($modules, $addons);
    tripActivate($ctx['company'], $ctx['branch']);
    CompanyCapabilityResolver::invalidate($ctx['company']);

    if (in_array(SubscriptionModule::Broker->value, $modules, true)) {
        tripGrantMany('customer.admin', [
            PermissionCodes::BROKER_LORRY_HIRE_VIEW,
            PermissionCodes::BROKER_VOUCHER_VIEW,
            PermissionCodes::BROKER_INVOICE_VIEW,
        ]);
    }
    if (in_array(SubscriptionModule::Partload->value, $modules, true)) {
        tripGrantMany('customer.admin', [
            PermissionCodes::PARTLOAD_CHALLAN_VIEW,
            PermissionCodes::PARTLOAD_INWARD_VIEW,
            PermissionCodes::PARTLOAD_DR_VIEW,
        ]);
    }

    rbacHttpAs($ctx['owner'], ['company' => $ctx['company'], 'branch' => $ctx['branch']]);
    tripGrantMany('customer.admin', [PermissionCodes::PLATFORM_VIEW]);

    $expected = expectedNavigationFlags($modules, $addons);
    if (in_array('accounting', $addons, true)) {
        tripGrantMany('customer.admin', [
            PermissionCodes::BRANCH_ACCOUNTING_VIEW,
            PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW,
            PermissionCodes::PLATFORM_VIEW_FREIGHT,
        ]);
        $expected['accounting'] = true;
    }

    $this->followingRedirects()
        ->get(route('branch.dashboard'))
        ->assertOk()
        ->assertInertia(function ($page) use ($expected): void {
            $nav = $page->toArray()['props']['workspace']['navigation'];
            foreach ($expected as $key => $value) {
                expect($nav[$key] ?? false)->toBe($value);
            }
        });

    $resolver = app(CompanyCapabilityResolver::class);
    $hasHireAddon = in_array('lorry_hire_voucher', $addons, true);

    expect($resolver->allowsRead($ctx['company'], CompanyCapabilities::BROKER_LORRY_HIRE))
        ->toBe(in_array(SubscriptionModule::Broker->value, $modules, true) && $hasHireAddon);
    expect($resolver->allowsRead($ctx['company'], CompanyCapabilities::OWNFLEET_TRIPS))
        ->toBe(in_array(SubscriptionModule::OwnFleet->value, $modules, true));
    expect($resolver->allowsRead($ctx['company'], CompanyCapabilities::PARTLOAD_LR))
        ->toBe(in_array(SubscriptionModule::Partload->value, $modules, true));
    expect($resolver->allowsRead($ctx['company'], CompanyCapabilities::LR_UNIFIED))
        ->toBe(
            in_array(SubscriptionModule::Broker->value, $modules, true)
            || in_array(SubscriptionModule::OwnFleet->value, $modules, true),
        );
    expect($resolver->allowsRead($ctx['company'], CompanyCapabilities::ACCOUNTING))
        ->toBe(in_array('accounting', $addons, true));
})->with('subscription_combinations');

test('subscription combination HTTP denies cross-module indexes', function (array $modules, array $addons): void {
    $ctx = tripWorkspace($modules, $addons);
    tripActivate($ctx['company'], $ctx['branch']);
    CompanyCapabilityResolver::invalidate($ctx['company']);

    $allCustomerCodes = PermissionCodes::customerAllCodes();
    foreach ($allCustomerCodes as $code) {
        tripGrant('customer.admin', $code);
    }

    $this->flushSession();
    auth()->guard('web')->logout();
    app('auth')->forgetGuards();
    CustomerWebSession::query()->where('user_id', $ctx['owner']->id)->delete();
    $login = $this->post(route('login.store'), [
        'email' => $ctx['owner']->email,
        'password' => 'owner-secret',
    ]);
    foreach ($login->headers->getCookies() as $cookie) {
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }
    enterBranchWorkspace($ctx['company'], $ctx['branch'])->assertRedirect();

    $hasBroker = in_array(SubscriptionModule::Broker->value, $modules, true);
    $hasOwnFleet = in_array(SubscriptionModule::OwnFleet->value, $modules, true);
    $hasPartload = in_array(SubscriptionModule::Partload->value, $modules, true);
    $hasFtl = $hasBroker || $hasOwnFleet;
    $hasAccounting = in_array('accounting', $addons, true);
    $hasHireAddon = in_array('lorry_hire_voucher', $addons, true);
    $hasChallanAddon = in_array('challan_main_challan', $addons, true);

    $assertAccess = function (string $routeName, bool $allowed): void {
        $response = test()->get(route($routeName));
        if ($allowed) {
            $response->assertOk();
        } else {
            $response->assertStatus(403);
        }
    };

    $assertAccess('branch.lorry-receipts.index', $hasFtl);
    $assertAccess('branch.broker.lorry-hires.index', $hasBroker && $hasHireAddon);
    $assertAccess('branch.partload.challans.index', $hasPartload && $hasChallanAddon);
    $assertAccess('branch.vehicle-drivers.index', $hasOwnFleet);
    $assertAccess('branch.accounting.vouchers.index', $hasAccounting);
})->with('subscription_combinations');

test('named branch routes declare subscription capability middleware or are exempt', function (): void {
    /** @var array{exempt: list<string>, routes: array<string, string>} $catalog */
    $catalog = config('subscription_route_capabilities');
    $exempt = $catalog['exempt'];

    foreach ($catalog['routes'] as $routeName => $capability) {
        $route = Route::getRoutes()->getByName($routeName);
        expect($route)->not->toBeNull("Missing route [{$routeName}]");
        $middleware = $route->gatherMiddleware();
        $matches = collect($middleware)->contains(
            fn (string $mw): bool => str_starts_with($mw, 'company.capability:')
                && (str_contains($mw, $capability) || str_contains($mw, explode('.', $capability)[0])),
        );
        expect($matches)->toBeTrue("Route [{$routeName}] missing middleware for [{$capability}]");
    }

    foreach ($exempt as $routeName) {
        expect(Route::getRoutes()->getByName($routeName))->not->toBeNull();
    }
});
