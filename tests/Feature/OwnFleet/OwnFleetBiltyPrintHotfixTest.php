<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\DocumentPrintDataProvider;
use App\Domains\Print\DocumentSamplePreviewService;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\PrintTemplateConfigurationService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\CustomerWebSession;
use App\Models\LorryReceipt;
use App\Models\LrEwayBill;
use App\Models\LrGoodsRow;
use App\Models\Party;
use App\Models\Station;
use App\Support\Files\PrivateFileService;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

/**
 * @param  array<string, mixed>  $ctx
 */
function ownFleetGoodsHttpAs(array $ctx): void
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

test('round trip ownfleet bilties store the recorded goods description instead of the leg route', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
    ]);
    ownFleetGoodsHttpAs($ctx);
    $customer = tripCreateBillingCustomer($ctx);

    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'trip_type' => 'round_trip',
        'route_legs' => [
            [
                'from_station_id' => $ctx['fromStation']->id,
                'to_station_id' => $ctx['toStation']->id,
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Outward turbines',
                'package_count' => 4,
                'actual_weight' => '4000.000',
                'charged_weight' => '4000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => '10000',
                'is_return_leg' => false,
                'is_empty_leg' => false,
            ],
            [
                'from_station_id' => $ctx['toStation']->id,
                'to_station_id' => $ctx['fromStation']->id,
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Return cement bags',
                'package_count' => 2,
                'actual_weight' => '2000.000',
                'charged_weight' => '2000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => '8000',
                'is_return_leg' => true,
                'is_empty_leg' => false,
            ],
        ],
    ])->assertRedirect();

    $bilties = LorryReceipt::query()
        ->where('company_id', $ctx['company']->id)
        ->orderBy('trip_sequence_no')
        ->get();

    expect($bilties)->toHaveCount(2)
        ->and($bilties[0]->goodsRows()->first()?->goods_description)->toBe('Outward turbines')
        ->and($bilties[1]->goodsRows()->first()?->goods_description)->toBe('Return cement bags');
});

test('round trip ownfleet bilties leave goods description blank when cargo text is missing', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
    ]);
    ownFleetGoodsHttpAs($ctx);
    $customer = tripCreateBillingCustomer($ctx);

    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'trip_type' => 'round_trip',
        'route_legs' => [
            [
                'from_station_id' => $ctx['fromStation']->id,
                'to_station_id' => $ctx['toStation']->id,
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'package_count' => 4,
                'actual_weight' => '4000.000',
                'charged_weight' => '4000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => '10000',
                'is_return_leg' => false,
                'is_empty_leg' => false,
            ],
            [
                'from_station_id' => $ctx['toStation']->id,
                'to_station_id' => $ctx['fromStation']->id,
                'distance_km' => '215',
                'is_return_leg' => true,
                'is_empty_leg' => true,
            ],
        ],
    ])->assertRedirect();

    $lr = LorryReceipt::query()->where('company_id', $ctx['company']->id)->firstOrFail();

    expect($lr->goodsRows()->first()?->goods_description)->toBeNull();
});

test('ownfleet print sanitizes historical route tags and keeps multiple goods rows', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);

    TenantContextHolder::inject(new TenantContext(
        companyId: $ctx['company']->id,
        branchId: $ctx['branch']->id,
        ownerId: (string) $ctx['company']->owner_user_id,
    ));

    $parties = app(PartyService::class);
    $consignor = $parties->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Hotfix Consignor',
            'address' => 'Ahmedabad office',
            'contact_number' => '9811100001',
            'state' => 'GJ',
            'city' => 'Ahmedabad',
        ],
        roles: [['role' => PartyRoleType::Customer->value, 'attributes' => []]],
        remark: 'hotfix consignor',
    );
    $consignee = $parties->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Hotfix Consignee',
            'address' => 'Jaipur depot',
            'contact_number' => '9811100002',
            'state' => 'RJ',
            'city' => 'Jaipur',
        ],
        roles: [['role' => PartyRoleType::Customer->value, 'attributes' => []]],
        remark: 'hotfix consignee',
    );
    $customer = tripCreateBillingCustomer($ctx);

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::OwnFleet->value,
        'vehicle_id' => $ctx['vehicle']->id,
        'number_mode' => 'auto',
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $customer->id,
        'consignor_party_id' => $consignor->id,
        'consignee_party_id' => $consignee->id,
        'goods' => [
            [
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Steel coils',
                'package_count' => 10,
                'actual_weight' => 5000,
                'charged_weight' => 5000,
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => 9000,
            ],
            [
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Copper drums',
                'package_count' => 4,
                'actual_weight' => 2000,
                'charged_weight' => 2000,
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => 4000,
            ],
        ],
    ]);

    $first = LrGoodsRow::query()->where('lorry_receipt_id', $lr->id)->orderBy('position')->firstOrFail();
    $first->forceFill(['goods_description' => 'Leg 1: Ahmedabad office → jaipur'])->save();

    app(PrintTemplateConfigurationService::class)->save(
        $ctx['owner'],
        $ctx['company'],
        null,
        PrintDocumentType::OwnfleetBilty->value,
        'ownfleet_bilty',
    );

    ownFleetGoodsHttpAs($ctx);
    $this->get(route('branch.lorry-receipts.print', [$lr]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/lorry-receipts/print')
            ->where('lorryReceipt.goods.0.goods_description', null)
            ->where('lorryReceipt.goods.0.goods_label', $ctx['goodsType']->name)
            ->where('lorryReceipt.goods.1.goods_description', 'Copper drums')
            ->where('lorryReceipt.goods.1.goods_label', 'Copper drums'));

    $service = app(DocumentPrintAttachmentService::class);
    $reflect = new ReflectionClass($service);
    $method = $reflect->getMethod('buildOwnFleetBiltyData');
    $method->setAccessible(true);
    $data = $method->invoke($service, $ctx['company']->id, $lr->id);

    expect($data['goods_description'])->toBe($ctx['goodsType']->name.', Copper drums')
        ->and($data['goods_description'])->not->toContain('Ahmedabad office');
});

