<?php

declare(strict_types=1);

/**
 * P10-FIN-002 — purchase return valuation difference, transfer value preservation, receipt dates, serialized stock.
 */

use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Enums\StockTransactionType;
use App\Domains\OwnFleetAssets\Enums\TyreStatus;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\InventoryPurchaseService;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\OwnFleetAssets\Inventory\StockLedgerService;
use App\Domains\OwnFleetAssets\Inventory\StockTransferService;
use App\Domains\OwnFleetAssets\Tyres\TyreService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Company;
use App\Models\StockMovement;
use App\Models\StoreStockBalance;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/AccountingHttpHelpers.php';
require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('purchase return captures valuation difference when original cost exceeds remaining weighted-average inventory value', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['spare_parts_store']);
    /** @var User $owner */
    $owner = $ctx['owner'];
    /** @var Company $company */
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    app(CompanyAccessService::class)->activateContext($owner, $company, $branch);

    $store = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'store_code' => 'VAL-RET',
        'name' => 'Valuation Return Store',
        'branch_id' => $branch->id,
    ]);
    $part = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'VAL-PART',
        'name' => 'Valuation Plate',
        'part_classification' => SparePartClassification::Consumable->value,
        'unit_of_measurement' => 'piece',
        'gst_rate_percent' => '0',
    ]);

    $vendor = app(PartyService::class)->create(
        $owner,
        $company,
        $branch,
        ['name' => 'Valuation Vendor', 'contact_person' => 'Vendor', 'contact_number' => '9000000001'],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );

    $today = CompanyBusinessClock::today($company);
    $ledger = app(StockLedgerService::class);
    $ledger->recordOpeningStock($owner, $company, $branch, $store, $part, '1', '100', $today, 'OPEN-LOW');

    $purchases = app(InventoryPurchaseService::class);
    $purchase = $purchases->createPurchase($owner, $company, $branch, [
        'store_id' => $store->id,
        'supplier_party_id' => $vendor->id,
        'supplier_invoice_number' => 'VI-VAL-1',
        'supplier_invoice_date' => $today,
        'gst_type' => 'none',
        'payment_status' => 'unpaid',
        'items' => [
            ['spare_part_id' => $part->id, 'quantity' => '1', 'unit_rate' => '1000.00', 'gst_rate_percent' => '0'],
        ],
    ]);

    $ledger->postOutbound(
        $owner,
        $company,
        $branch,
        $store,
        $part,
        StockTransactionType::DirectMaintenanceIssue,
        '1',
        $today,
        'maintenance',
        (string) Str::uuid(),
    );

    $lineItem = $purchase->items->firstOrFail();

    $retWithVariance = $purchases->createPurchaseReturn($owner, $company, $branch, $purchase, [
        'return_date' => $today,
        'settlement_type' => 'vendor_credit',
        'reason' => 'Return after WA erosion below original purchase rate',
        'items' => [['inventory_purchase_item_id' => $lineItem->id, 'quantity' => '1']],
    ]);

    expect((string) $retWithVariance->subtotal_amount)->toBe('1000.00')
        ->and((string) $retWithVariance->inventory_value_amount)->toBe('550.0000')
        ->and((string) $retWithVariance->valuation_difference_amount)->toBe('450.0000');
});

