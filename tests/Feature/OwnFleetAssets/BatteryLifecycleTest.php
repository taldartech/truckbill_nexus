<?php

declare(strict_types=1);

use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleetAssets\Batteries\BatteryService;
use App\Domains\OwnFleetAssets\Enums\BatteryStatus;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Battery;
use App\Models\BatteryFitment;
use App\Models\Company;
use App\Models\StoreStockBalance;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Database\QueryException;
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

function seedBatteryContext(): array
{
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['battery', 'spare_parts_store', 'vehicle_documents']);

    /** @var Company $company */
    $company = $ctx['company'];
    /** @var User $owner */
    $owner = $ctx['owner'];
    $branch = $ctx['branch'];

    $vehicleA = Vehicle::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'registration_number' => 'MH12BT1001',
        'ownership' => VehicleOwnership::Own->value,
        'battery_slot_count' => 2,
        'current_odometer_km' => '100000.0',
        'is_active' => true,
    ]);

    $vehicleB = Vehicle::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'registration_number' => 'MH12BT1002',
        'ownership' => VehicleOwnership::Own->value,
        'battery_slot_count' => 1,
        'current_odometer_km' => '45000.0',
        'is_active' => true,
    ]);

    $marketVehicle = Vehicle::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'registration_number' => 'MH14MK9002',
        'ownership' => VehicleOwnership::Market->value,
        'is_active' => true,
    ]);

    $store = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'name' => 'Central Battery Bay',
        'store_code' => 'BAT-BAY',
        'branch_id' => $branch->id,
    ]);

    $batPart = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'BAT-12V-150AH',
        'name' => 'Exide Xpress 12V 150Ah',
        'category_name' => 'Batteries',
        'part_classification' => SparePartClassification::Battery->value,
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
            'name' => 'PowerCell Battery Works',
            'contact_person' => 'Suresh',
            'contact_number' => '9822099881',
        ],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );

    return [
        'ctx' => $ctx,
        'company' => $company,
        'branch' => $branch,
        'owner' => $owner,
        'vehicleA' => $vehicleA,
        'vehicleB' => $vehicleB,
        'marketVehicle' => $marketVehicle,
        'store' => $store,
        'batPart' => $batPart,
        'vendor' => $vendor,
    ];
}

