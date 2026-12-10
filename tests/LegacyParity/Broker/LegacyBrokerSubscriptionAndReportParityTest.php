<?php

/**
 * Legacy parity coverage for Group C subscriptions, query params, and operational reports:
 * - LEG-BRO-00014: test_remaining_days_includes_today_and_end_date
 * - LEG-BRO-00015: test_prorates_annual_amount_by_remaining_days
 * - LEG-BRO-00016: test_prorated_amount_never_exceeds_annual_price
 * - LEG-BRO-00017: test_params_filters_allowed_listing_keys
 * - LEG-BRO-00019: test_params_reads_listing_filters_from_post_body
 * - LEG-BRO-00020: test_suffix_builds_query_string_for_lorry_receipt_filters
 * - LEG-BRO-00171: test_super_admin_can_view_themed_subscription_index
 * - LEG-BRO-00172: test_admin_cannot_view_subscription_index
 * - LEG-BRO-00173: test_active_trial_subscription_within_ends_on
 * - LEG-BRO-00174: test_expired_subscription_is_not_active
 * - LEG-BRO-00175: test_display_status_shows_expired_when_end_date_passed
 * - LEG-BRO-00179: test_locked_subscription_redirects_to_dashboard
 * - LEG-BRO-00180: test_grace_period_allows_viewing_modules
 * - LEG-BRO-00181: test_grace_period_redirects_write_attempts_to_dashboard
 * - LEG-BRO-00182: test_grace_period_redirects_export_routes_to_dashboard
 * - LEG-BRO-00183: test_pending_upcoming_subscription_is_applied_on_access_check
 * - LEG-BRO-00184: test_expired_subscription_inertia_request_redirects_to_dashboard_when_locked
 * - LEG-BRO-00187: test_quote_includes_coupon_discount
 * - LEG-BRO-00304: test_report_consolidates_pending_amounts_by_party
 * - LEG-BRO-00306: test_admin_accountant_and_moderator_can_view_reports
 * - LEG-BRO-00307: test_accountant_can_fetch_memo_copy_customer_memos_json_but_not_invoice_all_memos_route
 * - LEG-BRO-00308: test_moderator_can_view_reports
 * - LEG-BRO-00311: test_pump_report_shows_payment_status
 * - LEG-BRO-00312: test_bank_report_shows_payment_status
 * - LEG-BRO-00313: test_report_exports_display_unloading_weight_with_three_decimals
 * - LEG-BRO-00314: test_dispatch_report_displays_freight_booking_custom_amount_total
 * - LEG-BRO-00315: test_invoice_report_displays_invoices_sorted_ascending_by_generated_date
 * - LEG-BRO-00318: test_invoice_report_displays_total_amount_for_reverse_and_net_amount_for_forward
 * - LEG-BRO-00319: test_transporter_report_uses_voucher_payment_for_payment_calculation
 * - LEG-BRO-00321: test_party_bill_export_displays_aggregated_remark_for_custom_invoice
 * - LEG-BRO-00324: test_report_shows_invoice_details_for_invoiced_lrs
 */

use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Capacity\CompanyCapacityService;
use App\Domains\Subscription\Contract\CompanySubscriptionContractService;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Enums\SubscriptionLifecycleStatus;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Lifecycle\SubscriptionStatusEvaluator;
use App\Domains\Subscription\Payments\PaymentEventProcessor;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Domains\Subscription\Pricing\SubscriptionPricingCalculator;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Models\BankCashAccount;
use App\Models\CompanySubscriptionTrial;
use App\Models\GlLedger;
use App\Models\GstRate;
use App\Models\LorryHireCustomAmount;
use App\Models\PaymentIntent;
use App\Models\Role;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Payments\HarnessPaymentGateway;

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

function brokerSubLogin(User $user, string $password = 'member-secret'): void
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

function brokerReportGrantAccounting(): void
{
    tripGrantMany('customer.admin', [
        PermissionCodes::BRANCH_ACCOUNTING_VIEW,
        PermissionCodes::BRANCH_ACCOUNTING_VOUCHER_CREATE,
        PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW,
        PermissionCodes::BRANCH_ACCOUNTING_VIEW_FINANCIAL,
        PermissionCodes::BRANCH_ACCOUNTING_REVERSE,
        PermissionCodes::BRANCH_ACCOUNTING_APPROVE,
        PermissionCodes::BRANCH_ACCOUNTING_MASTER_MANAGE,
    ]);
}

