<?php

use App\Domains\OwnFleetAssets\Reminders\FleetAssetReminderDispatcher;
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
