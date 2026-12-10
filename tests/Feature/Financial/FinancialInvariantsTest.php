<?php

use App\Domains\Accounting\AccountingActivationLifecycleService;
use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Accounting\Enums\AccountingPostingStatus;
use App\Domains\Broker\Adjustment\BrokerAdjustmentService;
use App\Domains\Broker\Enums\BookBalanceEntryType;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\LinkedBilty\LinkedBiltyCombinedPaymentService;
use App\Domains\Broker\LinkedBilty\LinkedBiltyGroupService;
use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Broker\LorryHire\LorryHireCancellationService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Broker\Voucher\TransporterBookBalanceService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\OwnFleet\Trip\TripExpenseService;
use App\Models\AccountingPostingLink;
use App\Models\BankCashAccount;
use App\Models\BrokerInvoice;
use App\Models\OwnerCatalogueItem;
use App\Models\TransporterBookBalanceEntry;
use App\Models\TransporterVoucher;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/FinancialInvariantAssertions.php';
beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    brokerGrantLorryHirePermissions();
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantInvoicePermissions();
    brokerGrantVoucherPermissions();
    brokerGrantLinkedBiltyPermissions();
});

afterEach(function () {
    TenantContextHolder::clear();
});

test('own fleet trip profit formula matches domain profit summary', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);
    $expenses = app(TripExpenseService::class);
    $summary = $expenses->profitSummary($trip->fresh(['lorryReceipt']));
    $expectedProfit = bcsub(bcsub($summary['agreed_freight'], $summary['diesel_cost'], 2), $summary['other_expenses'], 2);
    assertBcEqual($expectedProfit, $summary['trip_profit'], 'trip profit formula');
});

test('own fleet trip profit follows agreed freight minus recorded diesel and toll', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);

    $expenses = app(TripExpenseService::class);
    $fuel = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'Fuel',
        'code' => 'FUEL2',
        'is_active' => true,
    ]);
    $expenses->add($trip, $ctx['member'], [
        'expense_category_id' => $fuel->id,
        'expense_date' => tripCompanyToday($ctx),
        'is_diesel' => true,
        'diesel_litres' => '10',
        'diesel_rate_per_litre' => '100',
        'diesel_odometer' => '1000',
    ]);
    $toll = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'Toll',
        'code' => 'TOLL2',
        'is_active' => true,
    ]);
    $expenses->add($trip, $ctx['member'], [
        'expense_category_id' => $toll->id,
        'expense_date' => tripCompanyToday($ctx),
        'amount' => '200',
    ]);

    $summary = $expenses->profitSummary($trip->fresh(['lorryReceipt']));
    // LR freight 12000 − diesel 1000 − other 200
    $expectedProfit = bcsub(bcsub($summary['agreed_freight'], $summary['diesel_cost'], 2), $summary['other_expenses'], 2);
    assertBcEqual($expectedProfit, $summary['trip_profit'], 'trip profit formula');
});

test('own fleet invoice total equals settlement plus balance after payments', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $invoice = financialOwnFleetInvoiceReady($ctx);
    assertOwnFleetInvoiceSettlementInvariant($invoice);

    $cashAccount = BankCashAccount::factory()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
    ]);
    $payments = app(BrokerInvoiceService::class);
    $payments->recordPayment($invoice, $ctx['member'], [
        'amount_received' => '500.00',
        'tds_amount' => '100.00',
        'payment_mode' => 'cash',
        'bank_cash_account_id' => $cashAccount->id,
    ]);
    assertOwnFleetInvoiceSettlementInvariant($invoice->fresh());

    $remaining = (string) $invoice->fresh()->balance_due;
    $payments->recordPayment($invoice->fresh(), $ctx['member'], [
        'amount_received' => $remaining,
        'tds_amount' => '0.00',
        'payment_mode' => 'cash',
        'bank_cash_account_id' => $cashAccount->id,
    ]);
    assertOwnFleetInvoiceSettlementInvariant($invoice->fresh());
});

