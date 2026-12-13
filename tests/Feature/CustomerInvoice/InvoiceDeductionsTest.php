<?php

use App\Domains\Accounting\Enums\AccountingPostingStatus;
use App\Domains\Accounting\Enums\AccountingVoucherStatus;
use App\Domains\Accounting\Exceptions\AccountingDomainException;
use App\Domains\Accounting\OperationalAccountingPoster;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\CustomerInvoice\Enums\InvoiceAdjustmentEntryKind;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceCalculator;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceChargeNormalizer;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\AccountingVoucherLine;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoiceCharge;
use App\Models\GlLedger;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Support\Money\DecimalMoney;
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

/**
 * @param  array<string, mixed>  $ctx
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function deductionInvoicePayload(array $ctx, LorryReceipt $lr, array $extra = []): array
{
    $suggested = app(FtlInvoiceService::class)->suggestedInvoiceNumber($ctx['company']);

    return array_merge([
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => now()->toDateString(),
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
    ], $extra);
}

function deductionPostedVoucherId(BrokerInvoice $invoice): string
{
    return (string) AccountingPostingLink::query()
        ->where('source_type', BrokerInvoice::class)
        ->where('source_id', $invoice->id)
        ->where('posting_purpose', 'invoice_issued')
        ->where('status', AccountingPostingStatus::Posted->value)
        ->firstOrFail()
        ->accounting_voucher_id;
}

function deductionLedgerAmount(string $companyId, string $voucherId, string $ledgerName, string $column): string
{
    $ledgerId = GlLedger::query()
        ->where('company_id', $companyId)
        ->where('name', $ledgerName)
        ->value('id');
    $total = '0.00';
    if ($ledgerId === null) {
        return $total;
    }

    $amounts = AccountingVoucherLine::query()
        ->where('accounting_voucher_id', $voucherId)
        ->where('gl_ledger_id', $ledgerId)
        ->pluck($column);
    foreach ($amounts as $amount) {
        $total = bcadd($total, DecimalMoney::normalize($amount, 2), 2);
    }

    return $total;
}

function deductionVoucherBalances(string $voucherId): void
{
    $lines = AccountingVoucherLine::query()->where('accounting_voucher_id', $voucherId)->get();
    $debit = '0.00';
    $credit = '0.00';
    foreach ($lines as $line) {
        $debit = bcadd($debit, DecimalMoney::normalize($line->debit_amount, 2), 2);
        $credit = bcadd($credit, DecimalMoney::normalize($line->credit_amount, 2), 2);
    }

    expect($debit)->toBe($credit)->and(bccomp($debit, '0', 2))->toBe(1);
}

/**
 * @param  array<string, mixed>  $ctx
 */
function deductionPinSameState(array $ctx): void
{
    $ctx['company']->forceFill([
        'gst_registration_type' => GstRegistrationType::Regular,
        'tax_liability' => TaxLiability::Fcm,
        'state' => 'Maharashtra',
        'state_id' => null,
        'gst_rate_snapshot' => [
            'gst_rate_id' => 'test-rate',
            'rate_percent' => '18.000',
            'version' => 1,
            'effective_from' => '2026-04-01',
        ],
    ])->save();
    $ctx['branch']->forceFill([
        'state' => 'Maharashtra',
        'state_id' => null,
    ])->save();
    $ctx['customer']->forceFill([
        'state' => 'Maharashtra',
        'state_id' => null,
    ])->save();
}

test('preview with no adjustments keeps freight taxable and a positive total', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);

    $totals = $this->postJson(route('branch.ftl-invoices.preview'), deductionInvoicePayload($ctx, $lr))
        ->assertOk()
        ->json('totals');

    expect($totals['freight_total'])->toBe('10000.00')
        ->and($totals['invoice_charges_total'])->toBe('0.00')
        ->and($totals['invoice_deductions_total'])->toBe('0.00')
        ->and($totals['taxable_total'])->toBe('10000.00')
        ->and($totals['round_off'])->toBe('0.00')
        ->and($totals['invoice_total'])->toBe(bcadd('10000.00', (string) $totals['gst_amount'], 2));
});

