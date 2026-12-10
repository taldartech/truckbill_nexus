<?php

/**
 * Legacy parity coverage for Tally Accounting & Financial Reports (TallyAccountingTest.php):
 * - LEG-BRO-00031: test_double_entry_balance_calculation_math
 * - LEG-BRO-00032: test_chart_of_accounts_provisioning
 * - LEG-BRO-00033: test_voucher_balance_validation
 * - LEG-BRO-00034: test_financial_report_day_book_and_trial_balance
 * - LEG-BRO-00035: test_post_advance_payment_creates_balanced_payment_voucher
 * - LEG-BRO-00036: test_post_freight_booking_accounts_for_shortage_damage_deductions_and_tds
 * - LEG-BRO-00037: test_post_voucher_payment_adjust_in_advance_does_not_credit_bank
 * - LEG-BRO-00038: test_fuel_pump_payment_credits_pump_ledger_not_bank
 * - LEG-BRO-00039: test_profit_and_loss_direct_classification_and_trading_balance
 * - LEG-BRO-00040: test_negative_cash_balance_and_ledger_search_query
 * - LEG-BRO-00041: test_advance_payment_observer_and_deletion
 * - LEG-BRO-00042: test_invoice_payment_with_tds_and_deductions_posts_balanced_voucher_and_clears_customer
 * - LEG-BRO-00043: test_transporter_advance_disbursement_debits_loans_and_advances_asset
 * - LEG-BRO-00044: test_freight_booking_adjust_in_advance_debits_payable_and_credits_advance_asset
 * - LEG-BRO-00045: test_transporter_with_194c6_declaration_receives_zero_tds_ledger_rate
 * - LEG-BRO-00046: test_statutory_tds_payment_challan_itns_281_persists_challan_fields
 * - LEG-BRO-00047: test_gstr1_report_correctly_partitions_fcm_table_4a_and_rcm_table_4b
 * - LEG-BRO-00048: test_multi_bank_ledger_selection_for_invoice_and_voucher_payments
 * - LEG-BRO-00049: test_credit_note_and_debit_note_accounting_posting
 * - LEG-BRO-00050: test_debtors_aging_report_categorizes_buckets_and_triggers_msme_alert
 * - LEG-BRO-00051: test_bill_to_bill_outstandings_and_unfiltered_count
 * - LEG-BRO-00052: test_ledger_statement_view_renders_with_outstandings
 * - LEG-BRO-00053: test_balance_sheet_view_renders_with_standard_balance_sheet_print_format
 * - LEG-BRO-00054: test_profit_and_loss_view_renders_with_standard_profit_and_loss_print_format
 * - LEG-BRO-00055: test_debtors_aging_report_print_format_and_structure
 * - LEG-BRO-00056: test_gstr1_report_print_format_and_structure
 * - LEG-BRO-00057: test_trial_balance_print_format_and_structure
 * - LEG-BRO-00058: test_voucher_create_view_and_store_workflow
 * - LEG-BRO-00059: test_voucher_show_view_renders_standard_print_format
 * - LEG-BRO-00060: test_voucher_posting_against_invoice_reduces_balance_due
 * - LEG-BRO-00061: test_customer_pending_invoices_lookup_endpoint
 * - LEG-BRO-00062: test_voucher_disallows_identical_ledger_on_debit_and_credit_and_autosuggest_view
 * - LEG-BRO-00063: test_bank_reconciliation_calculation_and_view
 * - LEG-BRO-00064: test_accounting_voucher_reversal_creates_offsetting_journal_and_prevents_duplicate_reversal
 * - LEG-BRO-00065: test_bank_payout_file_export_generates_correct_csv_stream
 * - LEG-BRO-00066: test_branch_profitability_report_filtering
 * - LEG-BRO-00067: test_broker_settlement_statement_calculation_and_view
 *
 * (LEG-BRO-00030 Tally XML export remains NOT_APPLICABLE per ADR-010.)
 */

use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Accounting\ChartOfAccountsBootstrapService;
use App\Domains\Accounting\Enums\AccountingVoucherStatus;
use App\Domains\Accounting\Enums\AccountingVoucherType;
use App\Domains\Accounting\Enums\AccountNature;
use App\Domains\Accounting\GlLedgerService;
use App\Domains\Accounting\OpeningBalanceService;
use App\Domains\Accounting\VoucherPostingService;
use App\Domains\Broker\Adjustment\BrokerAdjustmentService;
use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\LorryHire\LorryHireRevisionService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Broker\Voucher\TransporterBookBalanceService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Rbac\PermissionCodes;
use App\Models\AccountGroup;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\AccountingVoucherLine;
use App\Models\BankCashAccount;
use App\Models\GlLedger;
use App\Models\GstRate;
use App\Models\LorryHire;
use App\Models\TransporterBookBalanceEntry;
use App\Models\TransporterVoucher;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

function tallyLogin(User $user, string $password = 'member-secret'): void
{
    if (auth()->check()) {
        test()->post(route('logout'));
    }
    test()->flushSession();
    $response = test()->post(route('login.store'), [
        'email' => $user->email,
        'password' => $password,
    ]);
    $response->assertRedirect();
    foreach ($response->headers->getCookies() as $cookie) {
        test()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }
}

function tallyGrantAccountingPermissions(): void
{
    foreach ([
        PermissionCodes::BRANCH_ACCOUNTING_VIEW,
        PermissionCodes::BRANCH_ACCOUNTING_VOUCHER_CREATE,
        PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW,
        PermissionCodes::BRANCH_ACCOUNTING_APPROVE,
        PermissionCodes::BRANCH_ACCOUNTING_REVERSE,
        PermissionCodes::BRANCH_ACCOUNTING_MASTER_MANAGE,
        PermissionCodes::BRANCH_ACCOUNTING_VIEW_FINANCIAL,
    ] as $code) {
        tripGrant('customer.admin', $code);
    }
}

function tallyAccountingCtx(array $addonCodes = ['accounting']): array
{
    $ctx = brokerWorkspace($addonCodes);
    brokerGrantInvoicePermissions();
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantVoucherPermissions();
    tallyGrantAccountingPermissions();
    app(AccountingWorkspaceService::class)->bootstrap($ctx['company']);

    return $ctx;
}

function tallyLedger(array $ctx, string $name): GlLedger
{
    return GlLedger::query()
        ->where('company_id', $ctx['company']->id)
        ->where('name', $name)
        ->whereNull('deleted_at')
        ->firstOrFail();
}

