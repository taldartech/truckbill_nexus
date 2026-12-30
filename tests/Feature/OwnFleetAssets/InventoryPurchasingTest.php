<?php

use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Enums\StockTransactionType;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\InventoryPurchaseService;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\OwnFleetAssets\Inventory\StockLedgerService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\BankCashAccount;
use App\Models\Company;
use App\Models\InventoryPurchase;
use App\Models\StoreStockBalance;
use App\Models\VendorExpensePayment;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Http\UploadedFile;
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

test('multi-line spare parts purchase apportions extra charges, computes GST, updates weighted average, and enforces supplier invoice uniqueness', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['spare_parts_store']);
    $owner = $ctx['owner'];
    /** @var Company $company */
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    $store = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'store_code' => 'PUR-STR',
        'name' => 'Purchase Main Store',
        'branch_id' => $branch->id,
    ]);
    $partA = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'BRK-PAD',
        'name' => 'Brake Pad Set',
        'part_classification' => SparePartClassification::NonConsumable->value,
        'unit_of_measurement' => 'set',
        'gst_rate_percent' => '18',
    ]);
    $partB = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'AIR-FLT',
        'name' => 'Air Filter',
        'part_classification' => SparePartClassification::Consumable->value,
        'unit_of_measurement' => 'piece',
        'gst_rate_percent' => '18',
    ]);

    $this->actingAs($owner);
    $vendor = app(PartyService::class)->create(
        $owner,
        $company,
        $branch,
        ['name' => 'Metro Auto Spares', 'contact_person' => 'Ramesh', 'contact_number' => '9876543210'],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );

    $today = CompanyBusinessClock::today($company);
    $purchases = app(InventoryPurchaseService::class);

    $purchase = $purchases->createPurchase($owner, $company, $branch, [
        'store_id' => $store->id,
        'supplier_party_id' => $vendor->id,
        'supplier_invoice_number' => 'INV-2026-001',
        'supplier_invoice_date' => $today,
        'receipt_date' => $today,
        'gst_type' => 'intra_state',
        'additional_charges' => '300.00',
        'payment_status' => 'credit',
        'items' => [
            ['spare_part_id' => $partA->id, 'quantity' => '4', 'unit_rate' => '500.00', 'gst_rate_percent' => '18', 'warranty_months' => 12], // net 2000 (2/3 share -> 200 extra -> 2200/4 = 550)
            ['spare_part_id' => $partB->id, 'quantity' => '2', 'unit_rate' => '500.00', 'gst_rate_percent' => '18'], // net 1000 (1/3 share -> 100 extra -> 1100/2 = 550)
        ],
    ]);

    expect($purchase->purchase_number)->toStartWith('PUR-')
        ->and((string) $purchase->subtotal_amount)->toBe('3000.00')
        ->and((string) $purchase->gst_amount)->toBe('540.00')
        ->and((string) $purchase->cgst_amount)->toBe('270.00')
        ->and((string) $purchase->sgst_amount)->toBe('270.00')
        ->and((string) $purchase->total_amount)->toBe('3840.00')
        ->and($purchase->items)->toHaveCount(2);

    $balA = StoreStockBalance::query()->where('store_id', $store->id)->where('spare_part_id', $partA->id)->firstOrFail();
    $balB = StoreStockBalance::query()->where('store_id', $store->id)->where('spare_part_id', $partB->id)->firstOrFail();
    expect((string) $balA->physical_qty)->toBe('4.000')
        ->and((string) $balA->weighted_avg_cost)->toBe('550.000000')
        ->and((string) $balA->total_value)->toBe('2200.0000')
        ->and((string) $balB->physical_qty)->toBe('2.000')
        ->and((string) $balB->weighted_avg_cost)->toBe('550.000000');

    // Duplicate supplier invoice (even lowercase) must be rejected
    expect(fn () => $purchases->createPurchase($owner, $company, $branch, [
        'store_id' => $store->id,
        'supplier_party_id' => $vendor->id,
        'supplier_invoice_number' => 'inv-2026-001',
        'supplier_invoice_date' => $today,
        'items' => [['spare_part_id' => $partB->id, 'quantity' => '1', 'unit_rate' => '500']],
    ]))->toThrow(ValidationException::class);
});

