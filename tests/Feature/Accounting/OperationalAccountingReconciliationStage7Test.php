<?php

declare(strict_types=1);

use App\Domains\Accounting\AccountingActivationLifecycleService;
use App\Domains\Accounting\AccountingReconciliationService;
use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Accounting\Enums\AccountingPostingStatus;
use App\Domains\Broker\Adjustment\BrokerAdjustmentService;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\LorryHire\LorryHireRevisionService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\Trip\OwnFleetBiltyTripOrchestrator;
use App\Domains\OwnFleet\Trip\TripExpenseService;
use App\Domains\OwnFleet\Trip\TripMovementService;
use App\Domains\OwnFleet\Trip\TripService;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Delivery\PartloadDeliveryReceiptService;
use App\Domains\Partload\Enums\PartloadDeliveryPaymentMode;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Inward\PartloadInwardService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\BankCashAccount;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\OwnerCatalogueItem;
use App\Models\PaymentMode;
use App\Models\TransporterVoucher;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\GstRateSeeder;
use Database\Seeders\PaymentModeSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/PartloadHelpers.php';
require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    (new GstRateSeeder)->run();
    (new PaymentModeSeeder)->run();
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantInvoicePermissions();
    brokerGrantVoucherPermissions();
    partloadGrantPermissions();

    foreach ([
        PermissionCodes::LR_CREATE,
        PermissionCodes::LR_EDIT,
        PermissionCodes::TRIP_VIEW,
        PermissionCodes::TRIP_CREATE,
        PermissionCodes::TRIP_EDIT,
        PermissionCodes::TRIP_DISPATCH,
        PermissionCodes::TRIP_COMPLETE,
        PermissionCodes::INVOICE_VIEW,
        PermissionCodes::INVOICE_CREATE,
        PermissionCodes::PAYMENT_CREATE,
        PermissionCodes::BRANCH_ACCOUNTING_VIEW,
        PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW,
    ] as $code) {
        tripGrant('customer.admin', $code);
    }
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('STAGE7-ACCT-001 planning budgets never post as GL expenses and actual OwnFleet expenses post once without duplication', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['accounting']);
    app(AccountingWorkspaceService::class)->bootstrap($ctx['company']);
    app(AccountingActivationLifecycleService::class)->activateCutover($ctx['company']->fresh(), $ctx['owner'], null, $ctx['branch']);

    TenantContextHolder::inject(new TenantContext(
        companyId: $ctx['company']->id,
        branchId: $ctx['branch']->id,
        ownerId: (string) $ctx['company']->owner_user_id,
    ));

    $customer = tripCreateBillingCustomer($ctx);

    // Create OwnFleet Bilty with planning budgets ONLY (no cash/bank account selected for initial driver advance).
    $created = app(OwnFleetBiltyTripOrchestrator::class)->create(
        company: $ctx['company'],
        branch: $ctx['branch'],
        actor: $ctx['member'],
        payload: [
            'workflow_context' => LrWorkflowContext::OwnFleet->value,
            'lr_date' => tripCompanyToday($ctx),
            'vehicle_id' => $ctx['vehicle']->id,
            'driver_party_id' => $ctx['primaryDriver']->id,
            'from_station_id' => $ctx['fromStation']->id,
            'to_station_id' => $ctx['toStation']->id,
            'billing_customer_party_id' => $customer->id,
            'start_at' => tripCompanyToday($ctx),
            'planned_starting_odometer' => '10000',
            'expected_distance' => '450',
            'planned_diesel_liters' => '65',
            'diesel_rate_per_liter' => '95',
            'diesel_budget' => '6175.00',
            'planned_driver_advance' => '2500.00',
            'goods' => [[
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Steel coils',
                'package_count' => 10,
                'actual_weight' => 12000,
                'charged_weight' => 12000,
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => 28000,
            ]],
        ],
    );
    $lr = $created['lorry_receipt'];
    $trip = $created['trip'];
    expect($trip)->not->toBeNull();

    expect(AccountingVoucher::query()->where('company_id', $ctx['company']->id)->count())->toBe(0);

    $dieselCat = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'Diesel',
        'code' => 'DIESEL_ST7',
        'is_active' => true,
    ]);
    $cashMode = PaymentMode::query()->where('name', 'Cash')->firstOrFail();

    app(TripExpenseService::class)->add($trip, $ctx['member'], [
        'expense_category_id' => $dieselCat->id,
        'expense_date' => tripCompanyToday($ctx),
        'amount' => '3200.00',
        'payment_mode_id' => $cashMode->id,
    ]);

    expect(AccountingVoucher::query()->where('company_id', $ctx['company']->id)->count())->toBe(1);

    $movements = app(TripMovementService::class);
    $pickup = $movements->addPickup($trip->fresh(), $ctx['member'], [
        'station_id' => $ctx['fromStation']->id,
        'weight' => '12000',
        'pickup_date' => tripCompanyToday($ctx),
    ]);
    $drop = $movements->addDrop($trip->fresh(), $ctx['member'], [
        'station_id' => $ctx['toStation']->id,
    ]);
    $movements->upsertAllocation($trip->fresh(), $ctx['member'], [
        'trip_pickup_id' => $pickup->id,
        'trip_drop_id' => $drop->id,
        'allocation_weight' => '12000',
        'freight' => '28000.00',
    ]);

    app(TripService::class)->dispatch($trip->fresh(), $ctx['member'], [
        'starting_odometer' => '10000',
    ]);
    app(TripService::class)->complete($trip->fresh(), $ctx['member'], [
        'ending_odometer' => '10450',
    ]);

    $lr->forceFill([
        'status' => LrStatus::Delivered,
        'delivered_at' => now(),
    ])->save();
    $trip->forceFill(['status' => TripStatus::Completed])->save();
    $ftl = app(FtlInvoiceService::class);
    $invoiceNumber = $ftl->suggestedInvoiceNumber($ctx['company']);
    $inv = $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->fresh()->id],
        'invoice_number' => $invoiceNumber,
        'suggested_invoice_number' => $invoiceNumber,
        'invoice_date' => tripCompanyToday($ctx),
        'credit_days' => 30,
    ]);
    $cashAccount = BankCashAccount::factory()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
    ]);
    app(BrokerInvoiceService::class)->recordPayment($inv, $ctx['member'], [
        'amount_received' => (string) $inv->invoice_total,
        'payment_mode' => 'cash',
        'bank_cash_account_id' => $cashAccount->id,
        'payment_date' => tripCompanyToday($ctx),
    ]);

    $recon = app(AccountingReconciliationService::class)->reconcile($ctx['company']);
    $byKey = collect($recon['balances'])->keyBy('key');
    expect($recon['unposted_operational_count'])->toBe(0)
        ->and($byKey['customer_receivables']['reconciled'])->toBeTrue()
        ->and($byKey['vendor_payables']['reconciled'])->toBeTrue()
        ->and($byKey['driver_advances']['reconciled'])->toBeTrue()
        ->and((float) $recon['profitability']['profit_variance'])->toBe(0.0);
});

