<?php

declare(strict_types=1);

/**
 * Batch P2 — Partload Accounting & Vouchers Legacy Parity Suite (62 executable scenarios).
 *
 * Covers legacy Partload Accounting & Voucher tests (LEG-PAR-01044..01101, 01103, 01139, 01216..01217):
 * - EntityAccountLinkerTest.php: test_enable_disable_preserves_history
 * - TrialBalanceReportTest.php: test_trial_balance_totals_match
 * - AccountingEventPostingTest.php: test_paid_bilty_posts_receipt_advance_and_cash_cartage,
 *   test_bilty_edit_reposts_only_the_changed_event, test_cancelled_or_deleted_bilty_reverses_all_postings,
 *   test_to_pay_bilty_and_paid_bilty_without_mode_do_not_post_receipts, test_bilty_for_party_without_accounting_uses_unlinked_debtors,
 *   test_inward_posts_crossing_only_for_forward_rows, test_challan_settlement_is_itemised_and_nets_to_total,
 *   test_posting_into_closed_year_raises_validation_error, test_documents_post_only_to_their_own_company_ledgers,
 *   test_source_link_is_unique_per_document_and_event, test_balance_check_uses_exact_paise
 * - QuickStoreAccountingTest.php: test_party_quick_store_creates_ledger_account_when_considered_for_accounting,
 *   test_party_quick_store_skips_ledger_account_by_default, test_agent_quick_store_creates_ledger_account_when_considered_for_accounting,
 *   test_agent_quick_store_skips_ledger_account_by_default, test_quick_store_rejects_invalid_consider_for_accounting_value
 * - OperationalBridgeTest.php: test_invoice_posts_when_party_accounting_enabled,
 *   test_invoice_for_party_without_accounting_posts_to_unlinked_debtors
 * - ChartOfAccountsServiceTest.php: test_seeds_default_groups_and_system_accounts
 * - FinancialYearServiceTest.php: test_ensure_current_auto_creates_indian_financial_year,
 *   test_ensure_current_marks_existing_year_as_current, test_past_financial_year_stays_open_until_closed_manually,
 *   test_closed_year_rejects_postings_and_can_be_reopened, test_for_date_auto_creates_year_for_voucher_date
 * - AccountingReportsTest.php: test_reports_reconcile_with_posted_documents,
 *   test_branch_filter_limits_report_figures, test_every_report_page_renders
 * - AccountingAuditTrailTest.php: test_voucher_show_links_back_to_source_document,
 *   test_reversal_details_are_recorded_and_shown, test_document_show_page_lists_vouchers_for_accounting_users_only
 * - ManualVoucherTemplateTest.php: test_create_page_offers_templates_with_default_ledgers,
 *   test_template_voucher_posts_with_manual_event_key, test_unbalanced_template_voucher_is_rejected,
 *   test_unknown_template_is_rejected, test_system_voucher_cannot_be_cancelled_or_reversed_manually
 * - VoucherServiceTest.php: test_posts_balanced_voucher_and_rejects_unbalanced,
 *   test_rejects_inactive_and_cross_company_accounts, test_cancel_and_reverse_preserve_history,
 *   test_duplicate_voucher_number_rejected
 * - AccountingIntegrityTest.php: test_clean_company_has_no_issues, test_audit_detects_missing_stale_and_orphan_postings,
 *   test_audit_detects_duplicates_unbalanced_mismatch_fy_and_cross_company_accounts,
 *   test_reconcile_dry_run_changes_nothing_and_commit_fixes_issues, test_reconcile_event_filter_only_touches_that_event,
 *   test_reconcile_migrates_legacy_payment_and_receipt_vouchers, test_audit_and_reconcile_commands_run,
 *   test_health_page_lists_checks
 * - MainChallanAccountingTest.php: test_store_saves_edited_charges_and_posts_itemised_settlement,
 *   test_negative_total_leaves_agent_in_credit, test_no_voucher_without_agent,
 *   test_update_without_changes_keeps_existing_voucher, test_update_reverses_previous_voucher_and_posts_new_total,
 *   test_destroy_soft_deletes_and_reverses_voucher, test_main_challan_cannot_settle_challan_already_settled_with_agent,
 *   test_challan_cannot_settle_with_agent_once_main_challan_settles_it, test_print_shows_total_with_account_name
 * - VoucherIndexFilterTest.php: test_vouchers_index_redirects_to_accounting_module
 * - VoucherShowTest.php: test_user_with_view_permission_is_redirected_to_accounting_vouchers
 * - AccountingModuleTest.php: test_bank_account_crud_creates_chart_account, test_legacy_voucher_routes_redirect_to_accounting
 * (LEG-PAR-01102 BuildsAccountingContext helper trait is NOT_APPLICABLE.)
 */

use App\Domains\Accounting\AccountingActivationLifecycleService;
use App\Domains\Accounting\AccountingPeriodService;
use App\Domains\Accounting\AccountingReconciliationService;
use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Accounting\ChartOfAccountsBootstrapService;
use App\Domains\Accounting\Enums\AccountingPeriodStatus;
use App\Domains\Accounting\Enums\AccountingPostingStatus;
use App\Domains\Accounting\Enums\AccountingVoucherStatus;
use App\Domains\Accounting\Enums\AccountingVoucherType;
use App\Domains\Accounting\Enums\AccountNature;
use App\Domains\Accounting\Exceptions\AccountingDomainException;
use App\Domains\Accounting\GlLedgerService;
use App\Domains\Accounting\VoucherPostingService;
use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Master\BankCash\BankCashAccountService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Delivery\PartloadDeliveryReceiptService;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadDeliveryPaymentMode;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Enums\PartloadMainChallanStatus;
use App\Domains\Partload\MainChallan\PartloadMainChallanService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\AccountGroup;
use App\Models\AccountingPeriod;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\AccountingVoucherLine;
use App\Models\BankCashAccount;
use App\Models\BrokerInvoice;
use App\Models\CustomerWebSession;
use App\Models\GlLedger;
use App\Models\GstRate;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadDeliveryReceipt;
use App\Models\PartloadMainChallan;
use App\Models\Party;
use App\Models\State;
use App\Models\User;
use App\Support\Audit\AuditEntry;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\GstRateSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/PartloadHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    (new GstRateSeeder)->run();
    partloadGrantPermissions();

    foreach ([
        PermissionCodes::PLATFORM_VIEW,
        PermissionCodes::PLATFORM_CREATE,
        PermissionCodes::PLATFORM_EDIT,
        PermissionCodes::PLATFORM_DELETE,
        PermissionCodes::LR_EDIT,
        PermissionCodes::LR_DELETE,
        PermissionCodes::LR_CANCEL,
        PermissionCodes::PARTLOAD_DR_EDIT,
        PermissionCodes::PARTLOAD_DR_DELETE,
        PermissionCodes::INVOICE_VIEW,
        PermissionCodes::INVOICE_CREATE,
        PermissionCodes::INVOICE_EDIT,
        PermissionCodes::INVOICE_CANCEL,
        PermissionCodes::MASTERS_VIEW,
        PermissionCodes::MASTERS_CREATE,
        PermissionCodes::MASTERS_EDIT,
        PermissionCodes::MASTERS_MANAGE,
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
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    TenantContextHolder::clear();
});

function parAccToday(): string
{
    return now('Asia/Kolkata')->toDateString();
}

function parAccSetTenant(array $ctx): void
{
    TenantContextHolder::inject(new TenantContext(
        companyId: $ctx['company']->id,
        branchId: $ctx['branch']->id,
        ownerId: (string) $ctx['company']->owner_user_id,
    ));
}

function parAccWorkspace(bool $withAccounting = true): array
{
    $addons = $withAccounting ? ['accounting'] : [];
    $ctx = partloadWorkspace($addons);

    if ($withAccounting) {
        app(AccountingWorkspaceService::class)->bootstrap($ctx['company']);
        app(AccountingActivationLifecycleService::class)->activateCutover(
            $ctx['company']->fresh(),
            $ctx['owner'],
            null,
            $ctx['branch'],
        );
    }

    $ctx['cashAccount'] = BankCashAccount::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'account_kind' => 'cash',
        'name' => 'Drawer Cash '.Str::upper(Str::random(4)),
        'is_active' => true,
    ]);

    parAccSetTenant($ctx);

    return $ctx;
}

function parAccActAsBranch(array $ctx, User $actor): void
{
    partloadActAsBranch($ctx, $actor);
}

function parAccActAsOwner(array $ctx): void
{
    test()->withoutMiddleware(PreventRequestForgery::class);
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['owner']->id)->delete();
    test()->actingAs($ctx['owner']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedManagementSession($ctx['company']);
}

