<?php

declare(strict_types=1);

use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\CustomerInvoice\Ftl\Exceptions\FtlInvoiceConflictException;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceEligibility;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Master\Party\PartyService;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadChallanLine;
use App\Models\PartyRole;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

require_once dirname(__DIR__, 2).'/Support/PartloadHelpers.php';
require_once dirname(__DIR__, 2).'/Support/BrokerLorryHireHelpers.php';
require_once dirname(__DIR__, 2).'/Support/OwnFleetTripHelpers.php';

beforeEach(function (): void {
    $this->seed(RbacSeeder::class);
    (new SubscriptionCatalogueSeeder)->run();
    brokerGrantInvoicePermissions();
    partloadGrantPermissions();
    tripGrantMany('customer.admin', [
        PermissionCodes::INVOICE_VIEW,
        PermissionCodes::INVOICE_CREATE,
        PermissionCodes::INVOICE_EDIT,
        PermissionCodes::INVOICE_CANCEL,
        PermissionCodes::INVOICE_PRINT,
    ]);
});

/**
 * @return array<string, mixed>
 */
function partloadConsignorOnlyCtx(): array
{
    $ctx = tripWorkspace(
        [SubscriptionModule::Partload->value, SubscriptionModule::Broker->value],
        ['challan_main_challan', 'inward_dr', 'invoice'],
    );
    tripActivate($ctx['company'], $ctx['branch']);
    $partyService = app(PartyService::class);

    $ctx['consignor'] = $partyService->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Consignor Only '.Str::lower(Str::random(4)),
            'contact_number' => '9833333301',
            'state' => 'MH',
            'city' => 'Mumbai',
            'is_gst_applicable' => false,
        ],
        roles: [
            ['role' => PartyRoleType::Customer->value],
        ],
        remark: 'Partload consignor customer',
    );

    $ctx['consignee'] = $partyService->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Consignee Only '.Str::lower(Str::random(4)),
            'contact_number' => '9833333302',
            'state' => 'MH',
            'city' => 'Pune',
            'is_gst_applicable' => false,
        ],
        roles: [
            ['role' => PartyRoleType::Customer->value],
        ],
        remark: 'Partload consignee customer',
    );

    expect(
        PartyRole::query()
            ->where('party_id', $ctx['consignor']->id)
            ->where('role', PartyRoleType::Customer->value)
            ->whereNull('deleted_at')
            ->exists()
    )->toBeTrue();

    partloadActAsBranch($ctx, $ctx['member']);

    return $ctx;
}

/**
 * @param  array<string, mixed>  $ctx
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function partloadConsignorOnlyStorePayload(array $ctx, array $overrides = []): array
{
    return array_merge([
        'workflow_context' => LrWorkflowContext::Partload->value,
        'number_mode' => 'manual',
        'lr_number' => 'PL-NC-'.Str::upper(Str::random(5)),
        'lr_date' => now()->toDateString(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'consignor_party_id' => $ctx['consignor']->id,
        'consignee_party_id' => $ctx['consignee']->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::ToPay->value,
        'gst_liability_by' => null,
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
 * @param  array<string, mixed>  $ctx
 */
function partloadAttachOccupyingChallan(array $ctx, LorryReceipt $lr, string $challanNumber): void
{
    $challan = PartloadChallan::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'challan_number' => $challanNumber,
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
}

it('stores paid, to-pay and tbb partload bilties when consignor has the customer role', function (
    PartloadFreightPaymentTerm $term,
    string $expectedPartyKey,
): void {
    $ctx = partloadConsignorOnlyCtx();

    $response = $this->post(
        route('branch.partload.bilties.store'),
        partloadConsignorOnlyStorePayload($ctx, [
            'freight_payment_term' => $term->value,
        ]),
    );

    $response->assertSessionHasNoErrors()->assertRedirect();

    $lr = LorryReceipt::query()->latest('created_at')->first();
    expect($lr)->not->toBeNull()
        ->and($lr->billing_customer_party_id)->toBe($ctx[$expectedPartyKey]->id)
        ->and($lr->consignor_party_id)->toBe($ctx['consignor']->id);
})->with([
    'paid derives consignor' => [PartloadFreightPaymentTerm::Paid, 'consignor'],
    'to pay derives consignee' => [PartloadFreightPaymentTerm::ToPay, 'consignee'],
    'tbb derives consignor' => [PartloadFreightPaymentTerm::ToBeBilled, 'consignor'],
]);

it('updates an existing partload bilty when consignor has the customer role', function (): void {
    $ctx = partloadConsignorOnlyCtx();

    $this->post(
        route('branch.partload.bilties.store'),
        partloadConsignorOnlyStorePayload($ctx, [
            'freight_payment_term' => PartloadFreightPaymentTerm::ToBeBilled->value,
            'lr_number' => 'PL-NC-EDIT-1',
        ]),
    )->assertSessionHasNoErrors()->assertRedirect();

    $lr = LorryReceipt::query()->where('lr_number', 'PL-NC-EDIT-1')->firstOrFail();

    partloadActAsBranch($ctx, $ctx['member']);

    $this->patch(
        route('branch.partload.bilties.update', $lr),
        partloadConsignorOnlyStorePayload($ctx, [
            'freight_payment_term' => PartloadFreightPaymentTerm::ToBeBilled->value,
            'lr_number' => 'PL-NC-EDIT-1',
            'goods' => [[
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Revised cartons',
                'package_count' => 3,
                'actual_weight' => 120,
                'charged_weight' => 120,
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => 600,
            ]],
        ]),
    )->assertSessionHasNoErrors()->assertRedirect();

    expect($lr->fresh()?->billing_customer_party_id)->toBe($ctx['consignor']->id)
        ->and($lr->fresh()?->goodsRows->first()?->goods_description)->toBe('Revised cartons');
});

