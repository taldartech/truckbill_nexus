<?php

/**
 * Legacy reference: legacy/truckbill_broker/tests/Feature/Freight/FreightBookingTest.php
 *
 * Complete adapted execution of all FreightBookingTest scenarios (LEG-BRO-00133 .. LEG-BRO-00170)
 * against Nexus HTTP endpoints, Inertia props, domain services, Book Balance, and Accounting.
 */

use App\Domains\Accounting\Enums\AccountingPostingStatus;
use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Adjustment\BrokerAdjustmentService;
use App\Domains\Broker\Enums\BookBalanceEntryType;
use App\Domains\Broker\Enums\BrokerAdjustmentType;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Exceptions\BrokerAuthorizationException;
use App\Domains\Broker\Exceptions\BrokerConflictException;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\LinkedBilty\LinkedBiltyCombinedPaymentService;
use App\Domains\Broker\LinkedBilty\LinkedBiltyGroupService;
use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Broker\LorryHire\LorryHireCancellationService;
use App\Domains\Broker\LorryHire\LorryHireRevisionService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Broker\Voucher\TransporterBookBalanceService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\BankCashAccount;
use App\Models\BrokerAdjustment;
use App\Models\BrokerDelivery;
use App\Models\CustomerWebSession;
use App\Models\LorryHire;
use App\Models\LorryHireRevision;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\Role;
use App\Models\TransporterBookBalanceEntry;
use App\Models\TransporterVoucher;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditEntry;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    brokerGrantLorryHirePermissions();
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantVoucherPermissions();
    brokerGrantLinkedBiltyPermissions();
    brokerGrantInvoicePermissions();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    TenantContextHolder::clear();
});

function freightParityActAs(array $ctx, string|User $user = 'member'): User
{
    $actor = is_string($user) ? $ctx[$user] : $user;
    test()->withoutMiddleware(PreventRequestForgery::class);
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $actor->id)->delete();
    test()->actingAs($actor);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    return $actor;
}

function freightParityAssignNoFreightViewer(array $ctx): User
{
    $user = User::factory()->customer()->create();
    $workspace = app(CompanyWorkspaceService::class);
    $membership = $workspace->addMembership($ctx['company'], $user, 'Join no-freight viewer');
    $assignment = $workspace->assignBranch($membership, $ctx['branch'], 'Assign branch');
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $ctx['owner'],
        $membership,
        $ctx['branch'],
        $assignment,
        Role::query()->where('slug', 'customer.viewer_no_freight')->where('domain', PermissionDomain::Customer->value)->firstOrFail(),
        'Grant no-freight viewer',
    );
    tripGrant('customer.viewer_no_freight', PermissionCodes::BROKER_LORRY_HIRE_VIEW);

    return $user;
}

/**
 * Broker LR of 10 MT charged weight whose transporter defaults to 2% TDS (active PAN, no declaration).
 *
 * @param  array<string, mixed>  $ctx
 */
function freightParityLr(
    array $ctx,
    string $panStatus = 'active',
    bool $declaration = false,
    ?Vehicle $vehicle = null,
    ?Party $customer = null,
    string|int|float $rate = 1000,
    ?string $pan = null,
): LorryReceipt {
    $goods = [[
        'goods_type_id' => $ctx['goodsType']->id,
        'package_type_id' => $ctx['packageType']->id,
        'goods_description' => 'Cement',
        'package_count' => 1,
        'actual_weight' => 10000,
        'charged_weight' => 10000,
        'freight_rate_type' => FreightRateType::PerChargedWeight->value,
        'freight_rate' => $rate,
    ]];

    $lr = $vehicle !== null
        ? brokerCreateBrokerLrOnVehicle($ctx, $vehicle, $goods)
        : brokerCreateBrokerLr($ctx, $goods);

    if ($customer !== null) {
        $lr->forceFill(['billing_customer_party_id' => $customer->id])->save();
    }

    $panValue = $pan ?? 'BRKTR5678B';

    Party::query()->whereKey($lr->intended_payee_party_id)->update(['pan' => $panValue]);
    PartyRole::query()
        ->where('party_id', $lr->intended_payee_party_id)
        ->where('role', PartyRoleType::Transporter->value)
        ->firstOrFail()
        ->forceFill(['role_attributes' => [
            'pan' => $panValue,
            'pan_status' => $panStatus,
            'declaration' => $declaration,
        ]])->save();

    return $lr->fresh();
}

/**
 * @param  array<string, mixed>  $ctx
 */
function freightParityHire(array $ctx, ?LorryReceipt $lr = null, string|int|float $rate = '1000'): LorryHire
{
    $lr ??= freightParityLr($ctx);

    return app(LorryHireService::class)->createFromLorryReceipt($lr, $ctx['member'], [
        'goods_lines' => [[
            'lr_goods_row_id' => $lr->goodsRows()->firstOrFail()->id,
            'rate_type' => FreightRateType::PerChargedWeight->value,
            'rate' => (string) $rate,
        ]],
        'tds_amount' => '999',
        'advance_amount' => '2500',
        'tr_amount' => '1',
    ]);
}

/**
 * @return array<string, mixed>
 */
function freightParityRevisePayload(LorryHire $hire, array $extra = []): array
{
    $hire->loadMissing(['goodsLines', 'customAmounts']);
    $line = $hire->goodsLines->firstOrFail();

    return array_merge([
        'edit_remark' => 'Legacy freight booking update',
        'goods_lines' => [[
            'lr_goods_row_id' => $line->lr_goods_row_id,
            'rate_type' => $line->rate_type->value,
            'rate' => $line->rate,
        ]],
        'custom_amounts' => $hire->customAmounts->map(fn ($row): array => [
            'id' => $row->id,
            'description' => $row->description,
            'amount' => number_format((float) $row->amount, 2, '.', ''),
        ])->all(),
    ], $extra);
}

/**
 * Create a paid voucher for $amount on $hire via real service status transitions.
 */
function freightParityPayVoucher(
    array $ctx,
    LorryHire $hire,
    string $amount,
    VoucherPaymentType $type = VoucherPaymentType::Partial,
    VoucherPaymentMode $mode = VoucherPaymentMode::Cash,
    ?string $pumpReference = null,
    ?string $bankCashAccountId = null,
): TransporterVoucher {
    $vouchers = app(TransporterVoucherService::class);

    if (
        $bankCashAccountId === null
        && in_array($mode, [VoucherPaymentMode::Cash, VoucherPaymentMode::Bank], true)
    ) {
        $bankCashAccountId = $mode === VoucherPaymentMode::Cash
            ? brokerCashAccount($ctx, 'Freight Parity Cash')->id
            : BankCashAccount::query()->firstOrCreate(
                [
                    'company_id' => $ctx['company']->id,
                    'branch_id' => $ctx['branch']->id,
                    'name' => 'Freight Parity Bank',
                    'account_kind' => 'bank',
                ],
                [
                    'id' => (string) Str::uuid(),
                    'bank_name' => 'Demo Bank',
                    'account_number' => 'PARITY0001',
                    'ifsc' => 'DEMO0001234',
                    'account_holder_name' => 'Parity Holder',
                    'is_active' => true,
                ],
            )->id;
    }

    $voucher = $vouchers->createForLorryHire($hire->fresh(), $ctx['member'], [
        'amount' => $amount,
        'payment_type' => $type->value,
        'payment_mode' => $mode->value,
        'pump_reference' => $pumpReference,
        'bank_cash_account_id' => $bankCashAccountId,
        'confirm_duplicate' => true,
    ]);

    if ($voucher->status === VoucherStatus::Pending) {
        $voucher = $vouchers->transitionStatus($voucher, $ctx['member'], VoucherStatus::InProgress);
    }

    if ($voucher->status === VoucherStatus::InProgress) {
        $paymentDetails = $bankCashAccountId !== null
            ? ['bank_cash_account_id' => $bankCashAccountId]
            : [];
        $voucher = $vouchers->transitionStatus(
            $voucher,
            $ctx['member'],
            VoucherStatus::Paid,
            $paymentDetails,
        );
    }

    return $voucher->fresh();
}