function parAccLedger(array $ctx, string $name): GlLedger
{
    return GlLedger::query()
        ->where('company_id', $ctx['company']->id)
        ->where('name', $name)
        ->whereNull('deleted_at')
        ->firstOrFail();
}

function parAccGroup(array $ctx, string $name): AccountGroup
{
    return AccountGroup::query()
        ->where('company_id', $ctx['company']->id)
        ->where('name', $name)
        ->whereNull('deleted_at')
        ->firstOrFail();
}

function parAccBilty(array $ctx, PartloadFreightPaymentTerm $term = PartloadFreightPaymentTerm::Paid, array $overrides = []): LorryReceipt
{
    parAccSetTenant($ctx);

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], array_merge([
        'workflow_context' => LrWorkflowContext::Partload->value,
        'lr_date' => parAccToday(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $ctx['customer']->id,
        'consignor_party_id' => $ctx['customer']->id,
        'consignee_party_id' => $ctx['customer']->id,
        'freight_payment_term' => $term->value,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Cartons',
            'package_count' => 5,
            'actual_weight' => 500,
            'charged_weight' => 500,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 1500,
            'freight_amount' => 1500,
        ]],
    ], $overrides));

    return $lr->fresh();
}

/**
 * @param  list<string>  $lorryReceiptIds
 * @param  array<string, mixed>  $overrides
 */
function parAccFtlInvoice(array $ctx, array $lorryReceiptIds, array $overrides = []): BrokerInvoice
{
    parAccSetTenant($ctx);
    tripGrant('customer.admin', PermissionCodes::INVOICE_CREATE);

    LorryReceipt::query()
        ->whereIn('id', $lorryReceiptIds)
        ->where('company_id', $ctx['company']->id)
        ->update([
            'status' => LrStatus::Delivered->value,
            'delivered_at' => now(),
        ]);

    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($ctx['company']);

    return $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], array_merge([
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => $lorryReceiptIds,
        'invoice_date' => parAccToday(),
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
    ], $overrides));
}

function parAccVoucherNet(AccountingVoucher $voucher, string $ledgerId): string
{
    $voucher->loadMissing('lines');
    $net = '0.00';
    foreach ($voucher->lines->where('gl_ledger_id', $ledgerId) as $line) {
        $net = bcadd($net, bcsub((string) $line->debit_amount, (string) $line->credit_amount, 2), 2);
    }

    return $net;
}

function parAccPostedLink(string $sourceType, string $sourceId, string $purpose): ?AccountingPostingLink
{
    return AccountingPostingLink::query()
        ->where('source_type', $sourceType)
        ->where('source_id', $sourceId)
        ->where('posting_purpose', $purpose)
        ->where('status', AccountingPostingStatus::Posted->value)
        ->first();
}

function parAccAgentParty(array $ctx, string $name = 'Settlement Agent'): Party
{
    $pan = 'AABCS'.random_int(1000, 9999).'E';

    return app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: $ctx['branch'],
        attributes: [
            'name' => $name.' '.Str::upper(Str::random(4)),
            'contact_number' => '98111'.random_int(10000, 99999),
            'pan' => $pan,
            'state' => 'MH',
            'city' => 'Mumbai',
            'is_gst_applicable' => false,
        ],
        roles: [
            ['role' => PartyRoleType::Customer->value],
            [
                'role' => PartyRoleType::Transporter->value,
                'attributes' => [
                    'pan' => $pan,
                    'pan_status' => 'active',
                    'declaration' => true,
                    'tds_percentage' => '1.00',
                    'goods_vehicles_count' => 2,
                ],
            ],
        ],
        remark: 'Agent settlement party',
    );
}

function parAccEnableGst(array $ctx): void
{
    State::query()->firstOrCreate(
        ['code' => 'MH'],
        ['id' => (string) Str::uuid(), 'name' => 'Maharashtra', 'gst_code' => '27', 'country_code' => 'IN', 'is_active' => true],
    );
    $rate = GstRate::query()->where('rate_percent', '18.000')->first()
        ?? GstRate::query()->firstOrFail();

    $ctx['company']->forceFill([
        'gst_registration_type' => GstRegistrationType::Regular,
        'tax_liability' => TaxLiability::Fcm,
        'gstin' => '27AABCU9603R1ZM',
        'state' => 'MH',
        'gst_rate_id' => $rate->id,
        'gst_rate_snapshot' => $rate->toSnapshot(),
    ])->save();
}

// =============================================================================
// 1. Chart of Accounts, Entity Ledger Linking & Quick Store (01044, 01057-01064, 01216)
// =============================================================================

test('LEG-PAR-01044 linked party GL ledger deactivation preserves posted voucher history', function (): void {
    $ctx = parAccWorkspace();
    $debtors = parAccGroup($ctx, 'Sundry Debtors');

    $ledger = app(GlLedgerService::class)->create($ctx['company'], $ctx['member'], [
        'name' => 'ABC Transport Ledger',
        'account_group_id' => $debtors->id,
        'party_id' => $ctx['customer']->id,
    ]);

    expect($ledger->is_active)->toBeTrue()
        ->and($ledger->party_id)->toBe($ctx['customer']->id)
        ->and($ledger->accountGroup->name)->toBe('Sundry Debtors');

    $cash = parAccLedger($ctx, 'Cash');
    $voucher = app(VoucherPostingService::class)->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Journal,
        'voucher_date' => parAccToday(),
        'branch_id' => $ctx['branch']->id,
        'narration' => 'Linked party balance',
    ], [
        ['gl_ledger_id' => $ledger->id, 'debit_amount' => '100.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '0.00', 'credit_amount' => '100.00'],
    ], $ctx['branch']);

    $ledger->forceFill(['is_active' => false])->save();

    expect($ledger->fresh()->is_active)->toBeFalse()
        ->and(GlLedger::query()->whereKey($ledger->id)->exists())->toBeTrue()
        ->and(AccountingVoucherLine::query()->where('accounting_voucher_id', $voucher->id)->where('gl_ledger_id', $ledger->id)->exists())->toBeTrue();

    expect(fn () => app(VoucherPostingService::class)->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Journal,
        'voucher_date' => parAccToday(),
    ], [
        ['gl_ledger_id' => $ledger->id, 'debit_amount' => '50.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '0.00', 'credit_amount' => '50.00'],
    ], $ctx['branch']))->toThrow(ValidationException::class);
});

test('LEG-PAR-01064 chart of accounts bootstrap seeds defaults idempotently', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::Partload->value], ['accounting']);
    $bootstrap = app(ChartOfAccountsBootstrapService::class);

    $first = $bootstrap->ensureDefaults($ctx['company']);
    expect($first['groups'])->toBeGreaterThan(0)
        ->and($first['ledgers'])->toBeGreaterThan(0);

    $debtors = AccountGroup::query()->where('company_id', $ctx['company']->id)->where('name', 'Sundry Debtors')->first();
    $cash = GlLedger::query()->where('company_id', $ctx['company']->id)->where('name', 'Cash')->first();

    expect($debtors)->not->toBeNull()
        ->and($cash)->not->toBeNull()
        ->and($cash->accountGroup->nature)->toBe(AccountNature::Asset);

    $systemCount = GlLedger::query()->where('company_id', $ctx['company']->id)->where('is_system', true)->count();

    $second = $bootstrap->ensureDefaults($ctx['company']);
    expect($second['groups'])->toBe(0)
        ->and($second['ledgers'])->toBe(0)
        ->and(GlLedger::query()->where('company_id', $ctx['company']->id)->where('is_system', true)->count())->toBe($systemCount);
});

