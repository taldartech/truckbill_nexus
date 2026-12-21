<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\DocumentPrintDataProvider;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\PrintTemplateConfigurationService;
use App\Domains\Print\Stationery\StationeryLayoutService;
use App\Domains\Print\Stationery\StationeryPrintService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\CustomerWebSession;
use App\Models\LorryReceipt;
use App\Models\LrGoodsRow;
use App\Models\OwnerCatalogueItem;
use App\Models\Party;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../Support/PartloadHelpers.php';

beforeEach(function (): void {
    $this->seed(RbacSeeder::class);
    (new SubscriptionCatalogueSeeder)->run();
});

/**
 * @param  array<string, mixed>  $ctx
 */
function biltyGstReady(array $ctx, string $liability = 'fcm'): void
{
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::LR_EDIT,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
        PermissionCodes::MASTERS_VIEW,
        PermissionCodes::MASTERS_CREATE,
        PermissionCodes::MASTERS_EDIT,
    ]);
    $ctx['company']->forceFill([
        'gst_registration_type' => GstRegistrationType::Regular,
        'tax_liability' => TaxLiability::from($liability),
    ])->save();
}

/**
 * @param  array<string, mixed>  $ctx
 * @return array<string, mixed>
 */
function biltyGstHttpAs(array $ctx): void
{
    test()->withoutMiddleware([
        PreventRequestForgery::class,
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
    ]);
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['member']->id)->delete();
    test()->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

/**
 * @param  array<string, mixed>  $ctx
 * @return array<string, mixed>
 */
function brokerHsnCreatePayload(array $ctx, array $overrides = []): array
{
    $actors = brokerCreateTransporterAndMarketVehicle($ctx);
    $parties = app(PartyService::class);
    $consignor = $parties->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Broker HSN Consignor',
            'contact_number' => '9800055102',
            'state' => 'MH',
            'city' => 'Mumbai',
            'is_gst_applicable' => false,
        ],
        roles: [['role' => PartyRoleType::Consignor->value]],
        remark: 'Broker HSN consignor',
    );
    $consignee = $parties->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Broker HSN Consignee',
            'contact_number' => '9800055103',
            'state' => 'MH',
            'city' => 'Pune',
            'is_gst_applicable' => false,
        ],
        roles: [['role' => PartyRoleType::Consignee->value]],
        remark: 'Broker HSN consignee',
    );
    $customer = $parties->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Broker HSN Billing Customer',
            'contact_number' => '9800055110',
            'state' => 'MH',
            'city' => 'Mumbai',
            'is_gst_applicable' => false,
        ],
        roles: [['role' => PartyRoleType::Customer->value]],
        remark: 'Broker HSN billing customer',
    );

    return array_merge([
        'workflow_context' => LrWorkflowContext::Broker->value,
        'vehicle_id' => $actors['vehicle']->id,
        'number_mode' => 'auto',
        'lr_date' => tripCompanyToday($ctx),
        'from_text' => 'Mumbai',
        'to_text' => 'Pune',
        'consignor_party_id' => $consignor->id,
        'consignee_party_id' => $consignee->id,
        'billing_customer_party_id' => $customer->id,
        'intended_payee_type' => 'owner',
        'intended_payee_party_id' => $actors['transporter']->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Cement',
            'package_count' => 10,
            'actual_weight' => 1000,
            'charged_weight' => 1000,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 5000,
        ]],
    ], $overrides);
}

it('snapshots goods type hsn codes onto broker bilty goods rows', function (): void {
    $ctx = brokerWorkspace();
    biltyGstReady($ctx);
    $ctx['goodsType']->forceFill(['hsn_code' => '2523'])->save();
    $tiles = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'catalogue_type' => OwnerCatalogueType::GoodsType->value,
        'name' => 'Ceramic Tiles',
        'hsn_code' => '6907',
        'is_active' => true,
    ]);

    $payload = brokerHsnCreatePayload($ctx);
    $payload['goods'][] = [
        'goods_type_id' => $tiles->id,
        'package_type_id' => $ctx['packageType']->id,
        'goods_description' => 'Ceramic Tiles',
        'package_count' => 5,
        'actual_weight' => 500,
        'charged_weight' => 500,
        'freight_rate_type' => FreightRateType::FixedAmount->value,
        'freight_rate' => 2000,
    ];

    biltyGstHttpAs($ctx);
    $this->post(route('branch.lorry-receipts.store'), $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $rows = LrGoodsRow::query()->orderBy('position')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->hsn_code)->toBe('2523')
        ->and($rows[1]->hsn_code)->toBe('6907');
});

