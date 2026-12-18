<?php

use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\Exceptions\LorryReceiptConflictException;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Numbering\DocumentNumberAllocator;
use App\Domains\Numbering\Enums\DocumentNumberAllocationMode;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\Numbering\Exceptions\DocumentNumberConflictException;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Rbac\PermissionCodes;
use App\Models\DocumentNumberAllocation;
use App\Models\LorryReceipt;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../Support/PartloadHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

/**
 * @param  array<string, mixed>  $ctx
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function biltyBrokerPayload(array &$ctx, array $overrides = []): array
{
    if (! isset($ctx['bilty_reuse_market'])) {
        $ctx['bilty_reuse_market'] = brokerCreateTransporterAndMarketVehicle($ctx);
    }

    if (! isset($ctx['bilty_reuse_parties'])) {
        $consignor = app(PartyService::class)->create(
            actor: $ctx['owner'],
            company: $ctx['company'],
            branch: null,
            attributes: [
                'name' => 'Reuse Consignor',
                'contact_number' => '9800055102',
                'state' => 'MH',
                'city' => 'Mumbai',
                'is_gst_applicable' => false,
            ],
            roles: [['role' => PartyRoleType::Consignor->value]],
            remark: 'Reuse consignor',
        );
        $consignee = app(PartyService::class)->create(
            actor: $ctx['owner'],
            company: $ctx['company'],
            branch: null,
            attributes: [
                'name' => 'Reuse Consignee',
                'contact_number' => '9800055103',
                'state' => 'MH',
                'city' => 'Pune',
                'is_gst_applicable' => false,
            ],
            roles: [['role' => PartyRoleType::Consignee->value]],
            remark: 'Reuse consignee',
        );
        $customer = app(PartyService::class)->create(
            actor: $ctx['owner'],
            company: $ctx['company'],
            branch: null,
            attributes: [
                'name' => 'Reuse Billing Customer',
                'contact_number' => '9800055111',
                'state' => 'MH',
                'city' => 'Mumbai',
                'is_gst_applicable' => false,
            ],
            roles: [['role' => PartyRoleType::Customer->value]],
            remark: 'Reuse billing customer',
        );
        $ctx['bilty_reuse_parties'] = compact('consignor', 'consignee', 'customer');
    }

    $parties = $ctx['bilty_reuse_parties'];
    $vehicle = $ctx['bilty_reuse_market']['vehicle'];

    return array_merge([
        'workflow_context' => LrWorkflowContext::Broker->value,
        'vehicle_id' => $vehicle->id,
        'lr_date' => tripCompanyToday($ctx),
        'from_text' => 'Mumbai',
        'to_text' => 'Pune',
        'consignor_party_id' => $parties['consignor']->id,
        'consignee_party_id' => $parties['consignee']->id,
        'billing_customer_party_id' => $parties['customer']->id,
        'intended_payee_type' => 'owner',
        'intended_payee_party_id' => $vehicle->owner_party_id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Cartons',
            'package_count' => 10,
            'actual_weight' => 100,
            'charged_weight' => 100,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 7500,
        ]],
    ], $overrides);
}

/**
 * @return array{0: LorryReceipt, 1: LorryReceipt}
 */
function biltyReuseCreateDeleteAndRecreate(
    array $ctx,
    LorryReceiptService $service,
    string $number,
    callable $create,
): array {
    $first = $create($number);
    expect($first->lr_number)->toBe($number);

    $service->softDelete($first, $ctx['member'], 'Release Bilty number for reuse regression');

    expect(LorryReceipt::query()->whereKey($first->id)->exists())->toBeFalse()
        ->and(LorryReceipt::withTrashed()->whereKey($first->id)->exists())->toBeTrue()
        ->and(
            DocumentNumberAllocation::query()
                ->where('allocated_to_type', LorryReceipt::class)
                ->where('allocated_to_id', $first->id)
                ->whereNull('deleted_at')
                ->exists()
        )->toBeFalse();

    $second = $create($number);
    expect($second->lr_number)->toBe($number)
        ->and($second->id)->not->toBe($first->id);

    return [$first, $second];
}