it('supports multi-battery slots, full lifecycle, exchange replacement, warranty claims, inspections, and disposal without hard deletion', function (): void {
    Storage::fake('local');
    $s = seedBatteryContext();
    $service = app(BatteryService::class);
    $owner = $s['owner'];
    $company = $s['company'];
    $branch = $s['branch'];
    $store = $s['store'];
    $batPart = $s['batPart'];
    $vehicleA = $s['vehicleA'];
    $vehicleB = $s['vehicleB'];

    $b1 = $service->registerBattery($owner, $company, $branch, [
        'serial_number' => 'EXD-SN-1001',
        'spare_part_id' => $batPart->id,
        'store_id' => $store->id,
        'record_store_receipt' => true,
        'brand' => 'Exide',
        'model' => 'Xpress 1500',
        'battery_type' => 'Lead-Acid',
        'voltage' => '12V',
        'capacity_ah' => '150Ah',
        'purchase_date' => '2026-12-01',
        'purchase_cost' => '14000.00',
        'warranty_start_date' => '2026-12-01',
        'warranty_expiry_date' => '2028-12-01',
        'expected_life_months' => 24,
    ]);

    $b2 = $service->registerBattery($owner, $company, $branch, [
        'serial_number' => 'EXD-SN-1002',
        'spare_part_id' => $batPart->id,
        'store_id' => $store->id,
        'record_store_receipt' => true,
        'brand' => 'Amaron',
        'model' => 'Pro 150',
        'battery_type' => 'Tubular',
        'voltage' => '12V',
        'capacity_ah' => '150Ah',
        'purchase_date' => '2026-12-01',
        'purchase_cost' => '15500.00',
        'warranty_start_date' => '2026-12-01',
        'warranty_expiry_date' => '2028-12-01',
    ]);

    $b3 = $service->registerBattery($owner, $company, $branch, [
        'serial_number' => 'EXD-SN-1003',
        'spare_part_id' => $batPart->id,
        'store_id' => $store->id,
        'record_store_receipt' => true,
        'brand' => 'Exide',
        'voltage' => '12V',
        'capacity_ah' => '150Ah',
        'purchase_date' => '2026-12-01',
        'purchase_cost' => '14500.00',
        'warranty_expiry_date' => '2028-12-01',
    ]);

    // Store SKU balance reflects 3 registered batteries
    $bal = StoreStockBalance::query()
        ->where('company_id', $company->id)
        ->where('store_id', $store->id)
        ->where('spare_part_id', $batPart->id)
        ->firstOrFail();
    expect((float) $bal->physical_qty)->toBe(3.0);

    // Multi-battery vehicle slots (2 slots)
    expect($service->positionsForVehicle($vehicleA))->toHaveCount(2);
    $service->install($owner, $company, $branch, $b1, $vehicleA, 'BAT-1', [
        'installed_at' => '2026-12-02',
        'odometer_km' => '100000',
        'condition' => 'New',
    ]);
    $service->install($owner, $company, $branch, $b2, $vehicleA, 'BAT-2', [
        'installed_at' => '2026-12-02',
        'odometer_km' => '100000',
        'condition' => 'New',
    ]);

    $bal->refresh();
    expect((float) $bal->physical_qty)->toBe(1.0);

    // Inspection without inventing fault assumptions
    $insp = $service->recordInspection($owner, $company, $branch, $b1->fresh(), [
        'inspection_date' => '2026-12-03',
        'odometer_km' => '102500',
        'voltage_reading' => '12.58',
        'condition' => 'Good',
        'charging_condition' => 'Normal',
        'observed_issues' => 'Clean terminals',
        'next_inspection_date' => '2027-03-03',
    ]);
    expect((float) $insp->voltage_reading)->toBe(12.58);

    // Atomic replacement with old-battery exchange credit
    $rep = $service->replace(
        $owner,
        $company,
        $branch,
        $vehicleA,
        $b1->fresh(),
        $b3->fresh(),
        [
            'removed_at' => '2026-12-04',
            'odometer_km' => '108000',
            'removal_reason' => 'Cell Weak',
            'condition' => 'Weak',
            'next_destination' => 'repair',
            'is_exchange' => true,
            'exchange_credit_amount' => '1800.00',
        ],
        [
            'installed_at' => '2026-12-04',
            'odometer_km' => '108000',
            'condition' => 'New',
        ],
    );
    expect($rep['installed_fitment']->position_key)->toBe('BAT-1')
        ->and($b3->fresh()->status)->toBe(BatteryStatus::Installed)
        ->and($b1->fresh()->status)->toBe(BatteryStatus::UnderRepair);

    // Charging & repair + return to store
    $service->recordRepair($owner, $company, $branch, $b1->fresh(), [
        'repair_type' => 'charging',
        'repair_date' => '2026-12-05',
        'vendor_party_id' => $s['vendor']->id,
        'cost' => '650.00',
        'return_store_id' => $store->id,
        'mark_returned_to_stock' => true,
        'description' => 'Slow bench charge and terminal dressing',
    ]);
    expect($b1->fresh()->status)->toBe(BatteryStatus::InStock);

    // Transfer b2 from vehicleA BAT-2 to vehicleB BAT-1 cleanly
    $service->transferBetweenVehicles($owner, $company, $branch, $b2->fresh(), $vehicleB, [
        'target_position_key' => 'BAT-1',
        'transfer_date' => '2026-12-05',
        'source_odometer_km' => '112000',
        'target_odometer_km' => '45000',
        'condition' => 'Good',
    ]);
    expect($b2->fresh()->current_vehicle_id)->toBe($vehicleB->id)
        ->and($b2->fresh()->current_position_key)->toBe('BAT-1');

    // Warranty claim does not auto-approve reimbursement until resolved
    $claim = $service->submitWarrantyClaim($owner, $company, $branch, $b1->fresh(), [
        'vendor_party_id' => $s['vendor']->id,
        'claim_date' => '2026-12-06',
        'claim_reason' => 'Sudden voltage drop',
        'claimed_amount' => '14000.00',
    ]);
    expect($claim->status)->toBe('submitted')
        ->and($b1->fresh()->status)->toBe(BatteryStatus::WarrantyClaim);

    // Rejecting returns battery to store stock without fabricating reimbursement
    $service->resolveWarrantyClaim($owner, $company, $branch, $claim, [
        'status' => 'rejected',
        'resolved_date' => '2026-12-06',
        'return_store_id' => $store->id,
        'resolution_notes' => 'Normal wear and tear outside warranty',
    ]);
    expect($b1->fresh()->status)->toBe(BatteryStatus::InStock);

    // Warranty replacement issues a new physical replacement battery while closing old battery identity
    $b4 = $service->registerBattery($owner, $company, $branch, [
        'serial_number' => 'EXD-SN-1004',
        'spare_part_id' => $batPart->id,
        'store_id' => $store->id,
        'record_store_receipt' => true,
        'brand' => 'Exide',
        'voltage' => '12V',
        'capacity_ah' => '150Ah',
        'purchase_date' => '2026-12-06',
        'purchase_cost' => '13000.00',
        'warranty_expiry_date' => '2028-12-01',
    ]);
    $repClaim = $service->submitWarrantyClaim($owner, $company, $branch, $b4, [
        'vendor_party_id' => $s['vendor']->id,
        'claim_date' => '2026-12-06',
        'claim_reason' => 'Dead cell under warranty',
        'claimed_amount' => '13000.00',
    ]);
    $resolvedRepClaim = $service->resolveWarrantyClaim($owner, $company, $branch, $repClaim, [
        'status' => 'replacement_issued',
        'resolved_date' => '2026-12-06',
        'return_store_id' => $store->id,
        'replacement_serial_number' => 'EXD-REP-9001',
        'resolution_notes' => 'New OEM replacement received',
    ]);
    $replacementBat = Battery::query()->where('serial_number', 'EXD-REP-9001')->firstOrFail();
    expect($b4->fresh()->status)->toBe(BatteryStatus::Disposed)
        ->and($resolvedRepClaim->replacement_battery_id)->toBe($replacementBat->id)
        ->and($replacementBat->replaced_from_battery_id)->toBe($b4->id)
        ->and($replacementBat->status)->toBe(BatteryStatus::InStock);

    // Dispose b1 with supporting attachment & verify future install blocked
    $file = UploadedFile::fake()->create('scrap-receipt.pdf', 30, 'application/pdf');
    $service->dispose($owner, $company, $branch, $b1->fresh(), [
        'disposal_date' => '2026-12-07',
        'disposal_type' => 'scrap',
        'disposal_reason' => 'Dead cell unrecoverable',
        'disposal_recovery' => '1200.00',
        'disposal_buyer_party_id' => $s['vendor']->id,
    ], $file);

    $b1->refresh();
    expect($b1->status)->toBe(BatteryStatus::Scrapped);

    $analytics = $service->lifecycleAnalytics($b1, '2026-12-07');
    expect((float) $analytics['total_km'])->toBe(8000.0)
        ->and($analytics['purchase_cost'])->toBe('14000.00')
        ->and($analytics['repair_cost'])->toBe('650.00')
        ->and($analytics['disposal_recovery'])->toBe('1200.00')
        ->and($analytics['total_lifecycle_cost'])->toBe('13450.00');

    expect(fn () => $service->install($owner, $company, $branch, $b1, $vehicleA, 'BAT-2', [
        'odometer_km' => '112000',
    ]))->toThrow(ValidationException::class);
});