test('LEG-PAR-01057 LEG-PAR-01058 LEG-PAR-01059 LEG-PAR-01060 LEG-PAR-01061 party quick store and GL ledger quick create behavior', function (): void {
    $ctx = parAccWorkspace();
    $debtors = parAccGroup($ctx, 'Sundry Debtors');
    $creditors = parAccGroup($ctx, 'Sundry Creditors');

    parAccActAsBranch($ctx, $ctx['member']);
    $beforeLedgerCount = GlLedger::query()->where('company_id', $ctx['company']->id)->count();

    // LEG-PAR-01058: quick party create does not implicitly create extra GL ledgers
    $plainPartyRes = $this->postJson(route('branch.parties.store'), [
        'name' => 'Plain Party Co',
        'contact_number' => '9876543210',
        'state' => 'MH',
        'city' => 'Mumbai',
        'roles' => [['role' => PartyRoleType::Customer->value]],
    ])->assertCreated();
    expect(GlLedger::query()->where('company_id', $ctx['company']->id)->count())->toBe($beforeLedgerCount);

    // LEG-PAR-01057: creating explicit GL ledger via quick-store links cleanly under Sundry Debtors
    parAccActAsBranch($ctx, $ctx['member']);
    $quickLedger = $this->postJson(route('branch.accounting.ledgers.quick-store'), [
        'name' => $plainPartyRes->json('data.name').' Ledger',
        'account_group_id' => $debtors->id,
    ])->assertCreated()
        ->assertJsonPath('data.name', 'Plain Party Co Ledger');

    $createdLedger = GlLedger::query()->findOrFail($quickLedger->json('data.id'));
    expect($createdLedger->account_group_id)->toBe($debtors->id)
        ->and($createdLedger->is_active)->toBeTrue();

    // LEG-PAR-01059 & LEG-PAR-01060: transporter/agent party store skips GL by default, supports quick GL under Creditors
    parAccActAsBranch($ctx, $ctx['member']);
    $agentRes = $this->postJson(route('branch.parties.store'), [
        'name' => 'Quick Transporter Agent',
        'contact_number' => '9876543211',
        'pan' => 'AABCT9988E',
        'state' => 'MH',
        'city' => 'Pune',
        'roles' => [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => [
                'pan' => 'AABCT9988E',
                'pan_status' => 'active',
                'declaration' => true,
                'tds_percentage' => '1.00',
                'goods_vehicles_count' => 2,
            ],
        ]],
    ])->assertCreated();
    expect(GlLedger::query()->where('company_id', $ctx['company']->id)->where('party_id', $agentRes->json('data.id'))->exists())->toBeFalse();

    parAccActAsBranch($ctx, $ctx['member']);
    $agentLedgerRes = $this->postJson(route('branch.accounting.ledgers.quick-store'), [
        'name' => 'Quick Transporter Agent',
        'account_group_id' => $creditors->id,
    ])->assertCreated();
    expect(GlLedger::query()->findOrFail($agentLedgerRes->json('data.id'))->nature)->toBe(AccountNature::Liability);

    // LEG-PAR-01061: invalid account_group_id or blank name rejected with 422
    parAccActAsBranch($ctx, $ctx['member']);
    $this->postJson(route('branch.accounting.ledgers.quick-store'), [
        'name' => '',
        'account_group_id' => 'not-a-uuid',
    ])->assertStatus(422)->assertJsonValidationErrors(['name', 'account_group_id']);
});

test('LEG-PAR-01216 bank cash account CRUD automatically creates and syncs linked GL chart account when accounting is active', function (): void {
    $ctx = parAccWorkspace();
    parAccActAsBranch($ctx, $ctx['member']);

    $res = $this->postJson(route('branch.bank-cash.store'), [
        'account_kind' => 'bank',
        'name' => 'HDFC Current',
        'bank_name' => 'HDFC',
        'account_number' => '1234567890',
        'ifsc' => 'HDFC0001234',
        'is_active' => true,
    ])->assertCreated();

    $bank = BankCashAccount::query()->findOrFail($res->json('data.id'));
    $ledger = GlLedger::query()
        ->where('company_id', $ctx['company']->id)
        ->where('bank_cash_account_id', $bank->id)
        ->first();

    expect($ledger)->not->toBeNull()
        ->and($ledger->accountGroup->name)->toBe('Bank Accounts')
        ->and($ledger->nature)->toBe(AccountNature::Asset)
        ->and($ledger->is_active)->toBeTrue();

    app(BankCashAccountService::class)->update($ctx['owner'], $bank, ['is_active' => false], 'Deactivate bank');
    expect($ledger->fresh()->is_active)->toBeFalse();
});

test('LEG-PAR-01062 LEG-PAR-01063 partload invoice posts to Customer Receivables control account with GST split', function (): void {
    $ctx = parAccWorkspace();
    parAccEnableGst($ctx);

    $lr = parAccBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $invoice = parAccFtlInvoice($ctx, [$lr->id]);

    $link = parAccPostedLink(BrokerInvoice::class, $invoice->id, 'invoice_issued');
    expect($link)->not->toBeNull();

    $voucher = AccountingVoucher::query()->with('lines')->findOrFail($link->accounting_voucher_id);
    $receivables = parAccLedger($ctx, 'Customer Receivables');
    $freightIncome = parAccLedger($ctx, 'Freight Income');

    expect($voucher->lines->count())->toBeGreaterThanOrEqual(2)
        ->and((string) $voucher->total_debit)->toBe((string) $voucher->total_credit)
        ->and(parAccVoucherNet($voucher, $receivables->id))->toBe((string) $invoice->invoice_total)
        ->and(parAccVoucherNet($voucher, $freightIncome->id))->toBe('-'.number_format((float) $invoice->taxable_total, 2, '.', ''))
        ->and(GlLedger::query()->where('company_id', $ctx['company']->id)->where('party_id', $ctx['customer']->id)->exists())->toBeFalse();
});

// =============================================================================
// 2. Trial Balance & Financial Year Service (01045, 01065-01069)
// =============================================================================

test('LEG-PAR-01045 trial balance totals match across posted opening entries', function (): void {
    $ctx = parAccWorkspace();
    $cash = parAccLedger($ctx, 'Cash');
    $capital = parAccLedger($ctx, 'Capital');

    app(VoucherPostingService::class)->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Journal,
        'voucher_date' => parAccToday(),
        'branch_id' => $ctx['branch']->id,
        'narration' => 'Opening capital',
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '5000.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $capital->id, 'debit_amount' => '0.00', 'credit_amount' => '5000.00'],
    ], $ctx['branch']);

    $rows = app(AccountingWorkspaceService::class)->trialBalance(
        $ctx['company'],
        CarbonImmutable::now('Asia/Kolkata')->startOfMonth()->toDateString(),
        parAccToday(),
        $ctx['branch'],
    );

    $debit = array_reduce($rows, fn (string $c, array $r): string => bcadd($c, $r['closing_debit'], 2), '0.00');
    $credit = array_reduce($rows, fn (string $c, array $r): string => bcadd($c, $r['closing_credit'], 2), '0.00');

    expect($debit)->toBe($credit)
        ->and($debit)->toBe('5000.00');
});

test('LEG-PAR-01065 LEG-PAR-01066 LEG-PAR-01067 LEG-PAR-01068 LEG-PAR-01069 accounting financial year lifecycle', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-17 10:00:00', 'Asia/Kolkata'));

    $ctx = tripWorkspace([SubscriptionModule::Partload->value], ['accounting']);
    $periods = app(AccountingPeriodService::class);

    // 01065: ensureCurrentFinancialYear creates Indian Apr-Mar FY 2026-27
    $current = $periods->ensureCurrentFinancialYear($ctx['company'], CarbonImmutable::parse('2026-09-17', 'Asia/Kolkata'));
    expect($current->label)->toBe('2026-27')
        ->and($current->starts_on->toDateString())->toBe('2026-04-01')
        ->and($current->ends_on->toDateString())->toBe('2027-03-31')
        ->and($current->status)->toBe(AccountingPeriodStatus::Open);

    // 01066: idempotent retrieval of existing FY
    $again = $periods->ensureCurrentFinancialYear($ctx['company'], CarbonImmutable::parse('2026-09-17', 'Asia/Kolkata'));
    expect($again->id)->toBe($current->id)
        ->and(AccountingPeriod::query()->where('company_id', $ctx['company']->id)->where('label', '2026-27')->count())->toBe(1);

    // 01069 & 01067: periodForDate auto-creates 2025-26 and past FY remains Open until manually closed
    $past = $periods->periodForDate($ctx['company'], '2025-06-15');
    expect($past->label)->toBe('2025-26')
        ->and($past->starts_on->toDateString())->toBe('2025-04-01')
        ->and($past->ends_on->toDateString())->toBe('2026-03-31')
        ->and($past->status)->toBe(AccountingPeriodStatus::Open);
    $periods->assertOpenForPosting($past);

    // 01068: closing FY rejects postings and reopening restores posting
    $closed = $periods->close($past, $ctx['owner'], 'FY audit lock');
    expect($closed->status)->toBe(AccountingPeriodStatus::Closed)
        ->and($closed->closed_by_user_id)->toBe($ctx['owner']->id)
        ->and($closed->closed_at)->not->toBeNull();

    expect(fn () => $periods->assertOpenForPosting($closed))->toThrow(AccountingDomainException::class);

    $reopened = $periods->reopen($closed, $ctx['owner'], 'Tax adjustment');
    expect($reopened->status)->toBe(AccountingPeriodStatus::Open)
        ->and($reopened->closed_by_user_id)->toBeNull()
        ->and($reopened->closed_at)->toBeNull();
    $periods->assertOpenForPosting($reopened);
});

