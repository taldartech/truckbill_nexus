<?php

use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Models\LorryReceipt;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once dirname(__DIR__, 2).'/Support/PartloadHelpers.php';

beforeEach(function (): void {
    $this->seed(RbacSeeder::class);
    (new SubscriptionCatalogueSeeder)->run();
});

function partloadBiltyStorePayloadWithoutBilling(array $ctx, array $overrides = []): array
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

function partloadTwoPartyCtx(): array
{
    $ctx = partloadWorkspace();
    $partyService = app(PartyService::class);

    $ctx['consignor'] = $partyService->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Partload Consignor '.Str::lower(Str::random(4)),
            'contact_number' => '9811111101',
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
            'name' => 'Partload Consignee '.Str::lower(Str::random(4)),
            'contact_number' => '9811111102',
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

    partloadActAsBranch($ctx, $ctx['member']);

    return $ctx;
}

it('stores partload bilty without billing customer and defaults payer from payment term', function (
    PartloadFreightPaymentTerm $term,
    string $expectedPartyKey,
): void {
    $ctx = partloadTwoPartyCtx();

    $payload = partloadBiltyStorePayloadWithoutBilling($ctx, [
        'freight_payment_term' => $term->value,
    ]);
    if ($term === PartloadFreightPaymentTerm::Foc) {
        $payload['goods'][0]['freight_rate'] = 0;
    }

    $response = $this->post(route('branch.partload.bilties.store'), $payload);

    $response->assertSessionHasNoErrors()->assertRedirect();

    $lr = LorryReceipt::query()->latest('created_at')->first();
    expect($lr)->not->toBeNull()
        ->and($lr->billing_customer_party_id)->toBe($ctx[$expectedPartyKey]->id);

    if ($term === PartloadFreightPaymentTerm::Foc) {
        expect($lr->freight_total)->toBe('0.00');
    }
})->with([
    'to pay bills consignee' => [PartloadFreightPaymentTerm::ToPay, 'consignee'],
    'paid bills consignor' => [PartloadFreightPaymentTerm::Paid, 'consignor'],
    'tbb bills consignor' => [PartloadFreightPaymentTerm::ToBeBilled, 'consignor'],
    'foc bills consignor' => [PartloadFreightPaymentTerm::Foc, 'consignor'],
]);

it('rejects a FOC bilty store when freight is not zero', function (): void {
    $ctx = partloadTwoPartyCtx();

    $this->post(
        route('branch.partload.bilties.store'),
        partloadBiltyStorePayloadWithoutBilling($ctx, [
            'freight_payment_term' => PartloadFreightPaymentTerm::Foc->value,
        ]),
    )->assertSessionHasErrors('freight_total');
});

it('partload bilty index renders after billing defaults change', function (): void {
    $ctx = partloadTwoPartyCtx();

    $this->post(
        route('branch.partload.bilties.store'),
        partloadBiltyStorePayloadWithoutBilling($ctx),
    )->assertSessionHasNoErrors();

    partloadActAsBranch($ctx, $ctx['member']);

    $this->get(route('branch.partload.bilties.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/bilties/index')
            ->has('bilties.data', 1)
            ->where('bilties.data.0.status_label', 'Pending')
        );
});
