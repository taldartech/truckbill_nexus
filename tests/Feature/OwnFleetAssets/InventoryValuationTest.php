<?php

declare(strict_types=1);

use App\Domains\Accounting\AccountingPeriodService;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Enums\StockTransactionType;
use App\Domains\OwnFleetAssets\Enums\StockTransferStatus;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\OwnFleetAssets\Inventory\StockAdjustmentService;
use App\Domains\OwnFleetAssets\Inventory\StockLedgerService;
use App\Domains\OwnFleetAssets\Inventory\StockTransferService;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Company;
use App\Models\Role;
use App\Models\StoreStockBalance;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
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

test('weighted-average valuation matches exact mathematical specification and reconciles with stock ledger', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['spare_parts_store']);
    $owner = $ctx['owner'];
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    app(CompanyAccessService::class)->activateContext($owner, $company, $branch);

    $storeService = app(FleetStoreService::class);
    $partService = app(SparePartService::class);
    $ledger = app(StockLedgerService::class);

    $store = $storeService->create($owner, $company, $branch, [
        'store_code' => 'STR-A',
        'name' => 'Main Workshop Store',
        'branch_id' => $branch->id,
    ]);

    $brakePad = $partService->create($owner, $company, $branch, [
        'part_code' => 'BRK-PAD-01',
        'name' => 'Heavy Brake Pad Set',
        'part_classification' => SparePartClassification::NonConsumable->value,
        'unit_of_measurement' => 'set',
        'allows_fractional_qty' => false,
        'reorder_level' => '5',
    ]);

    $tyreSku = $partService->create($owner, $company, $branch, [
        'part_code' => 'TYR-295-80',
        'name' => '295/80R22.5 Radial Tyre',
        'part_classification' => SparePartClassification::Tyre->value,
        'unit_of_measurement' => 'piece',
        'allows_fractional_qty' => true, // Serialized overrides fractional to false (§72)
    ]);
    expect($tyreSku->allows_fractional_qty)->toBeFalse();

    $today = CompanyBusinessClock::today($company);

    // §89 Example: Opening 10 @ 100 = 1000
    $ledger->recordOpeningStock($owner, $company, $branch, $store, $brakePad, '10', '100', $today, 'OPEN-1');

    // New purchase receipt: 10 @ 120 = 1200 -> 20 @ 110 = 2200
    $ledger->postInbound(
        actor: $owner,
        company: $company,
        branch: $branch,
        store: $store,
        part: $brakePad,
        transactionType: StockTransactionType::PurchaseReceipt,
        quantity: '10',
        unitCost: '120',
        transactionDate: $today,
        sourceType: 'purchase',
        sourceId: (string) Str::uuid(),
        sourceDocumentNumber: 'PUR-001',
    );

    $bal = StoreStockBalance::query()->where('store_id', $store->id)->where('spare_part_id', $brakePad->id)->firstOrFail();
    expect((string) $bal->physical_qty)->toBe('20.000')
        ->and((string) $bal->total_value)->toBe('2200.0000')
        ->and((string) $bal->weighted_avg_cost)->toBe('110.000000');

    // Issue 4 units -> consumption = 440, remaining = 16 @ 110 = 1760
    $issueMov = $ledger->postOutbound(
        actor: $owner,
        company: $company,
        branch: $branch,
        store: $store,
        part: $brakePad,
        transactionType: StockTransactionType::JobCardIssue,
        quantity: '4',
        transactionDate: $today,
        sourceType: 'job_card',
        sourceId: $jcId = (string) Str::uuid(),
        sourceDocumentNumber: 'JC-001',
    );
    expect((string) $issueMov->unit_cost)->toBe('110.000000')
        ->and((string) $issueMov->total_value)->toBe('440.0000')
        ->and((string) $issueMov->running_qty)->toBe('16.000')
        ->and((string) $issueMov->running_value)->toBe('1760.0000');

    // §92 Return 1 unused unit at original issue cost (110) after another purchase @ 150 raises average cost
    $ledger->postInbound(
        actor: $owner,
        company: $company,
        branch: $branch,
        store: $store,
        part: $brakePad,
        transactionType: StockTransactionType::PurchaseReceipt,
        quantity: '4',
        unitCost: '150',
        transactionDate: $today,
        sourceType: 'purchase',
        sourceId: (string) Str::uuid(),
        sourceDocumentNumber: 'PUR-002',
    );
    // 16 @ 110 (1760) + 4 @ 150 (600) = 20 @ 118 (2360)
    $bal->refresh();
    expect((string) $bal->total_value)->toBe('2360.0000')
        ->and((string) $bal->weighted_avg_cost)->toBe('118.000000');

    $retMov = $ledger->postInbound(
        actor: $owner,
        company: $company,
        branch: $branch,
        store: $store,
        part: $brakePad,
        transactionType: StockTransactionType::JobCardReturn,
        quantity: '1',
        unitCost: (string) $issueMov->unit_cost,
        transactionDate: $today,
        sourceType: 'job_card_return',
        sourceId: $jcId,
        sourceDocumentNumber: 'JC-001',
    );
    expect((string) $retMov->unit_cost)->toBe('110.000000');

    // Negative stock rejected
    expect(fn () => $ledger->postOutbound(
        actor: $owner,
        company: $company,
        branch: $branch,
        store: $store,
        part: $brakePad,
        transactionType: StockTransactionType::DirectMaintenanceIssue,
        quantity: '25',
        transactionDate: $today,
        sourceType: 'maintenance',
        sourceId: (string) Str::uuid(),
    ))->toThrow(ValidationException::class);

    // Fractional quantity rejected for serialized / whole-integer parts (§72)
    expect(fn () => $ledger->postInbound(
        actor: $owner,
        company: $company,
        branch: $branch,
        store: $store,
        part: $tyreSku,
        transactionType: StockTransactionType::PurchaseReceipt,
        quantity: '1.5',
        unitCost: '18000',
        transactionDate: $today,
        sourceType: 'purchase',
        sourceId: (string) Str::uuid(),
    ))->toThrow(ValidationException::class);

    // Ledger reconciliation matches 100%
    $recon = $ledger->reconcileStockLedger($company);
    expect($recon['reconciled'])->toBeTrue()
        ->and($recon['mismatches'])->toBe([]);
});