it('keeps a historical bilty hsn snapshot after the goods type master changes', function (): void {
    $ctx = brokerWorkspace();
    biltyGstReady($ctx);
    $ctx['goodsType']->forceFill(['hsn_code' => '2523'])->save();

    $lr = brokerCreateBrokerLr($ctx);
    $row = $lr->goodsRows()->firstOrFail();
    expect($row->hsn_code)->toBe('2523');

    $ctx['goodsType']->forceFill(['hsn_code' => '9999'])->save();

    app(LorryReceiptService::class)->update($lr->fresh(), $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Broker->value,
        'lr_date' => $lr->lr_date?->toDateString(),
        'from_text' => $lr->from_text,
        'to_text' => $lr->to_text,
        'consignor_party_id' => $lr->consignor_party_id,
        'consignee_party_id' => $lr->consignee_party_id,
        'billing_customer_party_id' => $lr->billing_customer_party_id,
        'intended_payee_type' => $lr->intended_payee_type,
        'intended_payee_party_id' => $lr->intended_payee_party_id,
        'goods' => [[
            'id' => $row->id,
            'goods_type_id' => $row->goods_type_id,
            'package_type_id' => $row->package_type_id,
            'goods_description' => $row->goods_description,
            'package_count' => $row->package_count,
            'actual_weight' => $row->actual_weight,
            'charged_weight' => $row->charged_weight,
            'freight_rate_type' => $row->freight_rate_type->value,
            'freight_rate' => $row->freight_rate,
        ]],
        'edit_remark' => 'Keep snapshot',
    ]);

    expect($row->fresh()?->hsn_code)->toBe('2523');
});

it('does not invent an hsn code for a historical goods row', function (): void {
    $ctx = brokerWorkspace();
    biltyGstReady($ctx);

    $lr = brokerCreateBrokerLr($ctx);
    $row = $lr->goodsRows()->firstOrFail();
    expect($row->hsn_code)->toBeNull();

    $ctx['goodsType']->forceFill(['hsn_code' => '2523'])->save();
    expect($row->fresh()?->hsn_code)->toBeNull();
});

