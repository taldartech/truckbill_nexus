<?php

use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\LorryHire\LorryHireRevisionService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    brokerGrantVoucherPermissions();
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantInvoicePermissions();
});

test('broker operational reports render all 7 tabs, honour immediate voucher deduction, and stream csv', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $companyNow = now(tripCompanyTimezone($ctx['company']));
    $companyToday = tripCompanyToday($ctx);
    $fromDate = $companyNow->copy()->subDays(7)->toDateString();
    $market = brokerCreateTransporterAndMarketVehicle($ctx);

    $lr = brokerCreateBrokerLrOnVehicle($ctx, $market['vehicle'], [[
        'goods_type_id' => $ctx['goodsType']->id,
        'package_type_id' => $ctx['packageType']->id,
        'goods_description' => 'Steel Coils',
        'package_count' => 10,
        'actual_weight' => 12345,
        'charged_weight' => 12345,
        'freight_rate_type' => FreightRateType::FixedAmount->value,
        'freight_rate' => 15000,
    ]]);

    $hire = app(LorryHireService::class)->createFromLorryReceipt(
        $lr,
        $ctx['member'],
        brokerHirePayloadFromLr($lr, [
            'goods_lines' => brokerGoodsPayloadFromLr($lr, [['rate' => 10000]]),
        ]),
    );

    app(LorryHireRevisionService::class)->revise($hire, $ctx['member'], [
        'goods_lines' => brokerGoodsPayloadFromLr($lr, [['rate' => 10000]]),
        'custom_amounts' => [
            ['description' => 'Point Charges', 'amount' => '250.00'],
        ],
        'edit_remark' => 'Add unloading point charge',
    ]);

    // Pending voucher immediately reduces Balance Due in Transporter Payable report.
    $pumpParty = brokerCreatePumpVendorParty($ctx, 'HP Fuel Station');
    app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '1000.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::PaidToPump->value,
        'voucher_date' => $companyToday,
        'pump_vendor_party_id' => $pumpParty->id,
        'idempotency_key' => 'rpt-pending-voucher-1',
    ]);

    test()->withoutMiddleware(PreventRequestForgery::class);
    $login = $this->post('/login', [
        'email' => $ctx['member']->email,
        'password' => 'member-secret',
    ]);
    $login->assertRedirect();
    foreach ($login->headers->getCookies() as $cookie) {
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }
    $this->post(route('workspace.context.branch', ['company' => $ctx['company'], 'branch' => $ctx['branch']]))->assertRedirect();

    $this->get(route('branch.broker.reports.index', ['report' => 'dispatch']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('broker/reports/index')
            ->where('report.report', 'dispatch')
            ->where('report.generated', false)
            ->where('report.rows', []));

    $dateFilters = [
        'report' => 'dispatch',
        'from_date' => $fromDate,
        'to_date' => $companyToday,
    ];

    $this->get(route('branch.broker.reports.index', $dateFilters))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('broker/reports/index')
            ->where('report.report', 'dispatch')
            ->where('report.generated', true)
            ->where('report.rows.0.lr_number', $lr->lr_number)
            ->where('report.rows.0.loading_weight', '12.345')
            ->where('report.rows.0.charged_weight_mt', '12.345')
            ->where('report.rows.0.customer_freight', '15000.00')
            ->where(
                'report.rows.0.gr_number',
                filled($lr->external_gr_number) ? $lr->external_gr_number : $lr->lr_number,
            )
            ->where('report.rows.0.diesel_paid', '1000.00')
            ->where('report.rows.0.total_paid', '1000.00')
            ->where('report.rows.0.profit_loss', '4750.00')
            ->has('report.rows.0.diff')
            ->has('report.rows.0.balance'));

    $this->get(route('branch.broker.reports.index', ['report' => 'transporter']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('report.report', 'transporter')
            ->where('report.generated', false)
            ->where('report.rows', []));

    $this->get(route('branch.broker.reports.index', [
        'report' => 'transporter',
        'from_date' => $fromDate,
        'to_date' => $companyToday,
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('report.report', 'transporter')
            ->where('report.generated', true)
            ->where('report.rows.0.hire_number', $hire->hire_number)
            ->where('report.rows.0.diesel_paid', '1000.00')
            ->where('report.summary.3.value', '1000.00'));

    foreach (['pending_memo', 'pending_invoice', 'vouchers', 'tds', 'shortage_damage'] as $tab) {
        $this->get(route('branch.broker.reports.index', ['report' => $tab]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('report.report', $tab)
                ->where('report.generated', false)
                ->where('report.rows', []));

        $this->get(route('branch.broker.reports.index', [
            'report' => $tab,
            'from_date' => $fromDate,
            'to_date' => $companyToday,
        ]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('report.report', $tab)
                ->where('report.generated', true));
    }

    // TTC pending-memo parity: default status is Delivered; In-Progress excluded unless selected.
    brokerDeliverLr($lr, $ctx);
    $this->get(route('branch.broker.reports.index', [
        'report' => 'pending_memo',
        'from_date' => $fromDate,
        'to_date' => $companyToday,
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('report.report', 'pending_memo')
            ->where('report.title', 'Pending Memo / POD')
            ->where('report.generated', true)
            ->where('report.rows.0.consignment_no', $lr->lr_number)
            ->where('report.columns.7.label', 'QTY(MT)')
            ->where('report.columns.9.label', 'Damage')
            ->where('report.columns.10.label', 'Shortage')
            ->where('report.columns.11.label', 'Amt.'));

    $this->get(route('branch.broker.reports.index', [
        'report' => 'pending_memo',
        'from_date' => $fromDate,
        'to_date' => $companyToday,
        'status' => 'in_progress',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('report.report', 'pending_memo')
            ->where('report.rows', []));

    $csv = $this->get(route('branch.broker.reports.export', $dateFilters))->assertOk();
    expect($csv->streamedContent())->toContain($lr->lr_number)->toContain('12.345');

    // TTC date filter workflow: inverted range swapped; >3 months clamped with flash.
    $clamped = $this->get(route('branch.broker.reports.index', [
        'report' => 'dispatch',
        'from_date' => $companyNow->copy()->subMonths(6)->toDateString(),
        'to_date' => $companyToday,
    ]))->assertOk();
    $clamped->assertInertia(fn (AssertableInertia $page) => $page
        ->where('report.generated', true)
        ->where('filters.from_date', $companyNow->copy()->subMonths(3)->toDateString())
        ->where('filters.to_date', $companyToday));
    expect(session('error'))->toContain('Maximum allowed date range is 3 months');
});