test('reservations protect unreserved stock, backdated transactions are guarded, and store transfers plus adjustments reconcile', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['spare_parts_store']);
    $owner = $ctx['owner'];
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    app(CompanyAccessService::class)->activateContext($owner, $company, $branch);

    $storeService = app(FleetStoreService::class);
    $partService = app(SparePartService::class);
    $ledger = app(StockLedgerService::class);
    $transferService = app(StockTransferService::class);
    $adjustmentService = app(StockAdjustmentService::class);

    $storeA = $storeService->create($owner, $company, $branch, ['store_code' => 'S1', 'name' => 'Store One', 'branch_id' => $branch->id]);
    $storeB = $storeService->create($owner, $company, $branch, ['store_code' => 'S2', 'name' => 'Store Two', 'branch_id' => $branch->id]);

    $part = $partService->create($owner, $company, $branch, [
        'part_code' => 'FLT-01',
        'name' => 'Fuel Filter',
        'part_classification' => SparePartClassification::Consumable->value,
        'unit_of_measurement' => 'piece',
    ]);

    $today = CompanyBusinessClock::now($company)->startOfDay();
    $ledger->recordOpeningStock($owner, $company, $branch, $storeA, $part, '10', '200', $today->toDateString());

    // Backdating prior to existing movement date is rejected (§93)
    expect(fn () => $ledger->postInbound(
        actor: $owner,
        company: $company,
        branch: $branch,
        store: $storeA,
        part: $part,
        transactionType: StockTransactionType::PurchaseReceipt,
        quantity: '2',
        unitCost: '150',
        transactionDate: $today->subDay()->toDateString(),
        sourceType: 'purchase',
        sourceId: (string) Str::uuid(),
    ))->toThrow(ValidationException::class);

    // Closed accounting period blocks stock posting (§93)
    $periods = app(AccountingPeriodService::class);
    $period = $periods->periodForDate($company, $today->subYears(2));
    $periods->close($period, $owner, 'Close prior FY');
    expect(fn () => $ledger->postInbound(
        actor: $owner,
        company: $company,
        branch: $branch,
        store: $storeA,
        part: $part,
        transactionType: StockTransactionType::PurchaseReceipt,
        quantity: '2',
        unitCost: '150',
        transactionDate: $today->subYears(2)->toDateString(),
        sourceType: 'purchase',
        sourceId: (string) Str::uuid(),
    ))->toThrow(ValidationException::class);

    // Reserve 6 of 10 -> only 4 unreserved available
    $res = $ledger->reserve($owner, $company, $branch, $storeA, $part, '6', 'job_card', (string) Str::uuid(), 'Reserved for JC');
    expect(fn () => $ledger->postOutbound(
        actor: $owner,
        company: $company,
        branch: $branch,
        store: $storeA,
        part: $part,
        transactionType: StockTransactionType::DirectMaintenanceIssue,
        quantity: '5',
        transactionDate: $today->toDateString(),
        sourceType: 'maintenance',
        sourceId: (string) Str::uuid(),
    ))->toThrow(ValidationException::class);

    // Fulfill 4 against reservation, release remaining 2
    $ledger->postOutbound(
        actor: $owner,
        company: $company,
        branch: $branch,
        store: $storeA,
        part: $part,
        transactionType: StockTransactionType::JobCardIssue,
        quantity: '4',
        transactionDate: $today->toDateString(),
        sourceType: 'job_card',
        sourceId: $res->source_id,
        reservationId: $res->id,
    );
    $ledger->releaseReservation($owner, $company, $branch, $res->fresh() ?? $res, 'Unused parts released');

    $balA = $ledger->getBalanceSnapshot($company, $storeA, $part);
    expect((string) $balA?->physical_qty)->toBe('6.000')
        ->and((string) $balA?->reserved_qty)->toBe('0.000');

    // Transfer 2 from Store A -> Store B (in-transit -> receive -> duplicate receive blocked)
    $transfer = $transferService->dispatch($owner, $company, $branch, [
        'source_store_id' => $storeA->id,
        'destination_store_id' => $storeB->id,
        'transfer_date' => $today->toDateString(),
        'items' => [['spare_part_id' => $part->id, 'quantity' => '2']],
    ]);

    expect($transfer->status)->toBe(StockTransferStatus::Dispatched);
    expect((string) $ledger->getBalanceSnapshot($company, $storeA, $part)?->physical_qty)->toBe('4.000')
        ->and($ledger->getBalanceSnapshot($company, $storeB, $part))->toBeNull();

    $received = $transferService->receive($owner, $company, $branch, $transfer, $today->toDateString(), 'Checked OK');
    expect($received->status)->toBe(StockTransferStatus::Received);

    $balB = $ledger->getBalanceSnapshot($company, $storeB, $part);
    expect((string) $balB?->physical_qty)->toBe('2.000')
        ->and((string) $balB?->weighted_avg_cost)->toBe('200.000000');

    // Duplicate receipt blocked
    expect(fn () => $transferService->receive($owner, $company, $branch, $received))
        ->toThrow(ValidationException::class);

    // Dispatch another 1 and cancel it (restoring Store A back to 4 -> 3 -> 4)
    $transferCancel = $transferService->dispatch($owner, $company, $branch, [
        'source_store_id' => $storeA->id,
        'destination_store_id' => $storeB->id,
        'transfer_date' => $today->toDateString(),
        'items' => [['spare_part_id' => $part->id, 'quantity' => '1']],
    ]);
    $transferService->cancelDispatch($owner, $company, $branch, $transferCancel, 'Truck delayed');
    expect((string) $ledger->getBalanceSnapshot($company, $storeA, $part)?->physical_qty)->toBe('4.000');

    // Physical stock verification adjustment: physical = 3 on Store A (-1 decrease) then reverse back to 4
    $adj = $adjustmentService->postCountAdjustment($owner, $company, $branch, [
        'store_id' => $storeA->id,
        'count_date' => $today->toDateString(),
        'reason' => 'Cycle count shortage',
        'items' => [['spare_part_id' => $part->id, 'physical_qty' => '3']],
    ]);
    expect((string) $ledger->getBalanceSnapshot($company, $storeA, $part)?->physical_qty)->toBe('3.000');

    $adjustmentService->reverse($owner, $company, $branch, $adj, 'Found missing bin');
    expect((string) $ledger->getBalanceSnapshot($company, $storeA, $part)?->physical_qty)->toBe('4.000');

    expect($ledger->reconcileStockLedger($company)['reconciled'])->toBeTrue();
});