test('broker lorry hire net payable reflects freight tds adjustments and vouchers', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    assertLorryHirePayableInvariant($hire);

    $calc = app(LorryHireCalculationService::class);
    $before = $calc->summarize($hire);

    app(BrokerAdjustmentService::class)->createDetention($hire, $ctx['member'], ['amount' => '300.00']);
    $hire->refresh();
    assertLorryHirePayableInvariant($hire);
    expect(bccomp($calc->summarize($hire)['net_payable'], $before['net_payable'], 2))->toBe(1);

    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire->fresh(), $ctx['member'], [
        'amount' => '400.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]);
    assertLorryHirePayableInvariant($hire->fresh());
});

test('broker customer invoice total equals recorded settlements plus balance', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);

    $hire = brokerCreateLorryHire($ctx);
    $customer = brokerSetBillingCustomer($hire->lorryReceipt, $ctx);
    brokerDeliverLr($hire->lorryReceipt, $ctx);

    $service = app(BrokerInvoiceService::class);
    /** @var BrokerInvoice $invoice */
    $invoice = $service->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$hire->lorry_receipt_id],
    ]);

    assertBrokerInvoiceSettlementInvariant($invoice);

    $service->recordPayment($invoice, $ctx['member'], [
        'amount_received' => '200.00',
        'tds_amount' => '50.00',
        'deduction_amount' => '25.00',
        'deduction_reason' => 'Customer shortage adjustment',
    ]);
    assertBrokerInvoiceSettlementInvariant($invoice->fresh());

    $remaining = (string) $invoice->fresh()->balance_due;
    $service->recordPayment($invoice->fresh(), $ctx['member'], [
        'amount_received' => $remaining,
    ]);
    assertBrokerInvoiceSettlementInvariant($invoice->fresh());
});

test('adjust in advance voucher book entry reconciles with hire outstanding', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    app(TransporterBookBalanceService::class)->createSignedEntry($ctx['company'], $ctx['branch'], $ctx['member'], [
        'transporter_party_id' => $hire->transporter_party_id,
        'amount' => '500.00',
        'entry_type' => BookBalanceEntryType::AdvanceAdjustment->value,
        'source_type' => 'test_seed',
        'source_id' => (string) Str::uuid(),
    ]);
    $netPayable = app(LorryHireCalculationService::class)->summarize($hire->fresh())['net_payable'];

    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire->fresh(), $ctx['member'], [
        'amount' => '150.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::AdjustInAdvance->value,
    ]);

    $entry = TransporterBookBalanceEntry::query()
        ->where('transporter_voucher_id', $voucher->id)
        ->firstOrFail();

    expect((string) $entry->amount)->toBe('-150.00');
    assertLorryHirePayableInvariant($hire->fresh());

    app(TransporterVoucherService::class)->transitionStatus($voucher, $ctx['member'], VoucherStatus::Paid);

    assertLorryHirePayableInvariant($hire->fresh());
    expect((string) $hire->fresh()->outstanding_amount)->toBe(bcsub($netPayable, '150.00', 2));
});