test('multi-point ownfleet sibling bilties keep their respective goods descriptions', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
    ]);
    ownFleetGoodsHttpAs($ctx);
    $customer = tripCreateBillingCustomer($ctx);
    $mid = Station::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'name' => 'Hotfix Mid',
        'is_active' => true,
    ]);

    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'trip_type' => 'multi_point',
        'multi_point_mode' => 'builder',
        'multi_point_pickups' => [
            [
                'pickup_code' => 'P001',
                'station_id' => $ctx['fromStation']->id,
                'weight' => '5000.000',
                'pickup_date' => tripCompanyToday($ctx),
                'goods_description' => 'Coils A',
            ],
            [
                'pickup_code' => 'P002',
                'station_id' => $mid->id,
                'weight' => '3000.000',
                'pickup_date' => tripCompanyToday($ctx),
                'goods_description' => 'Drums B',
            ],
        ],
        'multi_point_drops' => [
            [
                'drop_code' => 'D001',
                'station_id' => $ctx['toStation']->id,
                'allocations' => [
                    [
                        'pickup_index' => 0,
                        'actual_weight' => '3000.000',
                        'charged_weight' => '3000.000',
                        'freight_rate_type' => FreightRateType::FixedAmount->value,
                        'freight_rate' => '6000',
                    ],
                    [
                        'pickup_index' => 1,
                        'actual_weight' => '3000.000',
                        'charged_weight' => '3000.000',
                        'freight_rate_type' => FreightRateType::FixedAmount->value,
                        'freight_rate' => '5000',
                    ],
                ],
            ],
            [
                'drop_code' => 'D002',
                'station_id' => $mid->id,
                'allocations' => [
                    [
                        'pickup_index' => 0,
                        'actual_weight' => '2000.000',
                        'charged_weight' => '2000.000',
                        'freight_rate_type' => FreightRateType::FixedAmount->value,
                        'freight_rate' => '4500',
                    ],
                ],
            ],
        ],
    ])->assertRedirect();

    $bilties = LorryReceipt::query()
        ->where('company_id', $ctx['company']->id)
        ->orderBy('trip_sequence_no')
        ->get();

    $descriptions = $bilties
        ->flatMap(fn (LorryReceipt $lr) => $lr->goodsRows()->orderBy('position')->pluck('goods_description'))
        ->all();

    expect($bilties)->toHaveCount(1)
        ->and($descriptions)->toContain('Coils A')
        ->and($descriptions)->toContain('Drums B')
        ->and(collect($descriptions)->contains(fn (?string $value): bool => is_string($value) && str_contains($value, 'Leg ')))->toBeFalse();

    $print = $this->get(route('branch.lorry-receipts.print', [$bilties[0]]).'?preview_template=ownfleet_bilty');
    $print->assertOk();
    $print->assertSee('Coils A', false);
    $print->assertSee('Drums B', false);
    $print->assertDontSee('Leg 1:', false);
});