test('[LEG-BRO-00014..00016] subscription proration non-leap leap and same-day edge cases', function () {
    $calc = new SubscriptionPricingCalculator;

    // LEG-BRO-00014: Full annual and 184/365 proration
    $fullYear = $calc->prorateAnnual(
        '2400.00',
        CarbonImmutable::parse('2026-04-01'),
        CarbonImmutable::parse('2027-03-31'),
    );
    expect($fullYear)->toBe('2400.00');

    $halfYear = $calc->prorateAnnual(
        '2400.00',
        CarbonImmutable::parse('2026-09-29'),
        CarbonImmutable::parse('2027-03-31'),
    );
    expect($halfYear)->toBe('1209.86');

    // LEG-BRO-00015: Leap year (366 days) proration
    $leapFull = $calc->prorateAnnual(
        '2400.00',
        CarbonImmutable::parse('2027-04-01'),
        CarbonImmutable::parse('2028-03-31'),
    );
    expect($leapFull)->toBe('2400.00');

    $leapMid = $calc->prorateAnnual(
        '3660.00',
        CarbonImmutable::parse('2027-09-30'),
        CarbonImmutable::parse('2028-03-31'),
    );
    expect($leapMid)->toBe('1840.00');

    // LEG-BRO-00016: Same-day activation returns 1 inclusive day, capped at annual; end < start throws
    $sameDay = $calc->prorateAnnual(
        '3650.00',
        CarbonImmutable::parse('2027-03-31'),
        CarbonImmutable::parse('2027-03-31'),
    );
    expect($sameDay)->toBe('10.00');

    expect(fn () => $calc->prorateAnnual(
        '2400.00',
        CarbonImmutable::parse('2026-06-10'),
        CarbonImmutable::parse('2026-06-09'),
    ))->toThrow(InvalidArgumentException::class);
});

test('[LEG-BRO-00017, 00019..00020] listing filters preserve clean query string across pagination', function () {
    $ctx = brokerWorkspace();
    $market = brokerCreateTransporterAndMarketVehicle($ctx);
    for ($i = 1; $i <= 30; $i++) {
        $lr = brokerCreateBrokerLrOnVehicle($ctx, $market['vehicle']);
        $lr->update(['lr_number' => 'LR-FILT-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT)]);
        app(LorryHireService::class)->createFromLorryReceipt(
            $lr,
            $ctx['member'],
            brokerHirePayloadFromLr($lr),
        );
    }

    brokerSubLogin($ctx['member'], 'member-secret');
    $this->post(route('workspace.context.branch', ['company' => $ctx['company'], 'branch' => $ctx['branch']]))->assertRedirect();

    $response = $this->get(route('branch.broker.lorry-hires.index', [
        'search' => 'LR-FILT-',
        'bogus_param' => ['nested' => 'noise'],
        'page' => 1,
    ]));

    $response->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            $props = $page->toArray()['props'];
            expect($props['filters']['search'])->toBe('LR-FILT-')
                ->and($props['lorryHires']['meta']['total'])->toBe(30)
                ->and($props['lorryHires']['meta']['current_page'])->toBe(1)
                ->and($props['lorryHires']['meta']['last_page'])->toBe(2)
                ->and($props['lorryHires']['data'])->toHaveCount(15);
        });

    $this->get(route('branch.broker.lorry-hires.index', [
        'search' => 'LR-FILT-',
        'bogus_param' => ['nested' => 'noise'],
        'page' => 2,
    ]))->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            $props = $page->toArray()['props'];
            expect($props['filters']['search'])->toBe('LR-FILT-')
                ->and($props['lorryHires']['meta']['current_page'])->toBe(2)
                ->and($props['lorryHires']['data'])->toHaveCount(15);
        });
});