function tallyCreateLrAndHire(array $ctx, array $opts = []): LorryHire
{
    $parties = app(PartyService::class);
    TenantContextHolder::inject(new TenantContext(
        companyId: $ctx['company']->id,
        branchId: $ctx['branch']->id,
        ownerId: (string) $ctx['company']->owner_user_id,
    ));

    $declaration = (bool) ($opts['declaration'] ?? false);
    $transporter = $parties->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => $opts['transporter_name'] ?? 'Taxable Roadlines',
            'contact_number' => $opts['transporter_mobile'] ?? '9800055101',
            'pan' => $opts['pan'] ?? 'ABCPY1234D',
            'state' => 'MH',
            'city' => 'Thane',
            'is_gst_applicable' => false,
            'bank_beneficiary_id' => $opts['beneficiary_id'] ?? null,
            'bank_name' => $opts['bank_name'] ?? null,
            'bank_ifsc' => $opts['bank_ifsc'] ?? null,
        ],
        roles: payeeRolesFor([
            'pan' => $opts['pan'] ?? 'ABCPY1234D',
            'pan_status' => 'active',
            'declaration' => $declaration,
            'goods_vehicles_count' => $declaration ? 2 : 12,
        ]),
        remark: 'Tally parity transporter',
    );

    $vehicle = Vehicle::query()->create([
        'company_id' => $ctx['company']->id,
        'registration_number' => validVehicleRegistration('tly'.substr((string) microtime(true), -6)),
        'is_active' => true,
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => $transporter->id,
    ]);

    $customer = $parties->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => $opts['customer_name'] ?? 'Steel Customer',
            'contact_number' => $opts['customer_mobile'] ?? '9800055202',
            'gstin' => $opts['customer_gstin'] ?? '27AAACT1234F1Z1',
            'state' => 'MH',
            'city' => 'Mumbai',
            'is_gst_applicable' => true,
        ],
        roles: [['role' => PartyRoleType::Customer->value]],
        remark: 'Tally parity customer',
    );

    $consignor = $parties->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Consignor Co',
            'contact_number' => '9800055203',
            'state' => 'MH',
            'city' => 'Mumbai',
            'is_gst_applicable' => false,
        ],
        roles: [['role' => PartyRoleType::Consignor->value]],
        remark: 'Consignor',
    );

    $consignee = $parties->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Consignee Co',
            'contact_number' => '9800055204',
            'state' => 'MH',
            'city' => 'Pune',
            'is_gst_applicable' => false,
        ],
        roles: [['role' => PartyRoleType::Consignee->value]],
        remark: 'Consignee',
    );

    $freightRate = (float) ($opts['customer_freight'] ?? 25000);
    $hireFreight = (float) ($opts['hire_freight'] ?? 20000);

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Broker->value,
        'vehicle_id' => $vehicle->id,
        'number_mode' => 'auto',
        'lr_date' => $opts['lr_date'] ?? now('Asia/Kolkata')->toDateString(),
        'from_text' => 'Mumbai',
        'to_text' => 'Pune',
        'consignor_party_id' => $consignor->id,
        'consignee_party_id' => $consignee->id,
        'billing_customer_party_id' => $customer->id,
        'intended_payee_type' => 'owner',
        'intended_payee_party_id' => $transporter->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Steel Coils',
            'package_count' => 5,
            'actual_weight' => 1000,
            'charged_weight' => 1000,
            'freight_rate_type' => 'fixed_amount',
            'freight_rate' => $freightRate,
        ]],
    ]);

    $payload = brokerHirePayloadFromLr($lr, [
        'goods_lines' => [[
            'lr_goods_row_id' => $lr->goodsRows()->firstOrFail()->id,
            'rate_type' => 'fixed_amount',
            'rate' => $hireFreight,
            'is_fixed_amount' => true,
        ]],
    ]);
    if (! empty($opts['custom_amounts'])) {
        $payload['custom_amounts'] = $opts['custom_amounts'];
    }

    return app(LorryHireService::class)->createFromLorryReceipt($lr, $ctx['member'], $payload);
}

test('LEG-BRO-00031 double entry balance math and opening balances reconcile accurately', function () {
    $ctx = tallyAccountingCtx();
    $cash = tallyLedger($ctx, 'Cash');
    $capital = tallyLedger($ctx, 'Capital');
    $expense = tallyLedger($ctx, 'Vehicle Expenses');

    $opening = app(OpeningBalanceService::class);
    $preview = $opening->dryRun($ctx['company'], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '15000.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $capital->id, 'debit_amount' => '0.00', 'credit_amount' => '15000.00'],
    ]);
    expect($preview['balanced'])->toBeTrue();

    $opening->post($ctx['company'], $ctx['member'], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '15000.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $capital->id, 'debit_amount' => '0.00', 'credit_amount' => '15000.00'],
    ], $ctx['branch'], now('Asia/Kolkata')->toDateString());

    app(VoucherPostingService::class)->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Payment,
        'voucher_date' => now('Asia/Kolkata')->toDateString(),
        'narration' => 'Fuel cash',
        'source_type' => 'manual',
        'source_id' => 'm-00031',
        'posting_purpose' => 'manual',
    ], [
        ['gl_ledger_id' => $expense->id, 'debit_amount' => '4500.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '0.00', 'credit_amount' => '4500.00'],
    ], $ctx['branch']);

    $stmt = app(AccountingWorkspaceService::class)->ledgerStatement($ctx['company'], $cash);
    expect($stmt['closing_debit'])->toBe('10500.00')
        ->and($stmt['closing_credit'])->toBe('0.00');
});

test('LEG-BRO-00032 chart of accounts provisions transport groups and ledgers idempotently', function () {
    $ctx = tallyAccountingCtx();
    $second = app(ChartOfAccountsBootstrapService::class)->ensureDefaults($ctx['company']);

    expect($second['groups'])->toBe(0)
        ->and($second['ledgers'])->toBe(0);

    foreach ([
        'Cash',
        'Bank',
        'Customer Receivables',
        'Transporter Advances',
        'Transporter Payables',
        'Freight Income',
        'Transporter Freight Expense',
        'TDS Payable',
        'TDS Receivable',
    ] as $ledgerName) {
        expect(GlLedger::query()->where('company_id', $ctx['company']->id)->where('name', $ledgerName)->exists())->toBeTrue();
    }
});

test('LEG-BRO-00033 manual voucher posting enforces debit credit balance and positive total', function () {
    $ctx = tallyAccountingCtx();
    $cash = tallyLedger($ctx, 'Cash');
    $capital = tallyLedger($ctx, 'Capital');
    $posting = app(VoucherPostingService::class);

    expect(fn () => $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Journal,
        'voucher_date' => now('Asia/Kolkata')->toDateString(),
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '500.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $capital->id, 'debit_amount' => '0.00', 'credit_amount' => '450.00'],
    ], $ctx['branch']))->toThrow(ValidationException::class);

    expect(fn () => $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Journal,
        'voucher_date' => now('Asia/Kolkata')->toDateString(),
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '0.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $capital->id, 'debit_amount' => '0.00', 'credit_amount' => '0.00'],
    ], $ctx['branch']))->toThrow(ValidationException::class);

    $voucher = $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Journal,
        'voucher_date' => now('Asia/Kolkata')->toDateString(),
        'source_type' => 'manual',
        'source_id' => 'bal-ok',
        'posting_purpose' => 'manual',
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '1250.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $capital->id, 'debit_amount' => '0.00', 'credit_amount' => '1250.00'],
    ], $ctx['branch']);

    expect($voucher->status)->toBe(AccountingVoucherStatus::Posted)
        ->and((string) $voucher->total_debit)->toBe('1250.00');
});

test('LEG-BRO-00034 financial report day book and trial balance balance accurately', function () {
    $ctx = tallyAccountingCtx();
    $cash = tallyLedger($ctx, 'Cash');
    $freight = tallyLedger($ctx, 'Freight Income');

    app(VoucherPostingService::class)->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Receipt,
        'voucher_date' => now('Asia/Kolkata')->toDateString(),
        'source_type' => 'manual',
        'source_id' => 'tb-00034',
        'posting_purpose' => 'manual',
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '8000.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $freight->id, 'debit_amount' => '0.00', 'credit_amount' => '8000.00'],
    ], $ctx['branch']);

    tallyLogin($ctx['member']);
    $this->get(route('branch.accounting.vouchers.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('accounting/vouchers/index')
            ->has('vouchers.data', 1));

    $this->get(route('branch.accounting.reports.trial-balance'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('accounting/reports/trial-balance')
            ->where('totals.closing_debit', '8000.00')
            ->where('totals.closing_credit', '8000.00')
            ->where('totals.balanced', true));
});

