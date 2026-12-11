<?php

use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucherLine;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoiceCharge;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    brokerGrantLorryHirePermissions();
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantInvoicePermissions();
});

afterEach(function () {
    TenantContextHolder::clear();
});

/**
 * @return array<string, mixed>
 */
function deductionWorkspace(): array
{
    $ctx = tripWorkspace([SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value], ['lorry_hire_voucher', 'invoice', 'accounting']);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $ctx['customer'] = tripCreateBillingCustomer($ctx);

    return $ctx;
}

/**
 * @param  array<string, mixed>  $ctx
 */
function deductionDeliveredBrokerLr(array $ctx, float $freightAmount = 10000.0): LorryReceipt
{
    $goods = [
        [
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'General Cargo',
            'package_count' => 10,
            'actual_weight' => 1000,
            'charged_weight' => 1000,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => $freightAmount,
        ],
    ];
    $lr = brokerCreateBrokerLr($ctx, $goods);
    /** @var Party $customer */
    $customer = $ctx['customer'];
    brokerSetBillingCustomer($lr, $ctx, $customer);
    app(LorryHireService::class)->createFromLorryReceipt($lr->fresh(), $ctx['member'], brokerHirePayloadFromLr($lr->fresh()));

    return brokerDeliverLr($lr->fresh(), $ctx, 'MEMO-DED-1');
}

test('preview calculates add-on charges and taxable vs non-taxable deductions accurately and clamps negative totals', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);

    // Base freight: 10000.00
    // Add-on charge: +1500.00
    // Taxable deduction: -500.00 -> taxable_total = 11000.00
    // GST (5% FCM or 12% depending on snapshot): compute relative check
    $response = $this->postJson(route('branch.ftl-invoices.preview'), [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lr->id],
        'charges' => [
            ['charge_type' => 'detention', 'description' => 'Detention day 1', 'amount' => '1500.00'],
        ],
        'deductions' => [
            ['description' => 'Early payment discount', 'amount' => '500.00', 'tax_treatment' => 'taxable'],
            ['description' => 'Claim settlement rebate', 'amount' => '200.00', 'tax_treatment' => 'non_taxable'],
        ],
    ])->assertOk();

    $totals = $response->json('totals');
    expect($totals['freight_total'])->toBe('10000.00')
        ->and($totals['invoice_charges_total'])->toBe('1500.00')
        ->and($totals['invoice_deductions_total'])->toBe('700.00')
        ->and($totals['taxable_deductions_total'])->toBe('500.00')
        ->and($totals['non_taxable_deductions_total'])->toBe('200.00')
        ->and($totals['taxable_total'])->toBe('11000.00')
        ->and($totals['deductions_exceed_total'])->toBeFalse();

    $expectedTotal = bcsub(bcadd('11000.00', (string) $totals['gst_amount'], 2), '200.00', 2);
    expect($totals['invoice_total'])->toBe($expectedTotal);

    // Excessive deduction clamps preview to 0.00 and flags deductions_exceed_total
    rbacHttpAs($ctx['member'], $ctx);
    $this->postJson(route('branch.ftl-invoices.preview'), [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lr->id],
        'deductions' => [
            ['description' => 'Excessive rebate', 'amount' => '50000.00', 'tax_treatment' => 'non_taxable'],
        ],
    ])->assertOk()
        ->assertJsonPath('totals.invoice_total', '0.00')
        ->assertJsonPath('totals.deductions_exceed_total', true);
});

test('creating an invoice stores charges and deductions, updates balance due, balances ledger, and exposes them in show and print', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);
    $suggested = app(FtlInvoiceService::class)->suggestedInvoiceNumber($ctx['company']);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);

    $this->post(route('branch.ftl-invoices.store'), [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => now()->toDateString(),
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
        'charges' => [
            ['charge_type' => 'detention', 'description' => 'Detention', 'amount' => '1000.00'],
        ],
        'deductions' => [
            ['description' => 'Volume discount', 'amount' => '400.00', 'tax_treatment' => 'taxable'],
            ['description' => 'Round rebate', 'amount' => '150.00', 'tax_treatment' => 'non_taxable'],
        ],
    ])->assertRedirect();

    $invoice = BrokerInvoice::query()->where('company_id', $ctx['company']->id)->latest('created_at')->firstOrFail();

    // 10000 + 1000 - 400 = 10600 taxable; final = 10600 + gst - 150
    $expectedTotal = bcsub(bcadd('10600.00', (string) $invoice->gst_amount, 2), '150.00', 2);

    expect((string) $invoice->taxable_total)->toBe('10600.00')
        ->and((string) $invoice->invoice_deductions_total)->toBe('550.00')
        ->and((string) $invoice->invoice_total)->toBe($expectedTotal)
        ->and((string) $invoice->balance_due)->toBe($expectedTotal);

    expect(BrokerInvoiceCharge::query()->where('broker_invoice_id', $invoice->id)->where('entry_kind', 'charge')->count())->toBe(1)
        ->and(BrokerInvoiceCharge::query()->where('broker_invoice_id', $invoice->id)->where('entry_kind', 'deduction')->count())->toBe(2);

    // Double-entry accounting check: total debits must equal total credits
    $link = AccountingPostingLink::query()
        ->where('source_type', BrokerInvoice::class)
        ->where('source_id', $invoice->id)
        ->where('posting_purpose', 'invoice_issued')
        ->firstOrFail();

    $entries = AccountingVoucherLine::query()->where('accounting_voucher_id', $link->accounting_voucher_id)->get();
    $debits = $entries->sum(fn (AccountingVoucherLine $line) => (float) $line->debit_amount);
    $credits = $entries->sum(fn (AccountingVoucherLine $line) => (float) $line->credit_amount);
    expect(round($debits, 2))->toBe(round($credits, 2))
        ->and(round((float) $entries->max('debit_amount'), 2))->toBe(round((float) $expectedTotal, 2));

    // Show & Print props
    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.broker.invoices.show', [$invoice]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('invoice.invoice_deductions_total', '550.00')
            ->where('invoice.additional_charges_total', '1000.00')
            ->has('invoice.invoice_charges', 1)
            ->has('invoice.invoice_deductions', 2));

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.broker.invoices.print', [$invoice]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('invoice.invoice_deductions_total', '550.00')
            ->where('invoice.additional_charges_total', '1000.00')
            ->has('invoice.invoice_charges', 1)
            ->has('invoice.invoice_deductions', 2));
});

