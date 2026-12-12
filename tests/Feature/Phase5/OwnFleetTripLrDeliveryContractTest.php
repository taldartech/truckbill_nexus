<?php

use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\CustomerInvoice\Ftl\Exceptions\FtlInvoiceConflictException;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceEligibility;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\Trip\TripService;
use App\Models\BrokerInvoice;
use App\Models\Trip;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Cache;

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
 * Contract: unified FTL OwnFleet eligibility requires Delivered Bilty + completed Trip + billing customer.
 * Trip completion must not auto-mark the LR Delivered (delivery remains a separate LR lifecycle transition).
 */
test('completing trip does not deliver lr and invoicing requires delivered bilty plus completed trip', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $customer = tripCreateBillingCustomer($ctx);
    $ctx['customer'] = $customer;
    $trip = tripCreatePendingTrip($ctx);
    $lr = $trip->lorryReceipt()->firstOrFail();
    tripAssignBillingCustomer($lr, $customer, $ctx);

    expect($lr->status)->toBe(LrStatus::Pending)
        ->and($lr->delivered_at)->toBeNull();

    $completed = tripCompleteTrip($ctx, $trip->fresh());
    $lrAfterTrip = $lr->fresh();

    expect($completed->status)->toBe(TripStatus::Completed)
        ->and($lrAfterTrip->status)->toBe(LrStatus::Pending)
        ->and($lrAfterTrip->delivered_at)->toBeNull()
        ->and($lrAfterTrip->workflow_context)->toBe(LrWorkflowContext::OwnFleet);

    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($ctx['company']);

    expect(fn () => $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lrAfterTrip->id],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => 'LR-DEL-CONTRACT-1',
        'suggested_invoice_number' => $suggested,
    ]))->toThrow(FtlInvoiceConflictException::class);

    $status = app(LorryReceiptOperationalStatusService::class);
    $status->changeStatus($lrAfterTrip, $ctx['member'], [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
    ]);
    $delivered = $status->changeStatus($lrAfterTrip->fresh(), $ctx['member'], [
        'status' => LrStatus::Delivered->value,
        'ending_odometer' => '1150',
    ])->fresh();

    $invoice = $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$delivered->id],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => 'LR-DEL-CONTRACT-1',
        'suggested_invoice_number' => $suggested,
    ]);

    expect($invoice)->toBeInstanceOf(BrokerInvoice::class)
        ->and($invoice->lines)->toHaveCount(1)
        ->and($invoice->lines->first()->lorry_receipt_id)->toBe($delivered->id);
});

test('delivered lr without completed trip remains ineligible for ownfleet ftl invoice', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $customer = tripCreateBillingCustomer($ctx);
    $trip = tripCreatePendingTrip($ctx);
    $lr = $trip->lorryReceipt()->firstOrFail();
    tripAssignBillingCustomer($lr, $customer, $ctx);

    $lr->forceFill([
        'status' => LrStatus::Delivered,
        'delivered_at' => now(),
    ])->save();

    expect(Trip::query()->whereKey($trip->id)->firstOrFail()->status)->toBe(TripStatus::Pending);

    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($ctx['company']);

    expect(fn () => $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->fresh()->id],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => 'LR-DEL-CONTRACT-2',
        'suggested_invoice_number' => $suggested,
    ]))->toThrow(FtlInvoiceConflictException::class);
});

test('delivering bilty after trip-only completion restores ownfleet ftl eligibility', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $customer = tripCreateBillingCustomer($ctx);
    $trip = tripCreatePendingTrip($ctx);
    $lr = $trip->lorryReceipt()->firstOrFail();
    tripAssignBillingCustomer($lr, $customer, $ctx);
    tripFullyAllocateForInvoice($ctx, $trip);

    $trips = app(TripService::class);
    $trips->dispatch($trip, $ctx['member'], ['starting_odometer' => '1000']);
    $trips->complete($trip->fresh(), $ctx['member'], ['ending_odometer' => '1150']);

    $lrAfterTripOnly = $lr->fresh();
    expect($lrAfterTripOnly->status)->toBe(LrStatus::Pending)
        ->and($lrAfterTripOnly->delivered_at)->toBeNull();

    $eligibility = app(FtlInvoiceEligibility::class);
    $contexts = [LrWorkflowContext::OwnFleet];
    $notEligible = $eligibility->eligibleReceipts(
        $ctx['company'],
        $ctx['branch'],
        $customer->id,
        $contexts,
    );
    expect($notEligible->pluck('id'))->not->toContain($lrAfterTripOnly->id);

    $status = app(LorryReceiptOperationalStatusService::class);
    $status->changeStatus($lrAfterTripOnly, $ctx['member'], [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
    ]);
    $delivered = $status->changeStatus($lr->fresh(), $ctx['member'], [
        'status' => LrStatus::Delivered->value,
        'ending_odometer' => '1150',
    ])->fresh();

    $eligibleAfterDeliver = $eligibility->eligibleReceipts(
        $ctx['company'],
        $ctx['branch'],
        $customer->id,
        $contexts,
    );
    expect($eligibleAfterDeliver->pluck('id'))->toContain($delivered->id);
});

test('invoice eligible list includes delivered completed-trip lr', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $customer = tripCreateBillingCustomer($ctx);
    $trip = tripCreatePendingTrip($ctx);
    $lr = $trip->lorryReceipt()->firstOrFail();
    tripAssignBillingCustomer($lr, $customer, $ctx);
    tripCompleteTrip($ctx, $trip->fresh());

    $status = app(LorryReceiptOperationalStatusService::class);
    $status->changeStatus($lr->fresh(), $ctx['member'], [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
    ]);
    $delivered = $status->changeStatus($lr->fresh(), $ctx['member'], [
        'status' => LrStatus::Delivered->value,
        'ending_odometer' => '1150',
    ])->fresh();

    $eligible = app(FtlInvoiceService::class)
        ->eligibleReceipts($ctx['member'], $ctx['company'], $ctx['branch'], $customer);

    expect($eligible->pluck('id'))->toContain($delivered->id)
        ->and($delivered->status)->toBe(LrStatus::Delivered);
});