test('cloned ownfleet gst bilty template is selectable without changing the default layout', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);

    TenantContextHolder::inject(new TenantContext(
        companyId: $ctx['company']->id,
        branchId: $ctx['branch']->id,
        ownerId: (string) $ctx['company']->owner_user_id,
    ));

    $parties = app(PartyService::class);
    $consignor = $parties->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Clone Consignor',
            'address' => 'Ahmedabad office',
            'contact_number' => '9811100011',
            'state' => 'GJ',
            'city' => 'Ahmedabad',
        ],
        roles: [['role' => PartyRoleType::Customer->value, 'attributes' => []]],
        remark: 'clone consignor',
    );
    $consignee = $parties->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Clone Consignee',
            'address' => 'Jaipur depot',
            'contact_number' => '9811100012',
            'state' => 'RJ',
            'city' => 'Jaipur',
        ],
        roles: [['role' => PartyRoleType::Customer->value, 'attributes' => []]],
        remark: 'clone consignee',
    );
    $customer = tripCreateBillingCustomer($ctx);

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::OwnFleet->value,
        'vehicle_id' => $ctx['vehicle']->id,
        'number_mode' => 'auto',
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $customer->id,
        'consignor_party_id' => $consignor->id,
        'consignee_party_id' => $consignee->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Clone cargo',
            'package_count' => 3,
            'actual_weight' => 1500,
            'charged_weight' => 1500,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 5000,
        ]],
    ]);

    ownFleetGoodsHttpAs($ctx);
    $this->get(route('branch.lorry-receipts.print', [$lr]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/lorry-receipts/print')
            ->where('printTemplate.template_key', 'ownfleet_bilty')
            ->where('printTemplate.layout_variant', 'ownfleet_bilty'));

    app(PrintTemplateConfigurationService::class)->save(
        $ctx['owner'],
        $ctx['company'],
        null,
        PrintDocumentType::OwnfleetBilty->value,
        'ownfleet_bilty_gst',
    );

    ownFleetGoodsHttpAs($ctx);
    $this->get(route('branch.lorry-receipts.print', [$lr]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/lorry-receipts/print')
            ->where('printTemplate.template_key', 'ownfleet_bilty_gst')
            ->where('printTemplate.layout_variant', 'ownfleet_bilty_gst')
            ->where('printTemplate.template_name', 'OwnFleet Trip Bilty (GST Payable By)'));

    $this->get(route('branch.documents.pdf', ['lorry_receipt', $lr->id]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Print-Template-Key', 'ownfleet_bilty_gst');
});

/**
 * @param  array<string, mixed>  $ctx
 * @return array{0: LorryReceipt, 1: Party, 2: Party, 3: Party}
 */
function ownFleetGstPrintFixture(array $ctx, ?string $billingCustomerId = null): array
{
    TenantContextHolder::inject(new TenantContext(
        companyId: $ctx['company']->id,
        branchId: $ctx['branch']->id,
        ownerId: (string) $ctx['company']->owner_user_id,
    ));

    $parties = app(PartyService::class);
    $consignor = $parties->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'GST Consignor',
            'address' => 'Ahmedabad office',
            'contact_number' => '9811100021',
            'state' => 'GJ',
            'city' => 'Ahmedabad',
        ],
        roles: [
            ['role' => PartyRoleType::Customer->value, 'attributes' => []],
        ],
        remark: 'gst consignor',
    );
    $consignee = $parties->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'GST Consignee',
            'address' => 'Jaipur depot',
            'contact_number' => '9811100022',
            'state' => 'RJ',
            'city' => 'Jaipur',
        ],
        roles: [
            ['role' => PartyRoleType::Customer->value, 'attributes' => []],
        ],
        remark: 'gst consignee',
    );
    $customer = tripCreateBillingCustomer($ctx, 'AABCG1234E');

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::OwnFleet->value,
        'vehicle_id' => $ctx['vehicle']->id,
        'number_mode' => 'auto',
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $billingCustomerId ?? $customer->id,
        'consignor_party_id' => $consignor->id,
        'consignee_party_id' => $consignee->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'GST cargo',
            'package_count' => 3,
            'actual_weight' => 1500,
            'charged_weight' => 1500,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 5000,
        ]],
    ]);

    return [$lr, $consignor, $consignee, $customer];
}

test('cloned ownfleet bilty ticks gst payable by from fcm and rcm party ids', function (string $liability, string $billing, string $ticked, ?string $extra): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);
    $ctx['company']->forceFill([
        'gst_registration_type' => GstRegistrationType::Regular,
        'tax_liability' => TaxLiability::from($liability),
    ])->save();

    [$lr, $consignor, $consignee, $customer] = ownFleetGstPrintFixture($ctx);
    $billingId = match ($billing) {
        'consignor' => $consignor->id,
        'consignee' => $consignee->id,
        default => $customer->id,
    };
    $lr->forceFill(['billing_customer_party_id' => $billingId])->save();

    app(PrintTemplateConfigurationService::class)->save(
        $ctx['owner'],
        $ctx['company'],
        null,
        PrintDocumentType::OwnfleetBilty->value,
        'ownfleet_bilty_gst',
    );

    ownFleetGoodsHttpAs($ctx);
    $this->get(route('branch.lorry-receipts.print', [$lr->fresh()]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('lorryReceipt.gst_payable_by.ticked', $ticked)
            ->where('lorryReceipt.gst_payable_by.extra_party_name', $extra)
            ->where('printTemplate.template_key', 'ownfleet_bilty_gst'));

    $service = app(DocumentPrintAttachmentService::class);
    $reflect = new ReflectionClass($service);
    $method = $reflect->getMethod('buildOwnFleetBiltyData');
    $method->setAccessible(true);
    $data = $method->invoke($service, $ctx['company']->id, $lr->id);

    expect($data['gst_payable_by']['ticked'])->toBe($ticked)
        ->and($data['gst_payable_by']['extra_party_name'])->toBe($extra)
        ->and($data['goods_description'])->toBe('GST cargo');
})->with([
    'fcm ticks transport agency' => ['fcm', 'customer', 'transport_agency', null],
    'rcm billed to consignor' => ['rcm', 'consignor', 'consignor', null],
    'rcm billed to consignee' => ['rcm', 'consignee', 'consignee', null],
    'rcm billed to third party' => ['rcm', 'customer', 'billing_customer', 'Invoice Customer'],
]);

