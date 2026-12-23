<?php

use App\Domains\Accounting\AccountingActivationLifecycleService;
use App\Domains\Accounting\AccountingReconciliationService;
use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Accounting\Enums\AccountingPostingStatus;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\TyreLayout\TyreLayoutService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Enums\TyreStatus;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\InventoryPurchaseService;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\OwnFleetAssets\Inventory\StockLedgerService;
use App\Domains\OwnFleetAssets\Reporting\FleetAssetReportService;
use App\Domains\OwnFleetAssets\Tyres\TyreService;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\AccountingVoucherLine;
use App\Models\BankCashAccount;
use App\Models\Battery;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionItem;
use App\Models\GlLedger;
use App\Models\InventoryPurchase;
use App\Models\StockMovement;
use App\Models\StoreStockBalance;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\Tyre;
use App\Models\Vehicle;
use App\Models\VendorExpensePayment;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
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

/**
 * @param  list<string>  $addons
 * @return array<string, mixed>
 */
function assetPurchaseWorkspace(array $addons = ['spare_parts_store', 'tyre', 'battery']): array
{
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], $addons);
    $owner = $ctx['owner'];
    /** @var Company $company */
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    $store = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'store_code' => 'AST-PUR',
        'name' => 'Asset Purchase Store',
        'branch_id' => $branch->id,
    ]);
    $tyrePart = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'TYR-PUR-1',
        'name' => 'Purchase Tyre',
        'part_classification' => SparePartClassification::Tyre->value,
        'unit_of_measurement' => 'piece',
        'allows_fractional_qty' => false,
        'manufacturer' => 'MRF',
        'manufacturer_part_number' => '10.00R20',
        'hsn_code' => '40112010',
        'gst_rate_percent' => '28',
    ]);
    $batteryPart = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'BAT-PUR-1',
        'name' => 'Purchase Battery',
        'part_classification' => SparePartClassification::Battery->value,
        'unit_of_measurement' => 'piece',
        'allows_fractional_qty' => false,
        'manufacturer' => 'Exide',
        'gst_rate_percent' => '28',
    ]);
    $sparePart = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'SPR-PUR-1',
        'name' => 'Purchase Spare',
        'part_classification' => SparePartClassification::Consumable->value,
        'unit_of_measurement' => 'piece',
        'gst_rate_percent' => '18',
    ]);

    test()->actingAs($owner);
    $vendor = app(PartyService::class)->create(
        $owner,
        $company,
        $branch,
        [
            'name' => 'Asset Vendor',
            'contact_person' => 'Kiran',
            'contact_number' => '9898989898',
            'gstin' => '27AABCU9603R1ZM',
            'state' => 'Maharashtra',
            'is_gst_applicable' => true,
        ],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );

    return [
        ...$ctx,
        'store' => $store,
        'tyrePart' => $tyrePart,
        'batteryPart' => $batteryPart,
        'sparePart' => $sparePart,
        'vendor' => $vendor,
        'today' => CompanyBusinessClock::today($company),
    ];
}

test('due cash bank and partial purchases settle supplier outstanding through existing payment vouchers', function (string $status, string $accountKind, ?string $paidAmount): void {
    $ctx = assetPurchaseWorkspace(['spare_parts_store', 'accounting']);
    $owner = $ctx['owner'];
    $company = $ctx['company'];
    $branch = $ctx['branch'];
    $account = $accountKind === 'credit'
        ? null
        : BankCashAccount::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'account_kind' => $accountKind,
        ]);

    $purchase = app(InventoryPurchaseService::class)->createPurchase($owner, $company, $branch, [
        'store_id' => $ctx['store']->id,
        'supplier_party_id' => $ctx['vendor']->id,
        'receipt_date' => $ctx['today'],
        'gst_type' => 'intra_state',
        'payment_status' => $status,
        'paid_amount' => $paidAmount,
        'bank_cash_account_id' => $account?->id,
        'items' => [[
            'spare_part_id' => $ctx['sparePart']->id,
            'quantity' => '2',
            'unit_rate' => '100.00',
            'gst_rate_percent' => '18',
        ]],
    ]);

    $remaining = app(InventoryPurchaseService::class)->remainingPayableForPurchase($purchase);
    $expectedRemaining = match ($status) {
        'paid' => '0.00',
        'partial' => '136.00',
        default => '236.00',
    };

    expect((string) $purchase->total_amount)->toBe('236.00')
        ->and($remaining)->toBe($expectedRemaining)
        ->and($purchase->supplier_invoice_number)->toBeNull();

    if ($status !== 'credit') {
        $paymentLink = AccountingPostingLink::query()
            ->where('company_id', $company->id)
            ->where('posting_purpose', 'vendor_expense_payment')
            ->where('status', 'posted')
            ->exists();
        expect($paymentLink)->toBeTrue();
    }
})->with([
    'due' => ['credit', 'credit', null],
    'cash' => ['paid', 'cash', null],
    'bank' => ['paid', 'bank', null],
    'partial' => ['partial', 'bank', '100.00'],
]);

