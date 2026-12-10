<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\CustomerInvoice\Ftl\Exceptions\FtlInvoiceConflictException;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Models\BrokerInvoice;
use App\Models\CustomerWebSession;
use App\Support\Audit\AuditEntry;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    $this->withoutMiddleware(PreventRequestForgery::class);
});

afterEach(function () {
    TenantContextHolder::clear();
});

/**
 * @param  array<string, mixed>  $ctx
 */
function tripInvoiceForChargesEdit(array $ctx): BrokerInvoice
{
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $customer = tripCreateBillingCustomer($ctx);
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
    $manual = 'CHG-'.uniqid();

    return $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => $manual,
        'suggested_invoice_number' => $ftl->suggestedInvoiceNumber($ctx['company']),
        'charges' => [[
            'charge_type' => 'detention',
            'description' => 'Initial detention',
            'amount' => '200',
        ]],
    ]);
}

test('pending invoice without payments allows charge edit with remark and audit', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $invoice = tripInvoiceForChargesEdit($ctx);
    $beforeAudit = AuditEntry::query()->count();
    $lrIds = $invoice->lines()->pluck('lorry_receipt_id')->all();

    $updated = app(FtlInvoiceService::class)->update($ctx['member'], $invoice, [
        'lorry_receipt_ids' => $lrIds,
        'invoice_date' => $invoice->invoice_date?->toDateString() ?? tripCompanyToday($ctx),
        'edit_remark' => 'Customer agreed revised detention',
        'charges' => [[
            'charge_type' => 'demurrage',
            'description' => 'Revised demurrage',
            'amount' => '750',
        ]],
    ]);

    expect($updated->additional_charges_total)->toBe('750.00')
        ->and($updated->charges)->toHaveCount(1)
        ->and($updated->charges->first()->description)->toBe('Revised demurrage')
        ->and(AuditEntry::query()->count())->toBe($beforeAudit + 1);
});

test('charge revision preview matches the saved totals and does not persist', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $invoice = tripInvoiceForChargesEdit($ctx);
    $beforeCharges = (string) $invoice->additional_charges_total;
    $beforeTotal = (string) $invoice->invoice_total;
    $lrIds = $invoice->lines()->pluck('lorry_receipt_id')->all();
    $customer = $invoice->billingCustomer;
    $service = app(FtlInvoiceService::class);
    $payloadCharges = [[
        'charge_type' => 'demurrage',
        'description' => 'Revised demurrage',
        'amount' => '750',
    ]];

    $preview = $service->preview(
        $ctx['member'],
        $ctx['company'],
        $ctx['branch'],
        $customer,
        $lrIds,
        $invoice,
        $payloadCharges,
    );

    expect($preview['totals']['invoice_charges_total'])->toBe('750.00')
        ->and($invoice->fresh()->additional_charges_total)->toBe($beforeCharges)
        ->and((string) $invoice->fresh()->invoice_total)->toBe($beforeTotal)
        ->and(bccomp((string) $preview['totals']['gst_amount'], (string) $invoice->gst_amount, 2))->toBe(1);

    $updated = $service->update($ctx['member'], $invoice, [
        'lorry_receipt_ids' => $lrIds,
        'invoice_date' => $invoice->invoice_date?->toDateString() ?? tripCompanyToday($ctx),
        'edit_remark' => 'Match the preview',
        'charges' => $payloadCharges,
    ]);

    expect($updated->additional_charges_total)->toBe($preview['totals']['invoice_charges_total'])
        ->and((string) $updated->gst_amount)->toBe($preview['totals']['gst_amount'])
        ->and((string) $updated->invoice_total)->toBe($preview['totals']['invoice_total']);
});

test('charge revision preview endpoint returns the revised figures without saving', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $invoice = tripInvoiceForChargesEdit($ctx);

    $this->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['member']->id)->delete();
    $this->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->postJson(route('branch.ftl-invoices.preview'), [
        'invoice_id' => $invoice->id,
        'billing_customer_party_id' => $invoice->billing_customer_party_id,
        'lorry_receipt_ids' => $invoice->lines()->pluck('lorry_receipt_id')->all(),
        'charges' => [[
            'charge_type' => 'halting',
            'description' => 'Halting at unload',
            'amount' => '100',
        ]],
    ])->assertOk()
        ->assertJsonPath('totals.invoice_charges_total', '100.00')
        ->assertJsonPath('charges.0.label', 'Halting')
        ->assertJsonPath('charges.0.description', 'Halting at unload');

    expect((string) $invoice->fresh()->additional_charges_total)->toBe('200.00');
});

test('charge edit requires remark', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $invoice = tripInvoiceForChargesEdit($ctx);
    $lrIds = $invoice->lines()->pluck('lorry_receipt_id')->all();

    expect(fn () => app(FtlInvoiceService::class)->update($ctx['member'], $invoice, [
        'lorry_receipt_ids' => $lrIds,
        'invoice_date' => tripCompanyToday($ctx),
        'edit_remark' => '   ',
        'charges' => [],
    ]))->toThrow(ValidationException::class);
});

test('first payment locks additional charge edits', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $invoice = tripInvoiceForChargesEdit($ctx);

    app(BrokerInvoiceService::class)->recordPayment($invoice, $ctx['member'], [
        'amount_received' => '100',
    ]);

    $locked = $invoice->fresh();

    expect($locked->charges_locked_at)->not->toBeNull();

    $lrIds = $locked->lines()->pluck('lorry_receipt_id')->all();

    expect(fn () => app(FtlInvoiceService::class)->update($ctx['member'], $locked, [
        'lorry_receipt_ids' => $lrIds,
        'invoice_date' => tripCompanyToday($ctx),
        'edit_remark' => 'Too late',
        'charges' => [],
    ]))->toThrow(FtlInvoiceConflictException::class);
});