test('cloned ownfleet bilty leaves gst payable by unticked when gst liability is not applicable', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);
    $ctx['company']->forceFill([
        'gst_registration_type' => GstRegistrationType::Unregistered,
        'tax_liability' => TaxLiability::Fcm,
        'gst_rate_snapshot' => null,
    ])->save();

    [$lr] = ownFleetGstPrintFixture($ctx);

    app(PrintTemplateConfigurationService::class)->save(
        $ctx['owner'],
        $ctx['company'],
        null,
        PrintDocumentType::OwnfleetBilty->value,
        'ownfleet_bilty_gst',
    );

    ownFleetGoodsHttpAs($ctx);
    $this->get(route('branch.lorry-receipts.print', [$lr]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('lorryReceipt.gst_payable_by.applicable', false)
            ->where('lorryReceipt.gst_payable_by.ticked', null)
            ->where('lorryReceipt.gst_payable_by.options.0.ticked', false)
            ->where('lorryReceipt.gst_payable_by.options.1.ticked', false)
            ->where('lorryReceipt.gst_payable_by.options.2.ticked', false));
});

test('original and cloned ownfleet bilty pdf html render gst payable by ticks', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);
    $ctx['company']->forceFill([
        'gst_registration_type' => GstRegistrationType::Regular,
        'tax_liability' => TaxLiability::Fcm,
    ])->save();

    [$lr, $consignor, $consignee, $customer] = ownFleetGstPrintFixture($ctx);
    $consignor->forceFill(['gstin' => '24AAAAA0000A1Z5'])->save();
    $consignee->forceFill(['gstin' => '08BBBBB0000B1Z5'])->save();
    $customer->forceFill(['gstin' => '27AAACA1234B1Z2'])->save();
    $lr->forceFill([
        'lc_number' => 'LC-KEEP-OFF-GST-PRINT',
        'lc_date' => '2026-12-10',
    ])->save();
    $service = app(DocumentPrintAttachmentService::class);
    $reflect = new ReflectionClass($service);
    $htmlMethod = $reflect->getMethod('renderTemplateHtml');
    $htmlMethod->setAccessible(true);

    $original = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'ownfleet_bilty',
    );
    $clone = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'ownfleet_bilty_gst',
    );

    $originalHtml = $htmlMethod->invoke($service, $original, $ctx['company']->id, '', '', true, 'lorry_receipt', $lr->id, $ctx['branch']);
    $cloneHtml = $htmlMethod->invoke($service, $clone, $ctx['company']->id, '', '', true, 'lorry_receipt', $lr->id, $ctx['branch']);

    expect($originalHtml)->toBeString()
        ->and($originalHtml)->toContain('GST PAYABLE BY')
        ->and($originalHtml)->toContain('Transport Agency ☑')
        ->and($originalHtml)->toContain('GST Number')
        ->and($cloneHtml)->toBeString()
        ->and($cloneHtml)->toContain('GST PAYABLE BY')
        ->and($cloneHtml)->toContain('Transport Agency ☑')
        ->and($cloneHtml)->toContain('EWB Validity')
        ->and($cloneHtml)->toContain('Invoice Number')
        ->and($cloneHtml)->not->toContain('GST Number')
        ->and($cloneHtml)->toContain('LC Number')
        ->and($cloneHtml)->toContain('LC Date')
        ->and($cloneHtml)->toContain('LC-KEEP-OFF-GST-PRINT')
        ->and($cloneHtml)->toContain('10-Dec-2026')
        ->and($cloneHtml)->toContain('Digitally Managed by TruckBill (www.truckbill.in)')
        ->and($cloneHtml)->not->toContain('TruckBill Nexus')
        ->and($cloneHtml)->not->toContain('truckbill-logo')
        ->and($cloneHtml)->toContain('GSTIN: 24AAAAA0000A1Z5')
        ->and($cloneHtml)->toContain('GSTIN: 08BBBBB0000B1Z5')
        ->and($originalHtml)->toContain('Consignor Signature')
        ->and($originalHtml)->toContain('Consignee Signature');
});