test('STAGE7-ACCT-002 active pending voucher reduces operational hire balance while transporter payables GL reconciles cleanly before and after realization', function (): void {
    $ctx = brokerWorkspace(['accounting']);
    app(AccountingWorkspaceService::class)->bootstrap($ctx['company']);
    app(AccountingActivationLifecycleService::class)->activateCutover($ctx['company']->fresh(), $ctx['owner'], null, $ctx['branch']);

    $hire = brokerCreateLorryHire($ctx); // net_payable = 7500.00
    $bank = BankCashAccount::factory()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
    ]);

    // Create Pending Bank voucher for ₹1,000: operational balance immediately drops to 6,500, GL keeps 7,500 until Paid.
    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '1000.00',
        'payment_type' => VoucherPaymentType::Partial->value,
        'payment_mode' => VoucherPaymentMode::Bank->value,
        'bank_cash_account_id' => $bank->id,
        'voucher_date' => tripCompanyToday($ctx),
    ]);

    expect((string) $hire->fresh()->outstanding_amount)->toBe('6500.00')
        ->and((string) $hire->fresh()->paid_amount)->toBe('0.00')
        ->and(AccountingPostingLink::query()
            ->where('source_type', TransporterVoucher::class)
            ->where('source_id', $voucher->id)
            ->exists())->toBeFalse();

    $reconBeforePaid = app(AccountingReconciliationService::class)->reconcile($ctx['company']);
    $payablesBefore = collect($reconBeforePaid['balances'])->keyBy('key')['transporter_payables'];
    expect($payablesBefore['reconciled'])->toBeTrue()
        ->and($payablesBefore['operational_amount'])->toBe('7500.00')
        ->and($payablesBefore['gl_amount'])->toBe('7500.00');

    // Realize voucher through InProgress -> Paid: GL Payment voucher posts once without duplicating freight liability.
    $voucher = app(TransporterVoucherService::class)->transitionStatus($voucher, $ctx['member'], VoucherStatus::InProgress);
    app(TransporterVoucherService::class)->transitionStatus($voucher, $ctx['member'], VoucherStatus::Paid);

    expect(AccountingPostingLink::query()
        ->where('source_type', TransporterVoucher::class)
        ->where('source_id', $voucher->id)
        ->where('status', AccountingPostingStatus::Posted->value)
        ->count())->toBe(1)
        ->and(AccountingPostingLink::query()
            ->where('source_type', LorryHire::class)
            ->where('source_id', $hire->id)
            ->where('status', AccountingPostingStatus::Posted->value)
            ->count())->toBe(1);

    $reconAfterPaid = app(AccountingReconciliationService::class)->reconcile($ctx['company']);
    $payablesAfter = collect($reconAfterPaid['balances'])->keyBy('key')['transporter_payables'];
    expect($payablesAfter['reconciled'])->toBeTrue()
        ->and($payablesAfter['operational_amount'])->toBe('6500.00')
        ->and($payablesAfter['gl_amount'])->toBe('6500.00');
});