test('LEG-BRO-00133 admin member and viewer can access good hires register with financial summary and freight redaction', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = freightParityHire($ctx);

    foreach (['owner', 'member', 'viewer'] as $roleUser) {
        freightParityActAs($ctx, $roleUser);

        $this->get(route('branch.broker.lorry-hires.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('broker/lorry-hires/index')
                ->has('lorryHires.data', 1)
                ->where('lorryHires.meta.total', 1)
                ->where('lorryHires.data.0.hire_number', $hire->hire_number)
                ->where('lorryHires.data.0.lr_number', $hire->lorryReceipt->lr_number)
                ->where('lorryHires.data.0.freight_total', '10000.00')
                ->where('lorryHires.data.0.outstanding_amount', '9800.00')
                ->where('summary.record_count', 1)
                ->where('summary.freight_total', '10000.00')
                ->where('summary.tds_amount', '200.00')
                ->where('summary.net_payable', '9800.00')
                ->where('summary.remaining_payable', '9800.00'));
    }

    $noFreightUser = freightParityAssignNoFreightViewer($ctx);
    freightParityActAs($ctx, $noFreightUser);
    $this->get(route('branch.broker.lorry-hires.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('lorryHires.data.0.freight_total', null)
            ->where('lorryHires.data.0.outstanding_amount', null)
            ->where('summary.freight_total', null)
            ->where('summary.remaining_payable', null));
});

test('LEG-BRO-00134 good hires register supports search by voucher lr route customer truck filters pagination and sorting', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $hireOne = freightParityHire($ctx, rate: '1000');
    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hireOne, $ctx['member'], [
        'amount' => '1500.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]);
    $voucher->forceFill(['voucher_number' => 'V-343233'])->save();

    $hireTwo = freightParityHire($ctx, rate: '2000');

    // Search by joined voucher number
    freightParityActAs($ctx, 'member');
    $this->get(route('branch.broker.lorry-hires.index', ['search' => '343233']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('lorryHires.data', 1)
            ->where('lorryHires.data.0.id', $hireOne->id)
            ->where('lorryHires.data.0.voucher_numbers.0', 'V-343233'));

    // Search by Bilty LR number
    freightParityActAs($ctx, 'member');
    $this->get(route('branch.broker.lorry-hires.index', ['lr_number' => $hireTwo->lorryReceipt->lr_number]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('lorryHires.data', 1)
            ->where('lorryHires.data.0.id', $hireTwo->id));

    // Filter by transporter party + pending_memo
    freightParityActAs($ctx, 'member');
    $this->get(route('branch.broker.lorry-hires.index', [
        'transporter_party_id' => $hireTwo->transporter_party_id,
        'pending_memo' => 1,
    ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('lorryHires.data', 1)
            ->where('lorryHires.data.0.id', $hireTwo->id));

    // Pagination + sorting by freight_total asc
    freightParityActAs($ctx, 'member');
    $this->get(route('branch.broker.lorry-hires.index', [
        'sort_by' => 'freight_total',
        'sort_dir' => 'asc',
        'per_page' => 1,
        'page' => 2,
    ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('lorryHires.data', 1)
            ->where('lorryHires.meta.total', 2)
            ->where('lorryHires.meta.current_page', 2)
            ->where('lorryHires.meta.last_page', 2)
            ->where('lorryHires.data.0.id', $hireTwo->id)
            ->where('summary.record_count', 2)
            ->where('summary.freight_total', '30000.00'));
});

test('LEG-BRO-00135 good hires register search with no matches returns empty results cleanly', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    freightParityHire($ctx);

    freightParityActAs($ctx, 'member');
    $this->get(route('branch.broker.lorry-hires.index', ['search' => 'ZZZ-NO-MATCH-TERM']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('lorryHires.data', 0)
            ->where('lorryHires.meta.total', 0)
            ->where('summary.record_count', 0)
            ->where('summary.freight_total', '0.00'));
});

test('LEG-BRO-00136 guest unauthorized user and cross-branch user are blocked from good hires register', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = freightParityHire($ctx);

    // True guest redirected to login
    Auth::logout();
    test()->flushSession();
    $this->get(route('branch.broker.lorry-hires.index'))
        ->assertRedirect(route('login'));

    // Authenticated user belonging to another company/branch cannot access this branch or its hire
    $outsider = User::factory()->customer()->create();
    $otherCompany = app(CompanyWorkspaceService::class)->createCompany($outsider, 'Other Broker Co');
    $otherBranch = $otherCompany->branches()->firstOrFail();
    tripActivate($otherCompany, $otherBranch);

    test()->withoutMiddleware(PreventRequestForgery::class);
    CustomerWebSession::query()->where('user_id', $outsider->id)->delete();
    test()->actingAs($outsider);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($otherCompany, $otherBranch);

    $this->get(route('branch.broker.lorry-hires.show', [$hire]))->assertNotFound();

    // Missing branch session redirects authenticated user to workspace landing
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $outsider->id)->delete();
    test()->actingAs($outsider);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    $this->get(route('branch.broker.lorry-hires.index'))->assertRedirect(route('workspace.landing'));
});

test('LEG-BRO-00137 LEG-BRO-00138 store creates hire from bilty and ignores client financial totals', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $lr = freightParityLr($ctx);
    $hire = freightParityHire($ctx, $lr);

    expect($hire->lorry_receipt_id)->toBe($lr->id)
        ->and($hire->freight_total)->toBe('10000.00')
        ->and($hire->tds_amount)->toBe('200.00')
        ->and($hire->paid_amount)->toBe('0.00')
        ->and($hire->outstanding_amount)->toBe('9800.00')
        ->and($lr->fresh()->status)->toBe(LrStatus::InProgress);
});

test('LEG-BRO-00139 store prevents a second active hire for the same bilty via service and http', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = freightParityHire($ctx);
    $lr = $hire->lorryReceipt;

    expect(fn () => freightParityHire($ctx, $lr))
        ->toThrow(BrokerConflictException::class, 'already has an active Lorry Hire');

    freightParityActAs($ctx, 'member');
    $this->post(route('branch.broker.lorry-hires.store-from-lr', [$lr]), [
        'goods_lines' => [[
            'lr_goods_row_id' => $lr->goodsRows()->firstOrFail()->id,
            'rate_type' => FreightRateType::PerChargedWeight->value,
            'rate' => '1000',
        ]],
    ])->assertRedirect(route('branch.broker.lorry-hires.show', [$hire]));

    expect(LorryHire::query()->where('lorry_receipt_id', $lr->id)->count())->toBe(1);
});

test('LEG-BRO-00140 member with create permission can create hire and viewer cannot', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $lr = freightParityLr($ctx);

    $hire = app(LorryHireService::class)->createFromLorryReceipt($lr, $ctx['member'], [
        'goods_lines' => [[
            'lr_goods_row_id' => $lr->goodsRows()->firstOrFail()->id,
            'rate_type' => FreightRateType::PerChargedWeight->value,
            'rate' => '1000',
        ]],
    ]);

    expect($hire->company_id)->toBe($ctx['company']->id);

    $other = freightParityLr($ctx);
    expect(fn () => app(LorryHireService::class)->createFromLorryReceipt($other, $ctx['viewer'], [
        'goods_lines' => [[
            'lr_goods_row_id' => $other->goodsRows()->firstOrFail()->id,
            'rate_type' => FreightRateType::PerChargedWeight->value,
            'rate' => '1000',
        ]],
    ]))->toThrow(BrokerAuthorizationException::class);

    freightParityActAs($ctx, 'viewer');
    $this->post(route('branch.broker.lorry-hires.store-from-lr', [$other]), [
        'goods_lines' => [[
            'lr_goods_row_id' => $other->goodsRows()->firstOrFail()->id,
            'rate_type' => FreightRateType::PerChargedWeight->value,
            'rate' => '1000',
        ]],
    ])->assertForbidden();
});

test('LEG-BRO-00141 payment history endpoint and hire details return previous payments with access control', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = freightParityHire($ctx);

    $bankAccount = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'name' => 'HDFC Current',
        'account_kind' => 'bank',
        'is_active' => true,
    ]);

    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '1250.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Bank->value,
        'bank_cash_account_id' => $bankAccount->id,
        'voucher_date' => now()->toDateString(),
    ]);

    freightParityActAs($ctx, 'member');
    $this->getJson(route('branch.broker.vouchers.payment-context', ['hire_ids' => [$hire->id]]))
        ->assertOk()
        ->assertJsonPath('previous_payments.0.voucher_number', $voucher->voucher_number)
        ->assertJsonPath('previous_payments.0.payment_type_value', VoucherPaymentType::Advance->value)
        ->assertJsonPath('previous_payments.0.payment_mode_value', VoucherPaymentMode::Bank->value)
        ->assertJsonPath('previous_payments.0.amount', '1250.00')
        ->assertJsonPath('previous_payments.0.status', VoucherStatus::Pending->value)
        ->assertJsonPath('previous_payments.0.bank_cash_account_name', 'HDFC Current')
        ->assertJsonPath('previous_payments.0.lr_number', $hire->lorryReceipt->lr_number)
        ->assertJsonPath('previous_payments.0.urls.show', route('branch.broker.vouchers.show', [$voucher], absolute: false));

    freightParityActAs($ctx, 'member');
    $this->get(route('branch.broker.vouchers.show', [$voucher]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/vouchers/show')
            ->where('voucher.voucher_number', $voucher->voucher_number));

    freightParityActAs($ctx, 'viewer');
    $this->getJson(route('branch.broker.vouchers.payment-context', ['hire_ids' => [$hire->id]]))
        ->assertForbidden();
});

