<?php

use App\Domains\Accounting\AccountingPeriodService;
use App\Domains\Accounting\ChartOfAccountsBootstrapService;
use App\Domains\Accounting\Enums\AccountingPostingStatus;
use App\Domains\Accounting\Enums\AccountingVoucherType;
use App\Domains\Accounting\VoucherPostingService;
use App\Domains\Broker\Adjustment\BrokerAdjustmentService;
use App\Domains\Broker\Enums\BookBalanceEntryType;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\LinkedBilty\LinkedBiltyGroupService;
use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Broker\LorryHire\LorryHireRevisionService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Broker\Voucher\TransporterBookBalanceService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Partload\Delivery\PartloadDeliveryReceiptService;
use App\Domains\Partload\Enums\PartloadDeliveryPaymentMode;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Exceptions\PartloadConflictException;
use App\Domains\Rbac\PermissionCodes;
use App\Models\AccountingPostingLink;
use App\Models\GlLedger;
use App\Models\PartloadDeliveryReceipt;
use App\Models\TransporterBookBalanceEntry;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/PartloadHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    brokerGrantLorryHirePermissions();
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantVoucherPermissions();
    brokerGrantLinkedBiltyPermissions();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('linked bilty negative balance adjustment reverses cleanly when freight increases in later revision', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $market = brokerCreateTransporterAndMarketVehicle($ctx);

    $lrOne = brokerCreateBrokerLrOnVehicle($ctx, $market['vehicle'], [[
        'goods_type_id' => $ctx['goodsType']->id,
        'package_type_id' => $ctx['packageType']->id,
        'goods_description' => 'Coils A',
        'package_count' => 10,
        'actual_weight' => 10000,
        'charged_weight' => 10000,
        'freight_rate_type' => FreightRateType::FixedAmount->value,
        'freight_rate' => 9700,
    ]]);
    $lrTwo = brokerCreateBrokerLrOnVehicle($ctx, $market['vehicle'], [[
        'goods_type_id' => $ctx['goodsType']->id,
        'package_type_id' => $ctx['packageType']->id,
        'goods_description' => 'Coils B',
        'package_count' => 10,
        'actual_weight' => 10000,
        'charged_weight' => 10000,
        'freight_rate_type' => FreightRateType::FixedAmount->value,
        'freight_rate' => 9700,
    ]]);

    $hireOne = app(LorryHireService::class)->createFromLorryReceipt($lrOne, $ctx['member'], [
        'goods_lines' => [[
            'lr_goods_row_id' => $lrOne->goodsRows()->firstOrFail()->id,
            'rate_type' => FreightRateType::FixedAmount->value,
            'rate' => '9700',
            'is_fixed_amount' => true,
            'fixed_amount' => '9700',
        ]],
    ]);
    $hireTwo = app(LorryHireService::class)->createFromLorryReceipt($lrTwo, $ctx['member'], [
        'goods_lines' => [[
            'lr_goods_row_id' => $lrTwo->goodsRows()->firstOrFail()->id,
            'rate_type' => FreightRateType::FixedAmount->value,
            'rate' => '9700',
            'is_fixed_amount' => true,
            'fixed_amount' => '9700',
        ]],
    ]);

    $cashAccount = brokerCashAccount($ctx, 'Integrity Audit Cash');
    foreach ([$hireOne, $hireTwo] as $hire) {
        $v = app(TransporterVoucherService::class)->createForLorryHire($hire->fresh(), $ctx['member'], [
            'amount' => '9700.00',
            'payment_type' => VoucherPaymentType::Final->value,
            'payment_mode' => VoucherPaymentMode::Cash->value,
        ]);
        app(TransporterVoucherService::class)->transitionStatus($v, $ctx['member'], VoucherStatus::Paid, [
            'bank_cash_account_id' => $cashAccount->id,
        ]);
    }

    app(LinkedBiltyGroupService::class)->createGroup($ctx['member'], $ctx['company'], $ctx['branch'], [
        'vehicle_id' => $market['vehicle']->id,
        'lorry_receipt_ids' => [$lrOne->id, $lrTwo->id],
    ]);

    brokerDeliverLr($lrTwo, $ctx, 'MEMO-LNK-REV');
    app(BrokerAdjustmentService::class)->createShortage($hireTwo->fresh(), $ctx['member'], [
        'quantity' => '1',
        'rate' => '250',
        'amount' => '250',
    ]);

    $bookBalance = app(TransporterBookBalanceService::class);
    expect($bookBalance->availableBalance($ctx['company'], $ctx['branch'], $market['transporter']->id))->toBe('250.00');

    // Increase Hire Two freight by 400 (from 9700 to 10100) -> net payable = 9850, group net = +150 -> stale 250 excess must reverse.
    $hireTwo->refresh()->loadMissing('goodsLines');
    $lineTwo = $hireTwo->goodsLines->firstOrFail();
    app(LorryHireRevisionService::class)->revise($hireTwo, $ctx['member'], [
        'edit_remark' => 'Rate increased after unloading',
        'goods_lines' => [[
            'lr_goods_row_id' => $lineTwo->lr_goods_row_id,
            'rate_type' => FreightRateType::FixedAmount->value,
            'rate' => '10100',
            'is_fixed_amount' => true,
            'fixed_amount' => '10100',
        ]],
    ]);

    $sumTwo = app(LorryHireCalculationService::class)->summarize($hireTwo->fresh(['adjustments', 'vouchers', 'bookBalanceEntries', 'customAmounts']));
    expect($bookBalance->availableBalance($ctx['company'], $ctx['branch'], $market['transporter']->id))->toBe('0.00')
        ->and($sumTwo['negative_adjusted_amount'])->toBe('0.00')
        ->and($sumTwo['outstanding_amount'])->toBe('150.00')
        ->and(TransporterBookBalanceEntry::query()
            ->where('lorry_hire_id', $hireTwo->id)
            ->where('entry_type', BookBalanceEntryType::ExcessPaymentAdjustment->value)
            ->get()
            ->sum(fn (TransporterBookBalanceEntry $entry): float => (float) $entry->amount))->toBe(0.0);
});