test('immediate voucher deduction and cash or bank accounting postings remain invariant across pending in progress and paid transitions', function () {
    $ctx = brokerWorkspace(['accounting']);
    app(AccountingWorkspaceService::class)->bootstrap($ctx['company']);
    app(AccountingActivationLifecycleService::class)->activateCutover(
        $ctx['company']->fresh(),
        $ctx['owner'],
        null,
        $ctx['branch'],
    );
    tripActivate($ctx['company'], $ctx['branch']);

    $hire = brokerCreateLorryHire($ctx);
    $account = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'name' => 'Invariant Operating Bank',
        'account_kind' => 'bank',
        'is_active' => true,
    ]);
    $cashAccount = brokerCashAccount($ctx, 'Invariant Operating Cash');

    $vouchers = app(TransporterVoucherService::class);
    $netPayable = (string) $hire->fresh()->outstanding_amount;

    // 1. Pending Bank voucher deducts operational outstanding immediately with zero paid_amount & zero GL posting.
    $bankVoucher = $vouchers->createForLorryHire($hire->fresh(), $ctx['member'], [
        'amount' => '2000.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Bank->value,
        'bank_cash_account_id' => $account->id,
    ]);
    expect($bankVoucher->status)->toBe(VoucherStatus::Pending)
        ->and((string) $hire->fresh()->paid_amount)->toBe('0.00')
        ->and((string) $hire->fresh()->outstanding_amount)->toBe(bcsub($netPayable, '2000.00', 2));
    assertLorryHirePayableInvariant($hire->fresh());

    // 2. In Progress Cash voucher deducts immediately without modifying paid_amount or GL voucher postings.
    $cashVoucher = $vouchers->createForLorryHire($hire->fresh(), $ctx['member'], [
        'amount' => '1500.00',
        'payment_type' => VoucherPaymentType::Partial->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]);
    $outstandingAfterCreation = (string) $hire->fresh()->outstanding_amount;
    expect($cashVoucher->status)->toBe(VoucherStatus::InProgress)
        ->and((string) $hire->fresh()->paid_amount)->toBe('0.00')
        ->and($outstandingAfterCreation)->toBe(bcsub($netPayable, '3500.00', 2))
        ->and($cashVoucher->bank_cash_account_id)->toBeNull();
    assertLorryHirePayableInvariant($hire->fresh());

    // 3. Transition Pending -> In Progress must NOT change operational outstanding.
    $bankVoucher = $vouchers->transitionStatus($bankVoucher, $ctx['member'], VoucherStatus::InProgress);
    expect((string) $hire->fresh()->outstanding_amount)->toBe($outstandingAfterCreation)
        ->and((string) $hire->fresh()->paid_amount)->toBe('0.00');
    assertLorryHirePayableInvariant($hire->fresh());

    // 4. Transition In Progress -> Paid updates paid_amount & posts Cash/Bank GL voucher without shifting outstanding.
    $vouchers->transitionStatus($bankVoucher, $ctx['member'], VoucherStatus::Paid);
    expect((string) $hire->fresh()->outstanding_amount)->toBe($outstandingAfterCreation)
        ->and((string) $hire->fresh()->paid_amount)->toBe('2000.00');
    assertLorryHirePayableInvariant($hire->fresh());

    $vouchers->transitionStatus($cashVoucher, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $cashAccount->id,
    ]);
    expect((string) $hire->fresh()->outstanding_amount)->toBe($outstandingAfterCreation)
        ->and((string) $hire->fresh()->paid_amount)->toBe('3500.00')
        ->and(AccountingPostingLink::query()
            ->where('company_id', $ctx['company']->id)
            ->where('source_type', TransporterVoucher::class)
            ->where('posting_purpose', 'transporter_voucher_paid')
            ->where('status', AccountingPostingStatus::Posted->value)
            ->count())->toBe(2);
    assertLorryHirePayableInvariant($hire->fresh());
});