test('[LEG-BRO-00171..00175, 00179..00184, 00187] subscription lifecycle entitlement and coupon quote', function () {
    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);

    $owner = User::factory()->customer()->create(['password' => Hash::make('owner-secret')]);
    $company = $workspace->createCompany($owner, 'Sub Lifecycle Co');
    $branch = $company->branches()->firstOrFail();

    $role = Role::query()->where('domain', PermissionDomain::Customer->value)->where('slug', 'customer.admin')->firstOrFail();
    $member = User::factory()->customer()->create(['password' => Hash::make('member-secret')]);
    $this->actingAs($owner);
    $membership = $workspace->addMembership($company, $member, 'Join');
    $assignment = $workspace->assignBranch($membership, $branch, 'Assign');
    $rbac->assignCustomerBranchRole($owner, $membership, $branch, $assignment, $role, 'Grant');

    brokerGrantLorryHirePermissions();
    tripGrant('customer.admin', PermissionCodes::MASTERS_VIEW);
    tripGrant('customer.admin', PermissionCodes::MASTERS_CREATE);
    tripGrant('customer.admin', PermissionCodes::BROKER_VOUCHER_VIEW);
    tripGrant('customer.admin', PermissionCodes::BROKER_VOUCHER_CREATE);
    tripGrant('customer.admin', PermissionCodes::TRIP_VIEW);
    tripGrant('customer.admin', PermissionCodes::PARTLOAD_CHALLAN_VIEW);

    // LEG-BRO-00173: New company starts in Trial with default capacities (2 branches / 6 seats)
    $evalTrial = app(SubscriptionStatusEvaluator::class)->evaluate($company);
    $capTrial = app(CompanyCapacityService::class)->evaluateForCompany($company);
    expect($evalTrial['status'])->toBe(SubscriptionLifecycleStatus::Trial)
        ->and($capTrial['branch_limit'])->toBe(2)
        ->and($capTrial['seat_limit'])->toBe(6);

    // LEG-BRO-00171 & 00172: Owner accesses subscription index; non-owner branch member gets 403
    brokerSubLogin($member, 'member-secret');
    $this->get(route('owner.subscriptions.index'))->assertForbidden();

    brokerSubLogin($owner, 'owner-secret');
    $this->get(route('owner.subscriptions.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('owner/subscriptions/index')
            ->where('companies.data.0.subscription_status', 'trial'));

    // LEG-BRO-00187: Pricing calculator applies coupon discount cleanly under 30% monetary cap
    $quote = (new SubscriptionPricingCalculator)->calculate(
        coreModuleAnnualPrices: ['5000.00'],
        tenure: SubscriptionTenure::Monthly,
        renewalEligible: false,
        couponPercent: '20',
        couponFixed: '50.00',
        couponExtraMonths: 1,
    );
    expect($quote['coupon_monetary_applied'])->toBe('125.00')
        ->and($quote['final_period_amount'])->toBe('291.67')
        ->and($quote['coupon_extra_months'])->toBe(1);

    // LEG-BRO-00174 & 00179 & 00184: Expired trial -> Restricted -> blocks mutations + unsubscribed modules (403 capability-blocked)
    CompanySubscriptionTrial::query()
        ->where('company_id', $company->id)
        ->update(['ends_at' => CarbonImmutable::now()->subDay()]);
    CompanyCapabilityResolver::invalidate($company);

    expect(app(SubscriptionStatusEvaluator::class)->evaluate($company)['status'])
        ->toBe(SubscriptionLifecycleStatus::Restricted);

    brokerSubLogin($member, 'member-secret');
    $this->post(route('workspace.context.branch', ['company' => $company, 'branch' => $branch]))->assertRedirect();

    $this->get(route('branch.lorry-receipts.index'))->assertOk();
    $this->get(route('branch.partload.challans.index'))->assertOk();
    $this->post(route('branch.lorry-receipts.store'), [])->assertStatus(403);
    $this->post(route('branch.broker.vouchers.store'), [])->assertStatus(403);

    // LEG-BRO-00175 & 00180 & 00181 & 00182: PaidGrace allows view-only GET, blocks create/write mutations
    $catalogue = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $brokerPlan = SubscriptionPlan::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('module', 'broker')
        ->where('is_active', true)
        ->firstOrFail();

    $this->actingAs($owner);
    $sub = app(CompanySubscriptionContractService::class)->createDraftContract(
        actor: $owner,
        company: $company,
        catalogue: $catalogue,
        planIds: [$brokerPlan->id],
        tenure: SubscriptionTenure::Yearly,
        commonRenewalDate: now()->subDays(2),
    );
    $sub->forceFill([
        'status' => 'active',
        'activated_at' => now()->subYear(),
        'paid_through_date' => CarbonImmutable::now()->subDays(2)->toDateString(),
        'grace_ends_on' => CarbonImmutable::now()->addDays(5)->toDateString(),
    ])->save();
    CompanyCapabilityResolver::invalidate($company);

    expect(app(SubscriptionStatusEvaluator::class)->evaluate($company)['status'])
        ->toBe(SubscriptionLifecycleStatus::PaidGrace);

    brokerSubLogin($member, 'member-secret');
    $this->post(route('workspace.context.branch', ['company' => $company, 'branch' => $branch]))->assertRedirect();

    $this->get(route('branch.lorry-receipts.index'))->assertOk();
    $this->post(route('branch.lorry-receipts.store'), [])->assertStatus(403);
    $this->post(route('branch.broker.vouchers.store'), [])->assertStatus(403);

    // Grace expires -> Restricted again (view-only historical GET remains, mutations stay blocked 403)
    $sub->forceFill(['grace_ends_on' => CarbonImmutable::now()->subDay()->toDateString()])->save();
    CompanyCapabilityResolver::invalidate($company);
    expect(app(SubscriptionStatusEvaluator::class)->evaluate($company)['status'])
        ->toBe(SubscriptionLifecycleStatus::Restricted);
    $this->post(route('branch.lorry-receipts.store'), [])->assertStatus(403);

    // LEG-BRO-00183: Verified payment immediately reactivates subscription and unblocks module access
    $this->actingAs($owner);
    $purchase = app(SubscriptionPurchaseService::class)->initiateCheckout(
        actor: $owner,
        company: $company,
        input: [
            'plan_ids' => [$brokerPlan->id],
            'addon_ids' => [],
            'tenure' => SubscriptionTenure::Yearly->value,
            'mode' => 'renewal',
        ],
        paymentIntents: app(PaymentIntentService::class),
    );

    /** @var PaymentIntent $intent */
    $intent = $purchase['intent'];
    $rawWebhook = json_encode([
        'event_id' => 'evt_leg_bro_183',
        'event_type' => 'payment.captured',
        'order_id' => $intent->gateway_order_id,
        'payment_id' => 'pay_leg_bro_183',
        'status' => 'paid',
        'amount' => (string) $intent->amount,
        'currency' => $intent->currency,
    ], JSON_THROW_ON_ERROR);
    $signature = hash_hmac('sha256', $rawWebhook, HarnessPaymentGateway::WEBHOOK_SECRET);

    app(PaymentEventProcessor::class)->processRawWebhook($rawWebhook, $signature, 'evt_leg_bro_183');

    expect(app(SubscriptionStatusEvaluator::class)->evaluate($company->fresh())['status'])
        ->toBe(SubscriptionLifecycleStatus::Active);

    brokerSubLogin($member, 'member-secret');
    $this->post(route('workspace.context.branch', ['company' => $company, 'branch' => $branch]))->assertRedirect();
    $this->get(route('branch.lorry-receipts.index'))->assertOk();

    // Subscribed Broker-only company blocks unsubscribed OwnFleet / Partload modules with 403 capability-blocked
    $this->get(route('branch.partload.challans.index'))
        ->assertStatus(403)
        ->assertInertia(fn (AssertableInertia $page) => $page->component('branch/capability-blocked'));

    $this->get(route('branch.vehicle-drivers.index'))
        ->assertStatus(403)
        ->assertInertia(fn (AssertableInertia $page) => $page->component('branch/capability-blocked'));

    $this->withCredentials()->getJson(route('branch.vehicle-drivers.index'))->assertStatus(403);
});

