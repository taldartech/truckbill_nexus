<?php

declare(strict_types=1);

use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\TyreLayout\TyreLayoutService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Enums\TyreStatus;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\OwnFleetAssets\Tyres\TyreService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Company;
use App\Models\StoreStockBalance;
use App\Models\Tyre;
use App\Models\TyreFitment;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/AccountingHttpHelpers.php';
require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function seedTyreContext(): array
{
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['tyre', 'spare_parts_store', 'vehicle_documents']);

    /** @var Company $company */
    $company = $ctx['company'];
    /** @var User $owner */
    $owner = $ctx['owner'];
    $branch = $ctx['branch'];

    $layout = app(TyreLayoutService::class)->create($owner, $company, [
        'name' => '6-Wheeler Standard',
        'spare_tyre_count' => 1,
        'axles' => [
            ['sequence' => 1, 'configuration' => 'single'],
            ['sequence' => 2, 'configuration' => 'dual'],
        ],
        'remark' => 'Test 6-wheeler layout',
    ]);

    $positions = app(TyreService::class)->positionsForVehicle(new Vehicle(['tyre_layout_id' => $layout->id]));
    $posKeys = array_values(array_map(static fn (array $p): string => $p['position_key'], $positions));

    $vehicleA = Vehicle::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'registration_number' => 'MH12TR1001',
        'ownership' => VehicleOwnership::Own->value,
        'tyre_layout_id' => $layout->id,
        'current_odometer_km' => '100000.0',
        'is_active' => true,
    ]);

    $vehicleB = Vehicle::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'registration_number' => 'MH12TR1002',
        'ownership' => VehicleOwnership::Own->value,
        'tyre_layout_id' => $layout->id,
        'current_odometer_km' => '55000.0',
        'is_active' => true,
    ]);

    $marketVehicle = Vehicle::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'registration_number' => 'MH14MK9001',
        'ownership' => VehicleOwnership::Market->value,
        'is_active' => true,
    ]);

    $store = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'name' => 'Central Tyre Bay',
        'store_code' => 'TYRE-BAY',
        'branch_id' => $branch->id,
    ]);

    $tyrePart = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'TYR-1000R20',
        'name' => 'MRF 10.00R20 Radial',
        'category_name' => 'Tyres',
        'part_classification' => SparePartClassification::Tyre->value,
        'unit_of_measurement' => 'piece',
        'allows_fractional_qty' => false,
        'gst_rate_percent' => '28',
    ]);

    test()->actingAs($owner);
    $vendor = app(PartyService::class)->create(
        $owner,
        $company,
        $branch,
        [
            'name' => 'Shree Tyre Retreaders',
            'contact_person' => 'Ramesh',
            'contact_number' => '9822011223',
        ],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );

    return [
        ...$ctx,
        'layout' => $layout,
        'posKeys' => $posKeys,
        'vehicleA' => $vehicleA,
        'vehicleB' => $vehicleB,
        'marketVehicle' => $marketVehicle,
        'store' => $store,
        'tyrePart' => $tyrePart,
        'vendor' => $vendor,
    ];
}