it('lists a customer consignor in ftl invoice party options after a tbb bilty exists', function (): void {
    $ctx = partloadConsignorOnlyCtx();

    $this->post(
        route('branch.partload.bilties.store'),
        partloadConsignorOnlyStorePayload($ctx, [
            'freight_payment_term' => PartloadFreightPaymentTerm::ToBeBilled->value,
            'lr_number' => 'PL-NC-OPT-1',
        ]),
    )->assertSessionHasNoErrors();

    $options = app(PartyOptionQuery::class)->forFtlInvoiceParties(
        $ctx['company'],
        $ctx['branch'],
        50,
    );

    expect(collect($options)->pluck('id')->all())->toContain($ctx['consignor']->id);

    partloadActAsBranch($ctx, $ctx['member']);

    $this->get(route('branch.ftl-invoices.create', [
        'customer_id' => $ctx['consignor']->id,
    ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/invoices/ftl/form')
            ->where('customer.id', $ctx['consignor']->id)
            ->where('customerOptions', fn ($options): bool => collect($options)->pluck('id')->contains($ctx['consignor']->id))
        );
});

it('creates a tbb invoice against a customer consignor and excludes paid/to-pay', function (): void {
    $ctx = partloadConsignorOnlyCtx();

    $store = function (PartloadFreightPaymentTerm $term, string $number) use ($ctx): LorryReceipt {
        partloadActAsBranch($ctx, $ctx['member']);
        test()->post(
            route('branch.partload.bilties.store'),
            partloadConsignorOnlyStorePayload($ctx, [
                'freight_payment_term' => $term->value,
                'lr_number' => $number,
            ]),
        )->assertSessionHasNoErrors();

        return LorryReceipt::query()->where('lr_number', $number)->firstOrFail();
    };

    $paid = $store(PartloadFreightPaymentTerm::Paid, 'PL-NC-PAID');
    partloadAttachOccupyingChallan($ctx, $paid, 'CH-NC-PAID');

    $toPay = $store(PartloadFreightPaymentTerm::ToPay, 'PL-NC-TOPAY');
    partloadAttachOccupyingChallan($ctx, $toPay, 'CH-NC-TOPAY');

    $tbb = $store(PartloadFreightPaymentTerm::ToBeBilled, 'PL-NC-TBB');
    partloadAttachOccupyingChallan($ctx, $tbb, 'CH-NC-TBB');

    $eligibility = app(FtlInvoiceEligibility::class);
    $eligibleIds = $eligibility
        ->eligibleReceipts($ctx['company'], $ctx['branch'], $ctx['consignor']->id, [LrWorkflowContext::Partload])
        ->pluck('id')
        ->all();

    expect($eligibleIds)->toContain($tbb->id)
        ->not->toContain($paid->id)
        ->not->toContain($toPay->id);

    tripActivate($ctx['company'], $ctx['branch']);
    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($ctx['company']);

    $invoice = $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $ctx['consignor']->id,
        'lorry_receipt_ids' => [$tbb->id],
        'invoice_date' => now()->toDateString(),
        'due_date' => null,
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
        'remark' => null,
    ]);

    expect($invoice->billing_customer_party_id)->toBe($ctx['consignor']->id)
        ->and($tbb->fresh()?->status)->toBe(LrStatus::Invoiced);

    expect(fn () => $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $ctx['consignor']->id,
        'lorry_receipt_ids' => [$paid->id],
        'invoice_date' => now()->toDateString(),
        'due_date' => null,
        'invoice_number' => $suggested.'-X',
        'suggested_invoice_number' => $suggested.'-X',
        'remark' => null,
    ]))->toThrow(FtlInvoiceConflictException::class);
});

it('still requires customer role when asserting broker billing customer', function (): void {
    $ctx = partloadConsignorOnlyCtx();

    $nonCustomer = app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Transporter Only '.Str::lower(Str::random(4)),
            'contact_number' => '9833333399',
            'pan' => 'AABCT3399E',
            'state' => 'MH',
            'city' => 'Mumbai',
            'is_gst_applicable' => false,
        ],
        roles: payeeRolesFor([
            'pan' => 'AABCT3399E',
            'pan_status' => 'active',
            'declaration' => true,
            'goods_vehicles_count' => 1,
        ]),
        remark: 'Non-customer billing party',
    );

    expect(fn () => app(LorryReceiptService::class)->assertBillingCustomer(
        $ctx['company'],
        $ctx['branch'],
        $nonCustomer->id,
        context: LrWorkflowContext::Broker,
    ))->toThrow(ValidationException::class);
});