test('LEG-BRO-00035 and LEG-BRO-00043 transporter advance payment posts balanced payment debiting advances asset', function () {
    $ctx = tallyAccountingCtx();
    $market = brokerCreateTransporterAndMarketVehicle($ctx);
    $bank = BankCashAccount::factory()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
    ]);

    $entry = app(TransporterBookBalanceService::class)->recordTransaction($ctx['company'], $ctx['branch'], $ctx['member'], [
        'transporter_party_id' => $market['transporter']->id,
        'transaction_type' => 'advance',
        'amount' => '10000.00',
        'entry_date' => now('Asia/Kolkata')->toDateString(),
        'payment_mode' => 'bank',
        'bank_cash_account_id' => $bank->id,
        'remark' => 'Pre-trip advance',
    ]);

    $link = AccountingPostingLink::query()
        ->where('company_id', $ctx['company']->id)
        ->where('source_type', TransporterBookBalanceEntry::class)
        ->where('source_id', $entry->id)
        ->firstOrFail();

    $voucher = AccountingVoucher::query()->with('lines.ledger.accountGroup')->findOrFail($link->accounting_voucher_id);
    $debitLine = $voucher->lines->first(fn (AccountingVoucherLine $l) => bccomp((string) $l->debit_amount, '0', 2) === 1);
    $creditLine = $voucher->lines->first(fn (AccountingVoucherLine $l) => bccomp((string) $l->credit_amount, '0', 2) === 1);

    expect($voucher->voucher_type)->toBe(AccountingVoucherType::Payment)
        ->and((string) $voucher->total_debit)->toBe('10000.00')
        ->and($debitLine?->ledger?->name)->toBe('Transporter Advances')
        ->and($debitLine?->ledger?->accountGroup?->name)->toBe('Loans and Advances (Asset)')
        ->and($creditLine?->ledger?->bank_cash_account_id)->toBe($bank->id);
});

test('LEG-BRO-00036 freight booking with tds shortage and damage posts balanced purchase and recovery journals', function () {
    $ctx = tallyAccountingCtx();
    $hire = tallyCreateLrAndHire($ctx, [
        'declaration' => false,
        'hire_freight' => 20000,
    ]);

    brokerDeliverLr($hire->lorryReceipt()->firstOrFail(), $ctx, 'MEMO-00036');

    app(BrokerAdjustmentService::class)->createShortage($hire, $ctx['member'], [
        'quantity' => '2',
        'rate' => '250.00',
        'reason' => '2 bags short',
    ]);
    app(BrokerAdjustmentService::class)->createDamage($hire->fresh(), $ctx['member'], [
        'quantity' => '1',
        'rate' => '250.00',
        'reason' => '1 carton wet',
    ]);

    $payableLedger = tallyLedger($ctx, 'Transporter Payables');
    $tdsLedger = tallyLedger($ctx, 'TDS Payable');

    $ws = app(AccountingWorkspaceService::class);
    $payableStmt = $ws->ledgerStatement($ctx['company'], $payableLedger);
    $tdsStmt = $ws->ledgerStatement($ctx['company'], $tdsLedger);

    // 20000 hire with active non-declaration transporter -> 1% TDS = 200, net payable = 19800; minus 500 + 250 = 19050.
    expect((string) $hire->tds_amount)->toBe('200.00')
        ->and($tdsStmt['closing_credit'])->toBe('200.00')
        ->and($payableStmt['closing_credit'])->toBe('19050.00');
});

test('LEG-BRO-00037 and LEG-BRO-00044 adjust in advance debits payable and credits advance asset without touching bank', function () {
    $ctx = tallyAccountingCtx();
    $hire = tallyCreateLrAndHire($ctx, ['declaration' => true, 'hire_freight' => 15000]);

    app(TransporterBookBalanceService::class)->recordTransaction($ctx['company'], $ctx['branch'], $ctx['member'], [
        'transporter_party_id' => $hire->transporter_party_id,
        'transaction_type' => 'advance',
        'amount' => '5000.00',
        'entry_date' => now('Asia/Kolkata')->toDateString(),
        'payment_mode' => 'cash',
        'remark' => 'Opening advance balance',
    ]);

    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '4000.00',
        'payment_type' => VoucherPaymentType::Final->value,
        'payment_mode' => VoucherPaymentMode::AdjustInAdvance->value,
        'voucher_date' => now('Asia/Kolkata')->toDateString(),
    ]);
    $voucher = app(TransporterVoucherService::class)->transitionStatus($voucher, $ctx['member'], VoucherStatus::InProgress);
    app(TransporterVoucherService::class)->transitionStatus($voucher, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $voucher->bank_cash_account_id ?? brokerCashAccount($ctx)->id,
    ]);

    $link = AccountingPostingLink::query()
        ->where('company_id', $ctx['company']->id)
        ->where('source_type', TransporterVoucher::class)
        ->where('source_id', $voucher->id)
        ->firstOrFail();

    $glVoucher = AccountingVoucher::query()->with('lines.ledger')->findOrFail($link->accounting_voucher_id);
    $debit = $glVoucher->lines->first(fn (AccountingVoucherLine $l) => bccomp((string) $l->debit_amount, '0', 2) === 1);
    $credit = $glVoucher->lines->first(fn (AccountingVoucherLine $l) => bccomp((string) $l->credit_amount, '0', 2) === 1);

    expect($glVoucher->voucher_type)->toBe(AccountingVoucherType::Journal)
        ->and($debit?->ledger?->name)->toBe('Transporter Payables')
        ->and($credit?->ledger?->name)->toBe('Transporter Advances')
        ->and($glVoucher->lines->contains(fn (AccountingVoucherLine $l) => $l->ledger?->name === 'Bank'))->toBeFalse();
});

test('LEG-BRO-00038 fuel pump payment credits pump liability ledger and never credits bank', function () {
    $ctx = tallyAccountingCtx();
    $hire = tallyCreateLrAndHire($ctx, ['declaration' => true, 'hire_freight' => 18000]);

    $pumpParty = brokerCreatePumpVendorParty($ctx, 'Highway IndianOil Pump');
    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '6000.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::PaidToPump->value,
        'pump_vendor_party_id' => $pumpParty->id,
        'voucher_date' => now('Asia/Kolkata')->toDateString(),
    ]);
    $voucher = app(TransporterVoucherService::class)->transitionStatus($voucher, $ctx['member'], VoucherStatus::InProgress);
    app(TransporterVoucherService::class)->transitionStatus($voucher, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $voucher->bank_cash_account_id ?? brokerCashAccount($ctx)->id,
    ]);

    $link = AccountingPostingLink::query()
        ->where('company_id', $ctx['company']->id)
        ->where('source_type', TransporterVoucher::class)
        ->where('source_id', $voucher->id)
        ->firstOrFail();

    $glVoucher = AccountingVoucher::query()->with('lines.ledger.accountGroup')->findOrFail($link->accounting_voucher_id);
    $creditLine = $glVoucher->lines->first(fn (AccountingVoucherLine $l) => bccomp((string) $l->credit_amount, '0', 2) === 1);

    expect($glVoucher->voucher_type)->toBe(AccountingVoucherType::Payment)
        ->and($creditLine?->ledger?->name)->toBe('Fuel Pump - Highway IndianOil Pump')
        ->and($creditLine?->ledger?->nature)->toBe(AccountNature::Liability)
        ->and($creditLine?->ledger?->accountGroup?->name)->toBe('Sundry Creditors')
        ->and($glVoucher->lines->contains(fn (AccountingVoucherLine $l) => $l->ledger?->name === 'Bank'))->toBeFalse();
});

test('LEG-BRO-00039 profit and loss separates direct trading income and expense from indirect expenses', function () {
    $ctx = tallyAccountingCtx();
    $cash = tallyLedger($ctx, 'Cash');
    $freightIncome = tallyLedger($ctx, 'Freight Income');
    $directExpense = tallyLedger($ctx, 'Transporter Freight Expense');
    $indirectExpense = tallyLedger($ctx, 'Software Subscription Expense');
    $posting = app(VoucherPostingService::class);
    $date = now('Asia/Kolkata')->toDateString();

    $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Receipt,
        'voucher_date' => $date,
        'source_type' => 'manual',
        'source_id' => 'pnl-1',
        'posting_purpose' => 'manual',
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '10000.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $freightIncome->id, 'debit_amount' => '0.00', 'credit_amount' => '10000.00'],
    ], $ctx['branch']);

    $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Payment,
        'voucher_date' => $date,
        'source_type' => 'manual',
        'source_id' => 'pnl-2',
        'posting_purpose' => 'manual',
    ], [
        ['gl_ledger_id' => $directExpense->id, 'debit_amount' => '6000.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '0.00', 'credit_amount' => '6000.00'],
    ], $ctx['branch']);

    $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Payment,
        'voucher_date' => $date,
        'source_type' => 'manual',
        'source_id' => 'pnl-3',
        'posting_purpose' => 'manual',
    ], [
        ['gl_ledger_id' => $indirectExpense->id, 'debit_amount' => '1500.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '0.00', 'credit_amount' => '1500.00'],
    ], $ctx['branch']);

    $pnl = app(AccountingWorkspaceService::class)->profitAndLoss($ctx['company'], branch: $ctx['branch']);
    expect($pnl['total_direct_income'])->toBe('10000.00')
        ->and($pnl['total_direct_expense'])->toBe('6000.00')
        ->and($pnl['gross_profit'])->toBe('4000.00')
        ->and($pnl['total_indirect_expense'])->toBe('1500.00')
        ->and($pnl['net_profit'])->toBe('2500.00');
});