it('saves a manual gst payable by selection without changing billing or freight', function (): void {
    $ctx = brokerWorkspace();
    biltyGstReady($ctx, 'rcm');
    $payload = brokerHsnCreatePayload($ctx, [
        'gst_payable_by_selection' => 'transport_agency',
    ]);

    biltyGstHttpAs($ctx);
    $this->post(route('branch.lorry-receipts.store'), $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $lr = LorryReceipt::query()->latest('created_at')->firstOrFail();
    expect($lr->gst_payable_by_selection)->toBe('transport_agency')
        ->and($lr->gst_payable_by_party_name)->toBe('Transport Agency')
        ->and($lr->billing_customer_party_id)->toBe($payload['billing_customer_party_id'])
        ->and((string) $lr->freight_total)->toBe('5000.00');
});

it('stores an other gst payable by party and shows it on view and print', function (): void {
    $ctx = brokerWorkspace();
    biltyGstReady($ctx, 'fcm');
    $payload = brokerHsnCreatePayload($ctx, [
        'gst_payable_by_selection' => 'other',
        'gst_payable_by_party_id' => null,
    ]);
    $otherPartyId = $payload['consignor_party_id'];
    $payload['gst_payable_by_party_id'] = $otherPartyId;

    biltyGstHttpAs($ctx);
    $this->post(route('branch.lorry-receipts.store'), $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $lr = LorryReceipt::query()->latest('created_at')->firstOrFail();
    $partyName = $lr->gst_payable_by_party_name;
    expect($lr->gst_payable_by_selection)->toBe('other')
        ->and($lr->gst_payable_by_party_id)->toBe($otherPartyId)
        ->and($partyName)->not->toBeNull();

    $this->get(route('branch.lorry-receipts.show', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('lorryReceipt.gst_payable_by.applicable', true)
            ->where('lorryReceipt.gst_payable_by.ticked', 'other')
            ->where('lorryReceipt.gst_payable_by.extra_party_name', $partyName));

    $this->get(route('branch.lorry-receipts.print', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('lorryReceipt.gst_payable_by.ticked', 'other')
            ->where('lorryReceipt.gst_payable_by.extra_party_name', $partyName));
});

it('accepts a transporter party master record for gst payable by other', function (): void {
    $ctx = brokerWorkspace();
    biltyGstReady($ctx);
    $payload = brokerHsnCreatePayload($ctx, [
        'gst_payable_by_selection' => 'other',
        'gst_payable_by_party_id' => null,
    ]);
    $transporterId = $payload['intended_payee_party_id'];
    $payload['gst_payable_by_party_id'] = $transporterId;

    biltyGstHttpAs($ctx);
    $this->post(route('branch.lorry-receipts.store'), $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $lr = LorryReceipt::query()->latest('created_at')->firstOrFail();
    expect($lr->gst_payable_by_selection)->toBe('other')
        ->and($lr->gst_payable_by_party_id)->toBe($transporterId)
        ->and($lr->gst_payable_by_party_name)->toBe('Broker Transporter');
});

it('requires a party when gst payable by is other', function (): void {
    $ctx = brokerWorkspace();
    biltyGstReady($ctx);
    $payload = brokerHsnCreatePayload($ctx, [
        'gst_payable_by_selection' => 'other',
    ]);

    biltyGstHttpAs($ctx);
    $this->post(route('branch.lorry-receipts.store'), $payload)
        ->assertSessionHasErrors('gst_payable_by_party_id');
});

it('hides gst payable by when gst liability is not applicable', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
    ]);
    $ctx['company']->forceFill([
        'gst_registration_type' => GstRegistrationType::Unregistered,
        'tax_liability' => TaxLiability::Fcm,
        'gst_rate_snapshot' => null,
    ])->save();

    $lr = brokerCreateBrokerLr($ctx);
    expect($lr->gst_payable_by_selection)->toBeNull();

    biltyGstHttpAs($ctx);
    $this->get(route('branch.lorry-receipts.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('formOptions.gstPayableBy.applicable', false));

    $this->get(route('branch.lorry-receipts.show', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('lorryReceipt.gst_payable_by.applicable', false));
});

it('prints automatic fcm gst payable by and goods hsn on broker and partload pdfs', function (): void {
    $ctx = brokerWorkspace();
    biltyGstReady($ctx, 'fcm');
    $ctx['goodsType']->forceFill(['hsn_code' => '2523'])->save();
    $lr = brokerCreateBrokerLr($ctx, [[
        'goods_type_id' => $ctx['goodsType']->id,
        'package_type_id' => $ctx['packageType']->id,
        'goods_description' => 'Cement',
        'package_count' => 10,
        'actual_weight' => 100,
        'charged_weight' => 100,
        'freight_rate_type' => FreightRateType::FixedAmount->value,
        'freight_rate' => 7500,
    ]]);

    expect($lr->gst_payable_by_selection)->toBe('automatic')
        ->and($lr->goodsRows()->value('hsn_code'))->toBe('2523');

    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
    );
    $goodsCell = (string) ($document['pages'][0]['tables'][0]['rows'][0][1] ?? '');
    expect($goodsCell)->toContain('HSN 2523')
        ->and($document['pages'][0]['gst_payable_by']['ticked'] ?? null)->toBe('transport_agency');

    biltyGstHttpAs($ctx);
    $pdf = $this->get(route('branch.documents.pdf', ['lorry_receipt', $lr->id]));
    $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(str_starts_with($pdf->getContent(), '%PDF'))->toBeTrue();

    $previewDir = storage_path('app/print-previews');
    if (! is_dir($previewDir)) {
        mkdir($previewDir, 0775, true);
    }
    file_put_contents($previewDir.'/broker-bilty-hsn-gst.pdf', $pdf->getContent());

    $partload = partloadWorkspace();
    biltyGstReady($partload, 'fcm');
    $partload['goodsType']->forceFill(['hsn_code' => '6907'])->save();
    $partloadLr = partloadCreateBilty($partload);
    expect($partloadLr->goodsRows()->value('hsn_code'))->toBe('6907');

    $partloadDoc = app(DocumentPrintDataProvider::class)->build(
        company: $partload['company'],
        branch: $partload['branch'],
        subjectType: 'partload_bilty',
        subjectId: $partloadLr->id,
        actor: $partload['member'],
    );
    $partloadCell = (string) ($partloadDoc['pages'][0]['tables'][0]['rows'][0][1] ?? '');
    expect($partloadCell)->toContain('HSN 6907');

    partloadActAsBranch($partload, $partload['member']);
    $partloadPdf = $this->get(route('branch.documents.pdf', ['partload_bilty', $partloadLr->id]));
    $partloadPdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
    file_put_contents($previewDir.'/partload-bilty-hsn-gst.pdf', $partloadPdf->getContent());

    TenantContextHolder::set(new TenantContext(
        companyId: $partload['company']->id,
        branchId: $partload['branch']->id,
        ownerId: (string) $partload['owner']->id,
        isOwnerScope: true,
    ));
    $layout = app(StationeryPrintService::class)->ensureSampleLayout($partload['owner'], $partload['company']);
    app(StationeryLayoutService::class)->assignDefault($partload['owner'], $partload['company'], $layout, $partload['branch']);
    $stationery = app(StationeryPrintService::class)->renderPartloadBilty(
        $partload['company'],
        $partload['branch'],
        $partloadLr->fresh() ?? $partloadLr,
        $layout,
    );
    expect($stationery['pdf'])->toStartWith('%PDF');
    file_put_contents($previewDir.'/partload-bilty-stationery-hsn-gst.pdf', $stationery['pdf']);
    TenantContextHolder::clear();
});

it('prints ownfleet gst payable by ticks for a manual other selection', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    biltyGstReady($ctx, 'fcm');
    $ctx['goodsType']->forceFill(['hsn_code' => '2523'])->save();
    $customer = tripCreateBillingCustomer($ctx);

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::OwnFleet->value,
        'vehicle_id' => $ctx['vehicle']->id,
        'number_mode' => 'auto',
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $customer->id,
        'consignor_party_id' => $customer->id,
        'consignee_party_id' => $customer->id,
        'gst_payable_by_selection' => 'other',
        'gst_payable_by_party_id' => $customer->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Cement',
            'package_count' => 3,
            'actual_weight' => 1500,
            'charged_weight' => 1500,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 5000,
        ]],
    ]);

    $service = app(DocumentPrintAttachmentService::class);
    $reflect = new ReflectionClass($service);
    $htmlMethod = $reflect->getMethod('renderTemplateHtml');
    $htmlMethod->setAccessible(true);
    $built = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'ownfleet_bilty',
    );
    $html = $htmlMethod->invoke($service, $built, $ctx['company']->id, '', '', true, 'lorry_receipt', $lr->id, $ctx['branch']);

    expect($html)->toContain('GST PAYABLE BY')
        ->and($html)->toContain($customer->name.' ☑')
        ->and($html)->toContain('HSN 2523');

    biltyGstHttpAs($ctx);
    $pdf = $this->get(route('branch.documents.pdf', ['lorry_receipt', $lr->id]));
    $pdf->assertOk();
    $previewDir = storage_path('app/print-previews');
    if (! is_dir($previewDir)) {
        mkdir($previewDir, 0775, true);
    }
    file_put_contents($previewDir.'/ownfleet-bilty-hsn-gst.pdf', $pdf->getContent());
});