test('stock transfer receive preserves dispatched total value and rejects receipt before dispatch date', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['spare_parts_store']);
    /** @var User $owner */
    $owner = $ctx['owner'];
    /** @var Company $company */
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    app(CompanyAccessService::class)->activateContext($owner, $company, $branch);

    $storeA = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'store_code' => 'TV-S1',
        'name' => 'Transfer Value One',
        'branch_id' => $branch->id,
    ]);
    $storeB = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'store_code' => 'TV-S2',
        'name' => 'Transfer Value Two',
        'branch_id' => $branch->id,
    ]);
    $part = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'TV-PART',
        'name' => 'Transfer Value Part',
        'part_classification' => SparePartClassification::Consumable->value,
        'unit_of_measurement' => 'piece',
    ]);

    $ledger = app(StockLedgerService::class);
    $today = CompanyBusinessClock::today($company);
    $yesterday = CarbonImmutable::parse($today)->subDay()->toDateString();

    $ledger->recordOpeningStock($owner, $company, $branch, $storeA, $part, '3', '100', $today);

    $transfer = app(StockTransferService::class)->dispatch($owner, $company, $branch, [
        'source_store_id' => $storeA->id,
        'destination_store_id' => $storeB->id,
        'transfer_date' => $today,
        'items' => [['spare_part_id' => $part->id, 'quantity' => '3']],
    ]);

    $dispatchItem = $transfer->items->firstOrFail();
    $dispatchOut = StockMovement::query()->where('transaction_type', StockTransactionType::StoreTransferOut->value)->latest()->firstOrFail();

    expect((string) $dispatchItem->total_value_snapshot)->toBe((string) $dispatchOut->total_value);

    expect(fn () => app(StockTransferService::class)->receive(
        $owner,
        $company,
        $branch,
        $transfer,
        $yesterday,
    ))->toThrow(ValidationException::class);

    app(StockTransferService::class)->receive($owner, $company, $branch, $transfer, $today);

    $receiveIn = StockMovement::query()
        ->where('transaction_type', StockTransactionType::StoreTransferIn->value)
        ->where('store_id', $storeB->id)
        ->firstOrFail();

    expect((string) $receiveIn->total_value)->toBe((string) $dispatchOut->total_value);

    $balB = StoreStockBalance::query()
        ->where('store_id', $storeB->id)
        ->where('spare_part_id', $part->id)
        ->firstOrFail();

    expect((string) $balB->total_value)->toBe((string) $dispatchOut->total_value);
});

test('serialized tyre retread does not inflate store quantity when stock was not deducted on dispatch', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['tyre', 'spare_parts_store']);
    /** @var User $owner */
    $owner = $ctx['owner'];
    /** @var Company $company */
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    app(CompanyAccessService::class)->activateContext($owner, $company, $branch);

    $store = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'store_code' => 'TYR-RT',
        'name' => 'Tyre Retread Store',
        'branch_id' => $branch->id,
    ]);
    $part = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'TYR-SKU',
        'name' => 'Tyre SKU',
        'part_classification' => SparePartClassification::Tyre->value,
        'unit_of_measurement' => 'piece',
    ]);

    $vendor = app(PartyService::class)->create(
        $owner,
        $company,
        $branch,
        ['name' => 'Retread Vendor', 'contact_person' => 'Retread', 'contact_number' => '9000000002'],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );

    $tyreService = app(TyreService::class);
    $tyre = $tyreService->registerTyre($owner, $company, $branch, [
        'store_id' => $store->id,
        'spare_part_id' => $part->id,
        'record_store_receipt' => true,
        'serial_number' => 'RET-SERIAL-1',
        'brand' => 'MRF',
        'size' => '295/80R22.5',
        'purchase_date' => CompanyBusinessClock::today($company),
        'purchase_cost' => '12000.00',
        'supplier_party_id' => $vendor->id,
    ]);

    $bal = StoreStockBalance::query()
        ->where('store_id', $store->id)
        ->where('spare_part_id', $part->id)
        ->firstOrFail();
    expect((string) $bal->physical_qty)->toBe('1.000');

    $tyre->forceFill(['status' => TyreStatus::UnderRepair->value, 'store_id' => null])->save();

    $retread = $tyreService->sendForRetread($owner, $company, $branch, $tyre->fresh() ?? $tyre, [
        'vendor_party_id' => $vendor->id,
        'retread_type' => 'Hot retread',
    ]);

    expect($retread->store_stock_deducted_on_dispatch)->toBeFalse();

    $bal->refresh();
    expect((string) $bal->physical_qty)->toBe('1.000');

    $tyreService->receiveFromRetread($owner, $company, $branch, $retread, [
        'return_store_id' => $store->id,
        'retread_cost' => '2500.00',
    ]);

    $bal->refresh();
    expect((string) $bal->physical_qty)->toBe('1.000');
});