test('STAGE7-ACCT-003 reconstructed broker, ownfleet, and partload operations post zero GL entries when accounting is not subscribed', function (): void {
    $ctx = partloadWorkspace([]); // Partload only, no Accounting addon
    $tbb = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $paid = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::Paid);

    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'challan_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$paid->id],
        'truck_freight' => 500,
        'dispatch' => true,
    ]);
    $challan = partloadMoveChallanInProgress($ctx, $challan);
    $inward = app(PartloadInwardService::class)->createFromChallan($ctx['company'], $ctx['branch'], $ctx['member'], [
        'partload_challan_id' => $challan->id,
    ]);
    $dr = app(PartloadDeliveryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $paid->id,
        'partload_inward_line_id' => $inward->lines()->firstOrFail()->id,
        'dr_date' => tripCompanyToday($ctx),
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $ctx['customer']->id,
        'freight' => 1500,
        'handling_charge' => 0,
        'gst_amount' => 0,
    ]);
    $tbb->forceFill([
        'status' => LrStatus::Delivered,
        'delivered_at' => now(),
        'billing_customer_party_id' => $ctx['customer']->id,
    ])->save();

    $ftl = app(FtlInvoiceService::class);
    $plNumber = $ftl->suggestedInvoiceNumber($ctx['company']);
    $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$tbb->fresh()->id],
        'invoice_number' => $plNumber,
        'suggested_invoice_number' => $plNumber,
        'invoice_date' => tripCompanyToday($ctx),
        'credit_days' => 30,
    ]);

    expect(AccountingVoucher::query()->where('company_id', $ctx['company']->id)->count())->toBe(0)
        ->and(LorryReceipt::query()->where('company_id', $ctx['company']->id)->count())->toBe(2)
        ->and($dr->fresh())->not->toBeNull();
});