it('executes complete tyre lifecycle with stock reconciliation, rotation, retread, repair, warranty, and disposal', function (): void {
    Storage::fake('local');
    $ctx = seedTyreContext();
    $owner = $ctx['owner'];
    $company = $ctx['company'];
    $branch = $ctx['branch'];
    $store = $ctx['store'];
    $part = $ctx['tyrePart'];
    $vehicleA = $ctx['vehicleA'];
    $vehicleB = $ctx['vehicleB'];
    $vendor = $ctx['vendor'];
    [$pos0, $pos1, $pos2] = $ctx['posKeys'];
    $posSpare = $ctx['posKeys'][count($ctx['posKeys']) - 1];

    $service = app(TyreService::class);

    // 1. Register tyre with store stock sync -> +1 unit in StoreStockBalance
    $tyre1 = $service->registerTyre($owner, $company, $branch, [
        'serial_number' => 'MRF-LIFE-001',
        'spare_part_id' => $part->id,
        'store_id' => $store->id,
        'record_store_receipt' => true,
        'brand' => 'MRF',
        'model' => 'Steel Muscle',
        'size' => '10.00R20',
        'purchase_date' => '2026-10-01',
        'purchase_cost' => '20000.00',
        'supplier_party_id' => $vendor->id,
        'initial_tread_depth_mm' => '16.5',
    ]);

    // Zero usage -> cost_per_km is null (never divides by zero!)
    $zeroAnalytics = $service->lifecycleAnalytics($tyre1);
    expect($zeroAnalytics['total_km'])->toBe('0.0')
        ->and($zeroAnalytics['cost_per_km'])->toBeNull();

    $bal = StoreStockBalance::query()->where('store_id', $store->id)->where('spare_part_id', $part->id)->firstOrFail();
    expect((float) $bal->physical_qty)->toBe(1.0);

    // Duplicate serial within same company rejected
    expect(fn () => $service->registerTyre($owner, $company, $branch, [
        'serial_number' => 'mrf-life-001',
        'brand' => 'MRF',
        'size' => '10.00R20',
    ]))->toThrow(ValidationException::class);

    // 2. Install on Vehicle A [pos0] at 100,000 km -> stock drops to 0
    $service->install($owner, $company, $branch, $tyre1, $vehicleA, $pos0, [
        'installed_at' => '2026-10-05',
        'odometer_km' => '100000',
        'tread_depth_mm' => '16.5',
    ]);

    $bal->refresh();
    expect((float) $bal->physical_qty)->toBe(0.0);
    expect($tyre1->fresh()->status)->toBe(TyreStatus::Installed);

    // 3. Rotate pos0 -> pos1 at 112,000 km -> stint +12,000 km preserved without resetting cumulative km
    $service->rotate($owner, $company, $branch, $vehicleA, [
        'from_position_key' => $pos0,
        'to_position_key' => $pos1,
        'rotation_date' => '2026-11-01',
        'odometer_km' => '112000',
        'remarks' => 'Even wear rotation',
    ]);

    $tyre1->refresh();
    expect($tyre1->current_position_key)->toBe($pos1)
        ->and((string) $tyre1->cumulative_km)->toBe('12000.0');

    // 4. Inter-vehicle transfer from Vehicle A (120,000 km -> +8,000 km) to Vehicle B (55,000 km -> 58,000 km)
    // Proves Vehicle A odometer is NEVER subtracted from Vehicle B odometer!
    $service->transferBetweenVehicles($owner, $company, $branch, $tyre1, $vehicleB, [
        'target_position_key' => $pos2,
        'transfer_date' => '2026-11-15',
        'source_odometer_km' => '120000',
        'target_odometer_km' => '55000',
        'remarks' => 'Reassigned to secondary truck',
    ]);

    $tyre1->refresh();
    expect($tyre1->current_vehicle_id)->toBe($vehicleB->id)
        ->and($tyre1->current_position_key)->toBe($pos2)
        ->and((string) $tyre1->cumulative_km)->toBe('20000.0');

    // 5. Remove on Vehicle B at 65,000 km (+10,000 km -> total 30,000 km) -> send for retread -> receive back
    $service->remove($owner, $company, $branch, $tyre1, [
        'removed_at' => '2026-11-25',
        'odometer_km' => '65000',
        'removal_reason' => 'Retread Due',
        'next_destination' => 'retread',
    ]);

    $retread = $service->sendForRetread($owner, $company, $branch, $tyre1->fresh(), [
        'vendor_party_id' => $vendor->id,
        'retread_type' => 'Cold Retread (Precured)',
        'dispatch_date' => '2026-11-26',
    ]);

    $service->receiveFromRetread($owner, $company, $branch, $retread, [
        'received_date' => '2026-12-01',
        'return_store_id' => $store->id,
        'retread_cost' => '4500.00',
        'tread_depth_mm' => '15.0',
    ]);

    // Same physical tyre preserved, retread_count = 1, back in store stock = 1!
    $tyre1->refresh();
    $bal->refresh();
    expect($tyre1->status)->toBe(TyreStatus::InStock)
        ->and($tyre1->retread_count)->toBe(1)
        ->and((string) $tyre1->retread_cost_total)->toBe('4500.00')
        ->and((string) $tyre1->cumulative_km)->toBe('30000.0')
        ->and((float) $bal->physical_qty)->toBe(1.0);

    // 6. Puncture repair cost 500 -> reinstall -> atomic replace with tyre2 -> dispose tyre1 with recovery 1,000
    $service->recordRepair($owner, $company, $branch, $tyre1, [
        'repair_type' => 'puncture',
        'cost' => '500.00',
        'description' => 'Sidewall patch repair',
    ]);

    $tyre2 = $service->registerTyre($owner, $company, $branch, [
        'serial_number' => 'MRF-LIFE-002',
        'spare_part_id' => $part->id,
        'store_id' => $store->id,
        'record_store_receipt' => true,
        'brand' => 'MRF',
        'size' => '10.00R20',
        'purchase_date' => '2026-12-01',
        'purchase_cost' => '21000.00',
    ]);

    $service->install($owner, $company, $branch, $tyre1, $vehicleB, $pos0, [
        'installed_at' => '2026-12-02',
        'odometer_km' => '65500',
    ]);

    $service->replace($owner, $company, $branch, $vehicleB, $tyre1->fresh(), $tyre2, [
        'removed_at' => '2026-12-04',
        'odometer_km' => '75500',
        'removal_reason' => 'Tread Worn',
        'next_destination' => 'repair',
    ], [
        'installed_at' => '2026-12-04',
        'odometer_km' => '75500',
    ]);

    $tyre1->refresh();
    $tyre2->refresh();
    expect($tyre1->status)->toBe(TyreStatus::UnderRepair)
        ->and((string) $tyre1->cumulative_km)->toBe('40000.0')
        ->and($tyre2->status)->toBe(TyreStatus::Installed)
        ->and($tyre2->current_position_key)->toBe($pos0);

    // Total cost before disposal = 20000 + 4500 + 500 = 25000. Dispose with recovery 1000 -> net 24000 over 40000 km = 0.60/km!
    $proof = UploadedFile::fake()->create('scrap-receipt.pdf', 120, 'application/pdf');
    $service->dispose($owner, $company, $branch, $tyre1, [
        'disposal_date' => '2026-12-05',
        'disposal_type' => 'sale',
        'disposal_reason' => 'Scrap Sale',
        'disposal_recovery' => '1000.00',
    ], $proof);

    $tyre1->refresh();
    $finalAnalytics = $service->lifecycleAnalytics($tyre1);
    expect($tyre1->status)->toBe(TyreStatus::Disposed)
        ->and($finalAnalytics['total_km'])->toBe('40000.0')
        ->and($finalAnalytics['total_lifecycle_cost'])->toBe('24000.00')
        ->and($finalAnalytics['cost_per_km'])->toBe('0.60');

    // Disposed tyre can never be reinstalled
    expect(fn () => $service->install($owner, $company, $branch, $tyre1, $vehicleA, $posSpare, [
        'odometer_km' => '125000',
    ]))->toThrow(ValidationException::class);

    // Warranty claim never auto-approves until explicit resolution
    $tyre3 = $service->registerTyre($owner, $company, $branch, [
        'serial_number' => 'MRF-LIFE-003',
        'store_id' => $store->id,
        'brand' => 'MRF',
        'size' => '10.00R20',
        'purchase_cost' => '18000.00',
    ]);
    $claim = $service->submitWarrantyClaim($owner, $company, $branch, $tyre3, [
        'vendor_party_id' => $vendor->id,
        'claim_reason' => 'Premature ply separation',
        'claimed_amount' => '12000.00',
    ]);
    expect($claim->status)->toBe('submitted')
        ->and((string) $claim->approved_credit_amount)->toBe('0.00');

    $resolved = $service->resolveWarrantyClaim($owner, $company, $branch, $claim, [
        'status' => 'approved_credit',
        'approved_credit_amount' => '9500.00',
    ]);
    expect($resolved->status)->toBe('approved_credit')
        ->and((string) $resolved->approved_credit_amount)->toBe('9500.00');
});