test('LEG-BRO-00142 payment history includes pump details and hire show redacts amounts for no-freight viewer', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = freightParityHire($ctx);

    $pumpParty = brokerCreatePumpVendorParty($ctx, 'HP Pump');
    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '500.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::PaidToPump->value,
        'pump_vendor_party_id' => $pumpParty->id,
        'voucher_date' => now()->toDateString(),
    ]);

    freightParityActAs($ctx, 'member');
    $this->getJson(route('branch.broker.vouchers.payment-context', ['hire_ids' => [$hire->id]]))
        ->assertOk()
        ->assertJsonPath('previous_payments.0.pump_details.pump_name', 'HP Pump')
        ->assertJsonPath('previous_payments.0.pump_reference', 'HP Pump')
        ->assertJsonPath('previous_payments.0.payment_mode_value', VoucherPaymentMode::PaidToPump->value);

    freightParityActAs($ctx, 'member');
    $this->get(route('branch.broker.lorry-hires.show', [$hire]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/lorry-hires/show')
            ->where('lorryHire.vouchers.0.voucher_number', $voucher->voucher_number)
            ->where('lorryHire.vouchers.0.pump_details.pump_name', 'HP Pump')
            ->where('lorryHire.vouchers.0.pump_reference', 'HP Pump')
            ->where('lorryHire.vouchers.0.amount', '500.00'));

    $noFreightUser = freightParityAssignNoFreightViewer($ctx);
    freightParityActAs($ctx, $noFreightUser);
    $this->get(route('branch.broker.lorry-hires.show', [$hire]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('lorryHire.vouchers.0.voucher_number', $voucher->voucher_number)
            ->where('lorryHire.vouchers.0.pump_reference', 'HP Pump')
            ->where('lorryHire.vouchers.0.amount', null));
});

test('LEG-BRO-00143 update persists revised freight while locking tds and snapshot after submission date with accounting entry', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2025-01-15 12:00:00', 'Asia/Kolkata'));
    $ctx = brokerWorkspace(['accounting']);
    tripActivate($ctx['company'], $ctx['branch']);

    $hire = freightParityHire($ctx);
    brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-TDS-LOCK');

    // Advance past Feb 3 TDS submission deadline
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2025-02-05 12:00:00', 'Asia/Kolkata'));

    $payload = freightParityRevisePayload($hire, [
        'edit_remark' => 'Rate revised after TDS submission deadline',
        'goods_lines' => [[
            'lr_goods_row_id' => $hire->goodsLines()->firstOrFail()->lr_goods_row_id,
            'rate_type' => FreightRateType::PerChargedWeight->value,
            'rate' => '900',
        ]],
    ]);

    freightParityActAs($ctx, 'member');
    $this->postJson(route('branch.broker.lorry-hires.revision-preview', [$hire]), $payload)
        ->assertOk()
        ->assertJsonPath('after.freight_total', '9000.00')
        ->assertJsonPath('after.tds_amount', '200.00')
        ->assertJsonPath('after.outstanding_amount', '8800.00')
        ->assertJsonPath('tds_locked_reason', fn ($reason) => is_string($reason) && str_contains($reason, 'TDS submission date'));

    freightParityActAs($ctx, 'member');
    $this->put(route('branch.broker.lorry-hires.update', [$hire]), $payload)
        ->assertRedirect(route('branch.broker.lorry-hires.show', [$hire]));

    $fresh = $hire->fresh(['tdsSnapshot', 'revisions']);
    expect($fresh->freight_total)->toBe('9000.00')
        ->and($fresh->tds_amount)->toBe('200.00')
        ->and($fresh->outstanding_amount)->toBe('8800.00')
        ->and($fresh->tdsSnapshot?->tds_amount)->toBe('200.00')
        ->and($fresh->tdsSnapshot?->freight_basis)->toBe('10000.00');

    $revision = $fresh->revisions->firstOrFail();
    expect($revision->freight_delta)->toBe('-1000.00')
        ->and($revision->tds_delta)->toBe('0.00')
        ->and(AccountingPostingLink::query()
            ->where('company_id', $ctx['company']->id)
            ->where('source_type', LorryHireRevision::class)
            ->where('source_id', $revision->id)
            ->where('posting_purpose', 'hire_revised')
            ->where('status', AccountingPostingStatus::Posted->value)
            ->exists())->toBeTrue();
});

