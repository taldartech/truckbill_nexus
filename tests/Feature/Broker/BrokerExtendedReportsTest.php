<?php

use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    brokerGrantLorryHirePermissions();
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantInvoicePermissions();
});

afterEach(function () {
    TenantContextHolder::clear();
});

test('all extended TTC-parity operational reports render and export CSV', function (string $reportKey) {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value], ['lorry_hire_voucher', 'invoice']);
    tripActivate($ctx['company'], $ctx['branch']);

    rbacHttpAs($ctx['member'], $ctx);

    $this->get(route('branch.broker.reports.index', ['report' => $reportKey]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/reports/index')
            ->where('report.report', $reportKey));

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.broker.reports.export', ['report' => $reportKey]))
        ->assertOk();
})->with([
    'consignor_consignee',
    'invoice',
    'profitability',
    'party_pending_invoice',
    'party_ledger',
    'eway_bill',
    'pump',
    'transporter_master',
    'bank',
    'cash',
    'lr_copy',
    'memo_copy',
    'party_bill',
]);