test('LEG-BRO-00040 negative cash balance flags alert and ledger search filters with unfiltered count', function () {
    $ctx = tallyAccountingCtx();
    $cash = tallyLedger($ctx, 'Cash');
    $vehicleExp = tallyLedger($ctx, 'Vehicle Expenses');

    app(VoucherPostingService::class)->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Payment,
        'voucher_date' => now('Asia/Kolkata')->toDateString(),
        'narration' => 'Trip payment for Truck MH12AB1234 LR 9988',
        'source_type' => 'manual',
        'source_id' => 'neg-cash-1',
        'posting_purpose' => 'manual',
    ], [
        ['gl_ledger_id' => $vehicleExp->id, 'debit_amount' => '15000.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '0.00', 'credit_amount' => '15000.00'],
    ], $ctx['branch']);

    tallyLogin($ctx['member']);

    $this->get(route('branch.accounting.ledgers.show', $cash))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('is_negative_cash', true)
            ->where('closing_credit', '15000.00')
            ->where('unfiltered_count', 1));

    $this->get(route('branch.accounting.ledgers.show', ['glLedger' => $vehicleExp->id, 'q' => 'MH12AB1234']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('is_filtered', true)
            ->where('unfiltered_count', 1)
            ->has('rows', 1));

    $this->get(route('branch.accounting.ledgers.show', ['glLedger' => $vehicleExp->id, 'q' => 'NONEXISTENT']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('is_filtered', true)
            ->where('unfiltered_count', 1)
            ->has('rows', 0));
});

test('LEG-BRO-00041 advance book balance creation auto posts and reversal reverses gl voucher immutably', function () {
    $ctx = tallyAccountingCtx();
    $market = brokerCreateTransporterAndMarketVehicle($ctx);
    $balances = app(TransporterBookBalanceService::class);

    $entry = $balances->recordTransaction($ctx['company'], $ctx['branch'], $ctx['member'], [
        'transporter_party_id' => $market['transporter']->id,
        'transaction_type' => 'advance',
        'amount' => '12000.00',
        'entry_date' => now('Asia/Kolkata')->toDateString(),
        'payment_mode' => 'cash',
        'remark' => 'Test advance for observer',
    ]);

    $link = AccountingPostingLink::query()
        ->where('company_id', $ctx['company']->id)
        ->where('source_type', TransporterBookBalanceEntry::class)
        ->where('source_id', $entry->id)
        ->firstOrFail();

    $glVoucher = AccountingVoucher::query()->findOrFail($link->accounting_voucher_id);
    expect((string) $glVoucher->total_debit)->toBe('12000.00');

    $reversalEntry = $balances->reverseManualEntry($entry, $ctx['member'], 'Entered against wrong transporter');

    expect($reversalEntry->reversal_of_entry_id)->toBe($entry->id)
        ->and($balances->availableBalance($ctx['company'], $ctx['branch'], $market['transporter']->id))->toBe('0.00')
        ->and($glVoucher->fresh()->status)->toBe(AccountingVoucherStatus::Reversed);
});

test('LEG-BRO-00042 invoice payment with tds and deductions posts 4-line balanced voucher and settles invoice', function () {
    $ctx = tallyAccountingCtx();
    $hire = tallyCreateLrAndHire($ctx, ['customer_freight' => 100000, 'hire_freight' => 70000, 'declaration' => true]);
    $lr = $hire->lorryReceipt()->firstOrFail();
    brokerDeliverLr($lr, $ctx, 'MEMO-00042');

    $invoices = app(BrokerInvoiceService::class);
    $invoice = $invoices->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_ids' => [$lr->id],
        'billing_customer_party_id' => $lr->billing_customer_party_id,
        'invoice_date' => now('Asia/Kolkata')->toDateString(),
    ]);

    $payment = $invoices->recordPayment($invoice, $ctx['member'], [
        'amount_received' => '95000.00',
        'tds_amount' => '2000.00',
        'deduction_amount' => '3000.00',
        'deduction_reason' => 'Transit shortage',
        'payment_mode' => 'bank_transfer',
        'payment_date' => now('Asia/Kolkata')->toDateString(),
    ]);

    $link = AccountingPostingLink::query()
        ->where('company_id', $ctx['company']->id)
        ->where('source_type', get_class($payment))
        ->where('source_id', $payment->id)
        ->firstOrFail();

    $voucher = AccountingVoucher::query()->with('lines.ledger')->findOrFail($link->accounting_voucher_id);
    expect((string) $voucher->total_debit)->toBe('100000.00')
        ->and($voucher->lines)->toHaveCount(4)
        ->and((string) $invoice->fresh()->balance_due)->toBe('0.00')
        ->and($invoice->fresh()->status)->toBe(BrokerInvoiceStatus::Paid);
});

test('LEG-BRO-00045 transporter with 194c6 declaration receives zero tds and no tds payable posting', function () {
    $ctx = tallyAccountingCtx();
    $hire = tallyCreateLrAndHire($ctx, ['declaration' => true, 'hire_freight' => 25000]);

    $link = AccountingPostingLink::query()
        ->where('company_id', $ctx['company']->id)
        ->where('source_type', LorryHire::class)
        ->where('source_id', $hire->id)
        ->firstOrFail();

    $voucher = AccountingVoucher::query()->with('lines.ledger')->findOrFail($link->accounting_voucher_id);

    expect((string) $hire->tds_percent)->toBe('0.000')
        ->and((string) $hire->tds_amount)->toBe('0.00')
        ->and($voucher->lines->contains(fn (AccountingVoucherLine $l) => $l->ledger?->name === 'TDS Payable'))->toBeFalse()
        ->and($voucher->lines->firstWhere('ledger.name', 'Transporter Payables')?->credit_amount)->toBe('25000.00');
});

test('LEG-BRO-00046 statutory tds payment challan itns 281 persists challan fields via http store and show', function () {
    $ctx = tallyAccountingCtx();
    $tdsPayable = tallyLedger($ctx, 'TDS Payable');
    $bank = tallyLedger($ctx, 'Bank');
    $date = now('Asia/Kolkata')->toDateString();

    tallyLogin($ctx['member']);
    $response = $this->post(route('branch.accounting.vouchers.store'), [
        'voucher_type' => 'payment',
        'voucher_date' => $date,
        'narration' => 'TDS deposit u/s 194C',
        'challan_bsr_code' => '0210045',
        'challan_serial_no' => '00482',
        'challan_tender_date' => $date,
        'challan_head' => '0021',
        'lines' => [
            ['gl_ledger_id' => $tdsPayable->id, 'debit_amount' => '15000.00', 'credit_amount' => '0.00'],
            ['gl_ledger_id' => $bank->id, 'debit_amount' => '0.00', 'credit_amount' => '15000.00'],
        ],
    ]);

    $voucher = AccountingVoucher::query()->where('company_id', $ctx['company']->id)->latest('created_at')->firstOrFail();
    $response->assertRedirect(route('branch.accounting.vouchers.show', $voucher));

    expect($voucher->challan_bsr_code)->toBe('0210045')
        ->and($voucher->challan_serial_no)->toBe('00482')
        ->and($voucher->challan_head)->toBe('0021')
        ->and($voucher->challan_tender_date?->toDateString())->toBe($date);

    $this->get(route('branch.accounting.vouchers.show', $voucher))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('voucher.challan_bsr_code', '0210045')
            ->where('voucher.challan_serial_no', '00482')
            ->where('voucher.challan_head', '0021'));
});