test('LEG-BRO-00144 LEG-BRO-00145 edit page exposes tds lock state vs auto-calculated state and hire financial summary', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2025-01-15 12:00:00', 'Asia/Kolkata'));
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = freightParityHire($ctx);

    // Before submission day (2025-02-01 < 2025-02-03) with outstanding balance -> TDS unlocked
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2025-02-01 12:00:00', 'Asia/Kolkata'));
    freightParityActAs($ctx, 'member');
    $this->get(route('branch.broker.lorry-hires.edit', [$hire]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/lorry-hires/edit')
            ->where('hire.tds_locked_reason', null)
            ->where('hire.freight_total', '10000.00')
            ->where('hire.tds_amount', '200.00')
            ->where('hire.net_payable', '9800.00')
            ->where('hire.balance_due', '9800.00')
            ->where('hire.adjustments_editable', false)
            ->where('tdsPreview.applicable_percent', '2.000')
            ->where('tdsPreview.explanation', fn ($text) => is_string($text) && $text !== ''));

    // Locked by submission date (2025-02-05 >= 2025-02-03)
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2025-02-05 12:00:00', 'Asia/Kolkata'));
    freightParityActAs($ctx, 'member');
    $this->get(route('branch.broker.lorry-hires.edit', [$hire]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('hire.tds_locked_reason', fn ($msg) => is_string($msg) && str_contains($msg, 'TDS submission date')));

    // Locked when settled
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2025-02-01 12:00:00', 'Asia/Kolkata'));
    freightParityPayVoucher($ctx, $hire, '9800.00', VoucherPaymentType::Final);
    freightParityActAs($ctx, 'member');
    $this->get(route('branch.broker.lorry-hires.edit', [$hire]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('hire.tds_locked_reason', 'TDS is locked because this Lorry Hire is fully settled.'));
});

test('LEG-BRO-00146 delivery-gated damage and shortage replace single active rows preserve audit history update accounting and adjust customer invoice', function () {
    $ctx = brokerWorkspace(['accounting']);
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = freightParityHire($ctx);

    // Undelivered edit must reject fixed adjustments
    freightParityActAs($ctx, 'member');
    $this->put(
        route('branch.broker.lorry-hires.update', [$hire]),
        freightParityRevisePayload($hire, [
            'edit_remark' => 'Premature shortage',
            'fixed_adjustments' => ['shortage' => '20'],
        ]),
    )->assertSessionHasErrors('fixed_adjustments');

    // Standalone adjustment endpoint cannot independently create fixed adjustments
    freightParityActAs($ctx, 'member');
    $this->post(route('branch.broker.lorry-hires.adjustments.store', [$hire]), [
        'type' => BrokerAdjustmentType::Shortage->value,
        'amount' => '20',
    ])->assertSessionHasErrors('type');
    expect(BrokerAdjustment::query()->where('lorry_hire_id', $hire->id)->count())->toBe(0);

    // POD/Memo flow cannot independently create fixed adjustments
    freightParityActAs($ctx, 'member');
    $this->post(route('branch.broker.deliveries.memo'), [
        'lorry_receipt_ids' => [$hire->lorry_receipt_id],
        'memo_number' => 'MEMO-DMG-1',
        'mark_delivered' => true,
        'shortage' => '50',
        'damage' => '40',
        'fixed_adjustments' => ['shortage' => '50', 'damage' => '40'],
    ])->assertRedirect();
    expect($hire->lorryReceipt->fresh()->status)->toBe(LrStatus::Delivered)
        ->and(BrokerAdjustment::query()->where('lorry_hire_id', $hire->id)->count())->toBe(0);

    // First Lorry Hire Edit: quantity * rate calculation
    freightParityActAs($ctx, 'member');
    $this->put(
        route('branch.broker.lorry-hires.update', [$hire]),
        freightParityRevisePayload($hire, [
            'edit_remark' => 'Initial unloading inspection',
            'fixed_adjustments' => [
                'damage_quantity' => '2',
                'damage_rate' => '25',
                'shortage_quantity' => '2',
                'shortage_rate' => '10',
            ],
        ]),
    )->assertRedirect(route('branch.broker.lorry-hires.show', [$hire]));

    $damageRow = BrokerAdjustment::query()->where('lorry_hire_id', $hire->id)->where('type', BrokerAdjustmentType::Damage->value)->firstOrFail();
    $shortageRow = BrokerAdjustment::query()->where('lorry_hire_id', $hire->id)->where('type', BrokerAdjustmentType::Shortage->value)->firstOrFail();

    expect($damageRow->amount)->toBe('50.00')
        ->and($shortageRow->amount)->toBe('20.00')
        ->and($damageRow->reason)->toBe('Initial unloading inspection')
        ->and($hire->fresh()->outstanding_amount)->toBe('9730.00');

    // Second Lorry Hire Edit: update values in place (no duplicate deductions, accounting reposts cleanly)
    freightParityActAs($ctx, 'member');
    $this->put(
        route('branch.broker.lorry-hires.update', [$hire]),
        freightParityRevisePayload($hire, [
            'edit_remark' => 'Re-verified shortage and damage',
            'fixed_adjustments' => [
                'damage_quantity' => '2',
                'damage_rate' => '35',
                'shortage' => '10',
            ],
        ]),
    )->assertRedirect(route('branch.broker.lorry-hires.show', [$hire]));

    expect(BrokerAdjustment::query()->where('lorry_hire_id', $hire->id)->whereNull('deleted_at')->count())->toBe(2)
        ->and($damageRow->fresh()->amount)->toBe('70.00')
        ->and($damageRow->fresh()->quantity)->toBe('2.000')
        ->and($damageRow->fresh()->rate)->toBe('35.0000')
        ->and($shortageRow->fresh()->amount)->toBe('10.00')
        ->and($damageRow->fresh()->reason)->toBe('Re-verified shortage and damage')
        ->and($hire->fresh()->outstanding_amount)->toBe('9720.00');

    $auditUpdate = AuditEntry::query()
        ->where('subject_type', BrokerAdjustment::class)
        ->where('subject_id', $damageRow->id)
        ->where('action', AuditAction::Updated->value)
        ->latest('created_at')
        ->firstOrFail();
    expect($auditUpdate->before['amount'])->toBe('50.00')
        ->and($auditUpdate->after['amount'])->toBe('70.00');

    expect(AccountingVoucher::query()
        ->where('company_id', $ctx['company']->id)
        ->where('status', 'reversed')
        ->count())->toBeGreaterThanOrEqual(2);
    expect(AccountingPostingLink::query()
        ->where('company_id', $ctx['company']->id)
        ->where('source_type', BrokerAdjustment::class)
        ->where('source_id', $damageRow->id)
        ->where('posting_purpose', 'broker_adjustment')
        ->where('status', AccountingPostingStatus::Posted->value)
        ->exists())->toBeTrue();

    $invoicePreview = app(BrokerInvoiceService::class)->previewAmounts(
        $ctx['company'],
        $ctx['branch'],
        [$hire->lorry_receipt_id],
    );
    expect($invoicePreview['lines'][0]['shortage_damage_amount'])->toBe('80.00')
        ->and($invoicePreview['lines'][0]['line_total'])->toBe('9920.00');
});

test('LEG-BRO-00148 document formula computes 20 percent tds from inactive pan rule and recalculates after adjustments and vouchers', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    // Real authoritative TDS rule: inactive PAN yields 20.000% TDS without forceFill
    $lr = freightParityLr($ctx, panStatus: 'inactive', declaration: false);
    $hire = freightParityHire($ctx, $lr);
    expect($hire->tds_percent)->toBe('20.000')
        ->and($hire->tds_amount)->toBe('2000.00')
        ->and($hire->outstanding_amount)->toBe('8000.00');

    brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-DOC-1');

    $adjustments = app(BrokerAdjustmentService::class);
    $adjustments->createUnloadingWeight($hire->fresh(), $ctx['member'], ['new_weight' => '8000']);
    $hire = $hire->fresh();
    app(LorryHireRevisionService::class)->revise($hire, $ctx['member'], freightParityRevisePayload($hire, [
        'goods_lines' => [[
            'lr_goods_row_id' => $hire->goodsLines()->firstOrFail()->lr_goods_row_id,
            'rate_type' => FreightRateType::PerChargedWeight->value,
            'rate' => '1100',
        ]],
    ]));

    $hire = $hire->fresh();
    $adjustments->createDetention($hire, $ctx['member'], ['amount' => '100']);
    $adjustments->createDeviation($hire->fresh(), $ctx['member'], ['amount' => '40']);
    $adjustments->createMiscExpense($hire->fresh(), $ctx['member'], ['amount' => '30']);
    $adjustments->createDamage($hire->fresh(), $ctx['member'], ['quantity' => '1', 'rate' => '20', 'amount' => '20']);
    $adjustments->createShortage($hire->fresh(), $ctx['member'], ['quantity' => '1', 'rate' => '50', 'amount' => '50']);

    $vouchers = app(TransporterVoucherService::class);
    foreach (['1000.00', '500.00'] as $amount) {
        $vouchers->createForLorryHire($hire->fresh(), $ctx['member'], [
            'amount' => $amount,
            'payment_type' => VoucherPaymentType::Partial->value,
            'payment_mode' => VoucherPaymentMode::Cash->value,
        ]);
    }

    $summary = app(LorryHireCalculationService::class)->summarize($hire->fresh(['adjustments', 'vouchers', 'customAmounts', 'bookBalanceEntries']));

    expect($hire->fresh()->freight_total)->toBe('8800.00')
        ->and($hire->fresh()->tds_amount)->toBe('2200.00')
        ->and($summary['reserved_voucher_amount'])->toBe('1500.00')
        ->and($summary['remaining_payable'])->toBe('5140.00');
});

test('LEG-BRO-00149 negative balance adjustment reconciles incrementally into transporter book balance when shortage applied after payment', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    // Individual PAN (4th char 'P') + active + no declaration -> 1.000% TDS naturally
    $lr = freightParityLr($ctx, panStatus: 'active', declaration: false, pan: 'BRKPR5678B');
    $hire = freightParityHire($ctx, $lr);
    expect($hire->tds_amount)->toBe('100.00')
        ->and($hire->outstanding_amount)->toBe('9900.00');

    freightParityPayVoucher($ctx, $hire, '9900.00', VoucherPaymentType::Final);
    brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-NEG-1');

    // Shortage 600 -> balance_due = -600.00 -> reconciled to Book Balance = 600.00
    app(BrokerAdjustmentService::class)->createShortage($hire->fresh(), $ctx['member'], [
        'quantity' => '1',
        'rate' => '600',
        'amount' => '600',
    ]);

    $bookBalances = app(TransporterBookBalanceService::class);
    $summaryOne = app(LorryHireCalculationService::class)->summarize($hire->fresh(['adjustments', 'vouchers', 'bookBalanceEntries']));
    expect($summaryOne['negative_adjusted_amount'])->toBe('600.00')
        ->and($summaryOne['outstanding_amount'])->toBe('0.00')
        ->and($bookBalances->availableBalance($ctx['company'], $ctx['branch'], $hire->transporter_party_id))->toBe('600.00');

    // Revise shortage to 5600 -> incremental 5000.00 reconciled (total negative_adjusted = 5600.00, outstanding = 0.00)
    app(BrokerAdjustmentService::class)->createShortage($hire->fresh(), $ctx['member'], [
        'quantity' => '1',
        'rate' => '5600',
        'amount' => '5600',
    ]);

    $summaryTwo = app(LorryHireCalculationService::class)->summarize($hire->fresh(['adjustments', 'vouchers', 'bookBalanceEntries']));
    expect($summaryTwo['negative_adjusted_amount'])->toBe('5600.00')
        ->and($summaryTwo['outstanding_amount'])->toBe('0.00')
        ->and($summaryTwo['balance_due'])->toBe('0.00')
        ->and($bookBalances->availableBalance($ctx['company'], $ctx['branch'], $hire->transporter_party_id))->toBe('5600.00')
        ->and(TransporterBookBalanceEntry::query()
            ->where('lorry_hire_id', $hire->id)
            ->where('entry_type', BookBalanceEntryType::ExcessPaymentAdjustment->value)
            ->count())->toBe(2);
});