test('purchase return preserves valuation, rejects over-return or returning consumed stock, and settles vendor outstanding', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['spare_parts_store']);
    $owner = $ctx['owner'];
    /** @var Company $company */
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    $store = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'store_code' => 'RET-STR',
        'name' => 'Return Store',
        'branch_id' => $branch->id,
    ]);
    $part = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'CLU-PLT',
        'name' => 'Clutch Plate',
        'part_classification' => SparePartClassification::NonConsumable->value,
        'unit_of_measurement' => 'piece',
        'gst_rate_percent' => '18',
    ]);

    $this->actingAs($owner);
    $vendor = app(PartyService::class)->create(
        $owner,
        $company,
        $branch,
        ['name' => 'Clutch India Pvt Ltd', 'contact_person' => 'Suresh', 'contact_number' => '9811112222'],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );
    $bank = BankCashAccount::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'account_kind' => 'bank']);

    $today = CompanyBusinessClock::today($company);
    $purchases = app(InventoryPurchaseService::class);

    $purchase = $purchases->createPurchase($owner, $company, $branch, [
        'store_id' => $store->id,
        'supplier_party_id' => $vendor->id,
        'supplier_invoice_number' => 'CI-8801',
        'supplier_invoice_date' => $today,
        'gst_type' => 'inter_state',
        'payment_status' => 'partial',
        'paid_amount' => '1000.00',
        'bank_cash_account_id' => $bank->id,
        'items' => [
            ['spare_part_id' => $part->id, 'quantity' => '5', 'unit_rate' => '1000.00', 'gst_rate_percent' => '18'],
        ],
    ]);

    expect((string) $purchase->total_amount)->toBe('5900.00')
        ->and((string) $purchase->igst_amount)->toBe('900.00')
        ->and((string) $purchase->paid_amount)->toBe('1000.00')
        ->and($purchases->remainingPayableForPurchase($purchase))->toBe('4900.00');

    // Issue 2 units first so only 3 physical units remain in store
    $ledger = app(StockLedgerService::class);
    $ledger->postOutbound(
        $owner,
        $company,
        $branch,
        $store,
        $part,
        StockTransactionType::DirectMaintenanceIssue,
        '2',
        $today,
        'maintenance',
        Str::uuid()->toString(),
    );

    $lineItem = $purchase->items->firstOrFail();

    // Returning 4 units exceeds physical stock (3 left)
    expect(fn () => $purchases->createPurchaseReturn($owner, $company, $branch, $purchase, [
        'reason' => 'Excess stock',
        'items' => [['inventory_purchase_item_id' => $lineItem->id, 'quantity' => '4']],
    ]))->toThrow(ValidationException::class);

    // Return 1 unit cleanly with vendor_credit (1000 + 180 GST = 1180)
    $ret = $purchases->createPurchaseReturn($owner, $company, $branch, $purchase, [
        'return_date' => $today,
        'settlement_type' => 'vendor_credit',
        'reason' => '1 plate damaged in transit',
        'items' => [['inventory_purchase_item_id' => $lineItem->id, 'quantity' => '1']],
    ]);

    expect((string) $ret->total_amount)->toBe('1180.00')
        ->and((string) $ret->igst_amount)->toBe('180.00');

    // Remaining payable: 5900 - 1180 (credit return) - 1000 (initial payment) = 3720.00
    $purchase->refresh();
    expect($purchases->remainingPayableForPurchase($purchase))->toBe('3720.00');

    // Pay remaining balance via shared VendorExpensePayment infrastructure
    $purchases->recordVendorPayment($owner, $company, $branch, $purchase, [
        'amount' => '3720.00',
        'payment_date' => $today,
        'bank_cash_account_id' => $bank->id,
    ]);

    $purchase->refresh();
    expect((string) $purchase->paid_amount)->toBe('4720.00')
        ->and($purchase->payment_status->value)->toBe('paid')
        ->and($purchases->remainingPayableForPurchase($purchase))->toBe('0.00')
        ->and(VendorExpensePayment::query()->where('inventory_purchase_id', $purchase->id)->count())->toBe(2);

    $summary = $purchases->vendorOutstandingSummary($owner, $company, $branch, $vendor->id, true);
    expect($summary['total_balance_due'])->toBe('0.00')
        ->and($summary['vendors'][0]['vendor_credits'])->toBe('1180.00');

    expect($ledger->reconcileStockLedger($company)['reconciled'])->toBeTrue();
});