test('voucher release on cancellation negative adjusted amount and linked bilty combined payment uphold invariants', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $vouchers = app(TransporterVoucherService::class);

    // A. Voucher cancellation via Lorry Hire cancellation restores unpaid & adjust-in-advance reservations cleanly.
    $cancelHire = brokerCreateLorryHire($ctx);
    app(TransporterBookBalanceService::class)->createSignedEntry($ctx['company'], $ctx['branch'], $ctx['member'], [
        'transporter_party_id' => $cancelHire->transporter_party_id,
        'amount' => '1000.00',
        'entry_type' => BookBalanceEntryType::AdvanceAdjustment->value,
        'source_type' => 'test_seed',
        'source_id' => (string) Str::uuid(),
    ]);
    $cashAccount = brokerCashAccount($ctx, 'Invariant Cancel Cash');
    $paidCash = $vouchers->createForLorryHire($cancelHire->fresh(), $ctx['member'], [
        'amount' => '1200.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]);
    $vouchers->transitionStatus($paidCash, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $cashAccount->id,
    ]);
    $vouchers->createForLorryHire($cancelHire->fresh(), $ctx['member'], [
        'amount' => '300.00',
        'payment_type' => VoucherPaymentType::Partial->value,
        'payment_mode' => VoucherPaymentMode::AdjustInAdvance->value,
    ]);
    assertLorryHirePayableInvariant($cancelHire->fresh());

    app(LorryHireCancellationService::class)->cancel($cancelHire->fresh(), $ctx['member'], [
        'reason' => 'Cancel with unpaid reservation and paid voucher',
        'settle_outstanding' => false,
    ]);
    assertLorryHirePayableInvariant($cancelHire->fresh());

    // B. Negative Adjusted Amount: shortage after full paid cash voucher reconciles via ExcessPaymentAdjustment.
    $negHire = brokerCreateLorryHire($ctx);
    $fullCash = $vouchers->createForLorryHire($negHire->fresh(), $ctx['member'], [
        'amount' => (string) $negHire->fresh()->outstanding_amount,
        'payment_type' => VoucherPaymentType::Final->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]);
    $vouchers->transitionStatus($fullCash, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $cashAccount->id,
    ]);
    assertLorryHirePayableInvariant($negHire->fresh());

    brokerDeliverLr($negHire->lorryReceipt, $ctx, 'MEMO-NEG-1');
    app(BrokerAdjustmentService::class)->createShortage($negHire->fresh(), $ctx['member'], [
        'quantity' => '1',
        'rate' => '350.00',
        'amount' => '350.00',
    ]);
    $negSummary = app(LorryHireCalculationService::class)->summarize($negHire->fresh(['adjustments', 'vouchers', 'bookBalanceEntries', 'customAmounts']));
    expect($negSummary['negative_adjusted_amount'])->toBe('350.00')
        ->and((string) $negHire->fresh()->outstanding_amount)->toBe('0.00');
    assertLorryHirePayableInvariant($negHire->fresh());

    // C. Linked Bilty Combined Payment with negative sibling offset & active Cash voucher transitions.
    $market = brokerCreateTransporterAndMarketVehicle($ctx);
    $lrA = brokerCreateBrokerLrOnVehicle($ctx, $market['vehicle']);
    $lrB = brokerCreateBrokerLrOnVehicle($ctx, $market['vehicle']);

    $hireA = app(LorryHireService::class)->createFromLorryReceipt($lrA, $ctx['member'], brokerHirePayloadFromLr($lrA));
    $hireB = app(LorryHireService::class)->createFromLorryReceipt($lrB, $ctx['member'], brokerHirePayloadFromLr($lrB));

    $paidB = $vouchers->createForLorryHire($hireB->fresh(), $ctx['member'], [
        'amount' => (string) $hireB->fresh()->outstanding_amount,
        'payment_type' => VoucherPaymentType::Final->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]);
    $vouchers->transitionStatus($paidB, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $cashAccount->id,
    ]);

    $group = app(LinkedBiltyGroupService::class)->createGroup($ctx['member'], $ctx['company'], $ctx['branch'], [
        'vehicle_id' => $market['vehicle']->id,
        'lorry_receipt_ids' => [$lrA->id, $lrB->id],
    ]);

    brokerDeliverLr($lrB, $ctx, 'MEMO-LNK-1');
    app(BrokerAdjustmentService::class)->createShortage($hireB->fresh(), $ctx['member'], [
        'quantity' => '1',
        'rate' => '250.00',
        'amount' => '250.00',
    ]);

    $combined = app(LinkedBiltyCombinedPaymentService::class);
    $groupNet = $combined->groupPayable($group->fresh());
    $combinedPayment = $combined->pay($group->fresh(), $ctx['member'], [
        'amount' => $groupNet,
        'payment_type' => VoucherPaymentType::Final->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]);

    assertLorryHirePayableInvariant($hireA->fresh());
    assertLorryHirePayableInvariant($hireB->fresh());

    $combined->transitionStatus($combinedPayment, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $cashAccount->id,
    ]);
    assertLorryHirePayableInvariant($hireA->fresh());
    assertLorryHirePayableInvariant($hireB->fresh());
});