test('preview adds before-GST charges to the taxable value', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);

    $totals = $this->postJson(route('branch.ftl-invoices.preview'), deductionInvoicePayload($ctx, $lr, [
        'charges' => [
            ['charge_type' => 'detention', 'description' => 'Detention day 1', 'amount' => '1500.00', 'tax_treatment' => 'taxable'],
        ],
    ]))->assertOk()->json('totals');

    expect($totals['invoice_charges_total'])->toBe('1500.00')
        ->and($totals['taxable_total'])->toBe('11500.00')
        ->and($totals['invoice_total'])->toBe(bcadd('11500.00', (string) $totals['gst_amount'], 2));
});

test('preview subtracts before-GST deductions before GST', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);

    $totals = $this->postJson(route('branch.ftl-invoices.preview'), deductionInvoicePayload($ctx, $lr, [
        'deductions' => [
            ['description' => 'Early payment discount', 'amount' => '500.00', 'tax_treatment' => 'taxable'],
        ],
    ]))->assertOk()->json('totals');

    expect($totals['invoice_deductions_total'])->toBe('500.00')
        ->and($totals['taxable_deductions_total'])->toBe('500.00')
        ->and($totals['taxable_total'])->toBe('9500.00')
        ->and($totals['invoice_total'])->toBe(bcadd('9500.00', (string) $totals['gst_amount'], 2));
});

test('preview rejects an after-GST deduction', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);

    $this->postJson(route('branch.ftl-invoices.preview'), deductionInvoicePayload($ctx, $lr, [
        'deductions' => [
            ['description' => 'Claim settlement rebate', 'amount' => '200.00', 'tax_treatment' => 'non_taxable'],
        ],
    ]))->assertUnprocessable()
        ->assertInvalid([
            'deductions.0.tax_treatment' => 'Deductions reduce the taxable value before GST. After-GST rebates are not allowed on the invoice.',
        ]);
});

test('preview rejects a zero invoice total', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);

    $this->postJson(route('branch.ftl-invoices.preview'), deductionInvoicePayload($ctx, $lr, [
        'deductions' => [
            ['description' => 'Full write-off', 'amount' => '10000.00', 'tax_treatment' => 'taxable'],
        ],
    ]))->assertUnprocessable()
        ->assertInvalid([
            'invoice_total' => FtlInvoiceCalculator::NON_POSITIVE_TOTAL,
        ]);
});

test('preview rejects a negative taxable value', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);

    $this->postJson(route('branch.ftl-invoices.preview'), deductionInvoicePayload($ctx, $lr, [
        'deductions' => [
            ['description' => 'Excessive rebate', 'amount' => '50000.00', 'tax_treatment' => 'taxable'],
        ],
    ]))->assertUnprocessable()
        ->assertInvalid([
            'deductions' => FtlInvoiceCalculator::DEDUCTIONS_EXCEED_TAXABLE,
        ]);
});

test('creating an invoice with no adjustments posts freight and GST without a round-off or TDS line', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);

    $this->post(route('branch.ftl-invoices.store'), deductionInvoicePayload($ctx, $lr))
        ->assertRedirect();

    $invoice = BrokerInvoice::query()->where('company_id', $ctx['company']->id)->firstOrFail();
    $expectedTotal = bcadd('10000.00', DecimalMoney::normalize($invoice->gst_amount, 2), 2);

    expect(DecimalMoney::normalize($invoice->taxable_total, 2))->toBe('10000.00')
        ->and(DecimalMoney::normalize($invoice->additional_charges_total, 2))->toBe('0.00')
        ->and(DecimalMoney::normalize($invoice->invoice_deductions_total, 2))->toBe('0.00')
        ->and(DecimalMoney::normalize($invoice->invoice_total, 2))->toBe($expectedTotal)
        ->and(DecimalMoney::normalize($invoice->customer_tds_amount, 2))->toBe('0.00')
        ->and(($invoice->gst_rate_snapshot['round_off'] ?? null))->toBe('0.00');

    $voucherId = deductionPostedVoucherId($invoice);
    deductionVoucherBalances($voucherId);
    expect(deductionLedgerAmount($ctx['company']->id, $voucherId, 'Freight Income', 'credit_amount'))->toBe('10000.00')
        ->and(deductionLedgerAmount($ctx['company']->id, $voucherId, 'Round Off', 'credit_amount'))->toBe('0.00')
        ->and(deductionLedgerAmount($ctx['company']->id, $voucherId, 'TDS Receivable', 'debit_amount'))->toBe('0.00')
        ->and(deductionLedgerAmount($ctx['company']->id, $voucherId, 'Customer Receivables', 'debit_amount'))->toBe($expectedTotal);
});

