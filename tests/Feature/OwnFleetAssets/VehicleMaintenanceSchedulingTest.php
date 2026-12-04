<?php

declare(strict_types=1);

use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\Trip\TripExpenseService;
use App\Domains\OwnFleet\Trip\TripService;
use App\Domains\OwnFleetAssets\Enums\MaintenanceStatus;
use App\Domains\OwnFleetAssets\Enums\ServiceScheduleStatus;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Enums\VehicleOperationalStatus;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\OwnFleetAssets\Inventory\StockLedgerService;
use App\Domains\OwnFleetAssets\Maintenance\MaintenanceMasterService;
use App\Domains\OwnFleetAssets\Maintenance\ServiceScheduleService;
use App\Domains\OwnFleetAssets\Maintenance\VehicleMaintenanceService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\BankCashAccount;
use App\Models\Company;
use App\Models\DriverAdvanceEntry;
use App\Models\StoreStockBalance;
use App\Models\Trip;
use App\Models\TripExpense;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceRecord;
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

function seedMaintenanceContext(): array
{
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['vehicle_maintenance', 'spare_parts_store', 'vehicle_documents']);

    /** @var Company $company */
    $company = $ctx['company'];
    /** @var User $owner */
    $owner = $ctx['owner'];
    $branch = $ctx['branch'];

    $ctx['vehicle']->forceFill(['current_odometer_km' => '150000.0'])->save();

    $marketVehicle = Vehicle::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'registration_number' => 'MH14MK9003',
        'ownership' => VehicleOwnership::Market->value,
        'is_active' => true,
    ]);

    $store = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'name' => 'Maintenance Parts Store',
        'store_code' => 'MNT-STR',
        'branch_id' => $branch->id,
    ]);

    $oilFilter = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'FLT-OIL-01',
        'name' => 'Engine Oil Filter',
        'category_name' => 'Filters',
        'part_classification' => SparePartClassification::Consumable->value,
        'unit_of_measurement' => 'piece',
        'allows_fractional_qty' => false,
        'gst_rate_percent' => '18',
    ]);

    app(StockLedgerService::class)->recordOpeningStock($owner, $company, $branch, $store, $oilFilter, '10.000', '500.000000', '2026-12-01');

    test()->actingAs($owner);
    $vendor = app(PartyService::class)->create(
        $owner,
        $company,
        $branch,
        [
            'name' => 'Highway Motors Service',
            'contact_person' => 'Anil',
            'contact_number' => '9822012345',
        ],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );

    $driver = $ctx['primaryDriver'];

    $cashAcct = BankCashAccount::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'account_kind' => 'cash',
        'name' => 'Branch Petty Cash',
        'is_active' => true,
    ]);

    return [
        'ctx' => $ctx,
        'company' => $company,
        'branch' => $branch,
        'owner' => $owner,
        'vehicle' => $ctx['vehicle'],
        'marketVehicle' => $marketVehicle,
        'store' => $store,
        'oilFilter' => $oilFilter,
        'vendor' => $vendor,
        'driver' => $driver,
        'cashAcct' => $cashAcct,
    ];
}