test('gst payable ownfleet bilty renders e-way bill compliance above shipment details on every copy', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);
    $ctx['company']->forceFill([
        'gst_registration_type' => GstRegistrationType::Regular,
        'tax_liability' => TaxLiability::Fcm,
    ])->save();

    [$lr] = ownFleetGstPrintFixture($ctx);
    $service = app(DocumentPrintAttachmentService::class);
    $reflect = new ReflectionClass($service);
    $htmlMethod = $reflect->getMethod('renderTemplateHtml');
    $htmlMethod->setAccessible(true);

    $original = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'ownfleet_bilty',
    );
    $gst = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'ownfleet_bilty_gst',
    );

    $originalHtml = (string) $htmlMethod->invoke($service, $original, $ctx['company']->id, '', '', true, 'lorry_receipt', $lr->id, $ctx['branch']);
    $gstHtml = (string) $htmlMethod->invoke($service, $gst, $ctx['company']->id, '', '', true, 'lorry_receipt', $lr->id, $ctx['branch']);
    $previewHtml = (string) app(DocumentSamplePreviewService::class)->renderSampleHtml(
        company: $ctx['company'],
        documentType: PrintDocumentType::OwnfleetBilty->value,
        templateKey: 'ownfleet_bilty_gst',
        paperSize: 'A4',
        orientation: 'portrait',
    );

    expectOwnFleetCopySectionOrder($originalHtml, eWayBeforeShipment: false);
    expectOwnFleetCopySectionOrder($gstHtml, eWayBeforeShipment: true);
    expectOwnFleetCopySectionOrder($previewHtml, eWayBeforeShipment: true);
});

test('gst payable ownfleet bilty prints populated dates as DD-MMM-YYYY on every copy', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);

    [$lr] = ownFleetGstPrintFixture($ctx);
    $lr->forceFill([
        'lr_date' => '2026-12-25',
        'lc_number' => 'LC-DATE-0042',
        'lc_date' => '2026-12-16',
        'client_invoice_number' => 'INV-OF-009',
    ])->save();
    LrEwayBill::query()->create([
        'company_id' => $ctx['company']->id,
        'lorry_receipt_id' => $lr->id,
        'ewb_number' => '331009876543',
        'ewb_date' => '2026-12-02',
        'valid_until' => '2026-12-15',
    ]);

    $service = app(DocumentPrintAttachmentService::class);
    $reflect = new ReflectionClass($service);
    $htmlMethod = $reflect->getMethod('renderTemplateHtml');
    $htmlMethod->setAccessible(true);

    $original = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'ownfleet_bilty',
    );
    $gst = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->fresh()->id,
        actor: $ctx['member'],
        previewTemplateKey: 'ownfleet_bilty_gst',
    );

    $originalHtml = (string) $htmlMethod->invoke($service, $original, $ctx['company']->id, '', '', true, 'lorry_receipt', $lr->id, $ctx['branch']);
    $gstHtml = (string) $htmlMethod->invoke($service, $gst, $ctx['company']->id, '', '', true, 'lorry_receipt', $lr->id, $ctx['branch']);
    $previewHtml = (string) app(DocumentSamplePreviewService::class)->renderSampleHtml(
        company: $ctx['company'],
        documentType: PrintDocumentType::OwnfleetBilty->value,
        templateKey: 'ownfleet_bilty_gst',
        paperSize: 'A4',
        orientation: 'portrait',
    );

    expect($gstHtml)->toContain('25-Dec-2026')
        ->and($gstHtml)->toContain('16-Dec-2026')
        ->and($gstHtml)->toContain('02-Dec-2026')
        ->and($gstHtml)->toContain('15-Dec-2026')
        ->and($gstHtml)->not->toContain('2026-12-25')
        ->and($gstHtml)->not->toContain('2026-12-16')
        ->and($gstHtml)->not->toContain('2026-12-02')
        ->and($previewHtml)->toContain('09-Dec-2026')
        ->and($previewHtml)->toContain('15-Dec-2026')
        ->and($originalHtml)->toContain('2026-12-25')
        ->and($originalHtml)->not->toContain('25-Dec-2026');
});