it('saves automatic rcm gst payable by from the billing customer', function (): void {
    $ctx = brokerWorkspace();
    biltyGstReady($ctx, 'rcm');
    $lr = brokerCreateBrokerLr($ctx);

    expect($lr->gst_payable_by_selection)->toBe('automatic')
        ->and($lr->gst_payable_by_tax_liability)->toBe('rcm')
        ->and($lr->gst_payable_by_party_id)->toBe($lr->billing_customer_party_id);
});

/**
 * @param  array<string, mixed>  $ctx
 * @return array{0: Party, 1: Party, 2: Party}
 */
function ownFleetGstStopParties(array $ctx): array
{
    $parties = app(PartyService::class);
    $consignor = $parties->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'OwnFleet GST Consignor',
            'contact_number' => '9800066101',
            'state' => 'MH',
            'city' => 'Mumbai',
        ],
        roles: [['role' => PartyRoleType::Consignor->value]],
        remark: 'ownfleet gst consignor',
    );
    $consignee = $parties->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'OwnFleet GST Consignee',
            'contact_number' => '9800066102',
            'state' => 'MH',
            'city' => 'Pune',
        ],
        roles: [['role' => PartyRoleType::Consignee->value]],
        remark: 'ownfleet gst consignee',
    );
    $customer = tripCreateBillingCustomer($ctx, 'AABCG6610E');

    return [$consignor, $consignee, $customer];
}