test('editing an invoice can add, modify, and remove deductions and rejects negative totals', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);
    $suggested = app(FtlInvoiceService::class)->suggestedInvoiceNumber($ctx['company']);

    $invoice = app(FtlInvoiceService::class)->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => now()->toDateString(),
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
        'deductions' => [
            ['description' => 'Initial discount', 'amount' => '300.00', 'tax_treatment' => 'taxable'],
            ['description' => 'Temp rebate', 'amount' => '100.00', 'tax_treatment' => 'non_taxable'],
        ],
    ]);

    expect((string) $invoice->invoice_deductions_total)->toBe('400.00');

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);

    // Reject negative total on update
    $this->put(route('branch.ftl-invoices.update', [$invoice]), [
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => now()->toDateString(),
        'edit_remark' => 'Too much deduction',
        'deductions' => [
            ['description' => 'Huge discount', 'amount' => '99999.00', 'tax_treatment' => 'non_taxable'],
        ],
    ])->assertSessionHasErrors('deductions');

    // Update: modify first deduction, remove second
    rbacHttpAs($ctx['member'], $ctx);
    $this->put(route('branch.ftl-invoices.update', [$invoice]), [
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => now()->toDateString(),
        'edit_remark' => 'Adjusted discount',
        'deductions' => [
            ['description' => 'Updated discount', 'amount' => '600.00', 'tax_treatment' => 'taxable'],
        ],
    ])->assertRedirect(route('branch.broker.invoices.show', [$invoice]));

    $invoice->refresh();
    expect((string) $invoice->taxable_total)->toBe('9400.00')
        ->and((string) $invoice->invoice_deductions_total)->toBe('600.00')
        ->and(BrokerInvoiceCharge::query()->where('broker_invoice_id', $invoice->id)->where('entry_kind', 'deduction')->count())->toBe(1);
});

test('taxable and non-taxable add-on charges compute GST and balanced ledger entries accurately', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);
    $suggested = app(FtlInvoiceService::class)->suggestedInvoiceNumber($ctx['company']);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);

    // Base freight: 10000.00
    // Taxable charge: +1000.00 -> taxable_total = 11000.00
    // Non-taxable charge: +500.00 (added after GST)
    // Non-taxable deduction: -150.00 (subtracted after GST)
    $this->post(route('branch.ftl-invoices.store'), [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => now()->toDateString(),
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
        'charges' => [
            ['charge_type' => 'detention', 'description' => 'Taxable Detention', 'amount' => '1000.00', 'tax_treatment' => 'taxable'],
            ['charge_type' => 'other', 'description' => 'Reimbursable Toll', 'amount' => '500.00', 'tax_treatment' => 'non_taxable'],
        ],
        'deductions' => [
            ['description' => 'Round rebate', 'amount' => '150.00', 'tax_treatment' => 'non_taxable'],
        ],
    ])->assertRedirect();

    $invoice = BrokerInvoice::query()->where('company_id', $ctx['company']->id)->latest('created_at')->firstOrFail();
    $expectedTotal = bcsub(bcadd(bcadd('11000.00', (string) $invoice->gst_amount, 2), '500.00', 2), '150.00', 2);

    expect((string) $invoice->taxable_total)->toBe('11000.00')
        ->and((string) $invoice->additional_charges_total)->toBe('1500.00')
        ->and((string) $invoice->invoice_total)->toBe($expectedTotal);

    $link = AccountingPostingLink::query()
        ->where('source_type', BrokerInvoice::class)
        ->where('source_id', $invoice->id)
        ->where('posting_purpose', 'invoice_issued')
        ->firstOrFail();
    $entries = AccountingVoucherLine::query()->where('accounting_voucher_id', $link->accounting_voucher_id)->get();
    $debits = $entries->sum(fn (AccountingVoucherLine $line) => (float) $line->debit_amount);
    $credits = $entries->sum(fn (AccountingVoucherLine $line) => (float) $line->credit_amount);
    expect(round($debits, 2))->toBe(round($credits, 2));
});