it('executes quick maintenance with weighted-average parts issue, vendor payment, next service scheduling, and preserves independent schedules', function (): void {
    Storage::fake('local');
    $s = seedMaintenanceContext();
    $owner = $s['owner'];
    $company = $s['company'];
    $branch = $s['branch'];
    $vehicle = $s['vehicle'];

    $masters = app(MaintenanceMasterService::class);
    $schedules = app(ServiceScheduleService::class);
    $maint = app(VehicleMaintenanceService::class);

    $masters->ensureDefaultsSeeded($company, $owner);
    $oilCat = $masters->categories($company)->firstWhere('code', 'PERIODIC_SERVICE');
    $brakeCat = $masters->categories($company)->firstWhere('code', 'BRAKES');

    // Create two independent schedules on the same vehicle (§54)
    $oilSchedule = $schedules->create($owner, $company, $branch, [
        'vehicle_id' => $vehicle->id,
        'maintenance_category_id' => $oilCat?->id,
        'schedule_title' => 'Engine Oil Service',
        'schedule_basis' => 'first_of',
        'interval_days' => 90,
        'interval_km' => '10000',
        'last_service_date' => '2026-09-01',
        'last_service_odometer_km' => '140000',
        'lead_km' => '500',
    ]);

    $brakeSchedule = $schedules->create($owner, $company, $branch, [
        'vehicle_id' => $vehicle->id,
        'maintenance_category_id' => $brakeCat?->id,
        'schedule_title' => 'Brake Inspection',
        'schedule_basis' => 'kilometres',
        'interval_km' => '15000',
        'last_service_date' => '2026-10-01',
        'last_service_odometer_km' => '142000',
    ]);

    // At 150,000 km: Oil Service due at 150,000 km -> Overdue; Brake due at 157,000 km -> Upcoming
    expect($schedules->evaluateStatus($oilSchedule, '2026-12-05'))->toBe(ServiceScheduleStatus::Overdue)
        ->and($schedules->evaluateStatus($brakeSchedule, '2026-12-05'))->toBe(ServiceScheduleStatus::Upcoming);

    $invoiceUpload = UploadedFile::fake()->create('vendor-service-bill.pdf', 25, 'application/pdf');
    $record = $maint->recordMaintenance($owner, $company, $branch, [
        'vehicle_id' => $vehicle->id,
        'workflow_mode' => 'quick',
        'complete_immediately' => true,
        'maintenance_category_id' => $oilCat?->id,
        'service_schedule_id' => $oilSchedule->id,
        'maintenance_date' => '2026-12-05',
        'odometer_km' => '150000',
        'work_description' => '150,000 km Engine Oil & Filter Replacement',
        'vendor_party_id' => $s['vendor']->id,
        'vendor_invoice_number' => 'HMS-INV-882',
        'labour_charges' => '1500.00',
        'external_service_charges' => '2000.00',
        'other_charges' => '250.00',
        'payment_status' => 'paid',
        'paid_amount' => '3750.00',
        'bank_cash_account_id' => $s['cashAcct']->id,
        'parts' => [
            [
                'store_id' => $s['store']->id,
                'spare_part_id' => $s['oilFilter']->id,
                'quantity' => '2',
            ],
        ],
        'schedule_next_service' => true,
        'next_service' => [
            'schedule_title' => 'Engine Oil Service',
            'schedule_basis' => 'first_of',
            'interval_days' => 90,
            'interval_km' => '10000',
        ],
    ], [$invoiceUpload]);

    // 2 * 500 = 1000 parts + 1500 labour + 2000 external + 250 other = 4750.00
    expect($record->status)->toBe(MaintenanceStatus::Completed)
        ->and($record->parts_cost_total)->toBe('1000.00')
        ->and($record->total_cost)->toBe('4750.00')
        ->and($record->payment_status)->toBe('paid')
        ->and($record->nextServiceSchedule?->next_due_date?->toDateString())->toBe('2027-03-05')
        ->and((float) $record->nextServiceSchedule?->next_due_odometer_km)->toBe(160000.0);

    // Stock deducted to 8.000
    $bal = StoreStockBalance::query()
        ->where('store_id', $s['store']->id)
        ->where('spare_part_id', $s['oilFilter']->id)
        ->firstOrFail();
    expect((float) $bal->physical_qty)->toBe(8.0);

    // Oil schedule closed as Completed while unrelated Brake Inspection remains Upcoming and untouched!
    expect($oilSchedule->fresh()->status)->toBe(ServiceScheduleStatus::Completed)
        ->and($brakeSchedule->fresh()->status)->toBe(ServiceScheduleStatus::Upcoming)
        ->and((float) $brakeSchedule->fresh()->next_due_odometer_km)->toBe(157000.0);
});