test('LEG-BRO-00150 linked negative balance adjustment is skipped when group net balance is zero', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $market = brokerCreateTransporterAndMarketVehicle($ctx);
    $lrOne = freightParityLr($ctx, vehicle: $market['vehicle']);
    $lrTwo = freightParityLr($ctx, vehicle: $market['vehicle']);
    $hireOne = freightParityHire($ctx, $lrOne);
    $hireTwo = freightParityHire($ctx, $lrTwo);

    freightParityPayVoucher($ctx, $hireOne, '9300.00');
    freightParityPayVoucher($ctx, $hireTwo, '9300.00');

    app(LinkedBiltyGroupService::class)->createGroup($ctx['member'], $ctx['company'], $ctx['branch'], [
        'vehicle_id' => $market['vehicle']->id,
        'lorry_receipt_ids' => [$lrOne->id, $lrTwo->id],
    ]);

    brokerDeliverLr($hireTwo->lorryReceipt, $ctx, 'MEMO-LNK-ZERO');
    app(BrokerAdjustmentService::class)->createShortage($hireTwo->fresh(), $ctx['member'], [
        'quantity' => '1',
        'rate' => '1000',
        'amount' => '1000',
    ]);

    $calc = app(LorryHireCalculationService::class);
    $sumOne = $calc->summarize($hireOne->fresh(['adjustments', 'vouchers', 'bookBalanceEntries']));
    $sumTwo = $calc->summarize($hireTwo->fresh(['adjustments', 'vouchers', 'bookBalanceEntries']));

    expect($sumOne['outstanding_amount'])->toBe('500.00')
        ->and($sumOne['negative_adjusted_amount'])->toBe('0.00')
        ->and($sumTwo['outstanding_amount'])->toBe('-500.00')
        ->and($sumTwo['negative_adjusted_amount'])->toBe('0.00')
        ->and(app(TransporterBookBalanceService::class)->availableBalance($ctx['company'], $ctx['branch'], $market['transporter']->id))->toBe('0.00')
        ->and(TransporterBookBalanceEntry::query()->where('entry_type', BookBalanceEntryType::ExcessPaymentAdjustment->value)->count())->toBe(0);
});