// =============================================================================
// 3. Partload Operational Accounting Events (01046-01056)
// =============================================================================

test('LEG-PAR-01046 LEG-PAR-01047 LEG-PAR-01048 LEG-PAR-01049 LEG-PAR-01050 paid bilty store, edit, payment-term switch, cancel and delete sync GL', function (): void {
    $ctx = parAccWorkspace();

    // 01046: Paid bilty posts Cash Dr / Freight Income Cr
    $paid = parAccBilty($ctx, PartloadFreightPaymentTerm::Paid);
    $paidLink = parAccPostedLink(LorryReceipt::class, $paid->id, 'partload_paid_booking');
    expect($paidLink)->not->toBeNull();

    $paidVoucher = AccountingVoucher::query()->with('lines')->findOrFail($paidLink->accounting_voucher_id);
    $cash = parAccLedger($ctx, 'Cash');
    $freightIncome = parAccLedger($ctx, 'Freight Income');

    expect($paidVoucher->voucher_type)->toBe(AccountingVoucherType::Receipt)
        ->and(parAccVoucherNet($paidVoucher, $cash->id))->toBe('1500.00')
        ->and(parAccVoucherNet($paidVoucher, $freightIncome->id))->toBe('-1500.00');

    // 01047: Non-financial update keeps existing voucher; freight change reverses old & posts new
    app(LorryReceiptService::class)->update($paid->fresh(['goodsRows']), $ctx['member'], [
        'lr_date' => parAccToday(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $ctx['customer']->id,
        'consignor_party_id' => $ctx['customer']->id,
        'consignee_party_id' => $ctx['customer']->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::Paid->value,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Updated note only',
            'package_count' => 5,
            'actual_weight' => 500,
            'charged_weight' => 500,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 1500,
            'freight_amount' => 1500,
        ]],
    ]);
    expect(parAccPostedLink(LorryReceipt::class, $paid->id, 'partload_paid_booking')?->accounting_voucher_id)
        ->toBe($paidVoucher->id);

    app(LorryReceiptService::class)->update($paid->fresh(['goodsRows']), $ctx['member'], [
        'lr_date' => parAccToday(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $ctx['customer']->id,
        'consignor_party_id' => $ctx['customer']->id,
        'consignee_party_id' => $ctx['customer']->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::Paid->value,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Cartons',
            'package_count' => 5,
            'actual_weight' => 500,
            'charged_weight' => 500,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 1800,
            'freight_amount' => 1800,
        ]],
    ]);

    expect($paidVoucher->fresh()->status)->toBe(AccountingVoucherStatus::Reversed);
    $revisedVoucherId = parAccPostedLink(LorryReceipt::class, $paid->id, 'partload_paid_booking')?->accounting_voucher_id;
    expect($revisedVoucherId)->not->toBe($paidVoucher->id);
    $revisedVoucher = AccountingVoucher::query()->with('lines')->findOrFail($revisedVoucherId);
    expect(parAccVoucherNet($revisedVoucher, $cash->id))->toBe('1800.00');

    // 01048 (part 1): Switching Paid -> TBB reverses active Paid voucher without reposting
    app(LorryReceiptService::class)->update($paid->fresh(['goodsRows']), $ctx['member'], [
        'lr_date' => parAccToday(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $ctx['customer']->id,
        'consignor_party_id' => $ctx['customer']->id,
        'consignee_party_id' => $ctx['customer']->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::ToBeBilled->value,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Cartons',
            'package_count' => 5,
            'actual_weight' => 500,
            'charged_weight' => 500,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 1800,
            'freight_amount' => 1800,
        ]],
    ]);
    expect($revisedVoucher->fresh()->status)->toBe(AccountingVoucherStatus::Reversed)
        ->and(parAccPostedLink(LorryReceipt::class, $paid->id, 'partload_paid_booking'))->toBeNull();

    // 01048 (part 2 & 3): Cancel and SoftDelete reverse Paid booking vouchers
    $cancelled = parAccBilty($ctx, PartloadFreightPaymentTerm::Paid);
    $cancelVoucherId = parAccPostedLink(LorryReceipt::class, $cancelled->id, 'partload_paid_booking')?->accounting_voucher_id;
    app(LorryReceiptService::class)->cancel($cancelled->fresh(), $ctx['member'], 'Cancelled by consignor');
    expect(AccountingVoucher::query()->findOrFail($cancelVoucherId)->status)->toBe(AccountingVoucherStatus::Reversed)
        ->and(parAccPostedLink(LorryReceipt::class, $cancelled->id, 'partload_paid_booking'))->toBeNull();

    $deleted = parAccBilty($ctx, PartloadFreightPaymentTerm::Paid);
    $deleteVoucherId = parAccPostedLink(LorryReceipt::class, $deleted->id, 'partload_paid_booking')?->accounting_voucher_id;
    app(LorryReceiptService::class)->softDelete($deleted->fresh(), $ctx['member'], 'Duplicate entry');
    expect(AccountingVoucher::query()->findOrFail($deleteVoucherId)->status)->toBe(AccountingVoucherStatus::Reversed)
        ->and(parAccPostedLink(LorryReceipt::class, $deleted->id, 'partload_paid_booking'))->toBeNull();

    // 01049: To Pay & TBB bilties do not post Paid Receipt voucher on store
    $toPay = parAccBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $tbb = parAccBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    expect(parAccPostedLink(LorryReceipt::class, $toPay->id, 'partload_paid_booking'))->toBeNull()
        ->and(parAccPostedLink(LorryReceipt::class, $tbb->id, 'partload_paid_booking'))->toBeNull();

    // 01050: Party without individual GlLedger uses Customer Receivables control account on Invoice
    $inv = parAccFtlInvoice($ctx, [$tbb->id]);
    $invVoucher = AccountingVoucher::query()->with('lines')->findOrFail(
        parAccPostedLink(BrokerInvoice::class, $inv->id, 'invoice_issued')->accounting_voucher_id
    );
    expect(parAccVoucherNet($invVoucher, parAccLedger($ctx, 'Customer Receivables')->id))->toBe('1500.00');
});

test('LEG-PAR-01051 LEG-PAR-01052 partload inward forward challan crossing and delivery receipt settlement post balanced GL', function (): void {
    $ctx = parAccWorkspace();
    $agent = parAccAgentParty($ctx, 'Crossing Agent');

    $lr = parAccBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'challan_date' => parAccToday(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
        'to_account_party_id' => $agent->id,
        'crossing_freight' => 500,
        'labour_charge' => 100,
        'truck_freight' => 1200,
        'cash_received' => 300,
        'cash_payment' => 50,
        'dispatch' => true,
    ]);

    // 01052: Itemised challan agent settlement voucher nets to challan total_amount
    $challanLink = parAccPostedLink(PartloadChallan::class, $challan->id, 'partload_challan_dispatched');
    expect($challanLink)->not->toBeNull();
    $challanVoucher = AccountingVoucher::query()->with('lines')->findOrFail($challanLink->accounting_voucher_id);
    $agentLedger = GlLedger::query()->where('company_id', $ctx['company']->id)->where('party_id', $agent->id)->firstOrFail();

    // to_pay (1500) + crossing (0; booking-only — no crossing lines) - labour (100) - truck (1200) + cash_payment (50) - cash_received (300) = -50.00
    expect((string) $challan->fresh()->total_amount)->toBe('-50.00')
        ->and(parAccVoucherNet($challanVoucher, $agentLedger->id))->toBe('-50.00')
        ->and(parAccVoucherNet($challanVoucher, parAccLedger($ctx, 'Freight Income')->id))->toBe('-1500.00')
        ->and(parAccVoucherNet($challanVoucher, parAccLedger($ctx, 'Loading and Unloading Expenses')->id))->toBe('100.00')
        ->and(parAccVoucherNet($challanVoucher, parAccLedger($ctx, 'Transporter Freight Expense')->id))->toBe('1200.00')
        ->and(parAccVoucherNet($challanVoucher, parAccLedger($ctx, 'Cash')->id))->toBe('250.00');

    // 01051: Inward receipt + Delivery Receipt settlement & edit/delete GL lifecycle
    partloadMoveChallanInProgress($ctx, $challan);
    $inwardLine = partloadDeliveryInwardLine($ctx, $lr);

    $dr = app(PartloadDeliveryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $lr->id,
        'partload_inward_line_id' => $inwardLine->id,
        'dr_date' => parAccToday(),
        'payment_mode' => PartloadDeliveryPaymentMode::Cash->value,
        'bank_cash_account_id' => $ctx['cashAccount']->id,
        'freight' => 1500,
        'handling_charge' => 100,
        'gst_amount' => 0,
    ]);
    $drLink = parAccPostedLink(PartloadDeliveryReceipt::class, $dr->id, 'partload_delivery_receipt');
    expect($drLink)->not->toBeNull();
    $drVoucher = AccountingVoucher::query()->with('lines')->findOrFail($drLink->accounting_voucher_id);
    expect($drVoucher->voucher_type)->toBe(AccountingVoucherType::Receipt)
        ->and((string) $drVoucher->total_debit)->toBe('1600.00');

    app(PartloadDeliveryReceiptService::class)->update($dr, $ctx['member'], [
        'dr_date' => parAccToday(),
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $ctx['customer']->id,
        'freight' => 1700,
        'handling_charge' => 0,
        'edit_remark' => 'Customer requested billing',
    ]);
    expect($drVoucher->fresh()->status)->toBe(AccountingVoucherStatus::Reversed);
    $dueDrVoucher = AccountingVoucher::query()->with('lines')->findOrFail(
        parAccPostedLink(PartloadDeliveryReceipt::class, $dr->id, 'partload_delivery_receipt')->accounting_voucher_id
    );
    expect($dueDrVoucher->voucher_type)->toBe(AccountingVoucherType::Sales)
        ->and(parAccVoucherNet($dueDrVoucher, parAccLedger($ctx, 'Customer Receivables')->id))->toBe('1700.00');

    app(PartloadDeliveryReceiptService::class)->delete($dr->fresh(), $ctx['member'], 'Reversed delivery receipt');
    expect($dueDrVoucher->fresh()->status)->toBe(AccountingVoucherStatus::Reversed);
});