it('handles breakdown during active Trip without auto-cancelling the trip, blocks new trip allocation, attributes cost without duplicate TripExpense, and reverses parts on cancel', function (): void {
    $s = seedMaintenanceContext();
    $owner = $s['owner'];
    $company = $s['company'];
    $branch = $s['branch'];
    $vehicle = $s['vehicle'];
    $vehicle->forceFill(['current_odometer_km' => '150000.0'])->save();

    // Create an active Trip for $vehicle using existing TripService flow
    $pendingTrip = tripCreatePendingTrip($s['ctx']);
    $activeTrip = app(TripService::class)->dispatch($pendingTrip, $s['ctx']['member'], [
        'starting_odometer' => '150000',
    ]);
    expect($activeTrip->status)->toBe(TripStatus::InProgress);

    $maint = app(VehicleMaintenanceService::class);

    // Log road breakdown on active trip -> keeps trip active, marks vehicle UnderBreakdown
    $breakdown = $maint->recordMaintenance($owner, $company, $branch, [
        'vehicle_id' => $vehicle->id,
        'workflow_mode' => 'breakdown',
        'complete_immediately' => false,
        'reported_date' => '2026-12-05',
        'maintenance_date' => '2026-12-05',
        'odometer_km' => '150400',
        'work_description' => 'Alternator belt snapped en route Pune Expressway',
        'breakdown_location' => 'Lonavala KM 48',
        'trip_id' => $activeTrip->id,
        'driver_party_id' => $s['driver']->id,
        'assistance_required' => 'Mobile roadside mechanic',
        'expense_attribution' => 'driver_paid',
        'parts' => [
            [
                'store_id' => $s['store']->id,
                'spare_part_id' => $s['oilFilter']->id,
                'quantity' => '1',
            ],
        ],
    ]);

    // Active Trip MUST NOT be cancelled; Vehicle MUST now block new Trip allocation
    expect($activeTrip->fresh()->status)->toBe(TripStatus::InProgress)
        ->and($vehicle->fresh()->operational_status)->toBe(VehicleOperationalStatus::UnderBreakdown)
        ->and($breakdown->status)->toBe(MaintenanceStatus::Reported);

    // Attempting to allocate this broken-down vehicle to a new LR/Trip without override fails!
    $secondLr = tripCreateOwnFleetLr($s['ctx']);
    expect(fn () => app(TripService::class)->createFromLorryReceipt($secondLr, $s['ctx']['member'], [
        'vehicle_id' => $vehicle->id,
    ]))->toThrow(ValidationException::class);

    // Complete breakdown with driver-paid roadside mechanic charge (single source -> Trip profitSummary includes it with ZERO duplicate TripExpense rows!)
    $completed = $maint->complete($owner, $company, $branch, $breakdown, [
        'completed_date' => '2026-12-05',
        'closing_odometer_km' => '150410',
        'downtime_hours' => '3.50',
        'external_service_charges' => '1800.00',
        'resolution_notes' => 'Belt & clamp replaced, resumed trip',
        'schedule_next_service' => false,
    ]);

    expect($completed->status)->toBe(MaintenanceStatus::Completed)
        ->and($completed->total_cost)->toBe('2300.00') // 500 part + 1800 external
        ->and($vehicle->fresh()->operational_status)->toBe(VehicleOperationalStatus::Available)
        ->and($completed->driver_advance_entry_id)->not->toBeNull();

    // Driver settlement recorded once (1800.00), NO duplicate TripExpense row created
    expect(TripExpense::query()->where('trip_id', $activeTrip->id)->count())->toBe(0);
    $driverSettlement = DriverAdvanceEntry::query()->findOrFail($completed->driver_advance_entry_id);
    expect($driverSettlement->entry_type)->toBe('settlement')
        ->and($driverSettlement->amount)->toBe('1800.00');

    $profitSummary = app(TripExpenseService::class)->profitSummary($activeTrip->fresh());
    expect($profitSummary['maintenance_expenses'])->toBe('2300.00')
        ->and($profitSummary['total_expenses'])->toBe('2300.00');

    // Cancel reverses issued spare part (1.000) back into stock at original 500.000000 cost
    $maint->cancel($owner, $company, $branch, $completed->fresh(), 'Duplicate test entry reversal');
    $bal = StoreStockBalance::query()
        ->where('store_id', $s['store']->id)
        ->where('spare_part_id', $s['oilFilter']->id)
        ->firstOrFail();
    expect((float) $bal->physical_qty)->toBe(10.0)
        ->and($completed->fresh()->status)->toBe(MaintenanceStatus::Cancelled);

    // Market Vehicle rejected cleanly
    expect(fn () => $maint->recordMaintenance($owner, $company, $branch, [
        'vehicle_id' => $s['marketVehicle']->id,
        'workflow_mode' => 'quick',
        'odometer_km' => '1000',
        'work_description' => 'Should fail',
    ]))->toThrow(ValidationException::class);
});

it('serves maintenance and service schedule Inertia routes, odometer blocking, vehicle maintenance tab, and cross-tenant isolation', function (): void {
    $s = seedMaintenanceContext();
    $otherCtx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['vehicle_maintenance']);
    $ctx = $s['ctx'];
    $vehicle = $s['vehicle'];

    accountingActAs($ctx, $s['owner']);
    $this->get('/fleet/maintenance')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('branch/fleet/maintenance/index'));

    accountingActAs($ctx, $s['owner']);
    $this->get('/fleet/service-schedules')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('branch/fleet/service-schedules/index'));

    accountingActAs($ctx, $s['owner']);
    $this->post('/fleet/maintenance', [
        'vehicle_id' => $vehicle->id,
        'workflow_mode' => 'quick',
        'complete_immediately' => true,
        'maintenance_date' => '2026-12-05',
        'odometer_km' => '150100',
        'work_description' => 'Quick air filter & greasing',
        'labour_charges' => '800',
        'schedule_next_service' => true,
        'next_service' => [
            'schedule_title' => 'General Greasing',
            'schedule_basis' => 'first_of',
            'interval_days' => 30,
            'interval_km' => '5000',
        ],
    ])->assertRedirect();

    $rec = VehicleMaintenanceRecord::query()->where('vehicle_id', $vehicle->id)->firstOrFail();
    expect($rec->nextServiceSchedule?->next_due_date?->toDateString())->toBe('2027-01-04');

    accountingActAs($ctx, $s['owner']);
    $this->get("/vehicles/{$vehicle->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/masters/vehicles/show')
            ->where('assetWorkspace.maintenance.enabled', true)
            ->where('assetWorkspace.overview.maintenance_expense_total', '800.00'));

    // Cross-tenant isolation check
    accountingActAs($otherCtx, $otherCtx['owner']);
    $this->post("/fleet/maintenance/{$rec->id}/cancel", [
        'cancelled_reason' => 'Cross tenant attempt',
    ])->assertNotFound();
});