test('LEG-BRO-00151 linked negative balance adjustment splits proportionally on combined group deficit', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $market = brokerCreateTransporterAndMarketVehicle($ctx);
    $lrOne = freightParityLr($ctx, vehicle: $market['vehicle']);
    $lrTwo = freightParityLr($ctx, vehicle: $market['vehicle']);
    $hireOne = freightParityHire($ctx, $lrOne);
    $hireTwo = freightParityHire($ctx, $lrTwo);

    freightParityPayVoucher($ctx, $hireOne, '9700.00');
    freightParityPayVoucher($ctx, $hireTwo, '9700.00');

    app(LinkedBiltyGroupService::class)->createGroup($ctx['member'], $ctx['company'], $ctx['branch'], [
        'vehicle_id' => $market['vehicle']->id,
        'lorry_receipt_ids' => [$lrOne->id, $lrTwo->id],
    ]);

    brokerDeliverLr($hireTwo->lorryReceipt, $ctx, 'MEMO-LNK-DEF');
    app(BrokerAdjustmentService::class)->createShortage($hireTwo->fresh(), $ctx['member'], [
        'quantity' => '1',
        'rate' => '250',
        'amount' => '250',
    ]);

    $calc = app(LorryHireCalculationService::class);
    $sumOne = $calc->summarize($hireOne->fresh(['adjustments', 'vouchers', 'bookBalanceEntries']));
    $sumTwo = $calc->summarize($hireTwo->fresh(['adjustments', 'vouchers', 'bookBalanceEntries']));

    expect($sumOne['outstanding_amount'])->toBe('100.00')
        ->and($sumOne['negative_adjusted_amount'])->toBe('0.00')
        ->and($sumTwo['negative_adjusted_amount'])->toBe('50.00')
        ->and($sumTwo['outstanding_amount'])->toBe('-100.00')
        ->and(bcadd($sumOne['outstanding_amount'], $sumTwo['outstanding_amount'], 2))->toBe('0.00')
        ->and(app(TransporterBookBalanceService::class)->availableBalance($ctx['company'], $ctx['branch'], $market['transporter']->id))->toBe('50.00')
        ->and(TransporterBookBalanceEntry::query()
            ->where('transporter_party_id', $market['transporter']->id)
            ->where('entry_type', BookBalanceEntryType::ExcessPaymentAdjustment->value)
            ->where('amount', '50.00')
            ->exists())->toBeTrue();
});

test('LEG-BRO-00152 LEG-BRO-00153 individual voucher payment rejected for linked booking zero-payable and unauthorized hires', function () {
    $ctx = brokerWorkspace(['accounting']);
    tripActivate($ctx['company'], $ctx['branch']);

    $market = brokerCreateTransporterAndMarketVehicle($ctx);
    $lrOne = freightParityLr($ctx, vehicle: $market['vehicle']);
    $lrTwo = freightParityLr($ctx, vehicle: $market['vehicle']);
    $hireOne = freightParityHire($ctx, $lrOne);
    $hireTwo = freightParityHire($ctx, $lrTwo);

    app(LinkedBiltyGroupService::class)->createGroup($ctx['member'], $ctx['company'], $ctx['branch'], [
        'vehicle_id' => $market['vehicle']->id,
        'lorry_receipt_ids' => [$lrOne->id, $lrTwo->id],
    ]);

    expect(fn () => app(TransporterVoucherService::class)->createForLorryHire($hireOne->fresh(), $ctx['member'], [
        'amount' => '1000.00',
        'payment_type' => VoucherPaymentType::Partial->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]))->toThrow(BrokerConflictException::class, 'Linked Bilty');

    freightParityActAs($ctx, 'member');
    $this->getJson(route('branch.broker.vouchers.payment-context', ['hire_ids' => [$hireOne->id]]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('hire_ids');

    freightParityActAs($ctx, 'member');
    $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [['lorry_hire_id' => $hireOne->id, 'amount' => '1000']],
        'payment_type' => VoucherPaymentType::Partial->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'voucher_date' => now()->toDateString(),
    ])->assertSessionHasErrors('lines');

    // Zero payable / duplicate settlement rejection
    $standalone = freightParityHire($ctx);
    freightParityPayVoucher($ctx, $standalone, '9800.00', VoucherPaymentType::Final);
    freightParityActAs($ctx, 'member');
    $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [['lorry_hire_id' => $standalone->id, 'amount' => '100']],
        'payment_type' => VoucherPaymentType::Final->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'voucher_date' => now()->toDateString(),
    ])->assertSessionHasErrors('lines');

    // Cancelled Hire voucher creation rejected without creating financial records
    $cancelledHire = freightParityHire($ctx);
    app(LorryHireCancellationService::class)->cancel(
        $cancelledHire,
        $ctx['member'],
        [
            'reason' => 'Cancelled before voucher payment',
            'settle_outstanding' => false,
        ],
    );
    freightParityActAs($ctx, 'member');
    $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [['lorry_hire_id' => $cancelledHire->id, 'amount' => '500']],
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'voucher_date' => now()->toDateString(),
    ])->assertSessionHasErrors('lines');

    // Cross-branch & cross-company Lorry Hire references rejected cleanly
    $otherBranch = app(CompanyWorkspaceService::class)
        ->createBranch($ctx['company'], 'Branch Two');
    tripActivate($ctx['company'], $otherBranch);
    $otherCompanyCtx = brokerWorkspace();
    tripActivate($otherCompanyCtx['company'], $otherCompanyCtx['branch']);
    $crossCompanyHire = freightParityHire($otherCompanyCtx);

    $otherBranchUser = $ctx['owner'];
    freightParityActAs(['company' => $ctx['company'], 'branch' => $otherBranch, 'owner' => $otherBranchUser], 'owner');
    $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [['lorry_hire_id' => $standalone->id, 'amount' => '100']],
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'voucher_date' => now()->toDateString(),
    ])->assertSessionHasErrors('lines');

    freightParityActAs($ctx, 'member');
    $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [['lorry_hire_id' => $crossCompanyHire->id, 'amount' => '100']],
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'voucher_date' => now()->toDateString(),
    ])->assertSessionHasErrors('lines');

    // Unauthorized viewer cannot create voucher
    $openHire = freightParityHire($ctx);
    freightParityActAs($ctx, 'viewer');
    $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [['lorry_hire_id' => $openHire->id, 'amount' => '500']],
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'voucher_date' => now()->toDateString(),
    ])->assertForbidden();

    expect(TransporterVoucher::query()->where('lorry_hire_id', $hireOne->id)->count())->toBe(0)
        ->and(TransporterVoucher::query()->where('lorry_hire_id', $cancelledHire->id)->count())->toBe(0)
        ->and(TransporterVoucher::query()->where('lorry_hire_id', $crossCompanyHire->id)->count())->toBe(0)
        ->and(TransporterVoucher::query()->where('lorry_hire_id', $openHire->id)->count())->toBe(0);
});

