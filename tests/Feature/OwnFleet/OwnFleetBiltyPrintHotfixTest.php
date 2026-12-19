<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\PrintTemplateConfigurationService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\CustomerWebSession;
use App\Models\LorryReceipt;
use App\Models\LrGoodsRow;
use App\Models\Station;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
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
        roles: [['role' => PartyRoleType::Consignor->value, 'attributes' => []]],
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
        roles: [['role' => PartyRoleType::Consignee->value, 'attributes' => []]],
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

    $descriptions = LorryReceipt::query()
        ->where('company_id', $ctx['company']->id)
        ->orderBy('trip_sequence_no')
        ->get()
        ->map(fn (LorryReceipt $lr): ?string => $lr->goodsRows()->first()?->goods_description)
        ->all();

    expect($descriptions)->toContain('Coils A')
        ->and($descriptions)->toContain('Drums B')
        ->and(collect($descriptions)->contains(fn (?string $value): bool => is_string($value) && str_contains($value, 'Leg ')))->toBeFalse();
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
        roles: [['role' => PartyRoleType::Consignor->value, 'attributes' => []]],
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
        roles: [['role' => PartyRoleType::Consignee->value, 'attributes' => []]],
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
