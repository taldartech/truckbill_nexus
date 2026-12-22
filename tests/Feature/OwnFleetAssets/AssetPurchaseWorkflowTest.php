<?php

use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\TyreLayout\TyreLayoutService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Enums\TyreStatus;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\InventoryPurchaseService;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\OwnFleetAssets\Reporting\FleetAssetReportService;
use App\Domains\OwnFleetAssets\Tyres\TyreService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\BankCashAccount;
use App\Models\Battery;
use App\Models\Company;
use App\Models\InventoryPurchase;
use App\Models\StoreStockBalance;
use App\Models\Tyre;
use App\Models\Vehicle;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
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

    app(InventoryPurchaseService::class)->cancelPurchase($ctx['owner'], $ctx['company'], $ctx['branch'], $purchase, 'Wrong supplier selected');

    expect($purchase->fresh()->status)->toBe('cancelled')
        ->and(Tyre::withTrashed()->where('serial_normalized', 'TYR-CAN-1')->first()?->trashed())->toBeTrue()
        ->and((string) StoreStockBalance::query()->where('store_id', $ctx['store']->id)->where('spare_part_id', $ctx['tyrePart']->id)->value('physical_qty'))->toBe('0.000')
        ->and(AccountingPostingLink::query()->where('source_id', $purchase->id)->where('posting_purpose', 'inventory_purchase_received')->where('status', 'posted')->count())->toBe(0);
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
