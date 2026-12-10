<?php

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\CustomerInvoice\Ftl\Exceptions\FtlInvoiceConflictException;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Models\BrokerInvoice;
use App\Models\LorryReceipt;
use App\Models\Party;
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
function ownFleetDeliveredLr(array $ctx): LorryReceipt
{
    $trip = tripCreatePendingTrip(array_merge($ctx, ['billingCustomer' => $ctx['customer']]));
    tripActivate($ctx['company'], $ctx['branch']);
    $status = app(LorryReceiptOperationalStatusService::class);
    $lr = $status->changeStatus($trip->lorryReceipt()->firstOrFail(), $ctx['member'], [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
    ]);

    return $status->changeStatus($lr->fresh(), $ctx['member'], [
        'status' => LrStatus::Delivered->value,
        'ending_odometer' => '1150',
    ])->fresh();
}

/**
 * @param  array<string, mixed>  $ctx
 * @param  array<string, mixed>  $overrides
 */
function ownFleetCreateInvoice(array $ctx, string $lrId, array $overrides = []): BrokerInvoice
{
    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($ctx['company']);

    return $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], array_merge([
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lrId],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
        'credit_days' => 30,
    ], $overrides));
}

test('individual invoice captures gst snapshot and manual numbering', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $ctx['customer'] = tripCreateBillingCustomer($ctx, 'AABCP1234E');

    $lr = ownFleetDeliveredLr($ctx);
    $invoice = ownFleetCreateInvoice($ctx, $lr->id, [
        'invoice_number' => 'OF-INV-1001',
        'charges' => [[
            'charge_type' => 'detention',
            'description' => 'Waiting at gate',
            'amount' => '500',
        ]],
    ]);

    expect($invoice->status)->toBe(BrokerInvoiceStatus::Issued)
        ->and($invoice->invoice_number)->toBe('OF-INV-1001')
        ->and($invoice->billing_customer_party_id)->toBe($ctx['customer']->id)
        ->and($invoice->gst_rate_snapshot)->not->toBeNull()
        ->and(bccomp((string) $invoice->additional_charges_total, '500', 2))->toBe(0)
        ->and(bccomp((string) $invoice->gst_amount, '0', 2))->toBe(1);
});

test('consolidated invoice requires same billing customer', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $ctx['customer'] = tripCreateBillingCustomer($ctx);

    $lr1 = ownFleetDeliveredLr($ctx);
    $lr2 = ownFleetDeliveredLr($ctx);

    $invoice = ownFleetCreateInvoice($ctx, $lr1->id, [
        'lorry_receipt_ids' => [$lr1->id, $lr2->id],
    ]);

    expect($invoice->lines)->toHaveCount(2);
});

test('active invoice blocks duplicate lr invoicing', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $ctx['customer'] = tripCreateBillingCustomer($ctx);
    $lr = ownFleetDeliveredLr($ctx);

    ownFleetCreateInvoice($ctx, $lr->id);

    expect(fn () => ownFleetCreateInvoice($ctx, $lr->id))
        ->toThrow(FtlInvoiceConflictException::class);
});

test('unpaid invoice can be cancelled and lr re-invoiced', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $ctx['customer'] = tripCreateBillingCustomer($ctx);
    $lr = ownFleetDeliveredLr($ctx);

    $first = ownFleetCreateInvoice($ctx, $lr->id, ['invoice_number' => 'OF-INV-CANCEL']);
    app(BrokerInvoiceService::class)->cancel($first, $ctx['member'], 'Customer dispute');

    $second = ownFleetCreateInvoice($ctx, $lr->fresh()->id, ['invoice_number' => 'OF-INV-CANCEL-2']);

    expect($first->fresh()->status)->toBe(BrokerInvoiceStatus::Cancelled)
        ->and($second->invoice_number)->toBe('OF-INV-CANCEL-2')
        ->and($lr->fresh()->status)->toBe(LrStatus::Invoiced);
});

test('manual invoice number is unique per company among active records', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $ctx['customer'] = tripCreateBillingCustomer($ctx);

    $lr1 = ownFleetDeliveredLr($ctx);
    $lr2 = ownFleetDeliveredLr($ctx);

    ownFleetCreateInvoice($ctx, $lr1->id, ['invoice_number' => 'DUP-INV']);

    expect(fn () => ownFleetCreateInvoice($ctx, $lr2->id, ['invoice_number' => 'DUP-INV']))
        ->toThrow(ValidationException::class);
});

test('latest unpaid invoice without payments can be soft deleted', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $ctx['customer'] = tripCreateBillingCustomer($ctx);
    $lr = ownFleetDeliveredLr($ctx);

    $invoice = ownFleetCreateInvoice($ctx, $lr->id, ['invoice_number' => 'OF-INV-DELETE']);
    app(BrokerInvoiceService::class)->softDelete($invoice, $ctx['member'], 'Delete latest unpaid');

    expect($invoice->fresh()->trashed())->toBeTrue();
});

test('billing customer must hold active customer role', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);

    $party = Party::factory()->create([
        'company_id' => $ctx['company']->id,
        'name' => 'Non-customer party',
    ]);
    $ctx['customer'] = $party;

    $trip = tripCreatePendingTrip($ctx);
    $lr = $trip->lorryReceipt()->firstOrFail();
    tripAssignBillingCustomer($lr, $party, $ctx);
    tripCompleteTrip($ctx, $trip->fresh());
    $lr->forceFill(['status' => LrStatus::Delivered, 'delivered_at' => now()])->save();

    expect(fn () => ownFleetCreateInvoice($ctx, $lr->fresh()->id))
        ->toThrow(ValidationException::class);
});