test('cloned ownfleet bilty shows only the signature for the selected copy', function (string $copyKey, string $expected, array $absent): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);

    [$lr] = ownFleetGstPrintFixture($ctx);
    $service = app(DocumentPrintAttachmentService::class);
    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'ownfleet_bilty_gst',
    );
    $document['pages'] = [[
        'copy_key' => $copyKey,
        'copy_label' => $copyKey,
        'show_money' => true,
    ]];

    $reflect = new ReflectionClass($service);
    $htmlMethod = $reflect->getMethod('renderTemplateHtml');
    $htmlMethod->setAccessible(true);
    $html = $htmlMethod->invoke($service, $document, $ctx['company']->id, '', '', true, 'lorry_receipt', $lr->id, $ctx['branch']);

    expect($html)->toBeString()
        ->and($html)->toContain($expected);
    foreach ($absent as $label) {
        expect($html)->not->toContain($label);
    }
})->with([
    'consignor copy' => ['consignor', 'Consignor&#039;s Signature', ['Consignee&#039;s Signature', 'Transporter&#039;s Signature']],
    'consignee copy' => ['consignee', 'Consignee&#039;s Signature', ['Consignor&#039;s Signature', 'Transporter&#039;s Signature']],
    'driver copy' => ['driver', 'Transporter&#039;s Signature', ['Consignor&#039;s Signature', 'Consignee&#039;s Signature']],
    'office copy' => ['office', 'Transporter&#039;s Signature', ['Consignor&#039;s Signature', 'Consignee&#039;s Signature']],
]);

/**
 * @param  array<string, mixed>  $ctx
 */
function ownFleetGstPrintHtml(array $ctx, LorryReceipt $lr): string
{
    $service = app(DocumentPrintAttachmentService::class);
    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'ownfleet_bilty_gst',
    );

    $reflect = new ReflectionClass($service);
    $htmlMethod = $reflect->getMethod('renderTemplateHtml');
    $htmlMethod->setAccessible(true);

    return (string) $htmlMethod->invoke(
        $service,
        $document,
        $ctx['company']->id,
        '',
        '',
        true,
        'lorry_receipt',
        $lr->id,
        $ctx['branch'],
    );
}

test('gst payable ownfleet bilty keeps aligned signature space with and without an uploaded signature', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);

    [$lr] = ownFleetGstPrintFixture($ctx);
    $emptyHtml = ownFleetGstPrintHtml($ctx, $lr);

    expect($emptyHtml)->toContain('of-sign-slot')
        ->and($emptyHtml)->toContain('height: 96px')
        ->and($emptyHtml)->toContain('max-height: 96px')
        ->and($emptyHtml)->not->toContain('height: 72px')
        ->and($emptyHtml)->not->toContain('max-height: 72px')
        ->and($emptyHtml)->not->toContain('max-height: 32px')
        ->and($emptyHtml)->not->toContain('alt="Authorized signature"')
        ->and($emptyHtml)->toContain('Consignor&#039;s Signature')
        ->and($emptyHtml)->toContain('Consignee&#039;s Signature')
        ->and($emptyHtml)->toContain('Transporter&#039;s Signature')
        ->and($emptyHtml)->toContain('Digitally Managed by TruckBill (www.truckbill.in)')
        ->and($emptyHtml)->not->toContain('truckbill-logo')
        ->and(substr_count($emptyHtml, 'class="of-sign-slot"'))->toBe(6);

    $image = imagecreatetruecolor(240, 120);
    expect($image)->not->toBeFalse();
    imagealphablending($image, false);
    imagesavealpha($image, true);
    $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
    $ink = imagecolorallocatealpha($image, 10, 10, 10, 0);
    expect($transparent)->not->toBeFalse();
    expect($ink)->not->toBeFalse();
    imagefill($image, 0, 0, $transparent);
    imageline($image, 70, 55, 170, 70, $ink);
    ob_start();
    imagepng($image);
    $png = (string) ob_get_clean();
    imagedestroy($image);

    $tmp = tempnam(sys_get_temp_dir(), 'tb_gst_sig_');
    file_put_contents($tmp, $png);
    $upload = new UploadedFile($tmp, 'company-signature.png', 'image/png', null, true);
    $stored = app(PrivateFileService::class)->storeCompanyImage($upload, $ctx['company']->id);
    $ctx['company']->forceFill(['signature_file_id' => $stored->id])->save();

    $signedHtml = ownFleetGstPrintHtml($ctx, $lr->fresh());

    expect($signedHtml)->toContain('alt="Authorized signature"')
        ->and($signedHtml)->toContain('class="of-sign-img"')
        ->and($signedHtml)->toContain('height: 96px')
        ->and($signedHtml)->toContain('max-height: 96px')
        ->and($signedHtml)->not->toContain('height: 72px')
        ->and($signedHtml)->not->toContain('max-height: 32px')
        ->and($signedHtml)->toContain('Digitally Managed by TruckBill (www.truckbill.in)')
        ->and(substr_count($signedHtml, 'class="of-sign-slot"'))->toBe(6)
        ->and(substr_count($signedHtml, 'alt="Authorized signature"'))->toBe(4)
        ->and($signedHtml)->toMatch('/of-sign-slot">\s*<img class="of-sign-img"/');

    preg_match('/src="data:image\/png;base64,([^"]+)" alt="Authorized signature"/', $signedHtml, $signatureMatch);
    $embedded = imagecreatefromstring((string) base64_decode($signatureMatch[1] ?? '', true));
    expect($embedded)->not->toBeFalse()
        ->and(imagesx($embedded))->toBeLessThan(240)
        ->and(imagesy($embedded))->toBeLessThan(120)
        ->and(imagesx($embedded))->toBeGreaterThan(80)
        ->and(imagesy($embedded))->toBeGreaterThan(10);
});

