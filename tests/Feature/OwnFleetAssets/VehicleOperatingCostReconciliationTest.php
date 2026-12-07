<?php

declare(strict_types=1);

use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\OwnFleet\Trip\TripExpenseService;
use App\Domains\OwnFleet\Trip\TripService;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentTypeService;
use App\Domains\OwnFleetAssets\Enums\TyreStatus;
use App\Domains\OwnFleetAssets\Maintenance\VehicleMaintenanceService;
use App\Domains\OwnFleetAssets\Odometer\VehicleOdometerService;
use App\Domains\OwnFleetAssets\Reporting\FleetAssetReportService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\OwnerCatalogueItem;
use App\Models\TripExpense;
use App\Models\Tyre;
use App\Models\VehicleDocument;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Str;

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

/**
 * P10-FIN-001: Maintenance ₹5,000 trip-attributed + diesel ₹10,000 + FASTag ₹2,000
 * must reconcile to ₹17,000 operating cost (not ₹22,000). Installed tyre purchase
 * must remain analytical and must not inflate operating cost.
 */
test('vehicle operating cost reconciles authoritative sources without double counting maintenance or tyre purchase', function (): void {
    $ctx = tripWorkspace(
        [SubscriptionModule::OwnFleet->value],
        ['vehicle_documents', 'tyre', 'battery', 'vehicle_maintenance', 'spare_parts_store', 'workshop_job_cards'],
    );
    tripActivate($ctx['company'], $ctx['branch']);

    $owner = $ctx['owner'];
    $company = $ctx['company'];
    $branch = $ctx['branch'];
    $vehicle = $ctx['vehicle'];
    $vehicle->forceFill(['current_odometer_km' => '100000.0'])->save();

    app(CompanyAccessService::class)->activateContext($owner, $company, $branch);

    $businessDate = CarbonImmutable::parse(tripCompanyToday($ctx), tripCompanyTimezone($company));
    $periodFrom = $businessDate->subDays(6);
    $periodTo = $businessDate->addDays(25);
    $periodEndReadingAt = $businessDate->setTime(18, 0);

    // Seed period start odometer before operational activity.
    app(VehicleOdometerService::class)->recordReading(
        company: $company,
        branch: $branch,
        vehicle: $vehicle->fresh(),
        actor: $owner,
        odometerKm: '100000.0',
        eventType: 'manual',
        recordedAt: $periodFrom->setTime(8, 0),
        remark: 'Period start baseline',
    );

    $pendingTrip = tripCreatePendingTrip($ctx);
    $trip = app(TripService::class)->dispatch($pendingTrip, $ctx['member'], [
        'starting_odometer' => '100000',
    ]);
    $trip->loadMissing('lorryReceipt');
    $expenseDate = $trip->lorryReceipt?->lr_date?->toDateString() ?? $businessDate->toDateString();

    $fuel = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $owner->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'Diesel',
        'code' => 'DIESEL',
        'is_active' => true,
    ]);
    $fastag = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $owner->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'Toll / FASTag',
        'code' => 'FASTAG',
        'is_active' => true,
    ]);

    $expenses = app(TripExpenseService::class);
    $expenses->add($trip, $ctx['member'], [
        'expense_category_id' => $fuel->id,
        'expense_date' => $expenseDate,
        'is_diesel' => true,
        'diesel_litres' => '100',
        'diesel_rate_per_litre' => '100',
        'diesel_odometer' => '100000',
    ]);
    $expenses->add($trip, $ctx['member'], [
        'expense_category_id' => $fastag->id,
        'expense_date' => $expenseDate,
        'amount' => '2000',
    ]);

    expect(TripExpense::query()->where('trip_id', $trip->id)->count())->toBe(2);

    // Same maintenance expense attributed to the trip — authoritative VMR source only (no TripExpense duplicate).
    $maint = app(VehicleMaintenanceService::class)->recordMaintenance($owner, $company, $branch, [
        'vehicle_id' => $vehicle->id,
        'workflow_mode' => 'quick',
        'complete_immediately' => true,
        'reported_date' => $expenseDate,
        'maintenance_date' => $expenseDate,
        'completed_date' => $expenseDate,
        'odometer_km' => '100050',
        'closing_odometer_km' => '100050',
        'work_description' => 'Roadside clutch adjustment attributed to trip',
        'trip_id' => $trip->id,
        'expense_attribution' => 'trip_attributed',
        'labour_charges' => '5000.00',
        'schedule_next_service' => false,
    ]);

    expect($maint->total_cost)->toBe('5000.00')
        ->and(TripExpense::query()->where('trip_id', $trip->id)->count())->toBe(2);

    // Installed tyre purchase must NOT enter operating cost (analytical only).
    Tyre::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'internal_number' => 'TYR-FIN-001',
        'serial_number' => 'TYRE-FIN-001',
        'brand' => 'MRF',
        'size' => '1000R20',
        'tyre_type' => 'Radial',
        'status' => TyreStatus::Installed->value,
        'purchase_cost' => '8000.00',
        'retread_cost_total' => '0.00',
        'repair_cost_total' => '0.00',
        'disposal_recovery' => '0.00',
        'current_vehicle_id' => $vehicle->id,
        'initial_condition' => 'New',
        'current_condition' => 'New',
        'created_by_user_id' => $owner->id,
    ]);

    $types = app(VehicleDocumentTypeService::class)->listForCompany($owner, $company, $branch);
    $fitness = $types->firstWhere('code', 'fitness_certificate') ?? $types->first();
    expect($fitness)->not->toBeNull();

    // Persist document fee as an authoritative VehicleDocument identity (report source).
    VehicleDocument::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'vehicle_id' => $vehicle->id,
        'vehicle_document_type_id' => $fitness->id,
        'document_number' => 'FIT-2026-1',
        'issue_date' => $expenseDate,
        'effective_date' => $expenseDate,
        'expiry_date' => CarbonImmutable::parse($expenseDate)->addYear()->toDateString(),
        'document_amount' => '1500.00',
        'paid_amount' => '0.00',
        'payment_status' => 'unpaid',
        'version' => 1,
        'is_current' => true,
        'is_renewal_pending' => false,
        'created_by_user_id' => $owner->id,
    ]);

    app(VehicleOdometerService::class)->recordReading(
        company: $company,
        branch: $branch,
        vehicle: $vehicle->fresh(),
        actor: $owner,
        odometerKm: '101000.0',
        eventType: 'manual',
        recordedAt: $periodEndReadingAt,
        remark: 'Period end reading',
    );

    $built = app(FleetAssetReportService::class)->build(
        $owner,
        $company,
        $branch,
        'vehicle_costs',
        [
            'date_from' => $periodFrom->toDateString(),
            'date_to' => $periodTo->toDateString(),
            'vehicle_id' => $vehicle->id,
        ],
        25,
    );

    $row = collect($built['rows']->items())->firstWhere('vehicle_id', $vehicle->id);
    expect($row)->not->toBeNull()
        ->and($row['diesel_cost'])->toBe('10000.00')
        ->and($row['fastag_cost'])->toBe('2000.00')
        ->and($row['maintenance_cost'])->toBe('5000.00')
        ->and($row['document_renewal_cost'])->toBe('1500.00')
        ->and($row['tyre_lifecycle_cost'])->toBe('8000.00')
        // 10k diesel + 2k FASTag + 5k maintenance + 1.5k document = 18,500
        ->and($row['total_operating_cost'])->toBe('18500.00')
        ->and($row['period_km'])->toBe('1000.0')
        ->and($row['cost_per_km'])->toBe('18.5000')
        ->and($row['cost_per_km_available'])->toBeTrue();

    // Core mandatory reconciliation without document fee: ₹17,000 not ₹22,000.
    $coreOperating = bcadd(bcadd($row['diesel_cost'], $row['fastag_cost'], 2), $row['maintenance_cost'], 2);
    expect($coreOperating)->toBe('17000.00');

    // Naïve double-count (maintenance again + tyre purchase) must not appear in operating total.
    expect(bccomp($row['total_operating_cost'], '22000.00', 2))->toBe(-1)
        ->and($row['total_operating_cost'])->not->toBe(bcadd('17000.00', '8000.00', 2));

    // Without a reporting window, cost/km must be unavailable (do not use absolute odometer).
    $allTime = app(FleetAssetReportService::class)->build(
        $owner,
        $company,
        $branch,
        'vehicle_costs',
        ['vehicle_id' => $vehicle->id],
        25,
    );
    $allTimeRow = collect($allTime['rows']->items())->firstWhere('vehicle_id', $vehicle->id);
    expect($allTimeRow['period_km'])->toBeNull()
        ->and($allTimeRow['cost_per_km'])->toBe('N/A')
        ->and($allTimeRow['cost_per_km_available'])->toBeFalse()
        ->and($allTimeRow['tyre_lifecycle_cost'])->toBe('8000.00')
        ->and($allTimeRow['total_operating_cost'])->toBe('18500.00');
});