test('LEG-BRO-00047 and LEG-BRO-00056 gstr1 report partitions fcm table 4a and rcm table 4b in service and http view', function () {
    $ctx = tallyAccountingCtx();
    $hire1 = tallyCreateLrAndHire($ctx, ['customer_freight' => 50000, 'customer_name' => 'Tata Motors Ltd', 'customer_mobile' => '9800055911']);
    $hire2 = tallyCreateLrAndHire($ctx, ['customer_freight' => 80000, 'customer_name' => 'Reliance Retail Ltd', 'customer_mobile' => '9800055912']);
    $lr1 = $hire1->lorryReceipt()->firstOrFail();
    $lr2 = $hire2->lorryReceipt()->firstOrFail();
    brokerDeliverLr($lr1, $ctx, 'MEMO-GSTR-1');
    brokerDeliverLr($lr2, $ctx, 'MEMO-GSTR-2');

    $gst12 = GstRate::query()->create([
        'id' => (string) str()->uuid(),
        'rate_percent' => '12.000',
        'effective_from' => '2026-04-01',
        'version' => 1,
        'is_active' => true,
    ]);

    $ctx['company']->forceFill([
        'gst_registration_type' => 'regular',
        'tax_liability' => 'fcm',
        'gst_rate_id' => $gst12->id,
    ])->save();

    $invoices = app(BrokerInvoiceService::class);
    $date = now('Asia/Kolkata')->toDateString();
    $fcmInvoice = $invoices->createInvoice($ctx['company']->fresh(), $ctx['branch'], $ctx['member'], [
        'lorry_receipt_ids' => [$lr1->id],
        'billing_customer_party_id' => $lr1->billing_customer_party_id,
        'invoice_date' => $date,
    ]);

    $ctx['company']->forceFill(['tax_liability' => 'rcm', 'gst_rate_id' => null])->save();
    $rcmInvoice = $invoices->createInvoice($ctx['company']->fresh(), $ctx['branch'], $ctx['member'], [
        'lorry_receipt_ids' => [$lr2->id],
        'billing_customer_party_id' => $lr2->billing_customer_party_id,
        'invoice_date' => $date,
    ]);

    $gstr1 = app(AccountingWorkspaceService::class)->gstr1Summary($ctx['company'], $date, $date, $ctx['branch']);
    expect($gstr1['table_4a'])->toHaveCount(1)
        ->and($gstr1['table_4b'])->toHaveCount(1)
        ->and($gstr1['table_4a'][0]['invoice_number'])->toBe($fcmInvoice->invoice_number)
        ->and($gstr1['table_4a'][0]['reverse_charge'])->toBe('No')
        ->and($gstr1['table_4a'][0]['taxable_value'])->toBe('50000.00')
        ->and($gstr1['table_4a'][0]['total_tax'])->toBe('6000.00')
        ->and($gstr1['table_4b'][0]['invoice_number'])->toBe($rcmInvoice->invoice_number)
        ->and($gstr1['table_4b'][0]['reverse_charge'])->toBe('Yes')
        ->and($gstr1['table_4b'][0]['invoice_value'])->toBe('80000.00');

    tallyLogin($ctx['member']);
    $this->get(route('branch.accounting.reports.tax-summary', ['from_date' => $date, 'to_date' => $date]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('accounting/reports/outstanding')
            ->has('gstr1.table_4a', 1)
            ->has('gstr1.table_4b', 1)
            ->where('gstr1.totals.table_4a_tax', '6000.00'));
});

test('LEG-BRO-00048 multi bank ledger selection posts receipts and voucher payments to selected bank account ledger', function () {
    $ctx = tallyAccountingCtx();
    $bankGroup = AccountGroup::query()->where('company_id', $ctx['company']->id)->where('name', 'Bank Accounts')->firstOrFail();

    $hdfcAccount = BankCashAccount::factory()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'account_kind' => 'bank',
        'name' => 'HDFC Current A/c 9876',
    ]);
    $hdfcLedger = app(GlLedgerService::class)->create($ctx['company'], $ctx['member'], [
        'name' => 'HDFC Current A/c 9876',
        'account_group_id' => $bankGroup->id,
        'bank_cash_account_id' => $hdfcAccount->id,
    ]);

    $hire = tallyCreateLrAndHire($ctx, ['customer_freight' => 40000, 'hire_freight' => 25000, 'declaration' => true]);
    $lr = $hire->lorryReceipt()->firstOrFail();
    brokerDeliverLr($lr, $ctx, 'MEMO-MBANK');

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_ids' => [$lr->id],
        'billing_customer_party_id' => $lr->billing_customer_party_id,
        'invoice_date' => now('Asia/Kolkata')->toDateString(),
    ]);

    $payment = app(BrokerInvoiceService::class)->recordPayment($invoice, $ctx['member'], [
        'amount_received' => '40000.00',
        'payment_mode' => 'bank_transfer',
        'bank_cash_account_id' => $hdfcAccount->id,
        'payment_date' => now('Asia/Kolkata')->toDateString(),
    ]);

    $receiptLink = AccountingPostingLink::query()
        ->where('company_id', $ctx['company']->id)
        ->where('source_type', get_class($payment))
        ->where('source_id', $payment->id)
        ->firstOrFail();
    $receiptVoucher = AccountingVoucher::query()->with('lines')->findOrFail($receiptLink->accounting_voucher_id);
    $debitLine = $receiptVoucher->lines->first(fn (AccountingVoucherLine $l) => bccomp((string) $l->debit_amount, '0', 2) === 1);
    expect($debitLine?->gl_ledger_id)->toBe($hdfcLedger->id);

    $trVoucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '15000.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Bank->value,
        'bank_cash_account_id' => $hdfcAccount->id,
        'voucher_date' => now('Asia/Kolkata')->toDateString(),
    ]);
    $trVoucher = app(TransporterVoucherService::class)->transitionStatus($trVoucher, $ctx['member'], VoucherStatus::InProgress);
    app(TransporterVoucherService::class)->transitionStatus($trVoucher, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $trVoucher->bank_cash_account_id ?? brokerCashAccount($ctx)->id,
    ]);

    $payLink = AccountingPostingLink::query()
        ->where('company_id', $ctx['company']->id)
        ->where('source_type', TransporterVoucher::class)
        ->where('source_id', $trVoucher->id)
        ->firstOrFail();
    $payVoucher = AccountingVoucher::query()->with('lines')->findOrFail($payLink->accounting_voucher_id);
    $creditLine = $payVoucher->lines->first(fn (AccountingVoucherLine $l) => bccomp((string) $l->credit_amount, '0', 2) === 1);
    expect($creditLine?->gl_ledger_id)->toBe($hdfcLedger->id);
});

