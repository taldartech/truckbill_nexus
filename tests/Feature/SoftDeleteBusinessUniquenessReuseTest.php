<?php

use App\Domains\Master\BankCash\BankCashAccountService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleService;
use App\Domains\OwnFleetAssets\Enums\WorkshopType;
use App\Domains\OwnFleetAssets\Workshop\WorkshopService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\OwnerCatalogueItem;
use App\Models\Vehicle;
use App\Models\Workshop;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

test('vehicle registration can be reused after soft-delete while active duplicates remain blocked', function () {
    $ws = tripWorkspace([SubscriptionModule::OwnFleet->value, SubscriptionModule::Broker->value]);

    $vehicles = app(VehicleService::class);
    $registration = 'MH12SD1234';

    $truckType = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ws['owner']->id,
        'catalogue_type' => OwnerCatalogueType::TruckType->value,
        'name' => 'SDU Truck',
        'code' => null,
        'is_active' => true,
    ]);

    $first = $vehicles->create($ws['owner'], $ws['company'], null, [
        'registration_number' => $registration,
        'ownership' => VehicleOwnership::Market->value,
        'truck_type_id' => $truckType->id,
    ]);

    $vehicles->softDelete($ws['owner'], $first, 'Soft-delete for registration reuse');

    expect(Vehicle::withTrashed()->whereKey($first->id)->value('deleted_at'))->not->toBeNull();

    $second = $vehicles->create($ws['owner'], $ws['company'], null, [
        'registration_number' => $registration,
        'ownership' => VehicleOwnership::Market->value,
        'truck_type_id' => $truckType->id,
    ]);

    expect($second->registration_number)->toBe($registration)
        ->and($second->id)->not->toBe($first->id);

    expect(fn () => $vehicles->create($ws['owner'], $ws['company'], null, [
        'registration_number' => $registration,
        'ownership' => VehicleOwnership::Market->value,
        'truck_type_id' => $truckType->id,
    ]))->toThrow(ValidationException::class);

    $updated = $vehicles->update($ws['owner'], $second, [
        'registration_number' => $registration,
        'is_active' => true,
    ], 'Edit keeps same registration');

    expect($updated->id)->toBe($second->id)
        ->and($updated->registration_number)->toBe($registration);
});

test('bank/cash account name can be reused after soft-delete while active duplicates remain blocked', function () {
    $ws = tripWorkspace();
    $accounts = app(BankCashAccountService::class);
    $name = 'Ops Cash SoftDelete';

    $first = $accounts->create($ws['owner'], $ws['company'], $ws['branch'], [
        'account_kind' => 'cash',
        'name' => $name,
        'is_active' => true,
    ], 'Create cash for reuse');

    $accounts->softDelete($ws['owner'], $first, 'Soft-delete cash for reuse');

    $second = $accounts->create($ws['owner'], $ws['company'], $ws['branch'], [
        'account_kind' => 'cash',
        'name' => $name,
        'is_active' => true,
    ], 'Recreate cash after soft-delete');

    expect($second->name)->toBe($name)
        ->and($second->id)->not->toBe($first->id);

    expect(fn () => $accounts->create($ws['owner'], $ws['company'], $ws['branch'], [
        'account_kind' => 'cash',
        'name' => $name,
        'is_active' => true,
    ], 'Duplicate active cash'))->toThrow(ValidationException::class);
});

test('workshop code can be reused after soft-delete while active duplicates remain blocked', function () {
    $ws = tripWorkspace([SubscriptionModule::OwnFleet->value], ['workshop_job_cards']);
    tripActivate($ws['company'], $ws['branch']);
    tripGrantMany('customer.admin', [PermissionCodes::FLEET_JOB_CARD_MANAGE]);

    $workshops = app(WorkshopService::class);
    $code = 'WS-SDU-01';

    $first = $workshops->create($ws['owner'], $ws['company'], $ws['branch'], [
        'code' => $code,
        'name' => 'Workshop One',
        'workshop_type' => WorkshopType::Internal->value,
    ]);

    TenantContextHolder::inject(new TenantContext(
        companyId: $ws['company']->id,
        branchId: $ws['branch']->id,
        ownerId: (string) $ws['company']->owner_user_id,
    ));
    Workshop::query()->whereKey($first->id)->firstOrFail()->delete();
    TenantContextHolder::clear();

    $second = $workshops->create($ws['owner'], $ws['company'], $ws['branch'], [
        'code' => $code,
        'name' => 'Workshop Two',
        'workshop_type' => WorkshopType::Internal->value,
    ]);

    expect($second->code)->toBe($code)
        ->and($second->id)->not->toBe($first->id);

    expect(fn () => $workshops->create($ws['owner'], $ws['company'], $ws['branch'], [
        'code' => $code,
        'name' => 'Workshop Three',
        'workshop_type' => WorkshopType::Internal->value,
    ]))->toThrow(ValidationException::class);
});