test('LEG-PAR-01053 LEG-PAR-01054 LEG-PAR-01055 LEG-PAR-01056 closed year lock, company isolation, unique source link and exact paise balance check', function (): void {
    $ctxA = parAccWorkspace();
    $ctxB = parAccWorkspace();
    parAccSetTenant($ctxA);

    $cashA = parAccLedger($ctxA, 'Cash');
    $expenseA = parAccLedger($ctxA, 'Loading and Unloading Expenses');

    // 01056: exact paise bcmath precision check
    $paiseVoucher = app(VoucherPostingService::class)->postManual($ctxA['company'], $ctxA['member'], [
        'voucher_type' => AccountingVoucherType::Payment,
        'voucher_date' => parAccToday(),
        'branch_id' => $ctxA['branch']->id,
    ], [
        ['gl_ledger_id' => $expenseA->id, 'debit_amount' => '0.10', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $expenseA->id, 'debit_amount' => '0.20', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $cashA->id, 'debit_amount' => '0.00', 'credit_amount' => '0.30'],
    ], $ctxA['branch']);
    expect((string) $paiseVoucher->total_credit)->toBe('0.30');

    expect(fn () => app(VoucherPostingService::class)->postManual($ctxA['company'], $ctxA['member'], [
        'voucher_type' => AccountingVoucherType::Payment,
        'voucher_date' => parAccToday(),
        'branch_id' => $ctxA['branch']->id,
    ], [
        ['gl_ledger_id' => $expenseA->id, 'debit_amount' => '33.33', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $expenseA->id, 'debit_amount' => '33.33', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $expenseA->id, 'debit_amount' => '33.33', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $cashA->id, 'debit_amount' => '0.00', 'credit_amount' => '100.00'],
    ], $ctxA['branch']))->toThrow(ValidationException::class);

    // 01054: company isolation on posted operational documents
    $lrA = parAccBilty($ctxA, PartloadFreightPaymentTerm::ToBeBilled);
    $invA = parAccFtlInvoice($ctxA, [$lrA->id]);
    $lrB = parAccBilty($ctxB, PartloadFreightPaymentTerm::ToBeBilled);
    $invB = parAccFtlInvoice($ctxB, [$lrB->id]);

    foreach ([$invA, $invB] as $inv) {
        $v = AccountingVoucher::query()->with('lines.ledger')->findOrFail(
            parAccPostedLink(BrokerInvoice::class, $inv->id, 'invoice_issued')->accounting_voucher_id
        );
        foreach ($v->lines as $line) {
            expect($line->ledger->company_id)->toBe($inv->company_id);
        }
    }

    // 01055: DB uniqueness on active AccountingPostingLink prevents duplicate posting links
    $issuedVoucherId = parAccPostedLink(BrokerInvoice::class, $invA->id, 'invoice_issued')->accounting_voucher_id;
    expect(fn () => DB::transaction(fn () => AccountingPostingLink::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctxA['company']->id,
        'source_type' => BrokerInvoice::class,
        'source_id' => $invA->id,
        'posting_purpose' => 'invoice_issued',
        'accounting_voucher_id' => $issuedVoucherId,
        'status' => AccountingPostingStatus::Posted,
    ])))->toThrow(UniqueConstraintViolationException::class);
    expect(AccountingPostingLink::query()
        ->where('source_type', BrokerInvoice::class)
        ->where('source_id', $invA->id)
        ->where('posting_purpose', 'invoice_issued')
        ->count())->toBe(1);

    // 01053: closing FY rejects subsequent postings (payment / receipt) while preserving existing posted voucher
    parAccSetTenant($ctxA);
    $fyA = app(AccountingPeriodService::class)->periodForDate($ctxA['company'], parAccToday());
    app(AccountingPeriodService::class)->close($fyA, $ctxA['owner'], 'Locked for audit');

    expect(fn () => app(BrokerInvoiceService::class)->recordPayment($invA, $ctxA['member'], [
        'amount_received' => '1400.00',
        'tds_amount' => '50.00',
        'deduction_amount' => '50.00',
        'deduction_reason' => 'Shortage',
        'payment_mode' => 'cash',
        'bank_cash_account_id' => $ctxA['cashAccount']->id,
        'payment_date' => parAccToday(),
    ]))->toThrow(AccountingDomainException::class);

    expect(parAccPostedLink(BrokerInvoice::class, $invA->id, 'invoice_issued'))->not->toBeNull();
});

// =============================================================================
// 4. Reports & Branch Scoping (01070-01072)
// =============================================================================

