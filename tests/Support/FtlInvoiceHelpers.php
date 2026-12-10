<?php

declare(strict_types=1);

use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\BrokerInvoice;
use App\Models\LorryReceipt;
use App\Models\Party;

require_once __DIR__.'/OwnFleetTripHelpers.php';
require_once __DIR__.'/BrokerLorryHireHelpers.php';

/**
 * @param  list<string>  $addonCodes
 * @return array<string, mixed>
 */
function ftlTestWorkspace(array $addonCodes = ['invoice', 'lorry_hire_voucher']): array
{
    $ctx = tripWorkspace(
        [SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value],
        $addonCodes,
    );
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $ctx['customer'] = tripCreateBillingCustomer($ctx);

    return $ctx;
}

/**
 * @param  array<string, mixed>  $ctx
 */
function ftlTestDeliveredOwnFleetLr(array $ctx, ?Party $customer = null): LorryReceipt
{
    $billingCustomer = $customer ?? $ctx['customer'];
    $trip = tripCreatePendingTrip(array_merge($ctx, ['billingCustomer' => $billingCustomer]));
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
 * @param  list<string>  $lorryReceiptIds
 * @param  array<string, mixed>  $overrides
 */
function ftlTestCreate(array $ctx, array $lorryReceiptIds, array $overrides = []): BrokerInvoice
{
    tripActivate($ctx['company'], $ctx['branch']);
    $service = app(FtlInvoiceService::class);
    $suggested = $service->suggestedInvoiceNumber($ctx['company']);
    $customerId = $overrides['billing_customer_party_id'] ?? $ctx['customer']->id;

    return $service->create($ctx['member'], $ctx['company'], $ctx['branch'], array_merge([
        'billing_customer_party_id' => $customerId,
        'lorry_receipt_ids' => $lorryReceiptIds,
        'invoice_date' => tripCompanyToday($ctx),
        'due_date' => null,
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
        'remark' => null,
    ], $overrides));
}