test('purchase HTTP page, attachment upload, cancellation reversal, and permissions work properly', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['spare_parts_store']);
    $owner = $ctx['owner'];
    $viewer = $ctx['viewer'];
    /** @var Company $company */
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    $store = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'store_code' => 'HTTP-PUR',
        'name' => 'HTTP Purchase Store',
        'branch_id' => $branch->id,
    ]);
    $part = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'BELT-FAN',
        'name' => 'Fan Belt',
        'part_classification' => SparePartClassification::Consumable->value,
        'unit_of_measurement' => 'piece',
        'gst_rate_percent' => '18',
    ]);

    $this->actingAs($owner);
    $vendor = app(PartyService::class)->create(
        $owner,
        $company,
        $branch,
        ['name' => 'Belt Supplier', 'contact_person' => 'Anil', 'contact_number' => '9822223333'],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );

    accountingActAs($ctx, $owner);
    $this->get('/fleet/purchases')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('branch/fleet/inventory/purchases/index'));

    $today = CompanyBusinessClock::today($company);
    $file = UploadedFile::fake()->create('supplier_invoice.pdf', 32, 'application/pdf');

    accountingActAs($ctx, $owner);
    $this->post('/fleet/purchases', [
        'store_id' => $store->id,
        'supplier_party_id' => $vendor->id,
        'supplier_invoice_number' => 'BS-2026-99',
        'supplier_invoice_date' => $today,
        'receipt_date' => $today,
        'gst_type' => 'intra_state',
        'payment_status' => 'credit',
        'invoice_file' => $file,
        'items' => [
            ['spare_part_id' => $part->id, 'quantity' => '3', 'unit_rate' => '400.00', 'gst_rate_percent' => '18'],
        ],
    ])->assertSessionHasNoErrors()->assertSessionHas('success')->assertRedirect();

    $purchase = InventoryPurchase::query()->where('company_id', $company->id)->firstOrFail();
    expect(StoreStockBalance::query()->where('store_id', $store->id)->where('spare_part_id', $part->id)->value('physical_qty'))->toBe('3.000');

    // Viewer cannot record purchases. No-Freight hides purchase amounts.
    tripGrantMany('customer.viewer', [PermissionCodes::FLEET_INVENTORY_VIEW]);
    accountingActAs($ctx, $viewer);
    $this->get('/fleet/purchases')->assertOk()
        ->assertInertia(fn ($page) => $page->where('permissions.can_view_amounts', true));

    $noFreightViewer = rbacBranchPersona($ctx, 'customer.viewer_no_freight');
    accountingActAs($ctx, $noFreightViewer);
    $this->get('/fleet/purchases')->assertOk()
        ->assertInertia(fn ($page) => $page->where('permissions.can_view_amounts', false));

    accountingActAs($ctx, $viewer);
    $this->post('/fleet/purchases', [
        'store_id' => $store->id,
        'supplier_party_id' => $vendor->id,
        'supplier_invoice_number' => 'UNAUTH-01',
        'supplier_invoice_date' => $today,
        'items' => [['spare_part_id' => $part->id, 'quantity' => '1', 'unit_rate' => '100']],
    ])->assertForbidden();

    // Owner cancels purchase -> reverses stock cleanly
    accountingActAs($ctx, $owner);
    $this->post("/fleet/purchases/{$purchase->id}/cancel", [
        'remark' => 'Wrong supplier invoice uploaded',
    ])->assertSessionHasNoErrors()->assertRedirect();

    $purchase->refresh();
    expect($purchase->status)->toBe('cancelled')
        ->and(StoreStockBalance::query()->where('store_id', $store->id)->where('spare_part_id', $part->id)->value('physical_qty'))->toBe('0.000');
});