/**
 * @param  array<string, mixed>  $ctx
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function ownFleetGstLeg(array $ctx, array $overrides = []): array
{
    return [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'goods_type_id' => $ctx['goodsType']->id,
        'package_type_id' => $ctx['packageType']->id,
        'goods_description' => 'GST stop cargo',
        'package_count' => 4,
        'actual_weight' => '4000.000',
        'charged_weight' => '4000.000',
        'freight_rate_type' => FreightRateType::FixedAmount->value,
        'freight_rate' => '10000',
        'is_return_leg' => false,
        'is_empty_leg' => false,
        ...$overrides,
    ];
}

it('exposes gst payable by on ownfleet bilty create when gst is applicable', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    biltyGstReady($ctx, 'fcm');

    biltyGstHttpAs($ctx);
    $this->get(route('branch.lorry-receipts.create', ['workflow_context' => LrWorkflowContext::OwnFleet->value]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('formOptions.gstPayableBy.applicable', true)
            ->where('formOptions.gstPayableBy.options.0.label', 'Automatic (Default)'));
});

it('exposes gst payable by options on ownfleet bilty create when gst is not applicable', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
    ]);
    $ctx['company']->forceFill([
        'gst_registration_type' => GstRegistrationType::Unregistered,
        'tax_liability' => TaxLiability::Fcm,
        'gst_rate_snapshot' => null,
    ])->save();

    biltyGstHttpAs($ctx);
    $this->get(route('branch.lorry-receipts.create', ['workflow_context' => LrWorkflowContext::OwnFleet->value]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('formOptions.gstPayableBy.applicable', false)
            ->where('formOptions.gstPayableBy.options.0.label', 'Automatic (Default)')
            ->where('formOptions.gstPayableBy.options.4.label', 'Other'));
});

it('saves one way ownfleet gst payable by from the route stop', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    biltyGstReady($ctx, 'fcm');
    [$consignor, $consignee, $customer] = ownFleetGstStopParties($ctx);

    biltyGstHttpAs($ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'trip_type' => 'one_way',
        'route_legs' => [
            ownFleetGstLeg($ctx, [
                'consignor_party_id' => $consignor->id,
                'consignee_party_id' => $consignee->id,
                'gst_payable_by_selection' => 'consignee',
            ]),
        ],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $lr = LorryReceipt::query()->where('company_id', $ctx['company']->id)->latest('created_at')->firstOrFail();
    expect($lr->gst_payable_by_selection)->toBe('consignee')
        ->and($lr->gst_payable_by_party_id)->toBe($consignee->id)
        ->and($lr->consignee_party_id)->toBe($consignee->id);

    $this->get(route('branch.lorry-receipts.edit', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('lorryReceipt.trip_planning.route_legs.0.gst_payable_by_selection', 'consignee')
            ->where('lorryReceipt.gst_payable_by.ticked', 'consignee'));
});

it('saves round trip ownfleet gst payable by independently on each loaded stop', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    biltyGstReady($ctx, 'fcm');
    [$consignor, $consignee, $customer] = ownFleetGstStopParties($ctx);

    biltyGstHttpAs($ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'trip_type' => 'round_trip',
        'route_legs' => [
            ownFleetGstLeg($ctx, [
                'consignor_party_id' => $consignor->id,
                'consignee_party_id' => $consignee->id,
                'gst_payable_by_selection' => 'consignor',
            ]),
            ownFleetGstLeg($ctx, [
                'from_station_id' => $ctx['toStation']->id,
                'to_station_id' => $ctx['fromStation']->id,
                'consignor_party_id' => $consignee->id,
                'consignee_party_id' => $consignor->id,
                'goods_description' => 'Return GST cargo',
                'freight_rate' => '8000',
                'is_return_leg' => true,
                'gst_payable_by_selection' => 'transport_agency',
            ]),
        ],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $bilties = LorryReceipt::query()
        ->where('company_id', $ctx['company']->id)
        ->orderBy('trip_sequence_no')
        ->get();

    expect($bilties)->toHaveCount(2)
        ->and($bilties[0]->gst_payable_by_selection)->toBe('consignor')
        ->and($bilties[0]->gst_payable_by_party_id)->toBe($consignor->id)
        ->and($bilties[1]->gst_payable_by_selection)->toBe('transport_agency');

    $this->get(route('branch.lorry-receipts.edit', $bilties[0]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('lorryReceipt.trip_planning.route_legs.0.gst_payable_by_selection', 'consignor')
            ->where('lorryReceipt.trip_planning.route_legs.1.gst_payable_by_selection', 'transport_agency'));
});

it('saves multi-point ownfleet gst payable by from the stop allocation', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    biltyGstReady($ctx, 'rcm');
    [$consignor, $consignee, $customer] = ownFleetGstStopParties($ctx);

    biltyGstHttpAs($ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'trip_type' => 'multi_point',
        'multi_point_mode' => 'builder',
        'multi_point_pickups' => [[
            'pickup_code' => 'P001',
            'station_id' => $ctx['fromStation']->id,
            'consignor_party_id' => $consignor->id,
            'goods_type_id' => $ctx['goodsType']->id,
            'weight' => '4000.000',
            'pickup_date' => tripCompanyToday($ctx),
        ]],
        'multi_point_drops' => [[
            'drop_code' => 'D001',
            'station_id' => $ctx['toStation']->id,
            'consignee_party_id' => $consignee->id,
            'allocations' => [[
                'pickup_index' => 0,
                'pickup_code' => 'P001',
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'actual_weight' => '4000.000',
                'charged_weight' => '4000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => '9000',
                'gst_payable_by_selection' => 'other',
                'gst_payable_by_party_id' => $customer->id,
            ]],
        ]],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $lr = LorryReceipt::query()->where('company_id', $ctx['company']->id)->latest('created_at')->firstOrFail();
    expect($lr->gst_payable_by_selection)->toBe('other')
        ->and($lr->gst_payable_by_party_id)->toBe($customer->id);

    app(PrintTemplateConfigurationService::class)->save(
        $ctx['owner'],
        $ctx['company'],
        null,
        PrintDocumentType::OwnfleetBilty->value,
        'ownfleet_bilty_gst',
    );

    $service = app(DocumentPrintAttachmentService::class);
    $reflect = new ReflectionClass($service);
    $htmlMethod = $reflect->getMethod('renderTemplateHtml');
    $htmlMethod->setAccessible(true);
    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'ownfleet_bilty_gst',
    );
    $html = $htmlMethod->invoke($service, $document, $ctx['company']->id, '', '', true, 'lorry_receipt', $lr->id, $ctx['branch']);
    expect($html)->toContain('GST PAYABLE BY')
        ->and($html)->toContain($customer->name.' ☑');

    $pdf = $this->get(route('branch.documents.pdf', ['lorry_receipt', $lr->id]));
    $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $previewDir = storage_path('app/print-previews');
    if (! is_dir($previewDir)) {
        mkdir($previewDir, 0775, true);
    }
    file_put_contents($previewDir.'/ownfleet-bilty-gst-payable-by-stop.pdf', $pdf->getContent());
});

it('saves and prints a manual ownfleet gst payable by selection when gst is not applicable', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::LR_EDIT,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);
    $ctx['company']->forceFill([
        'gst_registration_type' => GstRegistrationType::Unregistered,
        'tax_liability' => TaxLiability::Fcm,
        'gst_rate_snapshot' => null,
    ])->save();
    [$consignor, $consignee, $customer] = ownFleetGstStopParties($ctx);

    biltyGstHttpAs($ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'trip_type' => 'one_way',
        'route_legs' => [
            ownFleetGstLeg($ctx, [
                'consignor_party_id' => $consignor->id,
                'consignee_party_id' => $consignee->id,
                'gst_payable_by_selection' => 'consignee',
            ]),
        ],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $lr = LorryReceipt::query()->where('company_id', $ctx['company']->id)->latest('created_at')->firstOrFail();
    expect($lr->gst_payable_by_selection)->toBe('consignee')
        ->and($lr->gst_payable_by_party_id)->toBe($consignee->id);

    $this->get(route('branch.lorry-receipts.edit', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('lorryReceipt.trip_planning.route_legs.0.gst_payable_by_selection', 'consignee')
            ->where('lorryReceipt.gst_payable_by.ticked', 'consignee'));

    app(PrintTemplateConfigurationService::class)->save(
        $ctx['owner'],
        $ctx['company'],
        null,
        PrintDocumentType::OwnfleetBilty->value,
        'ownfleet_bilty_gst',
    );

    $service = app(DocumentPrintAttachmentService::class);
    $reflect = new ReflectionClass($service);
    $htmlMethod = $reflect->getMethod('renderTemplateHtml');
    $htmlMethod->setAccessible(true);
    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'ownfleet_bilty_gst',
    );
    $html = $htmlMethod->invoke($service, $document, $ctx['company']->id, '', '', true, 'lorry_receipt', $lr->id, $ctx['branch']);

    expect($html)->toContain('GST PAYABLE BY')
        ->and($html)->toContain('Consignee ☑');
});