test('gst ownfleet bilty print shows the bilty billing customer even when it matches the consignor', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);

    [$lr, $consignor, , $customer] = ownFleetGstPrintFixture($ctx);
    $html = ownFleetGstPrintHtml($ctx, $lr);

    expect($html)->toContain('Billing Customer')
        ->and($html)->toContain($customer->name)
        ->and($html)->toContain('GST PAYABLE BY')
        ->and($html)->toContain('GST cargo');

    $lr->forceFill(['billing_customer_party_id' => $consignor->id])->save();
    $matchedHtml = ownFleetGstPrintHtml($ctx, $lr->fresh());

    expect($matchedHtml)->toContain('Billing Customer')
        ->and($matchedHtml)->toContain($consignor->name);

    $original = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'ownfleet_bilty',
    );
    $service = app(DocumentPrintAttachmentService::class);
    $reflect = new ReflectionClass($service);
    $htmlMethod = $reflect->getMethod('renderTemplateHtml');
    $htmlMethod->setAccessible(true);
    $originalHtml = $htmlMethod->invoke($service, $original, $ctx['company']->id, '', '', true, 'lorry_receipt', $lr->id, $ctx['branch']);

    expect($originalHtml)->not->toContain('Billing Customer');
});

test('round trip gst ownfleet bilty print uses each bilty billing customer', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);
    $outward = tripCreateBillingCustomer($ctx, 'AABCG7701E');
    $returnCustomer = app(PartyService::class)->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Return Trip Billing Customer',
            'contact_number' => '9800077701',
            'state' => 'MH',
            'city' => 'Nashik',
            'pan' => 'AABCG7702F',
        ],
        roles: [['role' => PartyRoleType::Customer->value, 'attributes' => []]],
        remark: 'round trip return billing customer',
    );

    ownFleetGoodsHttpAs($ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'billing_customer_party_id' => $outward->id,
        'lr_date' => tripCompanyToday($ctx),
        'trip_type' => 'round_trip',
        'route_legs' => [
            [
                'from_station_id' => $ctx['fromStation']->id,
                'to_station_id' => $ctx['toStation']->id,
                'billing_customer_party_id' => $outward->id,
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Outward GST cargo',
                'package_count' => 4,
                'actual_weight' => '4000.000',
                'charged_weight' => '4000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => '10000',
                'is_empty_leg' => false,
            ],
            [
                'from_station_id' => $ctx['toStation']->id,
                'to_station_id' => $ctx['fromStation']->id,
                'billing_customer_party_id' => $returnCustomer->id,
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Return GST cargo',
                'package_count' => 3,
                'actual_weight' => '3000.000',
                'charged_weight' => '3000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => '8000',
                'is_return_leg' => true,
                'is_empty_leg' => false,
            ],
        ],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $bilties = LorryReceipt::query()
        ->where('company_id', $ctx['company']->id)
        ->orderBy('trip_sequence_no')
        ->get();

    expect($bilties)->toHaveCount(2);

    $outwardHtml = ownFleetGstPrintHtml($ctx, $bilties[0]);
    $returnHtml = ownFleetGstPrintHtml($ctx, $bilties[1]);

    expect($outwardHtml)->toContain('Billing Customer')
        ->and($outwardHtml)->toContain($outward->name)
        ->and($outwardHtml)->not->toContain($returnCustomer->name)
        ->and($returnHtml)->toContain('Billing Customer')
        ->and($returnHtml)->toContain($returnCustomer->name)
        ->and($returnHtml)->not->toContain($outward->name);
});