it('prevents installing batteries onto Market Vehicles and blocks duplicate active slot or duplicate battery installations', function (): void {
    $s = seedBatteryContext();
    $service = app(BatteryService::class);
    $owner = $s['owner'];
    $company = $s['company'];
    $branch = $s['branch'];
    $store = $s['store'];

    $b1 = $service->registerBattery($owner, $company, $branch, [
        'serial_number' => 'BAT-CONC-1',
        'store_id' => $store->id,
        'brand' => 'Exide',
        'voltage' => '12V',
        'capacity_ah' => '150Ah',
    ]);
    $b2 = $service->registerBattery($owner, $company, $branch, [
        'serial_number' => 'BAT-CONC-2',
        'store_id' => $store->id,
        'brand' => 'Exide',
        'voltage' => '12V',
        'capacity_ah' => '150Ah',
    ]);

    expect(fn () => $service->install($owner, $company, $branch, $b1, $s['marketVehicle'], 'BAT-1', [
        'odometer_km' => '50000',
    ]))->toThrow(ValidationException::class);

    $service->install($owner, $company, $branch, $b1, $s['vehicleA'], 'BAT-1', [
        'odometer_km' => '100000',
    ]);

    expect(fn () => $service->install($owner, $company, $branch, $b2, $s['vehicleA'], 'BAT-1', [
        'odometer_km' => '100100',
    ]))->toThrow(ValidationException::class);

    expect(fn () => $service->install($owner, $company, $branch, $b1->fresh(), $s['vehicleB'], 'BAT-1', [
        'odometer_km' => '45000',
    ]))->toThrow(ValidationException::class);

    expect(fn () => BatteryFitment::create([
        'company_id' => $company->id,
        'battery_id' => $b1->id,
        'vehicle_id' => $s['vehicleB']->id,
        'position_key' => 'BAT-1',
        'position_label' => 'Battery Slot 1',
        'installed_at' => '2026-12-05',
        'install_odometer_km' => '45000',
        'install_condition' => 'Good',
    ]))->toThrow(QueryException::class);
});