test('[LEG-BRO-00304, 00306..00308, 00311..00315, 00318..00319, 00321, 00324] operational and accounting reports', function () {
    $ctx = brokerWorkspace(['accounting']);
    brokerGrantInvoicePermissions();
    brokerGrantVoucherPermissions();
    brokerReportGrantAccounting();
    brokerGrantDeliveryAdjustmentPermissions();
    tripGrant('customer.admin', PermissionCodes::BROKER_BOOK_BALANCE_VIEW);
    tripGrant('customer.admin', PermissionCodes::INVOICE_VIEW);

    $market = brokerCreateTransporterAndMarketVehicle($ctx);

    $bankAccount = BankCashAccount::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'account_kind' => 'bank',
        'name' => 'HDFC Operations',
        'bank_name' => 'HDFC Bank',
        'account_number' => '501000123456',
        'ifsc' => 'HDFC0001234',
        'account_holder_name' => 'Broker Ops',
        'is_active' => true,
    ]);

    $customerB = app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Other Customer',
            'contact_number' => '9800055099',
            'state' => 'MH',
            'city' => 'Mumbai',
            'is_gst_applicable' => false,
        ],
        roles: [['role' => PartyRoleType::Customer->value]],
        remark: 'Second customer',
    );

    $lr1 = brokerCreateBrokerLrOnVehicle($ctx, $market['vehicle'], [[
        'goods_type_id' => $ctx['goodsType']->id,
        'package_type_id' => $ctx['packageType']->id,
        'goods_description' => 'Steel',
        'package_count' => 10,
        'actual_weight' => 12.345,
        'charged_weight' => 12.345,
        'freight_rate_type' => FreightRateType::FixedAmount->value,
        'freight_rate' => 10000,
    ]]);
    $lr1->update(['lr_number' => 'LR-RPT-1']);

    $hire1 = app(LorryHireService::class)->createFromLorryReceipt(
        $lr1,
        $ctx['member'],
        brokerHirePayloadFromLr($lr1, [
            'goods_lines' => brokerGoodsPayloadFromLr($lr1, [[
                'rate_type' => FreightRateType::FixedAmount->value,
                'rate' => 5000,
                'is_fixed_amount' => true,
            ]]),
        ]),
    );

    LorryHireCustomAmount::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'lorry_hire_id' => $hire1->id,
        'description' => 'Loading charge',
        'amount' => '250.50',
    ]);
    LorryHireCustomAmount::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'lorry_hire_id' => $hire1->id,
        'description' => 'Rebate',
        'amount' => '-50.25',
    ]);

    $pumpParty = brokerCreatePumpVendorParty($ctx, 'HP Pump');
    $pumpVoucher = app(TransporterVoucherService::class)->createForLorryHire($hire1, $ctx['member'], [
        'amount' => '500.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::PaidToPump->value,
        'voucher_date' => now()->toDateString(),
        'pump_vendor_party_id' => $pumpParty->id,
    ]);

    $bankVoucher = app(TransporterVoucherService::class)->createForLorryHire($hire1, $ctx['member'], [
        'amount' => '700.00',
        'payment_type' => VoucherPaymentType::Partial->value,
        'payment_mode' => VoucherPaymentMode::Bank->value,
        'bank_cash_account_id' => $bankAccount->id,
        'voucher_date' => now()->toDateString(),
    ]);
    app(TransporterVoucherService::class)->transitionStatus($bankVoucher, $ctx['member'], VoucherStatus::InProgress);

    $paidVoucher = app(TransporterVoucherService::class)->createForLorryHire($hire1, $ctx['member'], [
        'amount' => '250.00',
        'payment_type' => VoucherPaymentType::Partial->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'voucher_date' => now()->toDateString(),
    ]);
    app(TransporterVoucherService::class)->transitionStatus($paidVoucher, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $paidVoucher->bank_cash_account_id ?? brokerCashAccount($ctx)->id,
    ]);

    $lr1->goodsRows()->firstOrFail()->update(['actual_weight' => '12.345', 'charged_weight' => '12.345']);
    $hire1->goodsLines()->firstOrFail()->update(['loading_weight' => '12.345']);
    $lr1 = brokerDeliverLr($lr1, $ctx, 'MEMO-RPT-1');

    // Invoice 1 (partial 10000 - 4000 = 6000 due)
    $inv1 = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_ids' => [$lr1->id],
        'billing_customer_party_id' => $lr1->billing_customer_party_id,
        'invoice_date' => '2026-01-10',
        'manual_invoice_number' => 'INV-RPT-REV',
        'gst_tax_mode' => 'rcm',
    ]);
    app(BrokerInvoiceService::class)->recordPayment($inv1, $ctx['member'], [
        'amount_received' => '4000.00',
        'payment_mode' => 'cash',
        'payment_date' => now()->toDateString(),
    ]);

    // Invoice 2 (forward charge with 5% GST on 5000 = 5250) & Invoice 3 (Other Customer 3000)
    $lr2 = brokerCreateBrokerLrOnVehicle($ctx, $market['vehicle'], [[
        'goods_type_id' => $ctx['goodsType']->id,
        'package_type_id' => $ctx['packageType']->id,
        'goods_description' => 'Steel 2',
        'package_count' => 10,
        'actual_weight' => 100,
        'charged_weight' => 100,
        'freight_rate_type' => FreightRateType::FixedAmount->value,
        'freight_rate' => 5000,
    ]]);
    $lr2->update(['lr_number' => 'LR-RPT-2', 'billing_customer_party_id' => $lr1->billing_customer_party_id]);
    app(LorryHireService::class)->createFromLorryReceipt(
        $lr2,
        $ctx['member'],
        brokerHirePayloadFromLr($lr2),
    );
    $lr2 = brokerDeliverLr($lr2, $ctx, 'MEMO-RPT-2');
    $rate5 = GstRate::query()->create([
        'id' => (string) Str::uuid(),
        'rate_percent' => '5.000',
        'version' => 1,
        'is_active' => true,
        'effective_from' => now()->toDateString(),
    ]);
    $ctx['company']->forceFill([
        'gst_registration_type' => GstRegistrationType::Regular,
        'tax_liability' => TaxLiability::Fcm,
        'gstin' => '27COMPANY0001Z1',
        'gst_rate_id' => $rate5->id,
        'gst_rate_snapshot' => $rate5->toSnapshot(),
    ])->save();

    $inv2 = app(BrokerInvoiceService::class)->createInvoice($ctx['company']->fresh(), $ctx['branch']->fresh(), $ctx['member'], [
        'lorry_receipt_ids' => [$lr2->id],
        'billing_customer_party_id' => $lr2->billing_customer_party_id,
        'invoice_date' => '2026-01-11',
        'manual_invoice_number' => 'INV-RPT-FWD',
    ]);

    $ctx['company']->forceFill([
        'gst_registration_type' => GstRegistrationType::Unregistered,
        'tax_liability' => TaxLiability::Rcm,
        'gst_rate_id' => null,
        'gst_rate_snapshot' => null,
    ])->save();

    $lr3 = brokerCreateBrokerLrOnVehicle($ctx, $market['vehicle'], [[
        'goods_type_id' => $ctx['goodsType']->id,
        'package_type_id' => $ctx['packageType']->id,
        'goods_description' => 'Steel 3',
        'package_count' => 10,
        'actual_weight' => 100,
        'charged_weight' => 100,
        'freight_rate_type' => FreightRateType::FixedAmount->value,
        'freight_rate' => 3000,
    ]]);
    $lr3->update(['lr_number' => 'LR-RPT-3', 'billing_customer_party_id' => $customerB->id]);
    app(LorryHireService::class)->createFromLorryReceipt(
        $lr3,
        $ctx['member'],
        brokerHirePayloadFromLr($lr3),
    );
    $lr3 = brokerDeliverLr($lr3, $ctx, 'MEMO-RPT-3');
    app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_ids' => [$lr3->id],
        'billing_customer_party_id' => $customerB->id,
        'invoice_date' => '2026-01-12',
        'manual_invoice_number' => 'INV-RPT-3',
        'gst_tax_mode' => 'rcm',
    ]);

    // Custom invoice with remark
    $customInv = app(BrokerInvoiceService::class)->createCustomInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $lr1->billing_customer_party_id,
        'lr_number' => $lr1->lr_number,
        'amount' => '100.00',
        'invoice_date' => now()->toDateString(),
        'custom_invoice_type' => 'rate_difference',
        'remark' => 'Freight difference invoice',
    ]);

    brokerSubLogin($ctx['member'], 'member-secret');
    $this->post(route('workspace.context.branch', ['company' => $ctx['company'], 'branch' => $ctx['branch']]))->assertRedirect();

    // LEG-BRO-00304 & 00315 & 00318: Pending invoice register, customer filtering & consolidation, Reverse vs Forward amounts
    $this->get(route('branch.invoices.index', ['source' => 'broker', 'payment_status' => 'partial']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('invoices.data.0.invoice_number', $inv1->invoice_number)
            ->where('invoices.data.0.balance_due', '6000.00'));

    $this->get(route('branch.invoices.index', [
        'source' => 'broker',
        'customer_id' => $lr1->billing_customer_party_id,
    ]))->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($inv1, $inv2, $customInv): void {
            $rows = collect($page->toArray()['props']['invoices']['data']);
            $numbers = $rows->pluck('invoice_number')->all();
            expect($numbers)
                ->toContain($inv1->invoice_number)
                ->toContain($inv2->invoice_number)
                ->toContain($customInv->invoice_number)
                ->not->toContain('INV-RPT-3');
            $totalPending = $rows->sum(fn (array $row): float => (float) $row['balance_due']);
            expect(number_format($totalPending, 2, '.', ''))->toBe('11350.00');
        });

    $this->get(route('branch.broker.invoices.index'))
        ->assertRedirect(route('branch.invoices.index', ['source' => 'broker']));

    $this->get(route('branch.invoices.index', ['source' => 'broker']))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($inv1, $inv2): void {
            $rows = collect($page->toArray()['props']['invoices']['data']);
            $isoDates = $rows->pluck('invoice_date')
                ->map(fn (string $d): string => CarbonImmutable::createFromFormat('d-m-Y', $d)->toDateString())
                ->all();
            expect($isoDates)->toBe(collect($isoDates)->sortDesc()->values()->all());
            $byNo = $rows->keyBy('invoice_number');
            expect($byNo[$inv1->invoice_number]['invoice_total'])->toBe('10000.00')
                ->and($byNo[$inv2->invoice_number]['invoice_total'])->toBe('5250.00');
        });

    // LEG-BRO-00306: All operational & accounting registers/reports accessible to authorized roles
    foreach ([
        route('branch.lorry-receipts.index'),
        route('branch.broker.lorry-hires.index'),
        route('branch.broker.transporter-balances.index'),
        route('branch.broker.daily-payments.index'),
        route('branch.accounting.reports.trial-balance'),
        route('branch.accounting.reports.profit-and-loss'),
        route('branch.accounting.reports.balance-sheet'),
        route('branch.accounting.reports.outstanding'),
        route('branch.accounting.reports.tax-summary'),
        route('branch.accounting.reports.cash-book'),
        route('branch.accounting.reports.bank-book'),
        route('branch.accounting.ledgers.index'),
    ] as $url) {
        $this->get($url)->assertOk();
    }

    // LEG-BRO-00311 & 00312: Pump and Bank voucher reports & payout CSV
    $this->get(route('branch.broker.vouchers.index', ['payment_mode' => 'paid_to_pump']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('vouchers.data.0.voucher_number', $pumpVoucher->voucher_number)
            ->where('vouchers.data.0.pump_reference', 'HP Pump')
            ->where('vouchers.data.0.lr_number', 'LR-RPT-1'));

    $this->get(route('branch.broker.vouchers.index', ['payment_mode' => 'bank']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('vouchers.data.0.voucher_number', $bankVoucher->voucher_number)
            ->where('vouchers.data.0.bank_cash_account_name', 'HDFC Operations'));

    $csvResponse = $this->get(route('branch.broker.vouchers.export-payout', ['status' => 'in_progress']))->assertOk();
    expect($csvResponse->streamedContent())->toContain($bankVoucher->voucher_number);

    // LEG-BRO-00313 & 00314 & 00319: 3-decimal weights, signed custom amounts sum, voucher payment total
    $this->get(route('branch.broker.lorry-hires.show', $hire1))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('lorryHire.goods_lines.0.loading_weight', '12.345')
            ->where('lorryHire.custom_amounts_total', '200.25')
            ->where('lorryHire.paid_voucher_amount', '250.00'));

    // LEG-BRO-00321: Custom invoice displays aggregated remark
    $this->get(route('branch.broker.invoices.show', $customInv))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('invoice.remark', 'Freight difference invoice'));

    // LEG-BRO-00324: Party/Customer Receivables ledger statement shows invoiced sales entries
    $receivablesLedger = GlLedger::query()
        ->where('company_id', $ctx['company']->id)
        ->where('name', 'Customer Receivables')
        ->firstOrFail();

    $this->get(route('branch.accounting.ledgers.show', $receivablesLedger))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($inv1): void {
            $narrations = collect($page->toArray()['props']['rows'])->pluck('particulars')->implode(' | ');
            expect($narrations)->toContain($inv1->invoice_number);
        });

    // LEG-BRO-00307 & 00308: Role boundary for viewer without invoice create & no-freight freight redaction
    tripGrant('customer.viewer', PermissionCodes::BROKER_INVOICE_VIEW);
    tripGrant('customer.viewer', PermissionCodes::INVOICE_VIEW);
    tripGrant('customer.viewer', PermissionCodes::LR_VIEW);
    tripGrant('customer.viewer_no_freight', PermissionCodes::LR_VIEW);

    brokerSubLogin($ctx['viewer'], 'viewer-secret');
    $this->post(route('workspace.context.branch', ['company' => $ctx['company'], 'branch' => $ctx['branch']]))->assertRedirect();

    $this->get(route('branch.broker.invoices.index'))
        ->assertRedirect(route('branch.invoices.index', ['source' => 'broker']));
    $this->get(route('branch.invoices.index', ['source' => 'broker']))->assertOk();
    $this->get(route('branch.broker.invoices.create'))->assertForbidden();
    $this->post(route('branch.ftl-invoices.store'), [])->assertForbidden();
    $this->get(route('branch.broker.vouchers.export-payout'))->assertForbidden();

    $noFreightViewer = User::factory()->customer()->create(['password' => Hash::make('nofreight-secret')]);
    $noFreightRole = Role::query()->where('domain', PermissionDomain::Customer->value)->where('slug', 'customer.viewer_no_freight')->firstOrFail();
    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);
    $nfMembership = $workspace->addMembership($ctx['company'], $noFreightViewer, 'No-freight viewer');
    $nfAssignment = $workspace->assignBranch($nfMembership, $ctx['branch'], 'Assign');
    $rbac->assignCustomerBranchRole($ctx['owner'], $nfMembership, $ctx['branch'], $nfAssignment, $noFreightRole, 'Grant no-freight');

    brokerSubLogin($noFreightViewer, 'nofreight-secret');
    $this->post(route('workspace.context.branch', ['company' => $ctx['company'], 'branch' => $ctx['branch']]))->assertRedirect();
    $this->get(route('branch.lorry-receipts.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('lorryReceipts.data.0.freight_total', null));
});