test('Broker Bilty number can be reused after soft-delete while active duplicates remain blocked', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripGrantMany('customer.admin', [PermissionCodes::LR_DELETE, PermissionCodes::LR_EDIT]);

    $service = app(LorryReceiptService::class);
    $number = 'BILTY-REUSE-1001';

    [$first, $second] = biltyReuseCreateDeleteAndRecreate(
        $ctx,
        $service,
        $number,
        function (string $n) use (&$ctx, $service): LorryReceipt {
            return $service->create(
                $ctx['company'],
                $ctx['branch'],
                $ctx['member'],
                biltyBrokerPayload($ctx, ['lr_number' => $n]),
            );
        },
    );

    expect($first->workflow_context)->toBe(LrWorkflowContext::Broker)
        ->and($second->workflow_context)->toBe(LrWorkflowContext::Broker);

    expect(fn () => $service->create(
        $ctx['company'],
        $ctx['branch'],
        $ctx['member'],
        biltyBrokerPayload($ctx, ['lr_number' => $number]),
    ))->toThrow(LorryReceiptConflictException::class);

    $updated = $service->update($second, $ctx['member'], biltyBrokerPayload($ctx, [
        'goods_value' => 8800,
    ]));
    expect($updated->lr_number)->toBe($number)
        ->and($updated->id)->toBe($second->id);
});

test('OwnFleet Bilty number can be reused after soft-delete while active duplicates remain blocked', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripGrantMany('customer.admin', [PermissionCodes::LR_DELETE]);

    $service = app(LorryReceiptService::class);
    $number = 'OWN-REUSE-1001';
    $customer = $ctx['billingCustomer'] ?? tripCreateBillingCustomer($ctx);

    $payload = static function (string $n) use ($ctx, $customer): array {
        return [
            'workflow_context' => LrWorkflowContext::OwnFleet->value,
            'vehicle_id' => $ctx['vehicle']->id,
            'lr_number' => $n,
            'lr_date' => tripCompanyToday($ctx),
            'from_station_id' => $ctx['fromStation']->id,
            'to_station_id' => $ctx['toStation']->id,
            'billing_customer_party_id' => $customer->id,
            'goods' => [[
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Steel coils',
                'package_count' => 5,
                'actual_weight' => 1000,
                'charged_weight' => 1000,
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => 12000,
                'goods_value' => 500000,
            ]],
        ];
    };

    [$first, $second] = biltyReuseCreateDeleteAndRecreate(
        $ctx,
        $service,
        $number,
        fn (string $n): LorryReceipt => $service->create(
            $ctx['company'],
            $ctx['branch'],
            $ctx['member'],
            $payload($n),
        ),
    );

    expect($first->workflow_context)->toBe(LrWorkflowContext::OwnFleet)
        ->and($second->workflow_context)->toBe(LrWorkflowContext::OwnFleet);

    expect(fn () => $service->create(
        $ctx['company'],
        $ctx['branch'],
        $ctx['member'],
        $payload($number),
    ))->toThrow(LorryReceiptConflictException::class);
});