test('creating a mixed before-GST invoice stores each adjustment once and the print footing reconciles', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);

    $this->post(route('branch.ftl-invoices.store'), deductionInvoicePayload($ctx, $lr, [
        'charges' => [
            ['charge_type' => 'detention', 'description' => 'Detention', 'amount' => '1000.00', 'tax_treatment' => 'taxable'],
        ],
        'deductions' => [
            ['description' => 'Volume discount', 'amount' => '400.00', 'tax_treatment' => 'taxable'],
        ],
    ]))->assertRedirect();

    $invoice = BrokerInvoice::query()->where('company_id', $ctx['company']->id)->firstOrFail();
    $expectedTotal = bcadd('10600.00', DecimalMoney::normalize($invoice->gst_amount, 2), 2);

    expect(DecimalMoney::normalize($invoice->taxable_total, 2))->toBe('10600.00')
        ->and(DecimalMoney::normalize($invoice->invoice_deductions_total, 2))->toBe('400.00')
        ->and(DecimalMoney::normalize($invoice->additional_charges_total, 2))->toBe('1000.00')
        ->and(DecimalMoney::normalize($invoice->invoice_total, 2))->toBe($expectedTotal)
        ->and(DecimalMoney::normalize($invoice->balance_due, 2))->toBe($expectedTotal);

    expect(BrokerInvoiceCharge::query()->where('broker_invoice_id', $invoice->id)->where('entry_kind', InvoiceAdjustmentEntryKind::Charge->value)->count())->toBe(1)
        ->and(BrokerInvoiceCharge::query()->where('broker_invoice_id', $invoice->id)->where('entry_kind', InvoiceAdjustmentEntryKind::Deduction->value)->count())->toBe(1);

    $voucherId = deductionPostedVoucherId($invoice);
    deductionVoucherBalances($voucherId);
    expect(deductionLedgerAmount($ctx['company']->id, $voucherId, 'Freight Income', 'credit_amount'))->toBe('10600.00')
        ->and(deductionLedgerAmount($ctx['company']->id, $voucherId, 'Freight Income', 'debit_amount'))->toBe('0.00');

    $footing = function (Assert $page) use ($expectedTotal): Assert {
        return $page
            ->where('invoice.tax_footing.reconciles', true)
            ->where('invoice.tax_footing.grand_total', $expectedTotal)
            ->where('invoice.tax_footing.rows', function (mixed $rows): bool {
                $rows = collect($rows);
                $labels = $rows->pluck('label');

                return $rows->where('kind', 'charge')->count() === 1
                    && $rows->where('kind', 'deduction')->count() === 1
                    && $labels->contains('Add: Detention (Before GST)')
                    && $labels->contains('Less: Volume discount (Before GST)')
                    && $rows->where('label', 'Less: Volume discount (Before GST)')->count() === 1
                    && $labels->contains('Total Deductions') === false
                    && $rows->firstWhere('kind', 'deduction')['amount'] === '-400.00'
                    && $rows->firstWhere('kind', 'charge')['amount'] === '1000.00';
            });
    };

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.broker.invoices.show', [$invoice]))
        ->assertOk()
        ->assertInertia($footing);

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.broker.invoices.print', [$invoice]))
        ->assertOk()
        ->assertInertia($footing);
});