test('serialized tyre and battery purchases stay in stock with GST snapshots and inventory availability', function (): void {
    $ctx = assetPurchaseWorkspace();
    $purchase = app(InventoryPurchaseService::class)->createPurchase($ctx['owner'], $ctx['company'], $ctx['branch'], [
        'store_id' => $ctx['store']->id,
        'supplier_party_id' => $ctx['vendor']->id,
        'supplier_invoice_number' => 'AST-INV-1',
        'supplier_invoice_date' => $ctx['today'],
        'receipt_date' => $ctx['today'],
        'gst_type' => 'inter_state',
        'items' => [
            [
                'spare_part_id' => $ctx['tyrePart']->id,
                'quantity' => '1',
                'unit_rate' => '10000.00',
                'gst_rate_percent' => '28',
                'units' => [['serial_number' => 'TYR-SER-1', 'brand' => 'MRF', 'size' => '10.00R20']],
            ],
            [
                'spare_part_id' => $ctx['batteryPart']->id,
                'quantity' => '1',
                'unit_rate' => '8000.00',
                'gst_rate_percent' => '28',
                'units' => [['serial_number' => 'BAT-SER-1', 'brand' => 'Exide']],
            ],
            [
                'spare_part_id' => $ctx['sparePart']->id,
                'quantity' => '3',
                'unit_rate' => '100.00',
                'gst_rate_percent' => '18',
            ],
        ],
    ]);

    $tyre = Tyre::query()->where('inventory_purchase_id', $purchase->id)->firstOrFail();
    $battery = Battery::query()->where('inventory_purchase_id', $purchase->id)->firstOrFail();

    expect($tyre->status)->toBe(TyreStatus::InStock)
        ->and($tyre->serial_number)->toBe('TYR-SER-1')
        ->and($tyre->supplier_party_id)->toBe($ctx['vendor']->id)
        ->and($battery->status->value)->toBe('in_stock')
        ->and((string) $purchase->igst_amount)->toBe('5094.00')
        ->and($purchase->supplier_gstin)->toBe('27AABCU9603R1ZM')
        ->and($purchase->items)->toHaveCount(3)
        ->and((string) StoreStockBalance::query()->where('store_id', $ctx['store']->id)->where('spare_part_id', $ctx['tyrePart']->id)->value('physical_qty'))->toBe('1.000')
        ->and((string) StoreStockBalance::query()->where('store_id', $ctx['store']->id)->where('spare_part_id', $ctx['sparePart']->id)->value('physical_qty'))->toBe('3.000');

    expect(fn () => app(InventoryPurchaseService::class)->createPurchase($ctx['owner'], $ctx['company'], $ctx['branch'], [
        'store_id' => $ctx['store']->id,
        'supplier_party_id' => $ctx['vendor']->id,
        'receipt_date' => $ctx['today'],
        'gst_type' => 'none',
        'items' => [[
            'spare_part_id' => $ctx['tyrePart']->id,
            'quantity' => '1',
            'unit_rate' => '10000.00',
            'units' => [['serial_number' => 'TYR-SER-1']],
        ]],
    ]))->toThrow(ValidationException::class);
});