test('LEG-BRO-00154 LEG-BRO-00155 LEG-BRO-00156 LEG-BRO-00157 show page displays combined vs individual payment controls group totals and combined badge', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $singleHire = freightParityHire($ctx);
    freightParityActAs($ctx, 'member');
    $this->get(route('branch.broker.lorry-hires.show', [$singleHire]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('permissions.can_pay', true)
            ->where('permissions.can_pay_combined', false)
            ->where('linkedGroup', null));

    $market = brokerCreateTransporterAndMarketVehicle($ctx);
    $lrOne = freightParityLr($ctx, vehicle: $market['vehicle']);
    $lrTwo = freightParityLr($ctx, vehicle: $market['vehicle']);
    $hireOne = freightParityHire($ctx, $lrOne);
    $hireTwo = freightParityHire($ctx, $lrTwo);

    brokerDeliverLr($hireOne->lorryReceipt, $ctx, 'MEMO-COMB-1');
    app(BrokerAdjustmentService::class)->createShortage($hireOne->fresh(), $ctx['member'], [
        'quantity' => '1',
        'rate' => '100',
        'amount' => '100',
    ]);
    app(BrokerAdjustmentService::class)->createDamage($hireOne->fresh(), $ctx['member'], [
        'quantity' => '1',
        'rate' => '50',
        'amount' => '50',
    ]);

    $groupService = app(LinkedBiltyGroupService::class);
    $group = $groupService->createGroup($ctx['member'], $ctx['company'], $ctx['branch'], [
        'vehicle_id' => $market['vehicle']->id,
        'lorry_receipt_ids' => [$lrOne->id, $lrTwo->id],
    ]);

    freightParityActAs($ctx, 'member');
    $this->get(route('branch.broker.lorry-hires.show', [$hireOne]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('permissions.can_pay', false)
            ->where('permissions.can_pay_combined', true)
            ->where('linkedGroup.group_number', $group->group_number)
            ->where('linkedGroup.combined_amount', '19450.00')
            ->where('linkedGroup.shortage_amount', '100.00')
            ->where('linkedGroup.damage_amount', '50.00')
            ->where('linkedGroup.show_url', route('branch.broker.linked-bilties.show', [$group], absolute: false)));

    freightParityActAs($ctx, 'member');
    $this->get(route('branch.broker.linked-bilties.show', [$group]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('group.combined_amount', '19450.00')
            ->where('group.shortage_amount', '100.00')
            ->where('group.damage_amount', '50.00'));

    app(LinkedBiltyCombinedPaymentService::class)->pay($group->fresh(), $ctx['member'], [
        'amount' => '1500.00',
        'payment_type' => VoucherPaymentType::Partial->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'voucher_date' => now()->toDateString(),
        'idempotency_key' => 'parity-combined-1500',
    ]);

    freightParityActAs($ctx, 'member');
    $this->get(route('branch.broker.lorry-hires.show', [$hireOne]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('lorryHire.vouchers.0.is_combined', true)
            ->where('lorryHire.vouchers.0.linked_bilty_group_id', $group->id));
});

test('LEG-BRO-00158 voucher payment adjusts from transporter book balance and reports remaining balance', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = freightParityHire($ctx);

    $bookBalances = app(TransporterBookBalanceService::class);
    $bookBalances->recordTransaction($ctx['company'], $ctx['branch'], $ctx['member'], [
        'transporter_party_id' => $hire->transporter_party_id,
        'transaction_type' => 'advance',
        'amount' => '2500.00',
        'entry_date' => now()->toDateString(),
        'payment_mode' => 'cash',
        'remark' => 'Opening advance credit',
    ]);

    freightParityActAs($ctx, 'member');
    $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [['lorry_hire_id' => $hire->id, 'amount' => '1000.00']],
        'payment_type' => VoucherPaymentType::Final->value,
        'payment_mode' => VoucherPaymentMode::AdjustInAdvance->value,
        'voucher_date' => now()->toDateString(),
    ])
        ->assertRedirect()
        ->assertSessionHas('success', fn (string $msg): bool => str_contains($msg, '1500.00'));

    $summaryAfter = app(LorryHireCalculationService::class)->summarize(
        $hire->fresh(['adjustments', 'vouchers', 'bookBalanceEntries', 'customAmounts']),
    );
    expect($summaryAfter['remaining_payable'])->toBe('8800.00')
        ->and($summaryAfter['in_progress_voucher_amount'])->toBe('1000.00')
        ->and($bookBalances->availableBalance($ctx['company'], $ctx['branch'], $hire->transporter_party_id))->toBe('1500.00');

    $voucher = TransporterVoucher::query()->where('lorry_hire_id', $hire->id)->firstOrFail();
    app(TransporterVoucherService::class)->transitionStatus($voucher, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $voucher->bank_cash_account_id ?? brokerCashAccount($ctx)->id,
    ]);
    expect($hire->fresh()->outstanding_amount)->toBe('8800.00')
        ->and($hire->fresh()->paid_amount)->toBe('1000.00');
});

test('LEG-BRO-00159 positive custom amount increases remaining payable', function () {
    $summary = freightParityCustomSummary([['description' => 'Loading charge', 'amount' => '500']]);

    expect($summary['remaining_payable'])->toBe('5600.00');
});

test('LEG-BRO-00160 negative custom amount decreases remaining payable', function () {
    $summary = freightParityCustomSummary([['description' => 'Rate deduction', 'amount' => '-200']]);

    expect($summary['remaining_payable'])->toBe('4900.00');
});

test('LEG-BRO-00161 multiple custom amounts sum into remaining payable', function () {
    $summary = freightParityCustomSummary([
        ['description' => 'Loading charge', 'amount' => '300'],
        ['description' => 'Unloading charge', 'amount' => '200'],
    ]);

    expect($summary['remaining_payable'])->toBe('5600.00');
});

test('LEG-BRO-00162 removed custom amount row no longer affects remaining payable', function () {
    $ctx = freightParityPreparedHire();
    $hire = $ctx['hire'];
    $service = app(LorryHireRevisionService::class);
    $service->revise($hire, $ctx['member'], freightParityRevisePayload($hire, [
        'custom_amounts' => [
            ['description' => 'Loading charge', 'amount' => '500'],
            ['description' => 'Unloading charge', 'amount' => '300'],
        ],
    ]));
    $hire = $hire->fresh(['customAmounts', 'goodsLines']);
    $keep = $hire->customAmounts->firstWhere('description', 'Loading charge');
    $service->revise($hire, $ctx['member'], freightParityRevisePayload($hire, [
        'custom_amounts' => [[
            'id' => $keep->id,
            'description' => 'Loading charge',
            'amount' => '500',
        ]],
    ]));

    $summary = app(LorryHireCalculationService::class)->summarize($hire->fresh(['customAmounts', 'adjustments', 'vouchers', 'bookBalanceEntries']));

    expect($hire->fresh(['customAmounts'])->customAmounts)->toHaveCount(1)
        ->and($summary['remaining_payable'])->toBe('5600.00');
});

test('LEG-BRO-00163 custom amounts are additive with detention', function () {
    $ctx = freightParityPreparedHire();
    app(BrokerAdjustmentService::class)->createDetention($ctx['hire'], $ctx['member'], ['amount' => '100']);
    app(LorryHireRevisionService::class)->revise($ctx['hire']->fresh(), $ctx['member'], freightParityRevisePayload($ctx['hire'], [
        'custom_amounts' => [['description' => 'Loading charge', 'amount' => '500']],
    ]));

    $summary = app(LorryHireCalculationService::class)->summarize($ctx['hire']->fresh(['customAmounts', 'adjustments', 'vouchers', 'bookBalanceEntries']));

    expect($summary['remaining_payable'])->toBe('5700.00');
});

test('LEG-BRO-00164 voucher reservation respects custom amounts', function () {
    $ctx = freightParityPreparedHire();
    app(LorryHireRevisionService::class)->revise($ctx['hire'], $ctx['member'], freightParityRevisePayload($ctx['hire'], [
        'custom_amounts' => [['description' => 'Loading charge', 'amount' => '1000']],
    ]));
    $hire = $ctx['hire']->fresh();
    $summary = app(LorryHireCalculationService::class)->summarize($hire->fresh(['customAmounts', 'adjustments', 'vouchers', 'bookBalanceEntries']));

    app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => $summary['remaining_payable'],
        'payment_type' => VoucherPaymentType::Final->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]);

    $after = app(LorryHireCalculationService::class)->summarize($hire->fresh(['customAmounts', 'adjustments', 'vouchers', 'bookBalanceEntries']));

    expect($after['remaining_payable'])->toBe('0.00')
        ->and($after['net_payable'])->toBe(bcadd('6600.00', '1000.00', 2));
});