test('creating an invoice rejects an after-GST charge and leaves the bilty delivered', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);

    $this->post(route('branch.ftl-invoices.store'), deductionInvoicePayload($ctx, $lr, [
        'charges' => [
            ['charge_type' => 'other', 'description' => 'Reimbursable toll', 'amount' => '500.00', 'tax_treatment' => 'non_taxable'],
        ],
    ]))->assertInvalid([
        'charges.0.tax_treatment' => FtlInvoiceChargeNormalizer::CHARGE_AFTER_GST_MESSAGE,
    ]);

    expect($lr->fresh()->status)->toBe(LrStatus::Delivered)
        ->and(BrokerInvoice::query()->where('company_id', $ctx['company']->id)->count())->toBe(0);
});

test('creating an invoice rejects a zero total and does not mark the bilty invoiced', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);

    $this->post(route('branch.ftl-invoices.store'), deductionInvoicePayload($ctx, $lr, [
        'deductions' => [
            ['description' => 'Full write-off', 'amount' => '10000.00', 'tax_treatment' => 'taxable'],
        ],
    ]))->assertInvalid([
        'invoice_total' => 'Invoice total must be greater than zero.',
    ]);

    expect($lr->fresh()->status)->toBe(LrStatus::Delivered)
        ->and(BrokerInvoice::query()->where('company_id', $ctx['company']->id)->count())->toBe(0)
        ->and(AccountingPostingLink::query()->where('source_type', BrokerInvoice::class)->where('company_id', $ctx['company']->id)->count())->toBe(0);
});

test('creating an invoice rejects a negative total and does not mark the bilty invoiced', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);

    $this->post(route('branch.ftl-invoices.store'), deductionInvoicePayload($ctx, $lr, [
        'deductions' => [
            ['description' => 'Excessive rebate', 'amount' => '10001.00', 'tax_treatment' => 'taxable'],
        ],
    ]))->assertInvalid([
        'deductions' => 'Taxable deductions cannot exceed the invoice taxable amount.',
    ]);

    expect($lr->fresh()->status)->toBe(LrStatus::Delivered)
        ->and(BrokerInvoice::query()->where('company_id', $ctx['company']->id)->count())->toBe(0);
});

test('editing an invoice replaces deductions and rejects a negative total', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);

    $invoice = app(FtlInvoiceService::class)->create($ctx['member'], $ctx['company'], $ctx['branch'], deductionInvoicePayload($ctx, $lr, [
        'deductions' => [
            ['description' => 'Initial discount', 'amount' => '300.00', 'tax_treatment' => 'taxable'],
        ],
    ]));

    expect(DecimalMoney::normalize($invoice->invoice_deductions_total, 2))->toBe('300.00')
        ->and(DecimalMoney::normalize($invoice->taxable_total, 2))->toBe('9700.00');

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);

    $this->put(route('branch.ftl-invoices.update', [$invoice]), [
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => now()->toDateString(),
        'edit_remark' => 'Too much deduction',
        'deductions' => [
            ['description' => 'Huge discount', 'amount' => '99999.00', 'tax_treatment' => 'taxable'],
        ],
    ])->assertInvalid([
        'deductions' => 'Taxable deductions cannot exceed the invoice taxable amount.',
    ]);

    rbacHttpAs($ctx['member'], $ctx);
    $this->put(route('branch.ftl-invoices.update', [$invoice]), [
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => now()->toDateString(),
        'edit_remark' => 'Would zero the invoice',
        'deductions' => [
            ['description' => 'Full write-off', 'amount' => '10000.00', 'tax_treatment' => 'taxable'],
        ],
    ])->assertInvalid([
        'invoice_total' => 'Invoice total must be greater than zero.',
    ]);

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
    expect(DecimalMoney::normalize($invoice->taxable_total, 2))->toBe('9400.00')
        ->and(DecimalMoney::normalize($invoice->invoice_deductions_total, 2))->toBe('600.00')
        ->and($lr->fresh()->status)->toBe(LrStatus::Invoiced)
        ->and(BrokerInvoiceCharge::query()->where('broker_invoice_id', $invoice->id)->where('entry_kind', InvoiceAdjustmentEntryKind::Deduction->value)->count())->toBe(1);
});