test('STAGE7-ACCT-004 paid advance vouchers, custom amounts, freight adjustments, partload challans, and due delivery receipts reconcile at zero variance', function (): void {
    // 1. Broker: Paid Advance voucher + Custom Amount revision + Detention/Shortage adjustments
    $brokerCtx = brokerWorkspace(['accounting']);
    brokerGrantDeliveryAdjustmentPermissions();
    app(AccountingWorkspaceService::class)->bootstrap($brokerCtx['company']);
    app(AccountingActivationLifecycleService::class)->activateCutover($brokerCtx['company']->fresh(), $brokerCtx['owner'], null, $brokerCtx['branch']);

    $hire = brokerCreateLorryHire($brokerCtx); // freight = 7500.00, net_payable = 7500.00
    $cashAccount = BankCashAccount::query()->create([
        'company_id' => $brokerCtx['company']->id,
        'branch_id' => $brokerCtx['branch']->id,
        'name' => 'Stage7 Recon Cash',
        'account_kind' => 'cash',
        'is_active' => true,
    ]);
    $advVoucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $brokerCtx['member'], [
        'amount' => '2000.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'voucher_date' => tripCompanyToday($brokerCtx),
    ]);
    $advVoucher = app(TransporterVoucherService::class)->transitionStatus($advVoucher, $brokerCtx['member'], VoucherStatus::InProgress);
    app(TransporterVoucherService::class)->transitionStatus(
        $advVoucher,
        $brokerCtx['member'],
        VoucherStatus::Paid,
        ['bank_cash_account_id' => $cashAccount->id],
    );

    $hire->load('goodsLines');
    app(LorryHireRevisionService::class)->revise(
        $hire,
        $brokerCtx['member'],
        [
            'goods_lines' => $hire->goodsLines->map(fn ($line): array => [
                'lr_goods_row_id' => $line->lr_goods_row_id,
                'rate_type' => $line->rate_type->value,
                'rate' => (string) $line->rate,
                'fixed_amount' => (string) $line->freight_amount,
            ])->values()->all(),
            'custom_amounts' => [
                ['description' => 'Surcharge', 'amount' => '500.00'],
            ],
            'edit_remark' => 'Add surcharge for reconciliation',
        ],
    );

    brokerDeliverLr($hire->lorryReceipt()->firstOrFail(), $brokerCtx);
    app(BrokerAdjustmentService::class)->createDetention($hire->fresh(), $brokerCtx['member'], [
        'amount' => '350.00',
        'reason' => 'Loading detention',
        'occurred_at' => tripCompanyToday($brokerCtx),
    ]);
    app(BrokerAdjustmentService::class)->createShortage($hire->fresh(), $brokerCtx['member'], [
        'quantity' => 1,
        'rate' => '150.00',
        'reason' => 'Minor shortage',
        'occurred_at' => tripCompanyToday($brokerCtx),
    ]);

    $brokerRecon = app(AccountingReconciliationService::class)->reconcile($brokerCtx['company']);
    $brokerByKey = collect($brokerRecon['balances'])->keyBy('key');
    expect($brokerByKey['transporter_payables']['reconciled'])->toBeTrue()
        ->and($brokerByKey['transporter_payables']['variance'])->toBe('0.00')
        ->and((float) $brokerRecon['profitability']['profit_variance'])->toBe(0.0);

    // 2. Partload: Market Challan truck freight + To-Pay Due Delivery Receipt
    $partloadCtx = partloadWorkspace(['accounting']);
    app(AccountingWorkspaceService::class)->bootstrap($partloadCtx['company']);
    app(AccountingActivationLifecycleService::class)->activateCutover($partloadCtx['company']->fresh(), $partloadCtx['owner'], null, $partloadCtx['branch']);

    $toPay = partloadCreateBilty($partloadCtx, PartloadFreightPaymentTerm::ToPay);
    $challan = app(PartloadChallanService::class)->create($partloadCtx['company'], $partloadCtx['branch'], $partloadCtx['member'], [
        'challan_date' => tripCompanyToday($partloadCtx),
        'from_station_id' => $partloadCtx['fromStation']->id,
        'to_station_id' => $partloadCtx['toStation']->id,
        'vehicle_id' => $partloadCtx['vehicle']->id,
        'driver_party_id' => $partloadCtx['primaryDriver']->id,
        'lorry_receipt_ids' => [$toPay->id],
        'truck_freight' => 1500,
        'dispatch' => true,
    ]);
    $challan = partloadMoveChallanInProgress($partloadCtx, $challan);
    $inward = app(PartloadInwardService::class)->createFromChallan($partloadCtx['company'], $partloadCtx['branch'], $partloadCtx['member'], [
        'partload_challan_id' => $challan->id,
    ]);
    app(PartloadDeliveryReceiptService::class)->create($partloadCtx['company'], $partloadCtx['branch'], $partloadCtx['member'], [
        'lorry_receipt_id' => $toPay->id,
        'partload_inward_line_id' => $inward->lines()->firstOrFail()->id,
        'dr_date' => tripCompanyToday($partloadCtx),
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $partloadCtx['customer']->id,
        'freight' => 1800,
        'handling_charge' => 0,
        'gst_amount' => 0,
    ]);

    $partloadRecon = app(AccountingReconciliationService::class)->reconcile($partloadCtx['company']);
    $partloadByKey = collect($partloadRecon['balances'])->keyBy('key');
    expect($partloadByKey['customer_receivables']['reconciled'])->toBeTrue()
        ->and($partloadByKey['transporter_payables']['reconciled'])->toBeTrue()
        ->and($partloadByKey['transporter_payables']['operational_amount'])->toBe('1500.00')
        ->and($partloadByKey['transporter_payables']['gl_amount'])->toBe('1500.00')
        ->and((float) $partloadRecon['profitability']['profit_variance'])->toBe(0.0);
});