test('inclusive GST and ineligible input tax credit capitalize tax into inventory cost', function (): void {
    $ctx = assetPurchaseWorkspace(['spare_parts_store', 'accounting']);
    $unregistered = app(PartyService::class)->create(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
        [
            'name' => 'Unregistered Vendor',
            'contact_person' => 'Ravi',
            'contact_number' => '9777777777',
            'is_gst_applicable' => false,
        ],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );

    $inclusive = app(InventoryPurchaseService::class)->createPurchase($ctx['owner'], $ctx['company'], $ctx['branch'], [
        'store_id' => $ctx['store']->id,
        'supplier_party_id' => $ctx['vendor']->id,
        'receipt_date' => $ctx['today'],
        'gst_type' => 'intra_state',
        'gst_inclusive' => true,
        'items' => [[
            'spare_part_id' => $ctx['sparePart']->id,
            'quantity' => '1',
            'unit_rate' => '118.00',
            'gst_rate_percent' => '18',
        ]],
    ]);

    expect((string) $inclusive->items->first()->taxable_amount)->toBe('100.00')
        ->and((string) $inclusive->gst_amount)->toBe('18.00')
        ->and((string) $inclusive->total_amount)->toBe('118.00')
        ->and($inclusive->taxableAmount())->toBe('100.00');

    $inclusiveDiscounted = app(InventoryPurchaseService::class)->createPurchase($ctx['owner'], $ctx['company'], $ctx['branch'], [
        'store_id' => $ctx['store']->id,
        'supplier_party_id' => $ctx['vendor']->id,
        'receipt_date' => $ctx['today'],
        'gst_type' => 'intra_state',
        'gst_inclusive' => true,
        'discount_amount' => '10.00',
        'items' => [[
            'spare_part_id' => $ctx['sparePart']->id,
            'quantity' => '1',
            'unit_rate' => '118.00',
            'gst_rate_percent' => '18',
        ]],
    ]);

    expect((string) $inclusiveDiscounted->items->first()->taxable_amount)->toBe('90.00')
        ->and((string) $inclusiveDiscounted->gst_amount)->toBe('16.20')
        ->and((string) $inclusiveDiscounted->total_amount)->toBe('106.20');

    $ineligible = app(InventoryPurchaseService::class)->createPurchase($ctx['owner'], $ctx['company'], $ctx['branch'], [
        'store_id' => $ctx['store']->id,
        'supplier_party_id' => $unregistered->id,
        'receipt_date' => $ctx['today'],
        'items' => [[
            'spare_part_id' => $ctx['sparePart']->id,
            'quantity' => '1',
            'unit_rate' => '100.00',
            'gst_rate_percent' => '18',
        ]],
    ]);

    expect($ineligible->gst_type->value)->toBe('none')
        ->and($ineligible->itc_eligible)->toBeFalse()
        ->and((string) $ineligible->gst_amount)->toBe('0.00');
});

test('installing a purchased tyre expenses inventory once and blocks purchase cancellation', function (): void {
    $ctx = assetPurchaseWorkspace(['spare_parts_store', 'tyre', 'accounting']);
    $layout = app(TyreLayoutService::class)->create($ctx['owner'], $ctx['company'], [
        'name' => 'Purchase Layout',
        'spare_tyre_count' => 1,
        'axles' => [
            ['sequence' => 1, 'configuration' => 'single'],
            ['sequence' => 2, 'configuration' => 'dual'],
        ],
        'remark' => 'Purchase install layout',
    ]);
    $vehicle = Vehicle::factory()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'registration_number' => 'MH12PUR1001',
        'ownership' => VehicleOwnership::Own->value,
        'tyre_layout_id' => $layout->id,
        'current_odometer_km' => '100000.0',
        'is_active' => true,
    ]);

    $purchase = app(InventoryPurchaseService::class)->createPurchase($ctx['owner'], $ctx['company'], $ctx['branch'], [
        'store_id' => $ctx['store']->id,
        'supplier_party_id' => $ctx['vendor']->id,
        'receipt_date' => $ctx['today'],
        'gst_type' => 'intra_state',
        'items' => [[
            'spare_part_id' => $ctx['tyrePart']->id,
            'quantity' => '1',
            'unit_rate' => '10000.00',
            'gst_rate_percent' => '28',
            'units' => [['serial_number' => 'TYR-INST-1', 'size' => '10.00R20']],
        ]],
    ]);

    $purchaseLinksBefore = AccountingPostingLink::query()
        ->where('source_type', InventoryPurchase::class)
        ->where('source_id', $purchase->id)
        ->where('posting_purpose', 'inventory_purchase_received')
        ->count();
    $tyre = Tyre::query()->where('inventory_purchase_id', $purchase->id)->firstOrFail();
    $position = app(TyreService::class)->positionsForVehicle($vehicle)[0]['position_key'];

    app(TyreService::class)->install($ctx['owner'], $ctx['company'], $ctx['branch'], $tyre, $vehicle, $position, [
        'installed_at' => $ctx['today'],
        'odometer_km' => '100000.0',
        'condition' => 'New',
    ]);

    $purchaseVoucher = AccountingVoucher::query()->findOrFail(
        AccountingPostingLink::query()
            ->where('source_id', $purchase->id)
            ->where('posting_purpose', 'inventory_purchase_received')
            ->value('accounting_voucher_id'),
    );

    expect($purchaseLinksBefore)->toBe(1)
        ->and(AccountingPostingLink::query()->where('source_id', $purchase->id)->where('posting_purpose', 'inventory_purchase_received')->count())->toBe(1)
        ->and((string) $purchaseVoucher->total_debit)->toBe((string) $purchaseVoucher->total_credit)
        ->and(AccountingPostingLink::query()->where('posting_purpose', 'stock_issue')->where('status', 'posted')->count())->toBe(1)
        ->and((string) StoreStockBalance::query()->where('store_id', $ctx['store']->id)->where('spare_part_id', $ctx['tyrePart']->id)->value('physical_qty'))->toBe('0.000');

    expect(fn () => app(InventoryPurchaseService::class)->cancelPurchase(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
        $purchase->fresh(),
        'Cannot cancel installed asset',
    ))->toThrow(ValidationException::class);
});