test('editing charges and deductions revises accounting when the grand total stays the same', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);
    $invoice = app(FtlInvoiceService::class)->create($ctx['member'], $ctx['company'], $ctx['branch'], deductionInvoicePayload($ctx, $lr));
    $originalTotal = DecimalMoney::normalize($invoice->invoice_total, 2);
    $originalGst = DecimalMoney::normalize($invoice->gst_amount, 2);
    $originalVoucherId = deductionPostedVoucherId($invoice);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);

    $this->put(route('branch.ftl-invoices.update', [$invoice]), [
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => $invoice->invoice_date?->toDateString(),
        'edit_remark' => 'Offset a charge with a deduction',
        'charges' => [
            ['charge_type' => 'detention', 'description' => 'Detention', 'amount' => '1000.00', 'tax_treatment' => 'taxable'],
        ],
        'deductions' => [
            ['description' => 'Matching discount', 'amount' => '1000.00', 'tax_treatment' => 'taxable'],
        ],
    ])->assertRedirect();

    $invoice->refresh();
    $revisedVoucherId = deductionPostedVoucherId($invoice);

    expect(DecimalMoney::normalize($invoice->invoice_total, 2))->toBe($originalTotal)
        ->and(DecimalMoney::normalize($invoice->gst_amount, 2))->toBe($originalGst)
        ->and(DecimalMoney::normalize($invoice->taxable_total, 2))->toBe('10000.00')
        ->and($revisedVoucherId)->not->toBe($originalVoucherId)
        ->and(AccountingVoucher::query()->findOrFail($originalVoucherId)->status)->toBe(AccountingVoucherStatus::Reversed);

    deductionVoucherBalances($revisedVoucherId);
    expect(deductionLedgerAmount($ctx['company']->id, $revisedVoucherId, 'Freight Income', 'credit_amount'))->toBe('10000.00')
        ->and(deductionLedgerAmount($ctx['company']->id, $revisedVoucherId, 'Freight Income', 'debit_amount'))->toBe('0.00');
});

test('editing the GST split revises accounting when the grand total stays the same', function () {
    $ctx = deductionWorkspace();
    deductionPinSameState($ctx);
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);
    $invoice = app(FtlInvoiceService::class)->create($ctx['member'], $ctx['company'], $ctx['branch'], deductionInvoicePayload($ctx, $lr));
    $originalTotal = DecimalMoney::normalize($invoice->invoice_total, 2);
    $originalGst = DecimalMoney::normalize($invoice->gst_amount, 2);
    $originalVoucherId = deductionPostedVoucherId($invoice);

    expect($invoice->gst_rate_snapshot['supply_type'] ?? null)->toBe('intra_state')
        ->and(DecimalMoney::normalize($invoice->gst_rate_snapshot['cgst_amount'] ?? 0, 2))->toBe('900.00')
        ->and($originalGst)->toBe('1800.00')
        ->and($originalTotal)->toBe('11800.00');

    $ctx['customer']->forceFill(['state' => 'Gujarat', 'state_id' => null])->save();

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);
    $this->put(route('branch.ftl-invoices.update', [$invoice]), [
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => $invoice->invoice_date?->toDateString(),
        'edit_remark' => 'Customer state corrected',
    ])->assertRedirect();

    $invoice->refresh();
    $revisedVoucherId = deductionPostedVoucherId($invoice);

    expect(DecimalMoney::normalize($invoice->invoice_total, 2))->toBe($originalTotal)
        ->and(DecimalMoney::normalize($invoice->gst_amount, 2))->toBe($originalGst)
        ->and($invoice->gst_rate_snapshot['supply_type'] ?? null)->toBe('inter_state')
        ->and(DecimalMoney::normalize($invoice->gst_rate_snapshot['igst_amount'] ?? 0, 2))->toBe('1800.00')
        ->and(DecimalMoney::normalize($invoice->gst_rate_snapshot['cgst_amount'] ?? 0, 2))->toBe('0.00')
        ->and($revisedVoucherId)->not->toBe($originalVoucherId)
        ->and(AccountingVoucher::query()->findOrFail($originalVoucherId)->status)->toBe(AccountingVoucherStatus::Reversed)
        ->and(deductionLedgerAmount($ctx['company']->id, $revisedVoucherId, 'Output IGST', 'credit_amount'))->toBe('1800.00')
        ->and(deductionLedgerAmount($ctx['company']->id, $revisedVoucherId, 'Output CGST', 'credit_amount'))->toBe('0.00');

    rbacHttpAs($ctx['member'], $ctx);
    $this->put(route('branch.ftl-invoices.update', [$invoice]), [
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => $invoice->invoice_date?->toDateString(),
        'edit_remark' => 'Remark only',
    ])->assertRedirect();

    expect(deductionPostedVoucherId($invoice->fresh()))->toBe($revisedVoucherId);
});