test('LEG-PAR-01070 LEG-PAR-01071 LEG-PAR-01072 accounting reports reconcile, enforce branch scoping, and render all Inertia screens', function (): void {
    $ctx = parAccWorkspace();
    parAccEnableGst($ctx);

    $lr = parAccBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $invoice = parAccFtlInvoice($ctx, [$lr->id]);
    app(BrokerInvoiceService::class)->recordPayment($invoice, $ctx['member'], [
        'amount_received' => '1700.00',
        'tds_amount' => '30.00',
        'deduction_amount' => '40.00',
        'deduction_reason' => 'Shortage',
        'payment_mode' => 'cash',
        'bank_cash_account_id' => $ctx['cashAccount']->id,
        'payment_date' => parAccToday(),
    ]);

    $otherBranch = app(CompanyWorkspaceService::class)->createBranch($ctx['company'], 'Branch Two');
    $diesel = parAccLedger($ctx, 'Diesel Expenses');
    $cash = parAccLedger($ctx, 'Cash');
    $posting = app(VoucherPostingService::class);

    $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Payment,
        'voucher_date' => parAccToday(),
        'branch_id' => $ctx['branch']->id,
        'narration' => 'Branch 1 diesel',
    ], [
        ['gl_ledger_id' => $diesel->id, 'debit_amount' => '300.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '0.00', 'credit_amount' => '300.00'],
    ], $ctx['branch']);

    $posting->postManual($ctx['company'], $ctx['owner'], [
        'voucher_type' => AccountingVoucherType::Payment,
        'voucher_date' => parAccToday(),
        'branch_id' => $otherBranch->id,
        'narration' => 'Branch 2 diesel',
    ], [
        ['gl_ledger_id' => $diesel->id, 'debit_amount' => '200.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '0.00', 'credit_amount' => '200.00'],
    ], $otherBranch);

    $workspace = app(AccountingWorkspaceService::class);
    $today = parAccToday();
    $from = CarbonImmutable::parse($today, 'Asia/Kolkata')->startOfMonth()->toDateString();

    // 01070: Trial balance, P&L, Balance sheet, Tax & GSTR-1 reconcile
    $tb = $workspace->trialBalance($ctx['company'], $from, $today, null);
    $tbDr = array_reduce($tb, fn (string $c, array $r): string => bcadd($c, $r['closing_debit'], 2), '0.00');
    $tbCr = array_reduce($tb, fn (string $c, array $r): string => bcadd($c, $r['closing_credit'], 2), '0.00');
    expect($tbDr)->toBe($tbCr);

    $pnlAll = $workspace->profitAndLoss($ctx['company'], $from, $today, null);
    expect($pnlAll['total_income'])->toBe('1460.00') // 1500 - 40 deduction
        ->and($pnlAll['total_expenses'])->toBe('500.00')
        ->and($pnlAll['net_profit'])->toBe('960.00');

    $bs = $workspace->balanceSheet($ctx['company'], $today, null);
    expect($bs['balanced'])->toBeTrue();

    $gstr1 = $workspace->gstr1Summary($ctx['company'], $from, $today, $ctx['branch']);
    expect($gstr1['totals']['table_4a_taxable'])->toBe('1500.00')
        ->and($gstr1['totals']['table_4a_tax'])->toBe('270.00');

    // 01071: Non-owner branch user is scoped to own branch and denied foreign report_branch_id / company scope
    parAccActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.accounting.reports.profit-and-loss', [
        'from_date' => $from,
        'to_date' => $today,
    ]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('accounting/reports/profit-and-loss')
            ->where('report.total_expenses', '300.00'));

    parAccActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.accounting.reports.profit-and-loss', [
        'from_date' => $from,
        'to_date' => $today,
        'report_branch_id' => $otherBranch->id,
    ]))->assertForbidden();

    parAccActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.accounting.reports.profit-and-loss', [
        'scope' => 'company',
    ]))->assertForbidden();

    // Owner sees branch-specific OR company consolidated figures
    parAccActAsBranch($ctx, $ctx['owner']);
    $this->get(route('branch.accounting.reports.profit-and-loss', [
        'from_date' => $from,
        'to_date' => $today,
        'scope' => 'company',
    ]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('report.total_expenses', '500.00'));

    // 01072: Every report & workspace screen renders 200 OK
    $reportScreens = [
        'branch.accounting.workspace' => 'accounting/workspace',
        'branch.accounting.vouchers.index' => 'accounting/vouchers/index',
        'branch.accounting.ledgers.index' => 'accounting/ledgers/index',
        'branch.accounting.reports.trial-balance' => 'accounting/reports/trial-balance',
        'branch.accounting.reports.profit-and-loss' => 'accounting/reports/profit-and-loss',
        'branch.accounting.reports.balance-sheet' => 'accounting/reports/balance-sheet',
        'branch.accounting.reports.cash-book' => 'accounting/reports/cash-bank-book',
        'branch.accounting.reports.bank-book' => 'accounting/reports/cash-bank-book',
        'branch.accounting.reports.bank-reconciliation' => 'accounting/reports/bank-reconciliation',
        'branch.accounting.reports.outstanding' => 'accounting/reports/outstanding',
        'branch.accounting.reports.tax-summary' => 'accounting/reports/outstanding',
        'branch.accounting.reports.reconciliation' => 'accounting/reconciliation',
    ];

    foreach ($reportScreens as $routeName => $component) {
        parAccActAsBranch($ctx, $ctx['member']);
        $this->get(route($routeName))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component($component));
    }

    parAccActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.accounting.ledgers.show', parAccLedger($ctx, 'Customer Receivables')))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('accounting/ledgers/show'));
});

// =============================================================================
// 5. Audit Trail, Source Drill-down, Reversals & Manual Voucher Validation (01073-01084, 01103, 01139, 01217)
// =============================================================================

test('LEG-PAR-01073 LEG-PAR-01074 LEG-PAR-01075 LEG-PAR-01103 LEG-PAR-01139 LEG-PAR-01217 voucher index filters, voucher show source drill-down, reversal audit trail, and permission gate', function (): void {
    $ctx = parAccWorkspace();
    $lr = parAccBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $invoice = parAccFtlInvoice($ctx, [$lr->id]);
    $link = parAccPostedLink(BrokerInvoice::class, $invoice->id, 'invoice_issued');
    $voucher = AccountingVoucher::query()->findOrFail($link->accounting_voucher_id);

    // 01073 & 01139: Voucher show exposes source document drill-down URL & audit actor
    parAccActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.accounting.vouchers.show', $voucher))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('accounting/vouchers/show')
            ->where('voucher.posted_by_name', $ctx['member']->name)
            ->where('voucher.source_document.label', 'Partload Customer Invoice')
            ->where('voucher.source_document.url', route('branch.broker.invoices.show', [$invoice], absolute: false))
            ->where('permissions.can_reverse', true));

    // 01103 & 01217: Canonical Nexus accounting vouchers index filters cleanly by voucher_type & date
    parAccActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.accounting.vouchers.index', [
        'voucher_type' => AccountingVoucherType::Sales->value,
        'from_date' => parAccToday(),
        'to_date' => parAccToday(),
    ]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('accounting/vouchers/index')
            ->has('vouchers.data', 1)
            ->where('vouchers.data.0.id', $voucher->id));

    // 01074: Cancelling the source invoice records reversal voucher & exposes reversal audit trail
    app(BrokerInvoiceService::class)->cancel($invoice->fresh(), $ctx['member'], 'Rebill required');

    parAccActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.accounting.vouchers.show', $voucher->fresh()))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('voucher.status', AccountingVoucherStatus::Reversed->value)
            ->where('permissions.can_reverse', false)
            ->has('voucher.reversals', 1)
            ->where('voucher.reversals.0.posted_by_name', $ctx['member']->name));

    // 01075: Operator without accounting permission cannot read accounting vouchers or view source drill-down
    $operator = rbacCustomBranchPersona($ctx, 'customer.ops.'.Str::lower(Str::random(4)), 'Ops Only', [
        PermissionCodes::INVOICE_VIEW,
    ]);
    parAccActAsBranch($ctx, $operator);
    $this->get(route('branch.accounting.vouchers.show', $voucher))->assertForbidden();

    expect(app(AccountingReconciliationService::class)->sourceDocumentDrillDown($ctx['company'], $voucher->fresh(), false))
        ->toBeNull();
});

test('LEG-PAR-01076 LEG-PAR-01077 LEG-PAR-01078 LEG-PAR-01079 LEG-PAR-01080 manual voucher create, store, validation, and reversal constraints', function (): void {
    $ctx = parAccWorkspace();
    $diesel = parAccLedger($ctx, 'Diesel Expenses');
    $cash = parAccLedger($ctx, 'Cash');

    // 01076: Voucher create page supplies voucherTypeOptions, active ledgers, accountGroups & quick-create URL
    parAccActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.accounting.vouchers.create', ['voucher_type' => AccountingVoucherType::Payment->value]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('accounting/vouchers/create')
            ->where('defaultVoucherType', AccountingVoucherType::Payment->value)
            ->has('voucherTypeOptions')
            ->has('ledgers')
            ->has('accountGroups')
            ->where('urls.ledger_quick_create', route('branch.accounting.ledgers.quick-store', absolute: false)));

    // 01077: Balanced manual payment voucher posts via HTTP
    parAccActAsBranch($ctx, $ctx['member']);
    $this->post(route('branch.accounting.vouchers.store'), [
        'voucher_type' => AccountingVoucherType::Payment->value,
        'voucher_date' => parAccToday(),
        'narration' => 'Diesel purchase',
        'lines' => [
            ['gl_ledger_id' => $diesel->id, 'debit_amount' => '2500.50', 'credit_amount' => 0],
            ['gl_ledger_id' => $cash->id, 'debit_amount' => 0, 'credit_amount' => '2500.50'],
        ],
    ])->assertRedirect();

    $manual = AccountingVoucher::query()->where('company_id', $ctx['company']->id)->sole();
    expect((string) $manual->total_debit)->toBe('2500.50')
        ->and((string) $manual->total_credit)->toBe('2500.50');

    // 01078: Unbalanced manual voucher rejected cleanly
    parAccActAsBranch($ctx, $ctx['member']);
    $this->post(route('branch.accounting.vouchers.store'), [
        'voucher_type' => AccountingVoucherType::Payment->value,
        'voucher_date' => parAccToday(),
        'lines' => [
            ['gl_ledger_id' => $diesel->id, 'debit_amount' => '100.01', 'credit_amount' => 0],
            ['gl_ledger_id' => $cash->id, 'debit_amount' => 0, 'credit_amount' => '100.00'],
        ],
    ])->assertSessionHasErrors('lines');
    expect(AccountingVoucher::query()->where('company_id', $ctx['company']->id)->count())->toBe(1);

    // 01079: Unknown voucher_type rejected cleanly
    parAccActAsBranch($ctx, $ctx['member']);
    $this->post(route('branch.accounting.vouchers.store'), [
        'voucher_type' => 'salary_invalid',
        'voucher_date' => parAccToday(),
        'lines' => [
            ['gl_ledger_id' => $diesel->id, 'debit_amount' => '100.00', 'credit_amount' => 0],
            ['gl_ledger_id' => $cash->id, 'debit_amount' => 0, 'credit_amount' => '100.00'],
        ],
    ])->assertSessionHasErrors('voucher_type');

    // 01080: Reversal creates offsetting entry and blocks duplicate reversal or reversing a reversal
    parAccActAsBranch($ctx, $ctx['member']);
    $this->post(route('branch.accounting.vouchers.reverse', $manual), [
        'reason' => 'Wrong date',
    ])->assertRedirect();

    $reversal = AccountingVoucher::query()->where('reversal_of_voucher_id', $manual->id)->firstOrFail();

    parAccActAsBranch($ctx, $ctx['member']);
    $this->post(route('branch.accounting.vouchers.reverse', $manual), [
        'reason' => 'Second reversal attempt',
    ])->assertSessionHasErrors('reason');

    parAccActAsBranch($ctx, $ctx['member']);
    $this->post(route('branch.accounting.vouchers.reverse', $reversal), [
        'reason' => 'Cannot reverse reversal',
    ])->assertSessionHasErrors('reason');
});