test('cancelling an unused purchase reverses stock and accounting postings', function (): void {
    $ctx = assetPurchaseWorkspace(['spare_parts_store', 'tyre', 'accounting']);
    $account = BankCashAccount::factory()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'account_kind' => 'bank',
    ]);
    $purchase = app(InventoryPurchaseService::class)->createPurchase($ctx['owner'], $ctx['company'], $ctx['branch'], [
        'store_id' => $ctx['store']->id,
        'supplier_party_id' => $ctx['vendor']->id,
        'receipt_date' => $ctx['today'],
        'gst_type' => 'intra_state',
        'payment_status' => 'paid',
        'bank_cash_account_id' => $account->id,
        'items' => [[
            'spare_part_id' => $ctx['tyrePart']->id,
            'quantity' => '1',
            'unit_rate' => '10000.00',
            'gst_rate_percent' => '28',
            'units' => [['serial_number' => 'TYR-CAN-1', 'size' => '10.00R20']],
        ]],
    ]);

    $paymentId = VendorExpensePayment::query()->where('inventory_purchase_id', $purchase->id)->value('id');

    app(InventoryPurchaseService::class)->cancelPurchase($ctx['owner'], $ctx['company'], $ctx['branch'], $purchase, 'Wrong supplier selected');

    expect($purchase->fresh()->status)->toBe('cancelled')
        ->and(Tyre::withTrashed()->where('serial_normalized', 'TYR-CAN-1')->first()?->trashed())->toBeTrue()
        ->and((string) StoreStockBalance::query()->where('store_id', $ctx['store']->id)->where('spare_part_id', $ctx['tyrePart']->id)->value('physical_qty'))->toBe('0.000')
        ->and(AccountingPostingLink::query()->where('source_id', $purchase->id)->where('posting_purpose', 'inventory_purchase_received')->where('status', 'posted')->count())->toBe(0)
        ->and(AccountingPostingLink::query()->where('source_id', $paymentId)->where('posting_purpose', 'vendor_expense_payment')->where('status', AccountingPostingStatus::Reversed->value)->exists())->toBeTrue();
});

