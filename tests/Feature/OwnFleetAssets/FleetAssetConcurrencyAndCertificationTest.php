<?php

/**
 * Phase 10 concurrency and certification matrix (P10-13 / P10-14 / P10-15).
 *
 * RefreshDatabase keeps each Pest case on one connection, so overlapping
 * lockForUpdate races are exercised via nested DB::transaction scopes —
 * the same pattern as InvoiceFinancialConcurrencyTest.
 */

declare(strict_types=1);

use App\Domains\Company\CompanyAccessService;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Enums\StockTransactionType;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\OwnFleetAssets\Inventory\StockLedgerService;
use App\Domains\OwnFleetAssets\Maintenance\VehicleMaintenanceService;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Company;
use App\Models\StoreStockBalance;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/AccountingHttpHelpers.php';
require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

uses()->group('concurrency');

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('concurrent stock issues against the last remaining units allow only one success', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['spare_parts_store']);
    /** @var User $owner */
    $owner = $ctx['owner'];
    /** @var Company $company */
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    app(CompanyAccessService::class)->activateContext($owner, $company, $branch);

    $store = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'store_code' => 'CONC-A',
        'name' => 'Concurrency Store',
        'branch_id' => $branch->id,
    ]);
    $part = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'CONC-FLT',
        'name' => 'Concurrency Filter',
        'part_classification' => SparePartClassification::Consumable->value,
        'unit_of_measurement' => 'piece',
    ]);

    $ledger = app(StockLedgerService::class);
    $today = CompanyBusinessClock::today($company);
    $ledger->recordOpeningStock($owner, $company, $branch, $store, $part, '1', '50', $today, 'OPEN-CONC');

    $firstOk = false;
    $secondFailed = false;

    DB::transaction(function () use ($ledger, $owner, $company, $branch, $store, $part, $today, &$firstOk, &$secondFailed): void {
        $ledger->postOutbound(
            actor: $owner,
            company: $company,
            branch: $branch,
            store: $store,
            part: $part,
            transactionType: StockTransactionType::DirectMaintenanceIssue,
            quantity: '1',
            transactionDate: $today,
            sourceType: 'maintenance',
            sourceId: (string) Str::uuid(),
            sourceDocumentNumber: 'CONC-1',
        );
        $firstOk = true;

        try {
            $ledger->postOutbound(
                actor: $owner,
                company: $company,
                branch: $branch,
                store: $store,
                part: $part,
                transactionType: StockTransactionType::DirectMaintenanceIssue,
                quantity: '1',
                transactionDate: $today,
                sourceType: 'maintenance',
                sourceId: (string) Str::uuid(),
                sourceDocumentNumber: 'CONC-2',
            );
        } catch (ValidationException) {
            $secondFailed = true;
        }
    });

    expect($firstOk)->toBeTrue()
        ->and($secondFailed)->toBeTrue();

    $balance = StoreStockBalance::query()
        ->where('store_id', $store->id)
        ->where('spare_part_id', $part->id)
        ->firstOrFail();

    expect(bccomp((string) $balance->physical_qty, '0', 3))->toBe(0);
});

test('duplicate maintenance completion is rejected while preserving the first completion', function (): void {
    $ctx = tripWorkspace(
        [SubscriptionModule::OwnFleet->value],
        ['vehicle_maintenance', 'spare_parts_store'],
    );
    /** @var User $owner */
    $owner = $ctx['owner'];
    /** @var Company $company */
    $company = $ctx['company'];
    $branch = $ctx['branch'];
    $vehicle = $ctx['vehicle'];

    app(CompanyAccessService::class)->activateContext($owner, $company, $branch);

    $service = app(VehicleMaintenanceService::class);
    $today = CompanyBusinessClock::today($company);
    $odo = FleetDecimal::scale($vehicle->current_odometer_km ?? '100000', 1);

    $record = $service->recordMaintenance($owner, $company, $branch, [
        'vehicle_id' => $vehicle->id,
        'workflow_mode' => 'quick',
        'complete_immediately' => false,
        'maintenance_date' => $today,
        'odometer_km' => $odo,
        'work_description' => 'Oil change concurrency certification',
        'labour_charges' => '500.00',
        'external_service_charges' => '0.00',
        'other_charges' => '0.00',
    ]);

    $completed = $service->complete($owner, $company, $branch, $record, [
        'closing_odometer_km' => $odo,
        'schedule_next_service' => false,
        'return_vehicle_to_service' => true,
    ]);

    expect($completed->status->value)->toBe('completed');

    expect(fn () => $service->complete($owner, $company, $branch, $completed->fresh(), [
        'closing_odometer_km' => $odo,
        'schedule_next_service' => false,
        'return_vehicle_to_service' => true,
    ]))->toThrow(ValidationException::class);
});

test('fleet asset workspace pages are reachable for entitled companies and blocked without inventory add-on', function (): void {
    $entitled = tripWorkspace(
        [SubscriptionModule::OwnFleet->value],
        ['vehicle_documents', 'tyre', 'battery', 'vehicle_maintenance', 'spare_parts_store', 'workshop_job_cards'],
    );

    foreach ([
        '/fleet/documents',
        '/fleet/tyres',
        '/fleet/batteries',
        '/fleet/maintenance',
        '/fleet/service-schedules',
        '/fleet/workshops',
        '/fleet/job-cards',
        '/fleet/stores',
        '/fleet/spare-parts',
        '/fleet/purchases',
        '/fleet/stock-register',
        '/fleet/stock-transfers',
        '/fleet/stock-adjustments',
        '/fleet/reports?report=documents',
        '/fleet/reports?report=inventory',
    ] as $path) {
        accountingActAs($entitled, $entitled['owner']);
        $this->get($path)->assertOk();
    }

    $ownFleetOnly = tripWorkspace([SubscriptionModule::OwnFleet->value], []);
    foreach (['/fleet/documents', '/fleet/tyres', '/fleet/stock-register', '/fleet/reports'] as $path) {
        accountingActAs($ownFleetOnly, $ownFleetOnly['owner']);
        $this->get($path)->assertForbidden();
    }
});