test('a non-zero round-off posts to its own ledger and not to freight income', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);
    $invoice = app(FtlInvoiceService::class)->create($ctx['member'], $ctx['company'], $ctx['branch'], deductionInvoicePayload($ctx, $lr));
    $taxable = DecimalMoney::normalize($invoice->taxable_total, 2);
    $gst = DecimalMoney::normalize($invoice->gst_amount, 2);
    $withRoundOff = bcadd(bcadd($taxable, $gst, 2), '0.50', 2);
    $snapshot = $invoice->gst_rate_snapshot ?? [];
    $snapshot['round_off'] = '0.50';
    $invoice->forceFill([
        'invoice_total' => $withRoundOff,
        'balance_due' => $withRoundOff,
        'gst_rate_snapshot' => $snapshot,
    ])->save();

    app(OperationalAccountingPoster::class)->postBrokerInvoiceRevised($invoice->fresh(), $ctx['member'], 'Apply round-off');

    $voucherId = deductionPostedVoucherId($invoice->fresh());
    deductionVoucherBalances($voucherId);
    expect(deductionLedgerAmount($ctx['company']->id, $voucherId, 'Freight Income', 'credit_amount'))->toBe($taxable)
        ->and(deductionLedgerAmount($ctx['company']->id, $voucherId, 'Round Off', 'credit_amount'))->toBe('0.50')
        ->and(deductionLedgerAmount($ctx['company']->id, $voucherId, 'Customer Receivables', 'debit_amount'))->toBe($withRoundOff)
        ->and(deductionLedgerAmount($ctx['company']->id, $voucherId, 'TDS Receivable', 'debit_amount'))->toBe('0.00');
});

test('the sales voucher is not skipped when a zero total reaches the poster', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);
    $invoice = app(FtlInvoiceService::class)->create($ctx['member'], $ctx['company'], $ctx['branch'], deductionInvoicePayload($ctx, $lr));
    $voucherId = deductionPostedVoucherId($invoice);
    $invoice->forceFill([
        'taxable_total' => '0.00',
        'gst_amount' => '0.00',
        'invoice_total' => '0.00',
        'balance_due' => '0.00',
    ])->save();

    expect(fn () => app(OperationalAccountingPoster::class)->postBrokerInvoiceIssued($invoice->fresh(), $ctx['member']))
        ->toThrow(AccountingDomainException::class, 'Invoice total must be greater than zero.');

    expect(deductionPostedVoucherId($invoice))->toBe($voucherId)
        ->and(AccountingVoucherLine::query()->where('accounting_voucher_id', $voucherId)->where('narration', 'like', '%Non-taxable%')->count())->toBe(0);
});

test('an unapproved post-GST residual is not posted to freight income', function () {
    $ctx = deductionWorkspace();
    $lr = deductionDeliveredBrokerLr($ctx, 10000.0);
    $invoice = app(FtlInvoiceService::class)->create($ctx['member'], $ctx['company'], $ctx['branch'], deductionInvoicePayload($ctx, $lr));
    $invoice->forceFill([
        'invoice_total' => bcadd(DecimalMoney::normalize($invoice->invoice_total, 2), '10.00', 2),
    ])->save();

    expect(fn () => app(OperationalAccountingPoster::class)->postBrokerInvoiceIssued($invoice->fresh(), $ctx['member']))
        ->toThrow(AccountingDomainException::class, 'Invoice total does not match taxable value, GST, and round-off.');
});