test('purchase pages reports and tenant isolation follow company scope', function (): void {
    $ctx = assetPurchaseWorkspace(['spare_parts_store', 'tyre', 'accounting']);
    $purchase = app(InventoryPurchaseService::class)->createPurchase($ctx['owner'], $ctx['company'], $ctx['branch'], [
        'store_id' => $ctx['store']->id,
        'supplier_party_id' => $ctx['vendor']->id,
        'receipt_date' => $ctx['today'],
        'gst_type' => 'intra_state',
        'items' => [[
            'spare_part_id' => $ctx['tyrePart']->id,
            'quantity' => '1',
            'unit_rate' => '10000.00',
            'gst_rate_percent' => '28',
            'units' => [['serial_number' => 'TYR-ISO-1', 'size' => '10.00R20']],
        ]],
    ]);

    accountingActAs($ctx, $ctx['owner']);
    $this->get('/fleet/purchases/create')->assertOk()->assertInertia(fn ($page) => $page->component('branch/fleet/inventory/purchases/create'));
    accountingActAs($ctx, $ctx['owner']);
    $this->get("/fleet/purchases/{$purchase->id}")->assertOk()->assertInertia(fn ($page) => $page->component('branch/fleet/inventory/purchases/show'));
    accountingActAs($ctx, $ctx['owner']);
    $this->get("/fleet/purchases/{$purchase->id}/print")->assertOk();

    $register = app(FleetAssetReportService::class)->build($ctx['owner'], $ctx['company'], $ctx['branch'], 'purchase_register', [], 25);
    $gst = app(FleetAssetReportService::class)->build($ctx['owner'], $ctx['company'], $ctx['branch'], 'gst_purchases', [], 25);
    expect($register['rows']->total())->toBe(1)
        ->and($gst['rows']->first()['purchase_number'])->toBe($purchase->purchase_number);

    $voucher = AccountingVoucher::query()->findOrFail(
        AccountingPostingLink::query()
            ->where('source_id', $purchase->id)
            ->where('posting_purpose', 'inventory_purchase_received')
            ->value('accounting_voucher_id'),
    );
    expect((string) $voucher->total_debit)->toBe((string) $purchase->total_amount);

    $trialBalance = app(AccountingWorkspaceService::class)->trialBalance(
        $ctx['company'],
        $ctx['today'],
        $ctx['today'],
        $ctx['branch'],
    );
    $periodDebit = '0.00';
    $periodCredit = '0.00';
    foreach ($trialBalance as $row) {
        $periodDebit = bcadd($periodDebit, $row['period_debit'], 2);
        $periodCredit = bcadd($periodCredit, $row['period_credit'], 2);
    }
    expect($periodDebit)->toBe($periodCredit)
        ->and(bccomp($periodDebit, '0.00', 2))->toBe(1);

    $other = tripWorkspace([SubscriptionModule::OwnFleet->value], ['spare_parts_store']);
    accountingActAs($other, $other['owner']);
    $this->get("/fleet/purchases/{$purchase->id}")->assertNotFound();
});

test('composition buyer capitalizes GST and cash refund returns settle supplier outstanding', function (): void {
    $ctx = assetPurchaseWorkspace(['spare_parts_store', 'accounting']);
    $ctx['company']->forceFill(['gst_registration_type' => GstRegistrationType::Composition])->save();
    $account = BankCashAccount::factory()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'account_kind' => 'bank',
    ]);

    $purchase = app(InventoryPurchaseService::class)->createPurchase($ctx['owner'], $ctx['company'], $ctx['branch'], [
        'store_id' => $ctx['store']->id,
        'supplier_party_id' => $ctx['vendor']->id,
        'receipt_date' => $ctx['today'],
        'gst_type' => 'intra_state',
        'payment_status' => 'paid',
        'bank_cash_account_id' => $account->id,
        'items' => [[
            'spare_part_id' => $ctx['sparePart']->id,
            'quantity' => '2',
            'unit_rate' => '100.00',
            'gst_rate_percent' => '18',
        ]],
    ]);

    $inventoryLedgerId = GlLedger::query()->where('company_id', $ctx['company']->id)->where('name', 'Spare Parts Inventory')->value('id');
    $purchaseVoucherId = AccountingPostingLink::query()
        ->where('source_id', $purchase->id)
        ->where('posting_purpose', 'inventory_purchase_received')
        ->value('accounting_voucher_id');

    expect($purchase->itc_eligible)->toBeFalse()
        ->and((string) $purchase->gst_amount)->toBe('36.00')
        ->and((string) AccountingVoucherLine::query()->where('accounting_voucher_id', $purchaseVoucherId)->where('gl_ledger_id', $inventoryLedgerId)->value('debit_amount'))->toBe('236.00');

    $return = app(InventoryPurchaseService::class)->createPurchaseReturn($ctx['owner'], $ctx['company'], $ctx['branch'], $purchase->fresh(), [
        'return_date' => $ctx['today'],
        'settlement_type' => 'bank_refund',
        'bank_cash_account_id' => $account->id,
        'reason' => 'Damaged spare returned for refund',
        'items' => [['inventory_purchase_item_id' => $purchase->items->first()->id, 'quantity' => '1']],
    ]);

    expect((string) $return->total_amount)->toBe('118.00')
        ->and(app(InventoryPurchaseService::class)->remainingPayableForPurchase($purchase->fresh()))->toBe('0.00')
        ->and(AccountingPostingLink::query()->where('source_id', $return->id)->where('posting_purpose', 'inventory_purchase_return')->where('status', 'posted')->exists())->toBeTrue()
        ->and(AccountingPostingLink::query()->where('source_id', $return->id)->where('posting_purpose', 'inventory_purchase_return_refund')->where('status', 'posted')->exists())->toBeTrue();
});