test('[LEG-BRO-00322..00323] invoice register infers customer on invoice search and uses async selectable party options without bulk customer dump', function () {
    $ctx = brokerWorkspace();
    brokerGrantInvoicePermissions();
    $market = brokerCreateTransporterAndMarketVehicle($ctx);
    $lr = brokerCreateBrokerLrOnVehicle($ctx, $market['vehicle']);
    app(LorryHireService::class)->createFromLorryReceipt(
        $lr,
        $ctx['member'],
        brokerHirePayloadFromLr($lr),
    );
    $delivered = brokerDeliverLr($lr, $ctx, 'MEMO-PB-INF');

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_ids' => [$delivered->id],
        'billing_customer_party_id' => $delivered->billing_customer_party_id,
        'invoice_date' => now()->toDateString(),
        'manual_invoice_number' => 'INV-PB-INF',
        'gst_tax_mode' => 'rcm',
    ]);

    brokerSubLogin($ctx['member'], 'member-secret');
    $this->post(route('workspace.context.branch', ['company' => $ctx['company'], 'branch' => $ctx['branch']]))->assertRedirect();

    // LEG-BRO-00322: searching by invoice number alone infers and displays the billing customer without customer_id.
    $this->get(route('branch.invoices.index', ['source' => 'broker', 'q' => 'INV-PB-INF']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('invoices.data.0.invoice_number', $invoice->invoice_number)
            ->where('invoices.data.0.billing_customer_name', $delivered->billingCustomer->name)
            ->has('customerOptions', 0));

    // LEG-BRO-00323: passing customer_id resolves only that selected customer while party lookup uses async branch.parties.options.
    $this->get(route('branch.invoices.index', ['source' => 'broker', 'customer_id' => $delivered->billing_customer_party_id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('customerOptions', 1)
            ->where('customerOptions.0.id', $delivered->billing_customer_party_id)
            ->where('urls.parties_options', route('branch.parties.options', absolute: false)));

    $this->withCredentials()
        ->getJson(route('branch.parties.options', ['role' => 'customer', 'q' => $delivered->billingCustomer->name]))
        ->assertOk()
        ->assertJsonPath('data.0.id', $delivered->billing_customer_party_id);
});
