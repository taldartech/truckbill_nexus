<?php

use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceEligibility;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Models\BankCashAccount;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadChallanLine;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once dirname(__DIR__, 2).'/Support/PartloadHelpers.php';

beforeEach(function (): void {
    $this->seed(RbacSeeder::class);
    (new SubscriptionCatalogueSeeder)->run();
});

function partloadCartageStorePayload(array $ctx, array $overrides = []): array
{
    return array_merge([
        'workflow_context' => LrWorkflowContext::Partload->value,
        'number_mode' => 'manual',
        'lr_number' => 'PL-'.Str::upper(Str::random(6)),
        'lr_date' => now()->toDateString(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'consignor_party_id' => $ctx['consignor']->id,
        'consignee_party_id' => $ctx['consignee']->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::ToPay->value,
        'gst_liability_by' => 'Consignee',
        'additional_charges' => [
            ['description' => 'Cartage', 'amount' => 120],
        ],
        'cartage_type' => 'Cash',
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Cartons',
            'package_count' => 2,
            'actual_weight' => 100,
            'charged_weight' => 100,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 500,
        ]],
    ], $overrides);
}

/**
 * @return array<string, mixed>
 */
function partloadCartageTwoPartyCtx(): array
{
    $ctx = partloadWorkspace();
    $partyService = app(PartyService::class);

    $ctx['consignor'] = $partyService->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Cartage Consignor '.Str::lower(Str::random(4)),
            'contact_number' => '9822222201',
            'state' => 'MH',
            'city' => 'Mumbai',
            'is_gst_applicable' => false,
        ],
        roles: [
            ['role' => PartyRoleType::Customer->value],
            ['role' => PartyRoleType::Consignor->value],
        ],
        remark: 'Consignor',
    );

    $ctx['consignee'] = $partyService->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Cartage Consignee '.Str::lower(Str::random(4)),
            'contact_number' => '9822222202',
            'state' => 'MH',
            'city' => 'Pune',
            'is_gst_applicable' => false,
        ],
        roles: [
            ['role' => PartyRoleType::Customer->value],
            ['role' => PartyRoleType::Consignee->value],
        ],
        remark: 'Consignee',
    );

    $ctx['cashAccount'] = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'account_kind' => 'cash',
        'name' => 'Cartage Counter Cash',
        'is_active' => true,
    ]);

    partloadActAsBranch($ctx, $ctx['member']);

    return $ctx;
}

it('stores cartage mode Cash and clears account when cartage amount is present', function (): void {
    $ctx = partloadCartageTwoPartyCtx();

    $this->post(
        route('branch.partload.bilties.store'),
        partloadCartageStorePayload($ctx, [
            'cartage_type' => 'Cash',
            'cartage_account_id' => $ctx['cashAccount']->id,
        ]),
    )->assertSessionHasNoErrors()->assertRedirect();

    $lr = LorryReceipt::query()->latest('created_at')->first();
    expect($lr)->not->toBeNull()
        ->and($lr->cartage_type)->toBe('Cash')
        ->and($lr->cartage_account_id)->toBeNull();
});

it('rejects missing cartage mode when cartage charge is present', function (): void {
    $ctx = partloadCartageTwoPartyCtx();

    $this->post(
        route('branch.partload.bilties.store'),
        partloadCartageStorePayload($ctx, [
            'cartage_type' => null,
        ]),
    )->assertSessionHasErrors('cartage_type');
});

it('rejects due cartage without an account', function (): void {
    $ctx = partloadCartageTwoPartyCtx();

    $this->post(
        route('branch.partload.bilties.store'),
        partloadCartageStorePayload($ctx, [
            'cartage_type' => 'Due',
        ]),
    )->assertSessionHasErrors('cartage_account_id');
});

it('stores due cartage with account', function (): void {
    $ctx = partloadCartageTwoPartyCtx();

    $this->post(
        route('branch.partload.bilties.store'),
        partloadCartageStorePayload($ctx, [
            'cartage_type' => 'Due',
            'cartage_account_id' => $ctx['cashAccount']->id,
        ]),
    )->assertSessionHasNoErrors()->assertRedirect();

    $lr = LorryReceipt::query()->latest('created_at')->first();
    expect($lr)->not->toBeNull()
        ->and($lr->cartage_type)->toBe('Due')
        ->and($lr->cartage_account_id)->toBe($ctx['cashAccount']->id);
});

it('clears cartage mode when cartage charge is zero', function (): void {
    $ctx = partloadCartageTwoPartyCtx();

    $this->post(
        route('branch.partload.bilties.store'),
        partloadCartageStorePayload($ctx, [
            'additional_charges' => [],
            'cartage_type' => 'Cash',
            'cartage_account_id' => $ctx['cashAccount']->id,
        ]),
    )->assertSessionHasNoErrors()->assertRedirect();

    $lr = LorryReceipt::query()->latest('created_at')->first();
    expect($lr)->not->toBeNull()
        ->and($lr->cartage_type)->toBeNull()
        ->and($lr->cartage_account_id)->toBeNull();
});

it('hides gst liability requirement when company gst rate is zero', function (): void {
    $ctx = partloadCartageTwoPartyCtx();
    $ctx['company']->forceFill([
        'gst_rate_snapshot' => [
            'gst_rate_id' => 'zero-rate',
            'rate_percent' => '0.000',
            'version' => 1,
            'effective_from' => '2026-04-01',
        ],
    ])->save();

    partloadActAsBranch($ctx, $ctx['member']);

    $this->get(route('branch.partload.bilties.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/bilties/create')
            ->where('gstSettings.gst_rate_percent', fn ($rate): bool => (float) $rate <= 0)
        );

    partloadActAsBranch($ctx, $ctx['member']);

    $this->post(
        route('branch.partload.bilties.store'),
        partloadCartageStorePayload($ctx, [
            'gst_liability_by' => null,
            'additional_charges' => [],
            'cartage_type' => null,
        ]),
    )->assertSessionHasNoErrors()->assertRedirect();

    $lr = LorryReceipt::query()->latest('created_at')->first();
    expect($lr)->not->toBeNull()
        ->and($lr->gst_liability_by)->toBeNull();
});

