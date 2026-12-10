<?php

use App\Domains\Broker\Exceptions\BrokerConflictException;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Models\BrokerInvoice;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

/**
 * @param  array<string, mixed>  $ctx
 */
function tripInvoiceReady(array $ctx): BrokerInvoice
{
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $customer = tripCreateBillingCustomer($ctx, 'AAAHP1234A');
    $ctx['customer'] = $customer;

    $trip = tripCreatePendingTrip(array_merge($ctx, ['billingCustomer' => $customer]));
    $status = app(LorryReceiptOperationalStatusService::class);
    $lr = $status->changeStatus($trip->lorryReceipt()->firstOrFail(), $ctx['member'], [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
    ]);
    $lr = $status->changeStatus($lr->fresh(), $ctx['member'], [
        'status' => LrStatus::Delivered->value,
        'ending_odometer' => '1150',
    ])->fresh();

    $ftl = app(FtlInvoiceService::class);
    $manual = 'PAY-'.uniqid();

    return $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => $manual,
        'suggested_invoice_number' => $ftl->suggestedInvoiceNumber($ctx['company']),
        'credit_days' => 30,
    ]);
}

test('partial and full payments update settlement without overpayment', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $invoice = tripInvoiceReady($ctx);
    $payments = app(BrokerInvoiceService::class);

    $payments->recordPayment($invoice, $ctx['member'], [
        'amount_received' => '1000',
        'tds_amount' => '50',
    ]);

    $invoice = $invoice->fresh();
    expect($invoice->payment_status)->toBe(BrokerInvoicePaymentStatus::Partial);

    $payments->recordPayment($invoice, $ctx['member'], [
        'amount_received' => (string) $invoice->balance_due,
        'tds_amount' => '0',
        'deduction_amount' => '0',
    ]);

    expect($invoice->fresh()->payment_status)->toBe(BrokerInvoicePaymentStatus::Paid)
        ->and(bccomp((string) $invoice->fresh()->balance_due, '0', 2))->toBe(0);
});

test('overpayment and cumulative tds caps are enforced', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $invoice = tripInvoiceReady($ctx);
    $payments = app(BrokerInvoiceService::class);

    expect(fn () => $payments->recordPayment($invoice, $ctx['member'], [
        'amount_received' => bcadd((string) $invoice->invoice_total, '1', 2),
    ]))->toThrow(BrokerConflictException::class);

    $tdsCap = (string) ($invoice->tds_basis_freight ?? $invoice->taxable_total);

    expect(fn () => $payments->recordPayment($invoice, $ctx['member'], [
        'amount_received' => '0',
        'tds_amount' => bcadd($tdsCap, '1', 2),
    ]))->toThrow(ValidationException::class);
});

test('deduction amount contributes to settlement without cash receipt', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $invoice = tripInvoiceReady($ctx);
    $payments = app(BrokerInvoiceService::class);
    $beforeBalance = (string) $invoice->balance_due;

    $payments->recordPayment($invoice, $ctx['member'], [
        'amount_received' => '0',
        'deduction_amount' => '100',
        'deduction_reason' => 'Agreed settlement adjustment',
    ]);

    expect(bccomp((string) $invoice->fresh()->balance_due, bcsub($beforeBalance, '100', 2), 2))->toBe(0);
});