it('rejects market vehicles, double installation, occupied position, and rolls back failed replace atomically', function (): void {
    $ctx = seedTyreContext();
    $owner = $ctx['owner'];
    $company = $ctx['company'];
    $branch = $ctx['branch'];
    $store = $ctx['store'];
    $vehicleA = $ctx['vehicleA'];
    $vehicleB = $ctx['vehicleB'];
    $market = $ctx['marketVehicle'];
    [$pos0] = $ctx['posKeys'];
    $service = app(TyreService::class);

    $tyreA = $service->registerTyre($owner, $company, $branch, [
        'serial_number' => 'MRF-GUARD-01',
        'store_id' => $store->id,
        'brand' => 'MRF',
        'size' => '10.00R20',
    ]);
    $tyreB = $service->registerTyre($owner, $company, $branch, [
        'serial_number' => 'MRF-GUARD-02',
        'store_id' => $store->id,
        'brand' => 'MRF',
        'size' => '10.00R20',
    ]);

    // Market vehicle cannot receive company tyres
    expect(fn () => $service->install($owner, $company, $branch, $tyreA, $market, 'FL', [
        'odometer_km' => '1000',
    ]))->toThrow(ValidationException::class);

    // Install tyreA at vehicleA [pos0]
    $service->install($owner, $company, $branch, $tyreA, $vehicleA, $pos0, [
        'odometer_km' => '100500',
    ]);

    // Same tyre cannot be installed simultaneously on vehicleB
    expect(fn () => $service->install($owner, $company, $branch, $tyreA->fresh(), $vehicleB, $pos0, [
        'odometer_km' => '56000',
    ]))->toThrow(ValidationException::class);

    // Another tyre cannot occupy already-fitted pos0 position on vehicleA
    expect(fn () => $service->install($owner, $company, $branch, $tyreB, $vehicleA, $pos0, [
        'odometer_km' => '100600',
    ]))->toThrow(ValidationException::class);

    // Atomic replace rollback: if replacement tyre is disposed, old tyre stays installed on pos0!
    $tyreBadNew = $service->registerTyre($owner, $company, $branch, [
        'serial_number' => 'MRF-GUARD-03',
        'store_id' => $store->id,
        'brand' => 'MRF',
        'size' => '10.00R20',
    ]);
    $service->dispose($owner, $company, $branch, $tyreBadNew, [
        'disposal_type' => 'scrap',
        'disposal_reason' => 'Damaged in transit',
    ]);

    expect(fn () => $service->replace($owner, $company, $branch, $vehicleA, $tyreA->fresh(), $tyreBadNew->fresh(), [
        'odometer_km' => '102000',
        'removal_reason' => 'Tread Worn',
        'next_destination' => 'retread',
    ], [
        'odometer_km' => '102000',
    ]))->toThrow(ValidationException::class);

    expect($tyreA->fresh()->status)->toBe(TyreStatus::Installed)
        ->and($tyreA->fresh()->current_position_key)->toBe($pos0)
        ->and(TyreFitment::query()->where('vehicle_id', $vehicleA->id)->where('position_key', $pos0)->whereNull('removed_at')->count())->toBe(1);
});