test('LEG-BRO-00049 credit note and debit note post balanced vouchers through accounting voucher endpoint', function () {
    $ctx = tallyAccountingCtx();
    $debtorsGroup = AccountGroup::query()->where('company_id', $ctx['company']->id)->where('name', 'Sundry Debtors')->firstOrFail();
    $hire = tallyCreateLrAndHire($ctx, ['customer_freight' => 50000, 'hire_freight' => 25000, 'declaration' => true]);
    $lr = $hire->lorryReceipt()->firstOrFail();
    brokerDeliverLr($lr, $ctx, 'MEMO-CNDN');

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_ids' => [$lr->id],
        'billing_customer_party_id' => $lr->billing_customer_party_id,
        'invoice_date' => now('Asia/Kolkata')->toDateString(),
    ]);

    $customerLedger = app(GlLedgerService::class)->create($ctx['company'], $ctx['member'], [
        'name' => 'JSW Steel Ledger',
        'account_group_id' => $debtorsGroup->id,
        'party_id' => $lr->billing_customer_party_id,
    ]);
    $freightIncome = tallyLedger($ctx, 'Freight Income');
    $transporterPayable = tallyLedger($ctx, 'Transporter Payables');
    $freightExpense = tallyLedger($ctx, 'Transporter Freight Expense');
    $date = now('Asia/Kolkata')->toDateString();

    tallyLogin($ctx['member']);
    $this->post(route('branch.accounting.vouchers.store'), [
        'voucher_type' => 'credit_note',
        'voucher_date' => $date,
        'narration' => 'Rate difference rebate',
        'lines' => [
            ['gl_ledger_id' => $freightIncome->id, 'debit_amount' => '5000.00', 'credit_amount' => '0.00'],
            ['gl_ledger_id' => $customerLedger->id, 'debit_amount' => '0.00', 'credit_amount' => '5000.00', 'broker_invoice_id' => $invoice->id],
        ],
    ])->assertRedirect();

    $this->post(route('branch.accounting.vouchers.store'), [
        'voucher_type' => 'debit_note',
        'voucher_date' => $date,
        'narration' => 'Damage debit note on transporter',
        'lines' => [
            ['gl_ledger_id' => $transporterPayable->id, 'debit_amount' => '2000.00', 'credit_amount' => '0.00'],
            ['gl_ledger_id' => $freightExpense->id, 'debit_amount' => '0.00', 'credit_amount' => '2000.00'],
        ],
    ])->assertRedirect();

    expect(AccountingVoucher::query()->where('company_id', $ctx['company']->id)->where('voucher_type', 'credit_note')->exists())->toBeTrue()
        ->and(AccountingVoucher::query()->where('company_id', $ctx['company']->id)->where('voucher_type', 'debit_note')->exists())->toBeTrue()
        ->and((string) $invoice->fresh()->balance_due)->toBe('45000.00');
});

test('LEG-BRO-00050 and LEG-BRO-00055 debtors aging categorizes buckets triggers msme alert and renders http view', function () {
    $ctx = tallyAccountingCtx();
    $asOf = '2026-09-19';
    $hire1 = tallyCreateLrAndHire($ctx, ['customer_freight' => 25000, 'customer_name' => 'Fresh Supplies', 'customer_mobile' => '9800055921', 'lr_date' => '2026-09-04']);
    $hire2 = tallyCreateLrAndHire($ctx, ['customer_freight' => 75000, 'customer_name' => 'Overdue MSME Co', 'customer_mobile' => '9800055922', 'lr_date' => '2026-07-21']);
    $lr1 = $hire1->lorryReceipt()->firstOrFail();
    $lr2 = $hire2->lorryReceipt()->firstOrFail();
    brokerDeliverLr($lr1, $ctx, 'MEMO-AGE-1');
    brokerDeliverLr($lr2, $ctx, 'MEMO-AGE-2');

    $invoices = app(BrokerInvoiceService::class);
    $invoices->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_ids' => [$lr1->id],
        'billing_customer_party_id' => $lr1->billing_customer_party_id,
        'invoice_date' => '2026-09-04',
    ]);
    $invoices->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_ids' => [$lr2->id],
        'billing_customer_party_id' => $lr2->billing_customer_party_id,
        'invoice_date' => '2026-07-21',
    ]);

    $aging = app(AccountingWorkspaceService::class)->debtorsAging($ctx['company'], $asOf, $ctx['branch']);
    expect($aging['totals']['total_receivables'])->toBe('100000.00')
        ->and($aging['totals']['total_0_30'])->toBe('25000.00')
        ->and($aging['totals']['total_31_60'])->toBe('75000.00')
        ->and($aging['totals']['total_msme_overdue'])->toBe('75000.00')
        ->and($aging['totals']['msme_alert_customers_count'])->toBe(1);

    tallyLogin($ctx['member']);
    $this->get(route('branch.accounting.reports.outstanding', ['as_of' => $asOf]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('accounting/reports/outstanding')
            ->where('debtors_aging.totals.total_receivables', '100000.00')
            ->where('debtors_aging.totals.msme_alert_customers_count', 1));
});

test('LEG-BRO-00051 and LEG-BRO-00052 bill to bill outstandings and ledger statement view render unfiltered count and filters', function () {
    $ctx = tallyAccountingCtx();
    $hire1 = tallyCreateLrAndHire($ctx, ['customer_freight' => 50000, 'customer_name' => 'Bill Outstandings Co', 'customer_mobile' => '9800055931']);
    $lr1 = $hire1->lorryReceipt()->firstOrFail();
    brokerDeliverLr($lr1, $ctx, 'MEMO-BTB-1');

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_ids' => [$lr1->id],
        'billing_customer_party_id' => $lr1->billing_customer_party_id,
        'invoice_date' => now('Asia/Kolkata')->toDateString(),
    ]);

    $debtorsGroup = AccountGroup::query()->where('company_id', $ctx['company']->id)->where('name', 'Sundry Debtors')->firstOrFail();
    $customerLedger = app(GlLedgerService::class)->create($ctx['company'], $ctx['member'], [
        'name' => 'Bill Outstandings Co Ledger',
        'account_group_id' => $debtorsGroup->id,
        'party_id' => $lr1->billing_customer_party_id,
    ]);

    $ws = app(AccountingWorkspaceService::class);
    $all = $ws->billToBillOutstandings($ctx['company'], $customerLedger);
    $settled = $ws->billToBillOutstandings($ctx['company'], $customerLedger, 'settled');
    expect($all['entity_type'])->toBe('Customer')
        ->and($all['unfiltered_count'])->toBe(1)
        ->and($all['total_billed'])->toBe('50000.00')
        ->and($all['total_pending'])->toBe('50000.00')
        ->and($settled['unfiltered_count'])->toBe(1)
        ->and($settled['bills'])->toHaveCount(0);

    tallyLogin($ctx['member']);
    $this->get(route('branch.accounting.ledgers.show', ['glLedger' => $customerLedger->id, 'status' => 'pending']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('accounting/ledgers/show')
            ->where('bill_to_bill.unfiltered_count', 1)
            ->where('bill_to_bill.bills.0.invoice_number', $invoice->invoice_number));
});