it('ignores submitted billing customer and derives payer from pay mode', function (): void {
    $ctx = partloadCartageTwoPartyCtx();
    $stranger = app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Stranger Billing '.Str::lower(Str::random(4)),
            'contact_number' => '9822222299',
            'state' => 'MH',
            'city' => 'Nashik',
            'is_gst_applicable' => false,
        ],
        roles: [
            ['role' => PartyRoleType::Customer->value],
        ],
        remark: 'Stranger',
    );

    partloadActAsBranch($ctx, $ctx['member']);

    $this->post(
        route('branch.partload.bilties.store'),
        partloadCartageStorePayload($ctx, [
            'freight_payment_term' => PartloadFreightPaymentTerm::ToBeBilled->value,
            'billing_customer_party_id' => $stranger->id,
            'additional_charges' => [],
            'cartage_type' => null,
        ]),
    )->assertSessionHasNoErrors()->assertRedirect();

    $lr = LorryReceipt::query()->latest('created_at')->first();
    expect($lr)->not->toBeNull()
        ->and($lr->billing_customer_party_id)->toBe($ctx['consignor']->id)
        ->and($lr->billing_customer_party_id)->not->toBe($stranger->id);
});

it('excludes paid and to-pay partload bilties from ftl invoice eligibility even when billed to the customer', function (): void {
    $ctx = partloadCartageTwoPartyCtx();

    $storeTerm = function (PartloadFreightPaymentTerm $term) use ($ctx): LorryReceipt {
        partloadActAsBranch($ctx, $ctx['member']);
        $number = 'PL-'.Str::upper($term->value).'-'.Str::upper(Str::random(4));

        test()->post(
            route('branch.partload.bilties.store'),
            partloadCartageStorePayload($ctx, [
                'freight_payment_term' => $term->value,
                'lr_number' => $number,
                'additional_charges' => [],
                'cartage_type' => null,
            ]),
        )->assertSessionHasNoErrors();

        return LorryReceipt::query()->where('lr_number', $number)->firstOrFail();
    };

    $makeEligibleChallan = function (LorryReceipt $lr, string $number) use ($ctx): void {
        $challan = PartloadChallan::query()->create([
            'company_id' => $ctx['company']->id,
            'branch_id' => $ctx['branch']->id,
            'challan_number' => $number,
            'challan_date' => now()->toDateString(),
            'from_station_id' => $ctx['fromStation']->id,
            'to_station_id' => $ctx['toStation']->id,
            'vehicle_id' => $ctx['vehicle']->id,
            'driver_party_id' => $ctx['primaryDriver']->id,
            'ownership_mode' => $ctx['vehicle']->ownership,
            'status' => PartloadChallanStatus::InProgress,
            'dispatched_at' => now(),
        ]);
        PartloadChallanLine::query()->create([
            'company_id' => $ctx['company']->id,
            'partload_challan_id' => $challan->id,
            'lorry_receipt_id' => $lr->id,
            'to_station_id' => $ctx['toStation']->id,
            'position' => 1,
            'loaded_packages' => 2,
            'loaded_weight' => '100.000',
        ]);
        $lr->forceFill(['status' => LrStatus::InProgress])->save();
    };

    $paid = $storeTerm(PartloadFreightPaymentTerm::Paid);
    $makeEligibleChallan($paid, 'CH-PAID-1');

    $toPay = $storeTerm(PartloadFreightPaymentTerm::ToPay);
    $makeEligibleChallan($toPay, 'CH-TOPAY-1');

    $tbb = $storeTerm(PartloadFreightPaymentTerm::ToBeBilled);
    $makeEligibleChallan($tbb, 'CH-TBB-1');

    $eligibility = app(FtlInvoiceEligibility::class);

    $vsConsignor = $eligibility
        ->eligibleReceipts($ctx['company'], $ctx['branch'], $ctx['consignor']->id, [LrWorkflowContext::Partload])
        ->pluck('id')
        ->all();

    expect($vsConsignor)->toContain($tbb->id)
        ->not->toContain($paid->id)
        ->not->toContain($toPay->id);

    $vsConsignee = $eligibility
        ->eligibleReceipts($ctx['company'], $ctx['branch'], $ctx['consignee']->id, [LrWorkflowContext::Partload])
        ->pluck('id')
        ->all();

    expect($vsConsignee)->not->toContain($toPay->id)
        ->not->toContain($paid->id)
        ->not->toContain($tbb->id);
});

it('loading report create page exposes kg weights and eligible pools without checkbox table props', function (): void {
    $ctx = partloadWorkspace();
    partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    partloadActAsBranch($ctx, $ctx['member']);

    $this->get(route('branch.partload.loading-reports.create', [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
    ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/loading-reports/create')
            ->has('bilties', 1)
            ->where('bilties.0.weight_kg', fn ($weight): bool => (float) $weight === 1000.0)
            ->has('bilties.0.private_marka')
            ->where('defaults.from_station_id', $ctx['fromStation']->id)
            ->where('defaults.to_station_id', $ctx['toStation']->id)
            ->has('inwardDetails')
            ->missing('pendingRows')
        );
});
