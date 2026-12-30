<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\Trip\TripService;
use App\Models\CustomerWebSession;
use App\Models\Trip;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\UlipApiCatalogueSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/OwnFleetTripHelpers.php';

const TRIP_TOLL_VEHICLE = 'CG07BC9186';

function tripTollSetUp(array $addons = []): array
{
    TenantContextHolder::clear();
    Cache::flush();
    config(['ulip.enabled' => true, 'inertia.ssr.enabled' => false]);
    ulipFakeFastagTransactions(null, true);
    ulipFakeTollPlazas(null, true);
    fakeUlipHttp();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new UlipApiCatalogueSeeder)->run();
    test()->withoutMiddleware(PreventRequestForgery::class);

    $ctx = tripWorkspace(addonCodes: $addons);
    $ctx['vehicle']->forceFill(['registration_number' => TRIP_TOLL_VEHICLE])->save();
    $ctx['billingCustomer'] = tripCreateBillingCustomer($ctx);

    return $ctx;
}

function tripTollAs(array $ctx, ?User $user = null): mixed
{
    $user ??= $ctx['member'];
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    return test();
}

function tripTollTrip(array $ctx, CarbonImmutable $departure, ?CarbonImmutable $arrival = null, string $type = 'one_way'): Trip
{
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);
    $trip->forceFill([
        'status' => $arrival === null ? TripStatus::InProgress : TripStatus::Completed,
        'trip_type' => $type,
        'departure_at' => $departure,
        'actual_arrival_at' => $arrival,
    ])->save();

    return $trip->fresh();
}

function tripTollDispatched(array $ctx): Trip
{
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);
    tripFullyAllocateForInvoice($ctx, $trip);

    return app(TripService::class)->dispatch($trip, $ctx['member'], ['starting_odometer' => '1000'])->fresh();
}

/**
 * @param  array<string, CarbonImmutable>  $crossings
 */
function tripTollCrossings(array $crossings, string $plaza = 'Tundla Toll Plaza', string $geocode = '27.2183,78.2729'): void
{
    $rows = [];
    foreach ($crossings as $sequence => $at) {
        $rows[] = ulipFakeFastagTransaction(
            (string) $sequence,
            $at->timezone('Asia/Kolkata')->format('Y-m-d H:i:s').'.0',
            TRIP_TOLL_VEHICLE,
            $plaza,
            $geocode,
        );
    }

    ulipFakeFastagTransactions($rows, true);
}

function tripTollFetch(array $ctx, Trip $trip): void
{
    tripTollAs($ctx)->post(route('branch.trips.tolls.fetch', $trip))->assertSessionHasNoErrors();
}

function tripTollPlaza(array $overrides = []): array
{
    $today = CarbonImmutable::now('Asia/Kolkata');

    return ulipFakeTollPlaza([
        'dtEffectiveRates' => $today->subMonth()->format('d-m-Y'),
        'dtRateRevision' => $today->addMonth()->format('d-m-Y'),
        ...$overrides,
    ]);
}

function tripTollClassify(array $ctx, string $category = 'bus_truck'): void
{
    tripTollAs($ctx)->post(route('branch.vehicles.fastag.fetch', $ctx['vehicle']))->assertSessionHasNoErrors();
    tripTollAs($ctx)->post(route('branch.vehicles.fastag.toll-category', $ctx['vehicle']), ['toll_category' => $category])->assertSessionHasNoErrors();
}