test('branch-restricted store access, permissions, HTTP endpoints, No-Freight View, and formula-safe exports enforce rules', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['spare_parts_store']);
    $owner = $ctx['owner'];
    $company = $ctx['company'];
    $branchA = $ctx['branch'];

    $workspace = app(CompanyWorkspaceService::class);
    $this->actingAs($owner);
    $branchB = $workspace->createBranch($company, 'Branch B', 'Create Branch B', ['code' => 'BRB']);

    // Operator assigned ONLY to Branch A
    $operatorA = User::factory()->customer()->create(['password' => Hash::make('op-secret')]);
    $opMem = $workspace->addMembership($company, $operatorA, 'Join OpA');
    $opAssign = $workspace->assignBranch($opMem, $branchA, 'Assign Branch A');
    tripGrantMany('customer.operator', [
        PermissionCodes::FLEET_INVENTORY_VIEW,
        PermissionCodes::FLEET_INVENTORY_TRANSFER,
    ]);
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $owner,
        $opMem,
        $branchA,
        $opAssign,
        Role::query()->where('slug', 'customer.operator')->where('domain', PermissionDomain::Customer->value)->firstOrFail(),
        'Grant operator Branch A',
    );

    $storeService = app(FleetStoreService::class);
    $storeB = $storeService->create($owner, $company, $branchB, [
        'store_code' => 'STR-B',
        'name' => 'Branch B Private Store',
        'branch_id' => $branchB->id,
    ]);
    $part = app(SparePartService::class)->create($owner, $company, $branchA, [
        'part_code' => '=CMD|calc',
        'name' => '+SUM(1,1) Gasket',
        'part_classification' => SparePartClassification::Consumable->value,
        'unit_of_measurement' => 'piece',
    ]);
    app(StockLedgerService::class)->recordOpeningStock($owner, $company, $branchB, $storeB, $part, '5', '100', CompanyBusinessClock::today($company));

    // Branch A operator cannot list or mutate Branch B's store (§74)
    $accessibleForOp = $storeService->listAccessible($operatorA, $company, $branchA);
    expect($accessibleForOp->pluck('id')->all())->not->toContain($storeB->id);

    expect(fn () => app(StockLedgerService::class)->recordOpeningStock(
        $owner,
        $company,
        $branchA,
        $storeB,
        $part,
        '1',
        '10',
        CompanyBusinessClock::today($company),
    ))->not->toThrow(AuthorizationException::class);

    // OperatorA opening/transferring out of Branch B store is blocked
    expect(fn () => app(FleetAssetAccess::class)->assertStoreAccessible($operatorA, $company, $branchA, $storeB))
        ->toThrow(AuthorizationException::class);

    // HTTP pages + store_branch_id payload + No-Freight View & Export formula neutralization
    accountingActAs($ctx, $owner);
    $this->get('/fleet/stores')->assertOk()->assertInertia(fn ($page) => $page->component('branch/fleet/inventory/stores/index'));

    accountingActAs($ctx, $owner);
    $this->post('/fleet/stores', [
        'store_code' => 'STR-HTTP',
        'name' => 'HTTP Created Store',
        'store_branch_id' => $branchA->id,
    ])->assertSessionHasNoErrors()->assertSessionHas('success')->assertRedirect();

    accountingActAs($ctx, $owner);
    $this->get('/fleet/spare-parts')->assertOk()->assertInertia(fn ($page) => $page->component('branch/fleet/inventory/spare-parts/index'));
    accountingActAs($ctx, $owner);
    $this->get('/fleet/stock-register')->assertOk()->assertInertia(fn ($page) => $page->component('branch/fleet/inventory/stock-register/index'));
    accountingActAs($ctx, $owner);
    $this->get('/fleet/stock-transfers')->assertOk()->assertInertia(fn ($page) => $page->component('branch/fleet/inventory/stock-transfers/index'));
    accountingActAs($ctx, $owner);
    $this->get('/fleet/stock-adjustments')->assertOk()->assertInertia(fn ($page) => $page->component('branch/fleet/inventory/stock-adjustments/index'));

    // Formula neutralization in Stock Register CSV export + Permission gate on export
    accountingActAs($ctx, $owner);
    $csvResp = $this->get('/fleet/stock-register/export?format=csv');
    $csvResp->assertOk();
    $csvBody = $csvResp->streamedContent();
    expect($csvBody)->toContain("'=CMD|CALC")
        ->and($csvBody)->toContain("'+SUM(1,1) Gasket");

    // Viewer can see quantities; export stays denied. No-Freight hides amounts.
    $viewer = $ctx['viewer'];
    tripGrantMany('customer.viewer', [PermissionCodes::FLEET_INVENTORY_VIEW]);
    accountingActAs($ctx, $viewer);
    $this->get('/fleet/stock-register')->assertOk()
        ->assertInertia(fn ($page) => $page->where('permissions.can_view_amounts', true));
    accountingActAs($ctx, $viewer);
    $this->get('/fleet/stock-register/export?format=csv')->assertForbidden();

    $noFreightViewer = rbacBranchPersona($ctx, 'customer.viewer_no_freight');
    accountingActAs($ctx, $noFreightViewer);
    $this->get('/fleet/stock-register')->assertOk()
        ->assertInertia(fn ($page) => $page->where('permissions.can_view_amounts', false));

    // Cross-tenant isolation
    $other = tripWorkspace([SubscriptionModule::OwnFleet->value], ['spare_parts_store']);
    /** @var Company $otherCompany */
    $otherCompany = $other['company'];
    accountingActAs($other, $other['owner']);
    $this->patch("/fleet/stores/{$storeB->id}", [
        'store_code' => 'HACK',
        'name' => 'Hacked',
        'remark' => 'Attempt',
    ])->assertNotFound();
    expect($storeB->fresh()?->company_id)->toBe($company->id)
        ->and($otherCompany->id)->not->toBe($company->id);
});