test('Partload Bilty number can be reused after soft-delete while active duplicates remain blocked', function () {
    $ctx = partloadWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_DELETE,
        PermissionCodes::LR_EDIT,
        PermissionCodes::LR_CANCEL,
    ]);

    $service = app(LorryReceiptService::class);
    $number = 'PL-REUSE-1001';

    $payload = static function (string $n) use ($ctx): array {
        return [
            'workflow_context' => LrWorkflowContext::Partload->value,
            'lr_date' => tripCompanyToday($ctx),
            'from_station_id' => $ctx['fromStation']->id,
            'to_station_id' => $ctx['toStation']->id,
            'billing_customer_party_id' => $ctx['customer']->id,
            'consignor_party_id' => $ctx['customer']->id,
            'consignee_party_id' => $ctx['customer']->id,
            'freight_payment_term' => PartloadFreightPaymentTerm::ToPay->value,
            'lr_number' => $n,
            'goods' => [[
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Partload cartons',
                'package_count' => 5,
                'actual_weight' => 1000,
                'charged_weight' => 1000,
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => 1500,
                'freight_amount' => 1500,
            ]],
        ];
    };

    [$first, $second] = biltyReuseCreateDeleteAndRecreate(
        $ctx,
        $service,
        $number,
        fn (string $n): LorryReceipt => $service->create(
            $ctx['company'],
            $ctx['branch'],
            $ctx['member'],
            $payload($n),
        ),
    );

    expect($first->workflow_context)->toBe(LrWorkflowContext::Partload)
        ->and($second->workflow_context)->toBe(LrWorkflowContext::Partload);

    expect(fn () => $service->create(
        $ctx['company'],
        $ctx['branch'],
        $ctx['member'],
        $payload($number),
    ))->toThrow(LorryReceiptConflictException::class);
});

test('soft-deleted Bilty number reuse is protected by document allocation uniqueness under concurrency', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripGrantMany('customer.admin', [PermissionCodes::LR_DELETE]);

    $service = app(LorryReceiptService::class);
    $number = 'BILTY-CONCURRENT-1001';

    $first = $service->create(
        $ctx['company'],
        $ctx['branch'],
        $ctx['member'],
        biltyBrokerPayload($ctx, ['lr_number' => $number]),
    );
    $service->softDelete($first, $ctx['member'], 'Release for concurrent reuse');

    // Allocation was released; reclaiming the same number must succeed once.

    $allocator = new DocumentNumberAllocator;
    $allocation = $allocator->allocateManual(
        $ctx['company']->id,
        DocumentNumberType::LorryReceipt,
        DocumentNumberScopeType::Company,
        $number,
    );
    expect($allocation->number)->toBe($number);

    expect(fn () => $allocator->allocateManual(
        $ctx['company']->id,
        DocumentNumberType::LorryReceipt,
        DocumentNumberScopeType::Company,
        $number,
    ))->toThrow(DocumentNumberConflictException::class);

    $failed = false;
    try {
        DB::transaction(function () use ($ctx, $number): void {
            DocumentNumberAllocation::query()->create([
                'company_id' => $ctx['company']->id,
                'document_type' => DocumentNumberType::LorryReceipt,
                'scope_type' => DocumentNumberScopeType::Company,
                'branch_id' => null,
                'number' => $number,
                'allocation_mode' => DocumentNumberAllocationMode::Manual,
            ]);
        });
    } catch (UniqueConstraintViolationException) {
        $failed = true;
    }
    expect($failed)->toBeTrue();
});

test('historical soft-deleted and active Bilties may share a number while remaining distinct by id', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripGrantMany('customer.admin', [PermissionCodes::LR_DELETE]);

    $service = app(LorryReceiptService::class);
    $number = 'BILTY-HISTORY-1001';

    [$deleted, $active] = biltyReuseCreateDeleteAndRecreate(
        $ctx,
        $service,
        $number,
        function (string $n) use (&$ctx, $service): LorryReceipt {
            return $service->create(
                $ctx['company'],
                $ctx['branch'],
                $ctx['member'],
                biltyBrokerPayload($ctx, ['lr_number' => $n]),
            );
        },
    );

    $historical = LorryReceipt::withTrashed()->whereKey($deleted->id)->firstOrFail();
    $live = LorryReceipt::query()->whereKey($active->id)->firstOrFail();

    expect($historical->lr_number)->toBe($number)
        ->and($live->lr_number)->toBe($number)
        ->and($historical->id)->not->toBe($live->id)
        ->and($historical->trashed())->toBeTrue()
        ->and($live->trashed())->toBeFalse();
});
