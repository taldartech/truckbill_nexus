<?php

declare(strict_types=1);

use App\Domains\Consignment\Enums\FreightRateSemantics;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Reports\PartloadOperationalReportService;
use App\Models\LrGoodsRow;
use App\Support\Formatting\DisplayNumberFormatter;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;

require_once dirname(__DIR__, 2).'/Support/PartloadHelpers.php';

beforeEach(function (): void {
    $this->seed(RbacSeeder::class);
    (new SubscriptionCatalogueSeeder)->run();
});

it('stores and reports Partload weights in KG with weight_kg rate semantics', function (): void {
    $ctx = partloadWorkspace();

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Partload->value,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $ctx['customer']->id,
        'consignor_party_id' => $ctx['customer']->id,
        'consignee_party_id' => $ctx['customer']->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::ToPay->value,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'KG cartons',
            'package_count' => 10,
            'actual_weight' => 2500,
            'charged_weight' => 2500,
            'freight_rate_type' => FreightRateType::PerChargedWeight->value,
            'rate_semantics' => FreightRateSemantics::WeightKg->value,
            'freight_rate' => '2.00',
            'freight_amount' => 5000,
        ]],
    ]);

    $goods = LrGoodsRow::query()->where('lorry_receipt_id', $lr->id)->first();

    expect($goods)->not->toBeNull()
        ->and((float) $goods->actual_weight)->toBe(2500.0)
        ->and((float) $goods->charged_weight)->toBe(2500.0)
        ->and($goods->rate_semantics)->toBe(FreightRateSemantics::WeightKg)
        ->and((float) $goods->freight_amount)->toBe(5000.0);

    $dataset = app(PartloadOperationalReportService::class)->build(
        $ctx['company'],
        $ctx['branch'],
        'bilty_register',
        [
            'from_date' => now(tripCompanyTimezone($ctx['company']))->startOfMonth()->toDateString(),
            'to_date' => tripCompanyToday($ctx),
        ],
        maySeeFreight: true,
    );

    $columnKeys = collect($dataset['columns'])->pluck('key')->all();
    $row = collect($dataset['rows'])->firstWhere('id', $lr->id);

    expect($columnKeys)->toContain('weight_kg')
        ->and($columnKeys)->not->toContain('weight_mt')
        ->and($row['weight_kg'])->toBe('2500.000')
        ->and(DisplayNumberFormatter::weightKg('2500'))->toBe('2,500 KG');
});

it('defaults new Partload goods rows to weight_kg when semantics omitted', function (): void {
    $ctx = partloadWorkspace();

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Partload->value,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $ctx['customer']->id,
        'consignor_party_id' => $ctx['customer']->id,
        'consignee_party_id' => $ctx['customer']->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::Paid->value,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Default semantics',
            'package_count' => 2,
            'actual_weight' => 100,
            'charged_weight' => 100,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => '1500',
        ]],
    ]);

    $goods = LrGoodsRow::query()->where('lorry_receipt_id', $lr->id)->first();

    expect($goods?->rate_semantics)->toBe(FreightRateSemantics::WeightKg);
});
