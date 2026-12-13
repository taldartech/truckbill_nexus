<?php

use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Validation\ValidationException;

require_once dirname(__DIR__, 2).'/Support/PartloadHelpers.php';

beforeEach(function (): void {
    $this->seed(RbacSeeder::class);
    (new SubscriptionCatalogueSeeder)->run();
});

/**
 * @param  array<string, mixed>  $ctx
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function partloadFocPayload(array $ctx, array $overrides = []): array
{
    return array_replace_recursive([
        'workflow_context' => LrWorkflowContext::Partload->value,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $ctx['customer']->id,
        'consignor_party_id' => $ctx['customer']->id,
        'consignee_party_id' => $ctx['customer']->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::Foc->value,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'FOC cartons',
            'package_count' => 2,
            'actual_weight' => 100,
            'charged_weight' => 100,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 0,
        ]],
    ], $overrides);
}

it('rejects a FOC bilty when a booking amount is not zero', function (string $kind, string $message): void {
    $ctx = partloadWorkspace();
    $overrides = match ($kind) {
        'freight' => ['goods' => [['freight_rate' => 1500]]],
        'charges' => ['additional_charges' => [['description' => 'Cartage', 'amount' => '25.00']]],
        'advance' => ['less_advance_received' => '40.00', 'advance_payment_mode' => 'cash'],
        default => throw new InvalidArgumentException('Unknown FOC case.'),
    };

    expect(fn () => app(LorryReceiptService::class)->create(
        $ctx['company'],
        $ctx['branch'],
        $ctx['member'],
        partloadFocPayload($ctx, $overrides),
    ))->toThrow(ValidationException::class, $message);
})->with([
    'freight' => ['freight', 'FOC bookings must have zero freight.'],
    'additional charges' => ['charges', 'FOC bookings must have zero additional charges.'],
    'advance' => ['advance', 'FOC bookings must have zero advance.'],
]);

it('creates a FOC bilty when freight, charges, and advance are zero', function (): void {
    $ctx = partloadWorkspace();

    $lr = app(LorryReceiptService::class)->create(
        $ctx['company'],
        $ctx['branch'],
        $ctx['member'],
        partloadFocPayload($ctx),
    );

    expect($lr->freight_payment_term)->toBe(PartloadFreightPaymentTerm::Foc)
        ->and($lr->freight_total)->toBe('0.00')
        ->and($lr->additional_charges_total)->toBe('0.00')
        ->and($lr->less_advance_received)->toBe('0.00');
});

it('rejects a FOC update that introduces freight', function (): void {
    $ctx = partloadWorkspace();
    $service = app(LorryReceiptService::class);
    $lr = $service->create(
        $ctx['company'],
        $ctx['branch'],
        $ctx['member'],
        partloadFocPayload($ctx),
    );

    expect(fn () => $service->update(
        $lr->fresh() ?? $lr,
        $ctx['member'],
        partloadFocPayload($ctx, ['goods' => [['freight_rate' => 250]]]),
    ))->toThrow(ValidationException::class, 'FOC bookings must have zero freight.');

    expect($lr->fresh()?->freight_total)->toBe('0.00')
        ->and($lr->fresh()?->freight_payment_term)->toBe(PartloadFreightPaymentTerm::Foc);
});

it('updates a FOC bilty that keeps zero freight, charges, and advance', function (): void {
    $ctx = partloadWorkspace();
    $service = app(LorryReceiptService::class);
    $lr = $service->create(
        $ctx['company'],
        $ctx['branch'],
        $ctx['member'],
        partloadFocPayload($ctx),
    );

    $updated = $service->update(
        $lr,
        $ctx['member'],
        partloadFocPayload($ctx, ['goods' => [['goods_description' => 'FOC revised']]]),
    );

    expect($updated->freight_payment_term)->toBe(PartloadFreightPaymentTerm::Foc)
        ->and($updated->freight_total)->toBe('0.00')
        ->and($updated->additional_charges_total)->toBe('0.00')
        ->and($updated->less_advance_received)->toBe('0.00')
        ->and($updated->goodsRows->first()?->goods_description)->toBe('FOC revised');
});