it('serves battery management Inertia endpoints, slot configuration, vehicle workspace tab, and enforces cross-tenant isolation', function (): void {
    $s = seedBatteryContext();
    $otherCtx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['battery']);
    $ctx = $s['ctx'];
    $vehicleA = $s['vehicleA'];

    accountingActAs($ctx, $s['owner']);
    $this->get('/fleet/batteries')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('branch/fleet/batteries/index'));

    accountingActAs($ctx, $s['owner']);
    $this->post('/fleet/batteries', [
        'serial_number' => 'HTTP-BAT-99',
        'store_id' => $s['store']->id,
        'brand' => 'Amaron',
        'voltage' => '12V',
        'capacity_ah' => '180Ah',
        'purchase_cost' => '16500',
        'warranty_expiry_date' => '2028-12-01',
    ])->assertRedirect();

    $bat = Battery::query()->where('serial_number', 'HTTP-BAT-99')->firstOrFail();

    accountingActAs($ctx, $s['owner']);
    $this->patch("/fleet/batteries/vehicles/{$vehicleA->id}/slots", [
        'slot_count' => 3,
    ])->assertRedirect();
    expect($vehicleA->fresh()->battery_slot_count)->toBe(3);

    accountingActAs($ctx, $s['owner']);
    $this->post('/fleet/batteries/install', [
        'battery_id' => $bat->id,
        'vehicle_id' => $vehicleA->id,
        'position_key' => 'BAT-3',
        'installed_at' => '2026-12-05',
        'odometer_km' => '100500',
        'condition' => 'New',
    ])->assertRedirect();

    accountingActAs($ctx, $s['owner']);
    $this->post("/fleet/batteries/{$bat->id}/inspect", [
        'inspection_date' => '2026-12-05',
        'odometer_km' => '100500',
        'voltage_reading' => '12.72',
        'condition' => 'Good',
    ])->assertRedirect();

    accountingActAs($ctx, $s['owner']);
    $this->get("/vehicles/{$vehicleA->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/masters/vehicles/show')
            ->where('assetWorkspace.batteries.enabled', true)
            ->where('assetWorkspace.batteries.slot_count', 3)
            ->where('assetWorkspace.overview.battery_summary.installed_count', 1));

    // Cross-tenant isolation check
    accountingActAs($otherCtx, $otherCtx['owner']);
    $this->post("/fleet/batteries/{$bat->id}/inspect", [
        'inspection_date' => '2026-12-05',
        'condition' => 'Good',
    ])->assertNotFound();
});