test('LEG-BRO-00165 edit and show pages display negative adjusted amount', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = freightParityHire($ctx);

    freightParityPayVoucher($ctx, $hire, '9800.00', VoucherPaymentType::Final);
    brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-NEG-DISP');
    app(BrokerAdjustmentService::class)->createShortage($hire->fresh(), $ctx['member'], [
        'quantity' => '1',
        'rate' => '250.50',
        'amount' => '250.50',
    ]);

    freightParityActAs($ctx, 'member');
    $this->get(route('branch.broker.lorry-hires.edit', [$hire]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('hire.negative_adjusted_amount', '250.50')
            ->where('hire.balance_due', '0.00'));

    freightParityActAs($ctx, 'member');
    $this->get(route('branch.broker.lorry-hires.show', [$hire]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('lorryHire.negative_adjusted_amount', '250.50')
            ->where('lorryHire.balance_due', '0.00'));
});

test('LEG-BRO-00166 show page displays custom amounts table and total', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = freightParityHire($ctx);

    app(LorryHireRevisionService::class)->revise($hire, $ctx['member'], freightParityRevisePayload($hire, [
        'custom_amounts' => [['description' => 'Gate pass fee', 'amount' => '150.00']],
    ]));

    freightParityActAs($ctx, 'member');
    $this->get(route('branch.broker.lorry-hires.show', [$hire]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('lorryHire.custom_amounts.0.description', 'Gate pass fee')
            ->where('lorryHire.custom_amounts.0.amount', '150.00')
            ->where('lorryHire.custom_amounts_total', '150.00'));
});

test('LEG-BRO-00167 LEG-BRO-00168 LEG-BRO-00169 LEG-BRO-00170 bulk and single memo pod stores date defaults to today rejects future and stays atomic', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-07 13:55:00', 'Asia/Kolkata'));
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $sharedCustomer = app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Shared Memo Customer',
            'contact_number' => '9800055999',
            'state' => 'MH',
            'city' => 'Mumbai',
            'is_gst_applicable' => false,
        ],
        roles: [['role' => PartyRoleType::Customer->value]],
        remark: 'Shared memo customer',
    );

    $otherCustomer = app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Other Memo Customer',
            'contact_number' => '9800055998',
            'state' => 'MH',
            'city' => 'Pune',
            'is_gst_applicable' => false,
        ],
        roles: [['role' => PartyRoleType::Customer->value]],
        remark: 'Other memo customer',
    );

    $bulkHireA = freightParityHire($ctx, freightParityLr($ctx, customer: $sharedCustomer));
    $bulkHireB = freightParityHire($ctx, freightParityLr($ctx, customer: $sharedCustomer));
    $otherHire = freightParityHire($ctx, freightParityLr($ctx, customer: $otherCustomer));

    // LEG-BRO-00169: future date rejected cleanly across all selected records
    freightParityActAs($ctx, 'member');
    $this->post(route('branch.broker.deliveries.memo'), [
        'lorry_receipt_ids' => [$bulkHireA->lorry_receipt_id, $bulkHireB->lorry_receipt_id],
        'memo_number' => 'MEMO-FUTURE',
        'memo_date' => '2026-10-08',
    ])->assertSessionHasErrors('memo_date');
    expect(BrokerDelivery::query()->whereIn('lorry_receipt_id', [$bulkHireA->lorry_receipt_id, $bulkHireB->lorry_receipt_id])->count())->toBe(0);

    // Atomic rejection when one selected Bilty belongs to a different customer
    freightParityActAs($ctx, 'member');
    $this->post(route('branch.broker.deliveries.memo'), [
        'lorry_receipt_ids' => [$bulkHireA->lorry_receipt_id, $otherHire->lorry_receipt_id],
        'memo_number' => 'MEMO-MIXED',
        'memo_date' => '2026-10-02',
    ])->assertSessionHasErrors('lorry_receipt_ids');
    expect(BrokerDelivery::query()->whereIn('lorry_receipt_id', [$bulkHireA->lorry_receipt_id, $otherHire->lorry_receipt_id])->count())->toBe(0);

    // LEG-BRO-00167 + LEG-BRO-00170: real multi-LR bulk memo assigns common memo & date to every selected Bilty.
    // Approved operational rule: assigning Memo / POD also marks undelivered Bilties Delivered.
    freightParityActAs($ctx, 'member');
    $this->post(route('branch.broker.deliveries.memo'), [
        'lorry_receipt_ids' => [$bulkHireA->lorry_receipt_id, $bulkHireB->lorry_receipt_id],
        'memo_number' => 'MEMO-BULK-201',
        'memo_date' => '2026-10-02',
    ])->assertRedirect();

    foreach ([$bulkHireA, $bulkHireB] as $bulkHire) {
        $receipt = $bulkHire->lorryReceipt->fresh(['delivery']);
        expect($receipt->delivery?->memo_number)->toBe('MEMO-BULK-201')
            ->and($receipt->delivery?->memo_date?->toDateString())->toBe('2026-10-02')
            ->and($receipt->delivery?->delivery_date?->toDateString())->toBe('2026-10-02')
            ->and($receipt->status)->toBe(LrStatus::Delivered);
    }

    // LEG-BRO-00168: omitting memo_date defaults to company current date
    $defaultHireA = freightParityHire($ctx, freightParityLr($ctx, customer: $sharedCustomer));
    $defaultHireB = freightParityHire($ctx, freightParityLr($ctx, customer: $sharedCustomer));
    freightParityActAs($ctx, 'member');
    $this->post(route('branch.broker.deliveries.memo'), [
        'lorry_receipt_ids' => [$defaultHireA->lorry_receipt_id, $defaultHireB->lorry_receipt_id],
        'memo_number' => 'MEMO-BULK-202',
    ])->assertRedirect();

    expect($defaultHireA->lorryReceipt->fresh(['delivery'])->delivery?->memo_date?->toDateString())->toBe('2026-10-07')
        ->and($defaultHireB->lorryReceipt->fresh(['delivery'])->delivery?->memo_date?->toDateString())->toBe('2026-10-07');
});

/**
 * Hire at legacy custom-amount baseline: 8 MT x 1100, 20% TDS (from real inactive PAN rule), 1,500 reserved.
 *
 * @return array{hire: LorryHire, member: mixed}
 */
function freightParityPreparedHire(): array
{
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $lr = freightParityLr($ctx, panStatus: 'inactive', declaration: false);
    $hire = freightParityHire($ctx, $lr);
    brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-CA-'.substr((string) $hire->id, 0, 8));
    app(BrokerAdjustmentService::class)->createUnloadingWeight($hire->fresh(), $ctx['member'], ['new_weight' => '8000']);
    $hire = $hire->fresh();
    app(LorryHireRevisionService::class)->revise($hire, $ctx['member'], freightParityRevisePayload($hire, [
        'goods_lines' => [[
            'lr_goods_row_id' => $hire->goodsLines()->firstOrFail()->lr_goods_row_id,
            'rate_type' => FreightRateType::PerChargedWeight->value,
            'rate' => '1100',
        ]],
    ]));
    $hire = $hire->fresh();
    $vouchers = app(TransporterVoucherService::class);
    foreach (['1000.00', '500.00'] as $amount) {
        $vouchers->createForLorryHire($hire, $ctx['member'], [
            'amount' => $amount,
            'payment_type' => VoucherPaymentType::Partial->value,
            'payment_mode' => VoucherPaymentMode::Cash->value,
        ]);
    }

    return ['hire' => $hire->fresh(), 'member' => $ctx['member']];
}

/**
 * @param  list<array{description: string, amount: string}>  $rows
 * @return array<string, string>
 */
function freightParityCustomSummary(array $rows): array
{
    $ctx = freightParityPreparedHire();
    app(LorryHireRevisionService::class)->revise($ctx['hire'], $ctx['member'], freightParityRevisePayload($ctx['hire'], [
        'custom_amounts' => $rows,
    ]));

    return app(LorryHireCalculationService::class)->summarize(
        $ctx['hire']->fresh(['customAmounts', 'adjustments', 'vouchers', 'bookBalanceEntries']),
    );
}
