<?php

use App\Domains\Rbac\PermissionCodes;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/AccountingHttpHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

test('profit and loss returns 403 without view financial and 200 with report view and view financial', function () {
    $ctx = tripWorkspace(['broker'], ['accounting']);
    tripRevoke('customer.admin', PermissionCodes::BRANCH_ACCOUNTING_VIEW_FINANCIAL);
    foreach ([
        PermissionCodes::BRANCH_ACCOUNTING_VIEW,
        PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW,
    ] as $code) {
        tripGrant('customer.admin', $code);
    }

    accountingActAs($ctx, $ctx['member'], 'member-secret');
    $this->get(route('branch.accounting.reports.trial-balance'))->assertOk();

    accountingActAs($ctx, $ctx['member'], 'member-secret');
    $this->get(route('branch.accounting.reports.export', [
        'report' => 'trial_balance',
        'format' => 'csv',
    ]))->assertOk();

    foreach ([
        'branch.accounting.reports.profit-and-loss',
        'branch.accounting.reports.balance-sheet',
        'branch.accounting.reports.cash-flow',
        'branch.accounting.reports.funds-flow',
    ] as $name) {
        accountingActAs($ctx, $ctx['member'], 'member-secret');
        $this->get(route($name))->assertForbidden();
    }

    foreach (['profit_and_loss', 'balance_sheet', 'cash_flow', 'funds_flow'] as $report) {
        accountingActAs($ctx, $ctx['member'], 'member-secret');
        $this->get(route('branch.accounting.reports.export', [
            'report' => $report,
            'format' => 'csv',
        ]))->assertForbidden();
    }

    accountingActAs($ctx, $ctx['member'], 'member-secret');
    $this->get(route('branch.accounting.workspace'))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            $page->where('sections', function (mixed $sections): bool {
                $reports = collect($sections)->firstWhere('key', 'reports');
                $keys = array_column($reports['links'] ?? [], 'key');

                expect($keys)->toContain('trial_balance')
                    ->and($keys)->not->toContain('profit_and_loss')
                    ->and($keys)->not->toContain('balance_sheet')
                    ->and($keys)->not->toContain('cash_flow')
                    ->and($keys)->not->toContain('funds_flow');

                return true;
            });
        });

    tripGrant('customer.admin', PermissionCodes::BRANCH_ACCOUNTING_VIEW_FINANCIAL);
    accountingActAs($ctx, $ctx['member'], 'member-secret');

    $this->get(route('branch.accounting.reports.profit-and-loss'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('accounting/reports/profit-and-loss'));

    foreach ([
        'branch.accounting.reports.balance-sheet',
        'branch.accounting.reports.cash-flow',
        'branch.accounting.reports.funds-flow',
    ] as $name) {
        accountingActAs($ctx, $ctx['member'], 'member-secret');
        $this->get(route($name))->assertOk();
    }

    accountingActAs($ctx, $ctx['member'], 'member-secret');
    $this->get(route('branch.accounting.reports.export', [
        'report' => 'profit_and_loss',
        'format' => 'csv',
    ]))->assertOk();
});