test('multi-point gst ownfleet bilty print uses the respective bilty billing customer', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);
    [$consignor, $consignee, $customer] = [
        app(PartyService::class)->create(
            actor: $ctx['member'],
            company: $ctx['company'],
            branch: null,
            attributes: [
                'name' => 'Multi-Point GST Consignor',
                'contact_number' => '9800077801',
                'state' => 'MH',
                'city' => 'Pune',
            ],
            roles: [['role' => PartyRoleType::Customer->value]],
            remark: 'multi-point gst consignor',
        ),
        app(PartyService::class)->create(
            actor: $ctx['member'],
            company: $ctx['company'],
            branch: null,
            attributes: [
                'name' => 'Multi-Point GST Consignee',
                'contact_number' => '9800077802',
                'state' => 'MH',
                'city' => 'Nagpur',
            ],
            roles: [['role' => PartyRoleType::Customer->value]],
            remark: 'multi-point gst consignee',
        ),
        tripCreateBillingCustomer($ctx, 'AABCG7801E'),
    ];
    $biltyCustomer = app(PartyService::class)->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Multi-Point Bilty Billing Customer',
            'contact_number' => '9800077803',
            'state' => 'MH',
            'city' => 'Nashik',
            'pan' => 'AABCG7802F',
        ],
        roles: [['role' => PartyRoleType::Customer->value, 'attributes' => []]],
        remark: 'multi-point bilty billing customer',
    );
    $mid = Station::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'name' => 'GST Mid Hub',
        'city' => 'Nashik',
        'state' => 'MH',
        'is_active' => true,
    ]);

    ownFleetGoodsHttpAs($ctx);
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
        'multi_point_drops' => [
            [
                'drop_code' => 'D001',
                'station_id' => $mid->id,
                'consignee_party_id' => $consignee->id,
                'allocations' => [[
                    'pickup_index' => 0,
                    'pickup_code' => 'P001',
                    'goods_type_id' => $ctx['goodsType']->id,
                    'package_type_id' => $ctx['packageType']->id,
                    'actual_weight' => '1500.000',
                    'charged_weight' => '1500.000',
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'freight_rate' => '5000',
                ]],
            ],
            [
                'drop_code' => 'D002',
                'station_id' => $ctx['toStation']->id,
                'consignee_party_id' => $consignee->id,
                'allocations' => [[
                    'pickup_index' => 0,
                    'pickup_code' => 'P001',
                    'goods_type_id' => $ctx['goodsType']->id,
                    'package_type_id' => $ctx['packageType']->id,
                    'actual_weight' => '2500.000',
                    'charged_weight' => '2500.000',
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'freight_rate' => '9000',
                ]],
            ],
        ],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $lr = LorryReceipt::query()
        ->where('company_id', $ctx['company']->id)
        ->orderBy('trip_sequence_no')
        ->firstOrFail();

    expect($lr->billing_customer_party_id)->toBe($customer->id);

    $createdHtml = ownFleetGstPrintHtml($ctx, $lr);
    expect($createdHtml)->toContain('Billing Customer')
        ->and($createdHtml)->toContain($customer->name)
        ->and($createdHtml)->not->toContain($biltyCustomer->name);

    $lr->forceFill(['billing_customer_party_id' => $biltyCustomer->id])->save();
    $updatedHtml = ownFleetGstPrintHtml($ctx, $lr->fresh());

    expect($updatedHtml)->toContain('Billing Customer')
        ->and($updatedHtml)->toContain($biltyCustomer->name)
        ->and($updatedHtml)->not->toContain($customer->name);
});

test('gst ownfleet bilty print keeps a soft-deleted billing customer name', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);

    [$lr, , , $customer] = ownFleetGstPrintFixture($ctx);
    $customer->delete();

    $html = ownFleetGstPrintHtml($ctx, $lr->fresh());

    expect($html)->toContain('Billing Customer')
        ->and($html)->toContain($customer->name);
});

/**
 * @return list<int>
 */
function ownFleetPrintHeadingPositions(string $html, string $heading): array
{
    $positions = [];
    $offset = 0;
    $length = strlen($heading);

    while (($position = strpos($html, $heading, $offset)) !== false) {
        $positions[] = $position;
        $offset = $position + $length;
    }

    return $positions;
}

function expectOwnFleetCopySectionOrder(string $html, bool $eWayBeforeShipment): void
{
    $ewayPositions = ownFleetPrintHeadingPositions($html, 'E-WAY BILL &amp; COMPLIANCE');
    $shipmentPositions = ownFleetPrintHeadingPositions($html, 'SHIPMENT DETAILS');
    $gstPositions = ownFleetPrintHeadingPositions($html, 'GST PAYABLE BY');

    expect($ewayPositions)->not->toBeEmpty()
        ->and($shipmentPositions)->toHaveCount(count($ewayPositions));

    if ($eWayBeforeShipment) {
        expect($gstPositions)->toHaveCount(count($ewayPositions));
    }

    foreach ($ewayPositions as $index => $ewayPosition) {
        $shipmentPosition = $shipmentPositions[$index];

        if ($eWayBeforeShipment) {
            expect($ewayPosition)->toBeLessThan($shipmentPosition)
                ->and($shipmentPosition)->toBeLessThan($gstPositions[$index]);
        } else {
            expect($shipmentPosition)->toBeLessThan($ewayPosition);

            if (isset($gstPositions[$index])) {
                expect($ewayPosition)->toBeLessThan($gstPositions[$index]);
            }
        }
    }
}