test('LEG-BRO-00053 LEG-BRO-00054 LEG-BRO-00057 balance sheet profit and loss and trial balance http pages render structured totals', function () {
    $ctx = tallyAccountingCtx();
    $cash = tallyLedger($ctx, 'Cash');
    $capital = tallyLedger($ctx, 'Capital');
    $freight = tallyLedger($ctx, 'Freight Income');
    $posting = app(VoucherPostingService::class);
    $date = now('Asia/Kolkata')->toDateString();

    $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Receipt,
        'voucher_date' => $date,
        'source_type' => 'manual',
        'source_id' => 'stmt-cap',
        'posting_purpose' => 'manual',
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '10000.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $capital->id, 'debit_amount' => '0.00', 'credit_amount' => '10000.00'],
    ], $ctx['branch']);

    $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Receipt,
        'voucher_date' => $date,
        'source_type' => 'manual',
        'source_id' => 'stmt-inc',
        'posting_purpose' => 'manual',
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '5000.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $freight->id, 'debit_amount' => '0.00', 'credit_amount' => '5000.00'],
    ], $ctx['branch']);

    tallyLogin($ctx['member']);
    $this->get(route('branch.accounting.reports.balance-sheet', ['as_of' => $date]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('accounting/reports/balance-sheet')
            ->where('report.balanced', true)
            ->where('report.total_assets', '15000.00')
            ->where('report.net_profit', '5000.00'));

    $this->get(route('branch.accounting.reports.profit-and-loss', ['from_date' => $date, 'to_date' => $date]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('accounting/reports/profit-and-loss')
            ->where('report.total_income', '5000.00')
            ->where('report.net_profit', '5000.00'));

    $this->get(route('branch.accounting.reports.trial-balance', ['from_date' => $date, 'to_date' => $date]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('accounting/reports/trial-balance')
            ->where('totals.closing_debit', '15000.00')
            ->where('totals.closing_credit', '15000.00')
            ->where('totals.balanced', true));
});

test('LEG-BRO-00058 and LEG-BRO-00059 voucher create store and show workflows render via http', function () {
    $ctx = tallyAccountingCtx();
    $cash = tallyLedger($ctx, 'Cash');
    $expense = tallyLedger($ctx, 'Vehicle Expenses');
    $date = now('Asia/Kolkata')->toDateString();

    tallyLogin($ctx['member']);
    $this->get(route('branch.accounting.vouchers.create'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('accounting/vouchers/create')
            ->has('voucherTypeOptions')
            ->has('ledgers'));

    $store = $this->post(route('branch.accounting.vouchers.store'), [
        'voucher_type' => 'payment',
        'voucher_date' => $date,
        'narration' => 'Tyre repair',
        'lines' => [
            ['gl_ledger_id' => $expense->id, 'debit_amount' => '2200.00', 'credit_amount' => '0.00', 'narration' => 'Tyre'],
            ['gl_ledger_id' => $cash->id, 'debit_amount' => '0.00', 'credit_amount' => '2200.00', 'narration' => 'Cash'],
        ],
    ]);

    $voucher = AccountingVoucher::query()->where('company_id', $ctx['company']->id)->latest('created_at')->firstOrFail();
    $store->assertRedirect(route('branch.accounting.vouchers.show', $voucher));

    $this->get(route('branch.accounting.vouchers.show', $voucher))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('accounting/vouchers/show')
            ->where('voucher.voucher_number', $voucher->voucher_number)
            ->where('voucher.total_debit', '2200.00')
            ->where('voucher.narration', 'Tyre repair')
            ->has('voucher.lines', 2));
});

test('LEG-BRO-00060 and LEG-BRO-00061 pending invoices lookup endpoint and voucher allocation against invoice reduce balance due', function () {
    $ctx = tallyAccountingCtx();
    $hire = tallyCreateLrAndHire($ctx, ['customer_freight' => 33000, 'customer_name' => 'ABC Ltd', 'customer_mobile' => '9800055941']);
    $lr = $hire->lorryReceipt()->firstOrFail();
    brokerDeliverLr($lr, $ctx, 'MEMO-ALLOC');

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_ids' => [$lr->id],
        'billing_customer_party_id' => $lr->billing_customer_party_id,
        'invoice_date' => now('Asia/Kolkata')->toDateString(),
    ]);

    $debtorsGroup = AccountGroup::query()->where('company_id', $ctx['company']->id)->where('name', 'Sundry Debtors')->firstOrFail();
    $customerLedger = app(GlLedgerService::class)->create($ctx['company'], $ctx['member'], [
        'name' => 'ABC Ltd Ledger',
        'account_group_id' => $debtorsGroup->id,
        'party_id' => $lr->billing_customer_party_id,
    ]);
    $tdsReceivable = tallyLedger($ctx, 'TDS Receivable');

    tallyLogin($ctx['member']);
    $lookup = $this->withCredentials()->getJson(route('branch.accounting.ledgers.pending-invoices', $customerLedger))
        ->assertOk()
        ->json();
    expect($lookup['is_customer'])->toBeTrue()
        ->and($lookup['customer_name'])->toBe('ABC Ltd')
        ->and($lookup['invoices'])->toHaveCount(1)
        ->and($lookup['invoices'][0]['remaining_amount'])->toBe('33000.00');

    $nonCustomerLookup = $this->withCredentials()->getJson(route('branch.accounting.ledgers.pending-invoices', $tdsReceivable))
        ->assertOk()
        ->json();
    expect($nonCustomerLookup['is_customer'])->toBeFalse()
        ->and($nonCustomerLookup['invoices'])->toBe([]);

    $this->post(route('branch.accounting.vouchers.store'), [
        'voucher_type' => 'journal',
        'voucher_date' => now('Asia/Kolkata')->toDateString(),
        'narration' => 'TDS deducted by ABC Ltd',
        'lines' => [
            ['gl_ledger_id' => $tdsReceivable->id, 'debit_amount' => '500.00', 'credit_amount' => '0.00'],
            ['gl_ledger_id' => $customerLedger->id, 'debit_amount' => '0.00', 'credit_amount' => '500.00', 'broker_invoice_id' => $invoice->id],
        ],
    ])->assertRedirect();

    expect((string) $invoice->fresh()->balance_due)->toBe('32500.00');
});

test('LEG-BRO-00062 manual voucher rejects identical debit and credit ledger and create view includes autosuggest and circular warning', function () {
    $ctx = tallyAccountingCtx();
    $cash = tallyLedger($ctx, 'Cash');

    tallyLogin($ctx['member']);
    $this->from(route('branch.accounting.vouchers.create'))
        ->post(route('branch.accounting.vouchers.store'), [
            'voucher_type' => 'contra',
            'voucher_date' => now('Asia/Kolkata')->toDateString(),
            'lines' => [
                ['gl_ledger_id' => $cash->id, 'debit_amount' => '5000.00', 'credit_amount' => '0.00'],
                ['gl_ledger_id' => $cash->id, 'debit_amount' => '0.00', 'credit_amount' => '5000.00'],
            ],
        ])
        ->assertSessionHasErrors('lines');

    $tsx = file_get_contents(resource_path('js/pages/accounting/vouchers/create.tsx'));
    expect($tsx)
        ->toContain('handleAmountFocus')
        ->toContain('Circular Entry Warning');
});

test('LEG-BRO-00063 bank reconciliation computes book balance bank balance and renders inertia brs view', function () {
    $ctx = tallyAccountingCtx();
    $bank = tallyLedger($ctx, 'Bank');
    $cash = tallyLedger($ctx, 'Cash');
    $posting = app(VoucherPostingService::class);
    $date = now('Asia/Kolkata')->toDateString();

    $depositVoucher = $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Contra,
        'voucher_date' => $date,
        'narration' => 'Cash deposit',
        'source_type' => 'manual',
        'source_id' => 'brs-1',
        'posting_purpose' => 'manual',
    ], [
        ['gl_ledger_id' => $bank->id, 'debit_amount' => '10000.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '0.00', 'credit_amount' => '10000.00'],
    ], $ctx['branch']);

    $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Contra,
        'voucher_date' => $date,
        'narration' => 'Cash withdrawal',
        'source_type' => 'manual',
        'source_id' => 'brs-2',
        'posting_purpose' => 'manual',
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '3000.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $bank->id, 'debit_amount' => '0.00', 'credit_amount' => '3000.00'],
    ], $ctx['branch']);

    $ws = app(AccountingWorkspaceService::class);
    $brsBefore = $ws->bankReconciliation($ctx['company'], $bank, $date, $date, $ctx['branch']);
    expect($brsBefore['book_balance'])->toBe('7000.00')
        ->and($brsBefore['uncleared_debits'])->toBe('10000.00')
        ->and($brsBefore['uncleared_credits'])->toBe('3000.00')
        ->and($brsBefore['bank_balance'])->toBe('0.00');

    $depositBankLine = $depositVoucher->lines->firstWhere('gl_ledger_id', $bank->id);
    tallyLogin($ctx['member']);
    $this->post(route('branch.accounting.reports.bank-reconciliation.clear'), [
        'line_id' => $depositBankLine->id,
        'reconciliation_date' => $date,
    ])->assertRedirect();

    $this->get(route('branch.accounting.reports.bank-reconciliation', ['ledger_id' => $bank->id, 'from_date' => $date, 'to_date' => $date]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('accounting/reports/bank-reconciliation')
            ->where('reconciliation.book_balance', '7000.00')
            ->where('reconciliation.uncleared_debits', '0.00')
            ->where('reconciliation.uncleared_credits', '3000.00')
            ->where('reconciliation.bank_balance', '10000.00'));
});