test('accounting voucher auto numbering avoids soft-delete and manual number collisions', function (): void {
    $ctx = tripWorkspace(['broker'], ['accounting']);
    app(ChartOfAccountsBootstrapService::class)->ensureDefaults($ctx['company']);
    app(AccountingPeriodService::class)->ensureCurrentFinancialYear($ctx['company']);

    $cash = GlLedger::query()->where('company_id', $ctx['company']->id)->where('name', 'Cash')->firstOrFail();
    $capital = GlLedger::query()->where('company_id', $ctx['company']->id)->where('name', 'Capital')->firstOrFail();
    $posting = app(VoucherPostingService::class);

    $v1 = $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Journal,
        'voucher_date' => now()->toDateString(),
        'narration' => 'First auto',
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '100.00', 'credit_amount' => 0],
        ['gl_ledger_id' => $capital->id, 'debit_amount' => 0, 'credit_amount' => '100.00'],
    ], $ctx['branch']);

    // Manual voucher with higher number creates a gap between JOU-000001 and JOU-000005.
    $manualGap = $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Journal,
        'voucher_date' => now()->toDateString(),
        'voucher_number' => 'JOU-000005',
        'narration' => 'Manual gap',
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '200.00', 'credit_amount' => 0],
        ['gl_ledger_id' => $capital->id, 'debit_amount' => 0, 'credit_amount' => '200.00'],
    ], $ctx['branch']);

    // Soft-delete JOU-000001 so active count = 1 while JOU-000005 already exists.
    $v1->delete();

    $nextAuto = DB::transaction(function () use ($posting, $ctx, $cash, $capital) {
        return $posting->postManual($ctx['company'], $ctx['member'], [
            'voucher_type' => AccountingVoucherType::Journal,
            'voucher_date' => now()->toDateString(),
            'narration' => 'Next auto after soft delete and gap',
        ], [
            ['gl_ledger_id' => $cash->id, 'debit_amount' => '300.00', 'credit_amount' => 0],
            ['gl_ledger_id' => $capital->id, 'debit_amount' => 0, 'credit_amount' => '300.00'],
        ], $ctx['branch']);
    });

    expect($manualGap->voucher_number)->toBe('JOU-000005')
        ->and($nextAuto->voucher_number)->toBe('JOU-000006');
});

test('partload delivery receipt update and delete lock rows, guard active invoices, and keep single posted accounting link', function (): void {
    $ctx = partloadWorkspace(['accounting']);
    tripGrant('customer.admin', PermissionCodes::INVOICE_CREATE);
    tripGrant('customer.admin', PermissionCodes::INVOICE_CANCEL);

    app(ChartOfAccountsBootstrapService::class)->ensureDefaults($ctx['company']);
    app(AccountingPeriodService::class)->ensureCurrentFinancialYear($ctx['company']);

    // Unified FTL invoice eligibility requires To-Be-Billed Partload Bilties (not To Pay).
    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $inwardLine = partloadDeliveryInwardLine($ctx, $lr);
    $drService = app(PartloadDeliveryReceiptService::class);
    $dr = $drService->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $lr->id,
        'partload_inward_line_id' => $inwardLine->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $ctx['customer']->id,
        'freight' => '0.00',
        'demurrage' => '1500.00',
    ]);

    $updated = $drService->update($dr, $ctx['member'], [
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $ctx['customer']->id,
        'freight' => '0.00',
        'demurrage' => '1800.00',
        'edit_remark' => 'Updated delivery demurrage',
    ]);

    expect((string) $updated->final_amount)->toBe('1800.00')
        ->and(AccountingPostingLink::query()
            ->where('company_id', $ctx['company']->id)
            ->where('source_type', PartloadDeliveryReceipt::class)
            ->where('source_id', $updated->id)
            ->where('status', AccountingPostingStatus::Posted->value)
            ->count())->toBe(1);

    $lr->forceFill(['status' => LrStatus::Delivered, 'delivered_at' => now()])->save();
    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($ctx['company']);
    $invoice = $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lr->fresh()->id],
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
        'invoice_date' => tripCompanyToday($ctx),
    ]);

    expect(fn () => $drService->delete($updated->fresh(), $ctx['member'], 'Blocked while invoiced'))
        ->toThrow(PartloadConflictException::class, 'linked to an active invoice');

    app(BrokerInvoiceService::class)->cancel($invoice, $ctx['member'], 'Cancel to unblock DR');
    $drService->delete($updated->fresh(), $ctx['member'], 'Deleted after invoice cancellation');

    expect(PartloadDeliveryReceipt::query()->whereKey($updated->id)->exists())->toBeFalse()
        ->and($lr->fresh()->status)->toBe(LrStatus::InProgress)
        ->and(AccountingPostingLink::query()
            ->where('company_id', $ctx['company']->id)
            ->where('source_type', PartloadDeliveryReceipt::class)
            ->where('source_id', $updated->id)
            ->where('status', AccountingPostingStatus::Posted->value)
            ->exists())->toBeFalse();
});
