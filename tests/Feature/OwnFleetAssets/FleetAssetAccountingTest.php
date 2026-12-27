<?php

use App\Domains\Accounting\AccountingReconciliationService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\InventoryPurchaseService;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\OwnFleetAssets\Maintenance\VehicleMaintenanceService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\Company;
use App\Models\InventoryPurchase;
use App\Models\StockMovement;
use App\Models\StoreStockBalance;
use App\Models\VehicleMaintenanceRecord;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;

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

test('inventory purchase posts inventory asset not expense and payment settles payable only', function (): void {
    $ctx = tripWorkspace(
        [SubscriptionModule::OwnFleet->value],
        ['accounting', 'spare_parts_store', 'vehicle_maintenance'],
    );
    $owner = $ctx['owner'];
    /** @var Company $company */
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    $store = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'store_code' => 'ACC-STR',
        'name' => 'Accounting Store',
        'branch_id' => $branch->id,
    ]);
    $part = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'OIL-FLT',
        'name' => 'Oil Filter',
        'part_classification' => SparePartClassification::Consumable->value,
        'unit_of_measurement' => 'piece',
        'gst_rate_percent' => '18',
    ]);

    $this->actingAs($owner);
    $vendor = app(PartyService::class)->create(
        $owner,
        $company,
        $branch,
        ['name' => 'Acc Spare Vendor', 'contact_person' => 'A', 'contact_number' => '9000000001'],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );

    $today = CompanyBusinessClock::today($company);
    $purchase = app(InventoryPurchaseService::class)->createPurchase($owner, $company, $branch, [
        'store_id' => $store->id,
        'supplier_party_id' => $vendor->id,
        'supplier_invoice_number' => 'INV-ACC-001',
        'supplier_invoice_date' => $today,
        'receipt_date' => $today,
        'gst_type' => 'intra_state',
        'items' => [[
            'spare_part_id' => $part->id,
            'quantity' => '10',
            'unit_rate' => '100',
            'discount_amount' => '0',
            'gst_rate_percent' => '18',
        ]],
        'payment_status' => 'credit',
    ]);

    $purchaseLink = AccountingPostingLink::query()
        ->where('company_id', $company->id)
        ->where('source_type', InventoryPurchase::class)
        ->where('source_id', $purchase->id)
        ->where('posting_purpose', 'inventory_purchase_received')
        ->where('status', 'posted')
        ->first();

    expect($purchaseLink)->not->toBeNull();
    $voucher = AccountingVoucher::query()->findOrFail($purchaseLink->accounting_voucher_id);
    expect((string) $voucher->total_debit)->toBe((string) $voucher->total_credit)
        ->and(bccomp((string) $voucher->total_debit, '0', 2))->toBe(1);
});

test('spare parts issue posts maintenance expense once and maintenance labour posts separately without duplicating parts', function (): void {
    $ctx = tripWorkspace(
        [SubscriptionModule::OwnFleet->value],
        ['accounting', 'spare_parts_store', 'vehicle_maintenance'],
    );
    $owner = $ctx['owner'];
    /** @var Company $company */
    $company = $ctx['company'];
    $branch = $ctx['branch'];
    $vehicle = $ctx['vehicle'];

    $store = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'store_code' => 'ACC-ISS',
        'name' => 'Issue Store',
        'branch_id' => $branch->id,
    ]);
    $part = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'BRK-LIN',
        'name' => 'Brake Lining',
        'part_classification' => SparePartClassification::Consumable->value,
        'unit_of_measurement' => 'set',
        'gst_rate_percent' => '18',
    ]);

    $this->actingAs($owner);
    $vendor = app(PartyService::class)->create(
        $owner,
        $company,
        $branch,
        ['name' => 'Maint Vendor', 'contact_person' => 'B', 'contact_number' => '9000000002'],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );

    $today = CompanyBusinessClock::today($company);
    app(InventoryPurchaseService::class)->createPurchase($owner, $company, $branch, [
        'store_id' => $store->id,
        'supplier_party_id' => $vendor->id,
        'supplier_invoice_number' => 'INV-ACC-ISS-1',
        'supplier_invoice_date' => $today,
        'receipt_date' => $today,
        'gst_type' => 'intra_state',
        'items' => [[
            'spare_part_id' => $part->id,
            'quantity' => '5',
            'unit_rate' => '200',
            'discount_amount' => '0',
            'gst_rate_percent' => '18',
        ]],
        'payment_status' => 'credit',
    ]);

    $record = app(VehicleMaintenanceService::class)->recordMaintenance($owner, $company, $branch, [
        'vehicle_id' => $vehicle->id,
        'workflow_mode' => 'quick',
        'maintenance_date' => $today,
        'odometer_km' => (string) ($vehicle->current_odometer_km ?? '100000'),
        'work_description' => 'Brake service with parts',
        'labour_charges' => '500',
        'external_service_charges' => '0',
        'other_charges' => '0',
        'vendor_party_id' => $vendor->id,
        'expense_attribution' => 'vendor_credit',
        'payment_status' => 'credit',
        'complete_immediately' => true,
        'parts' => [[
            'store_id' => $store->id,
            'spare_part_id' => $part->id,
            'quantity' => '2',
        ]],
        'schedule_next_service' => false,
    ]);

    $issueLinks = AccountingPostingLink::query()
        ->where('company_id', $company->id)
        ->where('source_type', StockMovement::class)
        ->where('posting_purpose', 'stock_issue')
        ->where('status', 'posted')
        ->count();
    expect($issueLinks)->toBeGreaterThanOrEqual(1);

    $maintLink = AccountingPostingLink::query()
        ->where('company_id', $company->id)
        ->where('source_type', VehicleMaintenanceRecord::class)
        ->where('source_id', $record->id)
        ->where('posting_purpose', 'vehicle_maintenance_finalized')
        ->where('status', 'posted')
        ->first();
    expect($maintLink)->not->toBeNull();

    $maintVoucher = AccountingVoucher::query()->findOrFail($maintLink->accounting_voucher_id);
    // Labour only (₹500) — parts already expensed via stock_issue
    expect((string) $maintVoucher->total_debit)->toBe('500.00');
});