test('accounting catch-up posts inventory purchases created before the add-on and bank book includes the payment ledger', function (): void {
    $ctx = assetPurchaseWorkspace(['spare_parts_store']);
    $account = BankCashAccount::factory()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'account_kind' => 'bank',
    ]);
    $purchase = app(InventoryPurchaseService::class)->createPurchase($ctx['owner'], $ctx['company'], $ctx['branch'], [
        'store_id' => $ctx['store']->id,
        'supplier_party_id' => $ctx['vendor']->id,
        'receipt_date' => $ctx['today'],
        'gst_type' => 'intra_state',
        'payment_status' => 'paid',
        'bank_cash_account_id' => $account->id,
        'items' => [[
            'spare_part_id' => $ctx['sparePart']->id,
            'quantity' => '2',
            'unit_rate' => '100.00',
            'gst_rate_percent' => '18',
        ]],
    ]);

    expect(AccountingPostingLink::query()->where('source_id', $purchase->id)->exists())->toBeFalse();

    $subscription = CompanySubscription::query()->where('company_id', $ctx['company']->id)->where('status', 'active')->firstOrFail();
    $catalogue = SubscriptionCatalogueVersion::query()->where('code', 'v2026-initial')->firstOrFail();
    $accountingAddon = SubscriptionAddon::query()->where('catalogue_version_id', $catalogue->id)->where('code', 'accounting')->firstOrFail();
    CompanySubscriptionItem::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'company_subscription_id' => $subscription->id,
        'item_type' => 'addon',
        'addon_id' => $accountingAddon->id,
        'code' => 'accounting',
        'name' => $accountingAddon->name,
        'annual_price_snapshot' => $accountingAddon->annual_price,
        'quantity' => 1,
    ]);
    CompanyCapabilityResolver::invalidate($ctx['company']);

    $lifecycle = app(AccountingActivationLifecycleService::class);
    $lifecycle->activateCutover($ctx['company']->fresh(), $ctx['owner'], null, $ctx['branch'], $ctx['today']);
    $preview = $lifecycle->catchUpPreview($ctx['company']->fresh(), $ctx['today'], $ctx['today']);
    $catchUp = $lifecycle->runCatchUp($ctx['company']->fresh(), $ctx['owner'], $ctx['today'], $ctx['today']);

    expect($preview['breakdown']['inventory_purchases'])->toBe(1)
        ->and($catchUp['posted_count'])->toBeGreaterThanOrEqual(2)
        ->and(AccountingPostingLink::query()->where('source_id', $purchase->id)->where('posting_purpose', 'inventory_purchase_received')->where('status', 'posted')->exists())->toBeTrue()
        ->and($lifecycle->runCatchUp($ctx['company']->fresh(), $ctx['owner'], $ctx['today'], $ctx['today'])['posted_count'])->toBe(0);

    $due = app(InventoryPurchaseService::class)->createPurchase($ctx['owner'], $ctx['company']->fresh(), $ctx['branch'], [
        'store_id' => $ctx['store']->id,
        'supplier_party_id' => $ctx['vendor']->id,
        'receipt_date' => $ctx['today'],
        'gst_type' => 'intra_state',
        'items' => [[
            'spare_part_id' => $ctx['sparePart']->id,
            'quantity' => '1',
            'unit_rate' => '100.00',
            'gst_rate_percent' => '18',
        ]],
    ]);
    $recon = app(AccountingReconciliationService::class)->reconcile($ctx['company']->fresh());
    $vendor = collect($recon['balances'])->firstWhere('key', 'vendor_payables');

    expect($due->payment_status->value)->toBe('credit')
        ->and($vendor['operational_amount'])->toBe('118.00')
        ->and($vendor['reconciled'])->toBeTrue();

    accountingActAs($ctx, $ctx['owner']);
    $this->get('/accounting/reports/bank-book')->assertOk()->assertInertia(
        fn ($page) => $page->component('accounting/reports/cash-bank-book')
            ->where('ledgerName', 'All Bank Accounts')
            ->has('rows'),
    );
});

