<?php

use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\Stationery\StationeryFieldRegistry;
use App\Domains\Print\Stationery\StationeryPartloadBiltyValueMapper;
use App\Models\LorryReceipt;
use App\Support\Audit\AuditEntry;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    brokerGrantLorryHirePermissions();
});

afterEach(function () {
    TenantContextHolder::clear();
});

/**
 * @return array<string, mixed>
 */
function biltyUpdatePayloadFrom(LorryReceipt $lr, array $overrides = []): array
{
    $lr->loadMissing(['goodsRows', 'ewayBills', 'additionalCharges']);

    return array_merge([
        'workflow_context' => $lr->workflow_context->value,
        'vehicle_id' => $lr->vehicle_id,
        'lr_date' => $lr->lr_date?->toDateString(),
        'from_text' => $lr->from_text,
        'to_text' => $lr->to_text,
        'consignor_party_id' => $lr->consignor_party_id,
        'consignee_party_id' => $lr->consignee_party_id,
        'billing_customer_party_id' => $lr->billing_customer_party_id,
        'intended_payee_type' => $lr->intended_payee_type,
        'intended_payee_party_id' => $lr->intended_payee_party_id,
        'goods_value' => $lr->goods_value,
        'external_gr_number' => $lr->external_gr_number,
        'client_invoice_number' => $lr->client_invoice_number,
        'lc_number' => $lr->lc_number,
        'lc_date' => $lr->lc_date?->toDateString(),
        'seal_number' => $lr->seal_number,
        'goods' => $lr->goodsRows->map(fn ($row): array => [
            'goods_type_id' => $row->goods_type_id,
            'package_type_id' => $row->package_type_id,
            'goods_description' => $row->goods_description,
            'package_count' => $row->package_count,
            'actual_weight' => $row->actual_weight,
            'charged_weight' => $row->charged_weight,
            'freight_rate_type' => $row->freight_rate_type->value,
            'rate_semantics' => $row->rate_semantics->value,
            'freight_rate' => $row->freight_rate,
            'goods_value' => $row->goods_value,
        ])->all(),
        'eway_bills' => $lr->ewayBills->map(fn ($ewb): array => [
            'ewb_number' => $ewb->ewb_number,
            'ewb_date' => $ewb->ewb_date?->toDateString(),
            'valid_until' => $ewb->valid_until?->toDateString(),
        ])->all(),
        'additional_charges' => $lr->additionalCharges->map(fn ($charge): array => [
            'description' => $charge->description,
            'amount' => $charge->amount,
        ])->all(),
    ], $overrides);
}

test('bilty can be created and updated with optional lc and seal fields', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $service = app(LorryReceiptService::class);

    $withoutOptional = brokerCreateBrokerLr($ctx);
    expect($withoutOptional->lc_number)->toBeNull()
        ->and($withoutOptional->lc_date)->toBeNull()
        ->and($withoutOptional->seal_number)->toBeNull();

    $withFields = $service->update(
        $withoutOptional,
        $ctx['member'],
        biltyUpdatePayloadFrom($withoutOptional, [
            'lc_number' => 'LC-1001',
            'lc_date' => '2026-12-10',
            'seal_number' => 'SEAL-77',
        ]),
    );

    expect($withFields->lc_number)->toBe('LC-1001')
        ->and($withFields->lc_date?->toDateString())->toBe('2026-12-10')
        ->and($withFields->seal_number)->toBe('SEAL-77');

    $updated = $service->update(
        $withFields,
        $ctx['member'],
        biltyUpdatePayloadFrom($withFields, [
            'lc_number' => 'LC-UPDATED',
            'lc_date' => '2026-12-15',
            'seal_number' => null,
        ]),
    );

    expect($updated->lc_number)->toBe('LC-UPDATED')
        ->and($updated->lc_date?->toDateString())->toBe('2026-12-15')
        ->and($updated->seal_number)->toBeNull();

    $audit = AuditEntry::query()
        ->where('subject_type', LorryReceipt::class)
        ->where('subject_id', $withoutOptional->id)
        ->where('action', 'updated')
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull()
        ->and(data_get($audit->after, 'lc_number'))->toBe('LC-UPDATED')
        ->and(data_get($audit->before, 'seal_number'))->toBe('SEAL-77');
});

test('stationery registry and bilty value mapper expose seal number', function () {
    $registry = app(StationeryFieldRegistry::class);
    expect($registry->isAllowed(PrintDocumentType::PartloadBilty->value, 'seal_number'))->toBeTrue()
        ->and($registry->isAllowed(PrintDocumentType::Bilty->value, 'seal_number'))->toBeTrue();

    $sample = app(StationeryPartloadBiltyValueMapper::class)->sample();
    expect($sample['values'])->toHaveKey('seal_number')
        ->and($sample['values']['seal_number'])->toBe('SEAL-42');

    $lr = LorryReceipt::factory()->partload()->create([
        'seal_number' => 'SEAL-MAP',
    ]);
    $lr->load([
        'goodsRows.goodsType',
        'goodsRows.packageType',
        'ewayBills',
        'additionalCharges',
        'consignor',
        'consignee',
        'fromStation',
        'toStation',
    ]);

    $mapped = app(StationeryPartloadBiltyValueMapper::class)->map($lr, includeFreight: true);

    expect($mapped['values']['seal_number'])->toBe('SEAL-MAP');
});
