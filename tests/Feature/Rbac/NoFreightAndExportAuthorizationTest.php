<?php

use App\Domains\Accounting\AccountingWorkspaceService;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/PartloadHelpers.php';
require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('no-freight viewer cannot read inward freight on show or edit payloads', function (): void {
    $ctx = partloadWorkspace();
    $bilty = partloadCreateBilty($ctx);
    $line = partloadDeliveryInwardLine($ctx, $bilty);
    $inward = $line->inwardRegister;
    $viewer = rbacBranchPersona($ctx, 'customer.viewer_no_freight');

    partloadActAsBranch($ctx, $viewer);
    $this->get(route('branch.partload.inwards.show', $inward))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/inwards/show')
            ->where('inward.total_delivery_freight', null)
            ->where('inward.total_crossing_freight', null)
            ->where('inward.lines.0.freight', null)
            ->where('inward.lines.0.home_delivery_charge', null));

    $operator = rbacBranchPersona($ctx, 'customer.operator_no_freight');
    partloadActAsBranch($ctx, $operator);
    $this->get(route('branch.partload.inwards.edit', $inward))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/inwards/edit')
            ->where('inward.lines.0.freight', null)
            ->where('inward.lines.0.home_delivery_charge', null));
});

test('no-freight viewer cannot read transporter freight on the quick bilty lifecycle', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $lr = $hire->lorryReceipt;
    $viewer = rbacBranchPersona($ctx, 'customer.viewer_no_freight');

    rbacHttpAs($viewer, $ctx);
    $this->get(route('branch.quick-bilty-search.show', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/quick-bilty-search/index')
            ->where('overview.lifecycle.stages', function ($stages) use ($hire): bool {
                $freightStage = collect($stages)->firstWhere('key', 'transporter_freight');

                return is_array($freightStage)
                    && $freightStage['detail'] === null
                    && $hire->freight_total !== null;
            }));
});

test('viewer can open broker reports and cannot export them', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $viewer = rbacBranchPersona($ctx, 'customer.viewer');

    rbacHttpAs($viewer, $ctx);
    $this->get(route('branch.broker.reports.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/reports/index')
            ->where('permissions.can_export', false));

    rbacHttpAs($viewer, $ctx);
    $this->get(route('branch.broker.reports.export', ['report' => 'dispatch']))
        ->assertForbidden();
});

test('viewer accounting trial balance hides export links', function (): void {
    $ctx = brokerWorkspace(['accounting']);
    app(AccountingWorkspaceService::class)->bootstrap($ctx['company']);
    $viewer = rbacBranchPersona($ctx, 'customer.viewer');

    rbacHttpAs($viewer, $ctx);
    $this->get(route('branch.accounting.reports.trial-balance'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('export_urls.excel', null)
            ->where('export_urls.pdf', null)
            ->where('export_urls.tally', null));
});

test('operator cannot manage partload party default charges', function (): void {
    $ctx = partloadWorkspace();
    $operator = rbacBranchPersona($ctx, 'customer.operator');
    $admin = rbacBranchPersona($ctx, 'customer.admin');

    partloadActAsBranch($ctx, $operator);
    $this->get(route('branch.parties.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canEditDefaultCharges', false));

    partloadActAsBranch($ctx, $admin);
    $this->get(route('branch.parties.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canEditDefaultCharges', true));
});
