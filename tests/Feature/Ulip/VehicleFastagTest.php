<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Rbac\PermissionCodes;
use App\Models\CustomerWebSession;
use App\Models\Ulip\UlipApi;
use App\Models\User;
use App\Models\VehicleFastag;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\UlipApiCatalogueSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    config(['ulip.enabled' => true, 'inertia.ssr.enabled' => false]);
    fakeUlipHttp();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new UlipApiCatalogueSeeder)->run();
    $this->withoutMiddleware(PreventRequestForgery::class);

    $this->ctx = tripWorkspace();
    $this->ctx['vehicle']->forceFill(['registration_number' => 'MP09HF4987'])->save();
});

afterEach(function () {
    TenantContextHolder::clear();
});

function vehicleFastagAs(User $user, array $ctx): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

function vehicleFastagRequest(array $ctx): mixed
{
    vehicleFastagAs($ctx['member'], $ctx);

    return test();
}

test('fetching FASTag details selects the only active tag and masks tag IDs', function () {
    $vehicle = $this->ctx['vehicle'];

    vehicleFastagRequest($this->ctx)->post(route('branch.vehicles.fastag.fetch', $vehicle))->assertSessionHasNoErrors();

    $tags = VehicleFastag::query()->where('vehicle_id', $vehicle->id)->get();
    expect($tags)->toHaveCount(2)
        ->and($tags->firstWhere('is_selected', true)?->tag_status)->toBe('A')
        ->and($vehicle->fresh()->registration_number)->toBe('MP09HF4987');

    $response = vehicleFastagRequest($this->ctx)->get(route('branch.vehicles.show', $vehicle))->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->has('fastagDetails.tags', 2)
        ->where('fastagDetails.can_manage', true)
        ->missing('fastagDetails.tags.0.tag_id'));
    expect($response->getContent())->not->toContain('34161FA82033E764D9F45341');
});

test('multiple active FASTags require a manual selection of an active tag', function () {
    $vehicle = $this->ctx['vehicle'];
    $vehicle->forceFill(['registration_number' => 'MH12MULTI1'])->save();

    vehicleFastagRequest($this->ctx)->post(route('branch.vehicles.fastag.fetch', $vehicle))->assertSessionHasNoErrors();
    $tags = VehicleFastag::query()->where('vehicle_id', $vehicle->id)->get();
    expect($tags->where('is_selected', true))->toHaveCount(0);

    $inactive = $tags->firstWhere('tag_status', 'I');
    vehicleFastagRequest($this->ctx)->post(route('branch.vehicles.fastag.select', $vehicle), ['fastag_id' => $inactive->id])
        ->assertSessionHasErrors('fastag');

    $active = $tags->firstWhere('tag_status', 'A');
    vehicleFastagRequest($this->ctx)->post(route('branch.vehicles.fastag.select', $vehicle), ['fastag_id' => $active->id])
        ->assertSessionHasNoErrors();
    vehicleFastagRequest($this->ctx)->post(route('branch.vehicles.fastag.fetch', $vehicle))->assertSessionHasNoErrors();

    expect(VehicleFastag::query()->where('is_selected', true)->pluck('id')->all())->toBe([$active->id]);
});

test('the toll category is stored only when chosen', function () {
    $vehicle = $this->ctx['vehicle'];

    vehicleFastagRequest($this->ctx)->post(route('branch.vehicles.fastag.fetch', $vehicle));
    expect($vehicle->fresh()->toll_category)->toBeNull();

    vehicleFastagRequest($this->ctx)->post(route('branch.vehicles.fastag.toll-category', $vehicle), ['toll_category' => 'bus_truck'])
        ->assertSessionHasNoErrors();
    expect($vehicle->fresh()->toll_category?->value)->toBe('bus_truck');
});

test('a failed FASTag lookup keeps saved details', function () {
    $vehicle = $this->ctx['vehicle'];
    vehicleFastagRequest($this->ctx)->post(route('branch.vehicles.fastag.fetch', $vehicle));

    $vehicle->forceFill(['registration_number' => 'XX00NONE00'])->save();
    vehicleFastagRequest($this->ctx)->post(route('branch.vehicles.fastag.fetch', $vehicle))->assertSessionHasErrors('fastag');

    expect(VehicleFastag::query()->where('vehicle_id', $vehicle->id)->count())->toBe(2);
});

test('FASTag details respect permissions, tenancy and the API switch', function () {
    $vehicle = $this->ctx['vehicle'];

    vehicleFastagAs($this->ctx['viewer'], $this->ctx);
    $this->post(route('branch.vehicles.fastag.fetch', $vehicle))->assertForbidden();

    $other = tripWorkspace();
    vehicleFastagAs($other['member'], $other);
    $this->post(route('branch.vehicles.fastag.fetch', $vehicle))->assertNotFound();

    tripRevoke('customer.admin', PermissionCodes::MASTERS_FASTAG_LOOKUP);
    vehicleFastagRequest($this->ctx)->post(route('branch.vehicles.fastag.fetch', $vehicle))->assertForbidden();

    UlipApi::query()->where('code', 'FASTAG_02')->update(['is_enabled' => false]);
    vehicleFastagAs($this->ctx['owner'], $this->ctx);
    $this->post(route('branch.vehicles.fastag.fetch', $vehicle))->assertNotFound();
    vehicleFastagAs($this->ctx['owner'], $this->ctx);
    $this->get(route('branch.vehicles.show', $vehicle))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('fastagDetails', null));
});