test('LEG-BRO-00064 voucher reversal posts offsetting journal and prevents duplicate reversal or reversing reversal', function () {
    $ctx = tallyAccountingCtx();
    $cash = tallyLedger($ctx, 'Cash');
    $expense = tallyLedger($ctx, 'Transporter Freight Expense');

    $original = app(VoucherPostingService::class)->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Payment,
        'voucher_date' => now('Asia/Kolkata')->toDateString(),
        'narration' => 'Maintenance payment',
        'source_type' => 'manual',
        'source_id' => 'rev-orig-1',
        'posting_purpose' => 'manual',
    ], [
        ['gl_ledger_id' => $expense->id, 'debit_amount' => '5000.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '0.00', 'credit_amount' => '5000.00'],
    ], $ctx['branch']);

    tallyLogin($ctx['member']);
    $this->post(route('branch.accounting.vouchers.reverse', $original), [
        'reason' => 'Wrong expense head',
    ])->assertRedirect();

    $reversal = AccountingVoucher::query()->where('reversal_of_voucher_id', $original->id)->with('lines')->firstOrFail();
    expect($original->fresh()->status)->toBe(AccountingVoucherStatus::Reversed)
        ->and($reversal->voucher_type)->toBe(AccountingVoucherType::Journal)
        ->and((string) $reversal->total_debit)->toBe('5000.00')
        ->and((string) $reversal->lines->firstWhere('gl_ledger_id', $expense->id)?->credit_amount)->toBe('5000.00')
        ->and((string) $reversal->lines->firstWhere('gl_ledger_id', $cash->id)?->debit_amount)->toBe('5000.00');

    $this->post(route('branch.accounting.vouchers.reverse', $original), ['reason' => 'Duplicate'])
        ->assertSessionHasErrors('reason');

    $this->post(route('branch.accounting.vouchers.reverse', $reversal), ['reason' => 'Reverse reversal'])
        ->assertSessionHasErrors('reason');
});

test('LEG-BRO-00065 bank payout csv export streams expected headers and voucher beneficiary details', function () {
    $ctx = tallyAccountingCtx();
    $bank = BankCashAccount::factory()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'account_kind' => 'bank',
        'bank_name' => 'HDFC Bank',
        'account_number' => '50200012345678',
    ]);

    $hire = tallyCreateLrAndHire($ctx, [
        'transporter_name' => 'Fast Express Transporter',
        'beneficiary_id' => 'HDFC0001234_ACCT9876',
        'declaration' => true,
        'hire_freight' => 20000,
    ]);
    $lr = $hire->lorryReceipt()->firstOrFail();

    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '15000.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Bank->value,
        'bank_cash_account_id' => $bank->id,
        'voucher_date' => now('Asia/Kolkata')->toDateString(),
    ]);

    tallyLogin($ctx['member']);
    $response = $this->get(route('branch.broker.vouchers.export-payout', ['status' => 'pending']));
    $response->assertOk();
    expect((string) $response->headers->get('Content-Type'))->toContain('text/csv');

    $csv = $response->streamedContent();
    expect($csv)
        ->toContain('Voucher No')
        ->toContain('Debit Account No')
        ->toContain('Beneficiary Account / ID')
        ->toContain($voucher->voucher_number)
        ->toContain('50200012345678')
        ->toContain('HDFC0001234_ACCT9876')
        ->toContain('Fast Express Transporter')
        ->toContain('15000.00')
        ->toContain($lr->lr_number);
});

test('LEG-BRO-00066 branch profitability filters profit and loss per selected branch vs company scope', function () {
    $ctx = tallyAccountingCtx();
    $branchB = app(CompanyWorkspaceService::class)->createBranch($ctx['company'], 'Pune South');
    $cash = tallyLedger($ctx, 'Cash');
    $freight = tallyLedger($ctx, 'Freight Income');
    $posting = app(VoucherPostingService::class);
    $date = now('Asia/Kolkata')->toDateString();

    $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Receipt,
        'voucher_date' => $date,
        'branch_id' => $ctx['branch']->id,
        'source_type' => 'manual',
        'source_id' => 'branch-a-inc',
        'posting_purpose' => 'manual',
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '20000.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $freight->id, 'debit_amount' => '0.00', 'credit_amount' => '20000.00'],
    ], $ctx['branch']);

    $posting->postManual($ctx['company'], $ctx['owner'], [
        'voucher_type' => AccountingVoucherType::Receipt,
        'voucher_date' => $date,
        'branch_id' => $branchB->id,
        'source_type' => 'manual',
        'source_id' => 'branch-b-inc',
        'posting_purpose' => 'manual',
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '30000.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $freight->id, 'debit_amount' => '0.00', 'credit_amount' => '30000.00'],
    ], $branchB);

    tallyLogin($ctx['owner'], 'owner-secret');
    enterBranchWorkspace($ctx['company'], $ctx['branch'])->assertRedirect();
    $this->get(route('branch.accounting.reports.profit-and-loss', ['report_branch_id' => $ctx['branch']->id, 'from_date' => $date, 'to_date' => $date]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('report.total_income', '20000.00')
            ->has('branches', 2));

    $this->get(route('branch.accounting.reports.profit-and-loss', ['report_branch_id' => $branchB->id, 'from_date' => $date, 'to_date' => $date]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('report.total_income', '30000.00'));

    $this->get(route('branch.accounting.reports.profit-and-loss', ['scope' => 'company', 'from_date' => $date, 'to_date' => $date]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('report.total_income', '50000.00'));
});

test('LEG-BRO-00067 broker settlement statement calculation and print view reflect earnings deductions paid and utr', function () {
    $ctx = tallyAccountingCtx();
    $bank = BankCashAccount::factory()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
    ]);

    $hire = tallyCreateLrAndHire($ctx, [
        'transporter_name' => 'Royal Roadlines',
        'beneficiary_id' => 'HDFC0004321_ACCT5555',
        'declaration' => false,
        'hire_freight' => 35000,
    ]);

    $lr = $hire->lorryReceipt()->firstOrFail();
    brokerDeliverLr($lr, $ctx, 'MEMO-SETL-1');

    $goodsLines = $hire->goodsLines()->get()->map(fn ($line): array => [
        'lr_goods_row_id' => $line->lr_goods_row_id,
        'rate_type' => $line->rate_type->value,
        'rate' => (string) $line->rate,
        'is_fixed_amount' => (bool) $line->is_fixed_amount,
    ])->all();

    app(LorryHireRevisionService::class)->revise($hire->fresh(), $ctx['member'], [
        'goods_lines' => $goodsLines,
        'custom_amounts' => [
            ['description' => 'Detention', 'amount' => '2000.00'],
        ],
        'edit_remark' => 'Detention added after delivery',
    ]);

    app(BrokerAdjustmentService::class)->createShortage($hire, $ctx['member'], [
        'quantity' => '1',
        'rate' => '1500.00',
        'reason' => 'Shortage deduction',
    ]);

    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire->fresh(), $ctx['member'], [
        'amount' => '15000.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Bank->value,
        'bank_cash_account_id' => $bank->id,
        'cash_reference' => 'UTR9988776655',
        'voucher_date' => now('Asia/Kolkata')->toDateString(),
    ]);
    $voucher = app(TransporterVoucherService::class)->transitionStatus($voucher, $ctx['member'], VoucherStatus::InProgress);
    app(TransporterVoucherService::class)->transitionStatus($voucher, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $voucher->bank_cash_account_id ?? brokerCashAccount($ctx)->id,
    ]);

    // 35000 base hire + 2000 custom = 37000; TDS 1% of 35000 = 350; minus 1500 shortage = 35150 net_payable; minus 15000 paid = 20150 due.
    tallyLogin($ctx['member']);
    $this->get(route('branch.broker.lorry-hires.show', $hire))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('lorryHire.transporter_name', 'Royal Roadlines')
            ->where('lorryHire.transporter_beneficiary', 'HDFC0004321_ACCT5555')
            ->where('lorryHire.freight_total', '35000.00')
            ->where('lorryHire.custom_amounts_total', '2000.00')
            ->where('lorryHire.tds_amount', '350.00')
            ->where('lorryHire.net_payable', '35150.00')
            ->where('lorryHire.paid_voucher_amount', '15000.00')
            ->where('lorryHire.remaining_payable', '20150.00')
            ->where('lorryHire.vouchers.0.reference_number', 'UTR9988776655'));

    $this->get(route('branch.broker.lorry-hires.print', $hire))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('broker/lorry-hires/print')
            ->where('lorryHire.lr_number', $lr->lr_number)
            ->where('lorryHire.remaining_payable', '20150.00'));
});