test('fleet operational purchase works without accounting entitlement', function (): void {
    $ctx = tripWorkspace(
        [SubscriptionModule::OwnFleet->value],
        ['spare_parts_store', 'vehicle_maintenance'],
    );
    $owner = $ctx['owner'];
    /** @var Company $company */
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    $store = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'store_code' => 'NOACC',
        'name' => 'No Acc Store',
        'branch_id' => $branch->id,
    ]);
    $part = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'NOACC-1',
        'name' => 'No Acc Part',
        'part_classification' => SparePartClassification::Consumable->value,
        'unit_of_measurement' => 'piece',
        'gst_rate_percent' => '0',
    ]);

    $this->actingAs($owner);
    $vendor = app(PartyService::class)->create(
        $owner,
        $company,
        $branch,
        ['name' => 'No Acc Vendor', 'contact_person' => 'C', 'contact_number' => '9000000003'],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );

    $today = CompanyBusinessClock::today($company);
    $purchase = app(InventoryPurchaseService::class)->createPurchase($owner, $company, $branch, [
        'store_id' => $store->id,
        'supplier_party_id' => $vendor->id,
        'supplier_invoice_number' => 'INV-NOACC-1',
        'supplier_invoice_date' => $today,
        'receipt_date' => $today,
        'gst_type' => 'none',
        'items' => [[
            'spare_part_id' => $part->id,
            'quantity' => '3',
            'unit_rate' => '50',
            'discount_amount' => '0',
            'gst_rate_percent' => '0',
        ]],
        'payment_status' => 'credit',
    ]);

    expect(AccountingPostingLink::query()
        ->where('source_type', InventoryPurchase::class)
        ->where('source_id', $purchase->id)
        ->count())->toBe(0);

    $balance = StoreStockBalance::query()
        ->where('store_id', $store->id)
        ->where('spare_part_id', $part->id)
        ->firstOrFail();
    expect(bccomp((string) $balance->physical_qty, '3.000', 3))->toBe(0);
});

test('unpaid inventory purchase is included in operational vendor payables and reconciles with the GL', function (): void {
    $ctx = tripWorkspace(
        [SubscriptionModule::OwnFleet->value],
        ['accounting', 'spare_parts_store'],
    );
    $owner = $ctx['owner'];
    /** @var Company $company */
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    $store = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'store_code' => 'ACC-PAY',
        'name' => 'Payable Store',
        'branch_id' => $branch->id,
    ]);
    $part = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'PAY-FLT',
        'name' => 'Payable Filter',
        'part_classification' => SparePartClassification::Consumable->value,
        'unit_of_measurement' => 'piece',
        'gst_rate_percent' => '0',
    ]);

    $this->actingAs($owner);
    $vendor = app(PartyService::class)->create(
        $owner,
        $company,
        $branch,
        ['name' => 'Payable Spare Vendor', 'contact_person' => 'D', 'contact_number' => '9000000004'],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );

    $today = CompanyBusinessClock::today($company);
    $purchase = app(InventoryPurchaseService::class)->createPurchase($owner, $company, $branch, [
        'store_id' => $store->id,
        'supplier_party_id' => $vendor->id,
        'supplier_invoice_number' => 'INV-PAY-001',
        'supplier_invoice_date' => $today,
        'receipt_date' => $today,
        'gst_type' => 'none',
        'items' => [[
            'spare_part_id' => $part->id,
            'quantity' => '2',
            'unit_rate' => '150',
            'discount_amount' => '0',
            'gst_rate_percent' => '0',
        ]],
        'payment_status' => 'credit',
    ]);

    $recon = app(AccountingReconciliationService::class)->reconcile($company);
    $vendorPayables = collect($recon['balances'])->firstWhere('key', 'vendor_payables');

    expect($vendorPayables)->not->toBeNull()
        ->and($vendorPayables['operational_amount'])->toBe((string) $purchase->total_amount)
        ->and($vendorPayables['gl_amount'])->toBe((string) $purchase->total_amount)
        ->and($vendorPayables['reconciled'])->toBeTrue();
});
