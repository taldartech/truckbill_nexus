<?php

use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceEligibility;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Delivery\PartloadDeliveryReceiptService;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadDeliveryPaymentMode;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Inward\PartloadInwardService;
use App\Models\LorryReceipt;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Validation\ValidationException;

require_once dirname(__DIR__, 2).'/Support/PartloadHelpers.php';

beforeEach(function (): void {
    $this->seed(RbacSeeder::class);
    (new SubscriptionCatalogueSeeder)->run();
});

it('dispatches on challan create by default so bilty becomes in transit', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);

    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
    ]);

    expect($challan->status)->toBe(PartloadChallanStatus::Created)
        ->and($lr->fresh()->status)->toBe(LrStatus::InProgress);
});

it('rejects delivery receipt without an inward delivery line', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);

    expect(fn () => app(PartloadDeliveryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $lr->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $ctx['customer']->id,
    ]))->toThrow(ValidationException::class);
});

it('does not mark bilty delivered when creating a delivery receipt', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);

    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
    ]);

    $challan = partloadMoveChallanInProgress($ctx, $challan);

    $inward = app(PartloadInwardService::class)->createFromChallan($ctx['company'], $ctx['branch'], $ctx['member'], [
        'partload_challan_id' => $challan->id,
        'lines' => [[
            'lorry_receipt_id' => $lr->id,
            'packages' => (float) $challan->lines->first()->packages,
            'weight_kg' => (float) $challan->lines->first()->weight_kg,
            'disposition' => 'delivery',
        ]],
    ]);

    $line = $inward->lines->first();
    app(PartloadDeliveryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $lr->id,
        'partload_inward_line_id' => $line->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $ctx['customer']->id,
    ]);

    expect($lr->fresh()->status)->toBe(LrStatus::InProgress)
        ->and($lr->fresh()->delivered_at)->toBeNull();
});

it('creates a manual inward register with typed challan metadata', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);

    $inward = app(PartloadInwardService::class)->createManual($ctx['company'], $ctx['branch'], $ctx['member'], [
        'challan_number' => 'MC-LEGACY-901',
        'challan_date' => now()->toDateString(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'driver_name' => 'Legacy Driver',
        'lines' => [[
            'lorry_receipt_id' => $lr->id,
            'packages' => 5,
            'weight_kg' => 1000,
            'disposition' => 'delivery',
        ]],
    ]);

    expect($inward->partload_challan_id)->toBeNull()
        ->and($inward->challan_number)->toBe('MC-LEGACY-901')
        ->and($inward->lines)->toHaveCount(1)
        ->and($inward->lines->first()?->disposition->value)->toBe('delivery');
});

it('includes partload tbb bilties for consignor invoice party without delivered_at', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $lr->forceFill([
        'billing_customer_party_id' => null,
        'consignor_party_id' => $ctx['customer']->id,
    ])->save();

    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
    ]);

    expect($challan->status)->toBe(PartloadChallanStatus::Created);

    $eligible = app(FtlInvoiceEligibility::class)->eligibleReceipts(
        $ctx['company'],
        $ctx['branch'],
        $ctx['customer']->id,
        [LrWorkflowContext::Partload],
    );

    expect($eligible->modelKeys())->toContain($lr->id)
        ->and(LorryReceipt::query()->find($lr->id)?->delivered_at)->toBeNull();
});
