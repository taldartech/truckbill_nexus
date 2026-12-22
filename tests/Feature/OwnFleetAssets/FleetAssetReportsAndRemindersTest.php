<?php

use App\Domains\OwnFleetAssets\Reminders\FleetAssetReminderDispatcher;
use App\Domains\OwnFleetAssets\Reporting\FleetAssetReportService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Company;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;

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

test('fleet asset reports render document tyre maintenance inventory and vehicle cost views', function (): void {
    $ctx = tripWorkspace(
        [SubscriptionModule::OwnFleet->value],
        ['vehicle_documents', 'tyre', 'battery', 'vehicle_maintenance', 'spare_parts_store', 'workshop_job_cards'],
    );
    $owner = $ctx['owner'];
    /** @var Company $company */
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    $service = app(FleetAssetReportService::class);

    foreach ([
        'documents',
        'tyres',
        'batteries',
        'maintenance',
        'job_cards',
        'inventory',
        'stock_movements',
        'stock_transfers',
        'stock_adjustments',
        'vehicle_costs',
        'purchase_register',
        'supplier_purchases',
        'item_purchases',
        'outstanding_purchases',
        'tyre_purchases',
        'battery_purchases',
        'gst_purchases',
    ] as $report) {
        $built = $service->build($owner, $company, $branch, $report, [], 25);
        expect($built)->toHaveKeys(['rows', 'columns', 'summary'])
            ->and($built['columns'])->not->toBeEmpty();
    }

    accountingActAs($ctx, $owner);
    $this->get('/fleet/reports?report=vehicle_costs')->assertOk();
});

test('fleet reminder dispatcher runs without error for entitled company', function (): void {
    $ctx = tripWorkspace(
        [SubscriptionModule::OwnFleet->value],
        ['vehicle_documents', 'vehicle_maintenance', 'spare_parts_store'],
    );
    /** @var Company $company */
    $company = $ctx['company'];

    $result = app(FleetAssetReminderDispatcher::class)->dispatchForCompany($company);
    expect($result)->toHaveKeys(['documents', 'services', 'low_stock']);
});