it('serves HTTP endpoints for tyres workspace, vehicle asset workspace, odometer update, and asset history with tenant isolation', function (): void {
    $ctx = seedTyreContext();
    $otherCtx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['tyre']);
    $owner = $ctx['owner'];
    $company = $ctx['company'];
    $branch = $ctx['branch'];
    $vehicleA = $ctx['vehicleA'];
    $store = $ctx['store'];
    [, $pos1] = $ctx['posKeys'];

    accountingActAs($ctx, $owner);
    $this->get('/fleet/tyres')->assertOk();

    accountingActAs($ctx, $owner);
    $this->post('/fleet/tyres', [
        'serial_number' => 'HTTP-TYR-99',
        'store_id' => $store->id,
        'brand' => 'Apollo',
        'size' => '10.00R20',
        'purchase_cost' => '19500',
    ])->assertRedirect();

    $tyre = Tyre::query()->where('company_id', $company->id)->where('serial_normalized', 'HTTP-TYR-99')->firstOrFail();

    accountingActAs($ctx, $owner);
    $this->post('/fleet/tyres/install', [
        'tyre_id' => $tyre->id,
        'vehicle_id' => $vehicleA->id,
        'position_key' => $pos1,
        'odometer_km' => '101200',
    ])->assertRedirect();

    accountingActAs($ctx, $owner);
    $this->post("/vehicles/{$vehicleA->id}/odometer", [
        'odometer_km' => '101850',
        'remark' => 'Daily inspection reading',
    ])->assertRedirect();

    accountingActAs($ctx, $owner);
    $this->get("/vehicles/{$vehicleA->id}")->assertOk();

    accountingActAs($ctx, $owner);
    $this->get("/fleet/asset-history?vehicle_id={$vehicleA->id}")->assertOk();

    // Cross-tenant access rejected
    accountingActAs($otherCtx, $otherCtx['owner']);
    $this->post("/fleet/tyres/{$tyre->id}/dispose", [
        'disposal_type' => 'scrap',
        'disposal_reason' => 'Unauthorized',
    ])->assertNotFound();
});