test('LEG-PAR-01081 LEG-PAR-01082 LEG-PAR-01083 LEG-PAR-01084 voucher service balance, inactive/cross-company ledger, reversal history, and duplicate number guards', function (): void {
    $ctx = parAccWorkspace();
    $other = parAccWorkspace();
    $posting = app(VoucherPostingService::class);

    $cash = parAccLedger($ctx, 'Cash');
    $capital = parAccLedger($ctx, 'Capital');
    $otherCash = parAccLedger($other, 'Cash');

    // 01081: Balanced voucher succeeds, unbalanced fails
    $v1 = $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Journal,
        'voucher_date' => parAccToday(),
        'voucher_number' => 'JV-MANUAL-1',
        'branch_id' => $ctx['branch']->id,
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '1000.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $capital->id, 'debit_amount' => '0.00', 'credit_amount' => '1000.00'],
    ], $ctx['branch']);
    expect((string) $v1->total_debit)->toBe('1000.00');

    expect(fn () => $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Journal,
        'voucher_date' => parAccToday(),
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '500.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $capital->id, 'debit_amount' => '0.00', 'credit_amount' => '400.00'],
    ], $ctx['branch']))->toThrow(ValidationException::class);

    // 01084: Duplicate explicit voucher number rejected with ValidationException
    expect(fn () => $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Journal,
        'voucher_date' => parAccToday(),
        'voucher_number' => 'JV-MANUAL-1',
        'branch_id' => $ctx['branch']->id,
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '10.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $capital->id, 'debit_amount' => '0.00', 'credit_amount' => '10.00'],
    ], $ctx['branch']))->toThrow(ValidationException::class);

    // 01082: Cross-company & inactive ledgers rejected
    expect(fn () => $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Journal,
        'voucher_date' => parAccToday(),
    ], [
        ['gl_ledger_id' => $otherCash->id, 'debit_amount' => '100.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $capital->id, 'debit_amount' => '0.00', 'credit_amount' => '100.00'],
    ], $ctx['branch']))->toThrow(ValidationException::class);

    $inactive = app(GlLedgerService::class)->create($ctx['company'], $ctx['member'], [
        'name' => 'Inactive Expense',
        'account_group_id' => parAccGroup($ctx, 'Indirect Expenses')->id,
    ]);
    $inactive->forceFill(['is_active' => false])->save();

    expect(fn () => $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Journal,
        'voucher_date' => parAccToday(),
    ], [
        ['gl_ledger_id' => $inactive->id, 'debit_amount' => '25.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '0.00', 'credit_amount' => '25.00'],
    ], $ctx['branch']))->toThrow(ValidationException::class);

    // 01083: Reversal preserves original lines, creates AuditEntry & offsetting journal
    $reversal = $posting->reverse($v1, $ctx['member'], 'Audit adjustment');
    expect($reversal->reversal_of_voucher_id)->toBe($v1->id)
        ->and($v1->fresh()->status)->toBe(AccountingVoucherStatus::Reversed)
        ->and($v1->lines()->count())->toBe(2)
        ->and(AuditEntry::query()->where('subject_type', AccountingVoucher::class)->where('subject_id', $v1->id)->exists())->toBeTrue();
});

// =============================================================================
// 6. Accounting Reconciliation, Cutover Dry-Run & Catch-Up Integrity (01085-01092)
// =============================================================================

test('LEG-PAR-01085 LEG-PAR-01086 LEG-PAR-01087 LEG-PAR-01088 LEG-PAR-01089 LEG-PAR-01090 LEG-PAR-01091 LEG-PAR-01092 reconciliation, catch-up dry-run/commit, date filtering, and health screen', function (): void {
    // 01085: Clean Partload workflow has zero operational vs GL variance
    $cleanCtx = parAccWorkspace();
    $cleanLr = parAccBilty($cleanCtx, PartloadFreightPaymentTerm::ToBeBilled);
    parAccFtlInvoice($cleanCtx, [$cleanLr->id]);

    $cleanRecon = app(AccountingReconciliationService::class)->reconcile($cleanCtx['company']);
    $byKey = collect($cleanRecon['balances'])->keyBy('key');
    expect($cleanRecon['unposted_operational_count'])->toBe(0)
        ->and($byKey['customer_receivables']['reconciled'])->toBeTrue()
        ->and((float) $cleanRecon['profitability']['profit_variance'])->toBe(0.0);

    // 01086-01090: Company creates Partload ops while Accounting addon inactive, then activates & runs catch-up
    $ctx = parAccWorkspace(withAccounting: false);
    $today = parAccToday();
    $priorDate = CarbonImmutable::parse($today, 'Asia/Kolkata')->subDays(2)->toDateString();

    $oldPaidLr = parAccBilty($ctx, PartloadFreightPaymentTerm::Paid, ['lr_date' => $priorDate]);
    $todayTbbLr = parAccBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled, ['lr_date' => $today]);
    $todayInvoice = parAccFtlInvoice($ctx, [$todayTbbLr->id], ['invoice_date' => $today]);
    $todayPayment = app(BrokerInvoiceService::class)->recordPayment($todayInvoice, $ctx['member'], [
        'amount_received' => '1500.00',
        'payment_mode' => 'cash',
        'bank_cash_account_id' => $ctx['cashAccount']->id,
        'payment_date' => $today,
    ]);

    expect(AccountingVoucher::query()->where('company_id', $ctx['company']->id)->count())->toBe(0);

    // Grant accounting addon & inspect dryRunCutover + catchUpPreview (dry-run creates 0 vouchers)
    tripActivatePaidModules($ctx['owner'], $ctx['company'], [SubscriptionModule::Partload->value], addonCodes: ['accounting']);
    $lifecycle = app(AccountingActivationLifecycleService::class);
    $lifecycle->operationalCutoverSummary($ctx['company']);
    $dryRun = $lifecycle->dryRunCutover($ctx['company'], [
        ['gl_ledger_id' => parAccLedger($ctx, 'Cash')->id, 'debit_amount' => '1000.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => parAccLedger($ctx, 'Capital')->id, 'debit_amount' => '0.00', 'credit_amount' => '1000.00'],
    ], $today);
    expect($dryRun['balanced'])->toBeTrue()
        ->and(AccountingVoucher::query()->where('company_id', $ctx['company']->id)->count())->toBe(0);

    $previewAll = $lifecycle->catchUpPreview($ctx['company'], $priorDate, $today);
    expect($previewAll['unposted_count'])->toBe(3); // oldPaidLr + todayInvoice + todayPayment

    // 01089: Date-window catch-up touches only events inside [$priorDate, $priorDate]
    $pastCatchUp = $lifecycle->runCatchUp($ctx['company'], $ctx['owner'], $priorDate, $priorDate);
    expect($pastCatchUp['posted_count'])->toBe(1)
        ->and(parAccPostedLink(LorryReceipt::class, $oldPaidLr->id, 'partload_paid_booking'))->not->toBeNull()
        ->and(parAccPostedLink(BrokerInvoice::class, $todayInvoice->id, 'invoice_issued'))->toBeNull();

    // Catch-up remaining window & confirm idempotency
    $todayCatchUp = $lifecycle->runCatchUp($ctx['company'], $ctx['owner'], $today, $today);
    expect($todayCatchUp['posted_count'])->toBe(2)
        ->and(parAccPostedLink(BrokerInvoice::class, $todayInvoice->id, 'invoice_issued'))->not->toBeNull()
        ->and(parAccPostedLink($todayPayment::class, $todayPayment->id, 'invoice_payment'))->not->toBeNull();

    expect($lifecycle->runCatchUp($ctx['company'], $ctx['owner'], $priorDate, $today)['posted_count'])->toBe(0);

    // 01091 & 01092: Reconciliation page renders full checks cleanly over HTTP
    parAccActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.accounting.reports.reconciliation'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('accounting/reconciliation')
            ->has('reconciliation.balances', 4)
            ->where('reconciliation.unposted_operational_count', 0));
});