test('opening stock and standalone tyre receipts keep inventory valuation aligned with the general ledger', function (): void {
    $ctx = assetPurchaseWorkspace(['spare_parts_store', 'tyre', 'accounting']);

    app(StockLedgerService::class)->recordOpeningStock(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
        $ctx['store'],
        $ctx['sparePart'],
        '10',
        '100.00',
        $ctx['today'],
        'OPEN-INV-01',
    );

    app(TyreService::class)->registerTyre($ctx['owner'], $ctx['company'], $ctx['branch'], [
        'serial_number' => 'MRF-OPEN-9001',
        'spare_part_id' => $ctx['tyrePart']->id,
        'store_id' => $ctx['store']->id,
        'record_store_receipt' => true,
        'brand' => 'MRF',
        'size' => '10.00R20',
        'purchase_date' => $ctx['today'],
        'purchase_cost' => '2000.00',
        'supplier_party_id' => $ctx['vendor']->id,
    ]);

    $purchase = app(InventoryPurchaseService::class)->createPurchase($ctx['owner'], $ctx['company'], $ctx['branch'], [
        'store_id' => $ctx['store']->id,
        'supplier_party_id' => $ctx['vendor']->id,
        'receipt_date' => $ctx['today'],
        'gst_type' => 'intra_state',
        'items' => [[
            'spare_part_id' => $ctx['sparePart']->id,
            'quantity' => '2',
            'unit_rate' => '100.00',
            'gst_rate_percent' => '18',
        ]],
    ]);

    $stockValue = number_format((float) StoreStockBalance::query()->where('company_id', $ctx['company']->id)->sum('total_value'), 2, '.', '');
    $inventoryLedgerId = GlLedger::query()->where('company_id', $ctx['company']->id)->where('name', 'Spare Parts Inventory')->value('id');
    $inventoryGl = number_format((float) AccountingVoucherLine::query()
        ->where('gl_ledger_id', $inventoryLedgerId)
        ->whereHas('voucher', fn ($query) => $query->where('company_id', $ctx['company']->id)->where('status', 'posted'))
        ->selectRaw('coalesce(sum(debit_amount),0) - coalesce(sum(credit_amount),0) as balance')
        ->value('balance'), 2, '.', '');
    $recon = collect(app(AccountingReconciliationService::class)->reconcile($ctx['company']->fresh())['balances'])->firstWhere('key', 'spare_parts_inventory');
    $purchaseReceiptIds = StockMovement::query()
        ->where('company_id', $ctx['company']->id)
        ->where('source_type', InventoryPurchase::class)
        ->pluck('id');

    expect($purchase->status)->toBe('received')
        ->and($stockValue)->toBe('3200.00')
        ->and($inventoryGl)->toBe('3200.00')
        ->and($recon['operational_amount'])->toBe('3200.00')
        ->and($recon['reconciled'])->toBeTrue()
        ->and(AccountingPostingLink::query()->where('company_id', $ctx['company']->id)->where('posting_purpose', 'opening_stock')->where('status', 'posted')->count())->toBe(1)
        ->and(AccountingPostingLink::query()->where('company_id', $ctx['company']->id)->where('posting_purpose', 'serialized_store_receipt')->where('status', 'posted')->count())->toBe(1)
        ->and(AccountingPostingLink::query()->whereIn('source_id', $purchaseReceiptIds)->where('posting_purpose', 'serialized_store_receipt')->exists())->toBeFalse();
});