// =============================================================================
// 7. Main Challan Agent Settlement Accounting & Mutual Exclusion (01093-01101)
// =============================================================================

test('LEG-PAR-01093 LEG-PAR-01094 LEG-PAR-01095 LEG-PAR-01096 LEG-PAR-01097 LEG-PAR-01098 LEG-PAR-01099 LEG-PAR-01100 LEG-PAR-01101 main challan settlement lifecycle', function (): void {
    $ctx = parAccWorkspace();
    $agent = parAccAgentParty($ctx, 'Mumbai Settlement Agent');

    $toPayLr = parAccBilty($ctx, PartloadFreightPaymentTerm::ToPay, [
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Bulk',
            'package_count' => 10,
            'actual_weight' => 1000,
            'charged_weight' => 1000,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 5000,
            'freight_amount' => 5000,
        ]],
    ]);

    $challanA = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'challan_date' => parAccToday(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$toPayLr->id],
    ]);

    // 01093: Main Challan dispatch with agent settlement posts exact itemised GL lines
    $main = app(PartloadMainChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'main_challan_date' => parAccToday(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$challanA->id],
        'to_account_party_id' => $agent->id,
        'labour_charge' => 150,
        'kat' => 25,
        'home_delivery_charge' => 40,
        'truck_freight' => 3000,
        'cash_received' => 200,
        'cash_paid' => 100,
        'dispatch' => true,
    ]);

    expect((string) $main->total_amount)->toBe('1685.00')
        ->and($main->to_account_party_id)->toBe($agent->id);

    $link = parAccPostedLink(PartloadMainChallan::class, $main->id, 'partload_main_challan_dispatched');
    expect($link)->not->toBeNull();
    $voucher = AccountingVoucher::query()->with('lines')->findOrFail($link->accounting_voucher_id);
    $agentLedger = GlLedger::query()->where('company_id', $ctx['company']->id)->where('party_id', $agent->id)->firstOrFail();

    expect(parAccVoucherNet($voucher, $agentLedger->id))->toBe('1685.00')
        ->and(parAccVoucherNet($voucher, parAccLedger($ctx, 'Freight Income')->id))->toBe('-5000.00')
        ->and(parAccVoucherNet($voucher, parAccLedger($ctx, 'Loading and Unloading Expenses')->id))->toBe('215.00')
        ->and(parAccVoucherNet($voucher, parAccLedger($ctx, 'Transporter Freight Expense')->id))->toBe('3000.00')
        ->and(parAccVoucherNet($voucher, parAccLedger($ctx, 'Cash')->id))->toBe('100.00');

    // 01096: Re-dispatching an already-dispatched Main Challan is idempotent (keeps existing voucher)
    app(PartloadMainChallanService::class)->dispatch($main->fresh(), $ctx['member']);
    expect(parAccPostedLink(PartloadMainChallan::class, $main->id, 'partload_main_challan_dispatched')?->accounting_voucher_id)
        ->toBe($voucher->id);

    // 01101: Print view omits To Account / Total Balance Amt (Cr/Dr) per PO Main Challan field removal
    parAccActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.main-challans.print', $main))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/main-challans/print')
            ->missing('mainChallan.to_account_party_name')
            ->missing('mainChallan.dr_cr_label')
            ->missing('mainChallan.net_settlement_amount')
            ->where('mainChallan.total_amount', '1685.00'));

    // 01094: Negative total_amount leaves agent ledger in credit (-500.00)
    $zeroPayLr = parAccBilty($ctx, PartloadFreightPaymentTerm::Paid);
    $challanNeg = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'challan_date' => parAccToday(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$zeroPayLr->id],
    ]);
    $mainNeg = app(PartloadMainChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'main_challan_date' => parAccToday(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$challanNeg->id],
        'to_account_party_id' => $agent->id,
        'truck_freight' => 500,
        'dispatch' => true,
    ]);
    $negVoucher = AccountingVoucher::query()->with('lines')->findOrFail(
        parAccPostedLink(PartloadMainChallan::class, $mainNeg->id, 'partload_main_challan_dispatched')->accounting_voucher_id
    );
    expect((string) $mainNeg->total_amount)->toBe('-500.00')
        ->and(parAccVoucherNet($negVoucher, $agentLedger->id))->toBe('-500.00')
        ->and(parAccVoucherNet($negVoucher, parAccLedger($ctx, 'Transporter Freight Expense')->id))->toBe('500.00');

    // 01095: Without settlement agent and without movement charges, zero vouchers posted
    $lrNoAgent = parAccBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $challanNoAgent = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'challan_date' => parAccToday(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lrNoAgent->id],
    ]);
    $mainNoAgent = app(PartloadMainChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'main_challan_date' => parAccToday(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$challanNoAgent->id],
        'dispatch' => true,
    ]);
    expect(parAccPostedLink(PartloadMainChallan::class, $mainNoAgent->id, 'partload_main_challan_dispatched'))->toBeNull();

    // 01097 & 01098: Draft Main Challan cancel releases child challan cleanly; Dispatched Challan cancel reverses GL voucher
    $lrDraft = parAccBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $draftChallan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'challan_date' => parAccToday(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lrDraft->id],
    ]);
    $draftMain = app(PartloadMainChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'main_challan_date' => parAccToday(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$draftChallan->id],
        'to_account_party_id' => $agent->id,
        'dispatch' => false,
    ]);
    // 01100: A child already In Progress on a Main Challan is unchanged by an independent dispatch.
    expect(app(PartloadChallanService::class)->dispatch($draftChallan->fresh(), $ctx['member'])->status)
        ->toBe(PartloadChallanStatus::InProgress);

    app(PartloadMainChallanService::class)->cancel($draftMain, $ctx['member'], 'Reassigning route');
    expect($draftMain->fresh()->status)->toBe(PartloadMainChallanStatus::Cancelled)
        ->and($draftChallan->fresh()->partload_main_challan_id)->toBeNull();

    // Dispatch released challan directly with truck_freight then cancel it to verify GL reversal
    $releasedDispatched = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'challan_date' => parAccToday(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [parAccBilty($ctx, PartloadFreightPaymentTerm::ToPay)->id],
        'truck_freight' => 900,
        'dispatch' => true,
    ]);
    $chVoucherId = parAccPostedLink(PartloadChallan::class, $releasedDispatched->id, 'partload_challan_dispatched')->accounting_voucher_id;
    app(PartloadChallanService::class)->cancel($releasedDispatched->fresh(), $ctx['member'], 'Wrong truck');
    expect(AccountingVoucher::query()->findOrFail($chVoucherId)->status)->toBe(AccountingVoucherStatus::Reversed);

    // 01099: Main Challan HTTP store persists To Account; print still omits settlement (01101).
    parAccActAsBranch($ctx, $ctx['member']);
    $lrHttp = parAccBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $challanHttp = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'challan_date' => parAccToday(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lrHttp->id],
    ]);
    $store = $this->post(route('branch.partload.main-challans.store'), [
        'main_challan_date' => parAccToday(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$challanHttp->id],
        'to_account_party_id' => $agent->id,
    ]);
    $store->assertSessionHasNoErrors()->assertRedirect();

    $challanHttp->refresh();
    expect($challanHttp->partload_main_challan_id)->not->toBeNull();

    $httpMain = PartloadMainChallan::query()->findOrFail($challanHttp->partload_main_challan_id);
    $store->assertRedirect(route('branch.partload.main-challans.show', $httpMain));

    expect($httpMain->to_account_party_id)->toBe($agent->id)
        ->and($httpMain->company_id)->toBe($ctx['company']->id)
        ->and($httpMain->branch_id)->toBe($ctx['branch']->id)
        ->and($httpMain->challans()->whereKey($challanHttp->id)->exists())->toBeTrue();

    // A Challan with its own settlement party can still be consolidated onto a Main Challan without To Account.
    $settledChallan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'challan_date' => parAccToday(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [parAccBilty($ctx, PartloadFreightPaymentTerm::ToPay)->id],
        'to_account_party_id' => $agent->id,
    ]);

    $mainWithoutSettlement = app(PartloadMainChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'main_challan_date' => parAccToday(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$settledChallan->id],
    ]);

    expect($mainWithoutSettlement->to_account_party_id)->toBeNull()
        ->and($settledChallan->fresh()->to_account_party_id)->toBe($agent->id);
});
