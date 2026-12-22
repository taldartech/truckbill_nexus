<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Consignment\Enums\FreightRateSemantics;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\DocumentPrintDataProvider;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\PrintTemplateConfigurationService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\CustomerWebSession;
use App\Models\LorryReceipt;
use App\Models\Station;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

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
function ownFleetDeclaredValueHttpAs(array $ctx): void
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
 * @param  array<string, mixed>  $overrides
 */
function ownFleetDeclaredValueLr(array $ctx, array $overrides = []): LorryReceipt
{
    TenantContextHolder::inject(new TenantContext(
        companyId: $ctx['company']->id,
        branchId: $ctx['branch']->id,
        ownerId: (string) $ctx['company']->owner_user_id,
    ));

    $customer = tripCreateBillingCustomer($ctx);

    return app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], array_merge([
        'workflow_context' => LrWorkflowContext::OwnFleet->value,
        'vehicle_id' => $ctx['vehicle']->id,
        'number_mode' => 'auto',
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $customer->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Declared cargo',
            'package_count' => 2,
            'actual_weight' => 1500,
            'charged_weight' => 1500,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 5000,
            'goods_value' => '500000.00',
        ]],
    ], $overrides));
}

function ownFleetDeclaredValueHtml(array $ctx, LorryReceipt $lr, string $templateKey): string
{
    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: $templateKey,
    );
    $service = app(DocumentPrintAttachmentService::class);
    $method = (new ReflectionClass($service))->getMethod('renderTemplateHtml');
    $method->setAccessible(true);
    $html = $method->invoke($service, $document, $ctx['company']->id, '', '', true, 'lorry_receipt', $lr->id, $ctx['branch']);

    return is_string($html) ? $html : '';
}

test('ownfleet bilty prints formatted declared value on trip templates and omits it when empty', function (string $templateKey): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);

    $withValue = ownFleetDeclaredValueLr($ctx);
    $withoutValue = ownFleetDeclaredValueLr($ctx, [
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'No value cargo',
            'package_count' => 1,
            'actual_weight' => 1000,
            'charged_weight' => 1000,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 4000,
        ]],
    ]);

    app(PrintTemplateConfigurationService::class)->save(
        $ctx['owner'],
        $ctx['company'],
        null,
        PrintDocumentType::OwnfleetBilty->value,
        $templateKey,
    );

    ownFleetDeclaredValueHttpAs($ctx);
    $this->get(route('branch.lorry-receipts.print', [$withValue]).'?preview_template='.$templateKey)
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/lorry-receipts/print')
            ->where('lorryReceipt.declared_value', '₹5,00,000.00'));

    $this->get(route('branch.lorry-receipts.print', [$withoutValue]).'?preview_template='.$templateKey)
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('lorryReceipt.declared_value', null));

    $html = ownFleetDeclaredValueHtml($ctx, $withValue, $templateKey);
    $emptyHtml = ownFleetDeclaredValueHtml($ctx, $withoutValue, $templateKey);

    expect($html)->toContain('Declared Value')
        ->and($html)->toContain('₹5,00,000.00')
        ->and($emptyHtml)->not->toContain('Declared Value');
})->with(['ownfleet_bilty', 'ownfleet_bilty_gst']);

test('standard ownfleet bilty print shows declared value from the recorded goods value', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);

    $lr = ownFleetDeclaredValueLr($ctx, [
        'goods' => [
            [
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Steel coils',
                'package_count' => 2,
                'actual_weight' => 1500,
                'charged_weight' => 1500,
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => 5000,
                'goods_value' => '150000.00',
            ],
            [
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Steel drums',
                'package_count' => 1,
                'actual_weight' => 800,
                'charged_weight' => 800,
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => 2500,
                'goods_value' => '50000.00',
            ],
        ],
    ]);

    ownFleetDeclaredValueHttpAs($ctx);
    $this->get(route('branch.lorry-receipts.print', [$lr]).'?preview_template=standard')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/lorry-receipts/print')
            ->where('printTemplate.template_key', 'standard')
            ->where('lorryReceipt.declared_value', '₹2,00,000.00'));

    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'standard',
    );

    $labels = collect($document['pages'][0]['meta_pairs'] ?? [])->pluck('value', 'label');

    expect($labels['Declared Value'] ?? null)->toBe('₹2,00,000.00');

    $lr->forceFill(['goods_value' => null])->save();
    $lr->goodsRows()->update(['goods_value' => null]);
    $lr->goodsRows()->orderBy('position')->first()?->forceFill(['goods_value' => '125000.00'])->save();

    ownFleetDeclaredValueHttpAs($ctx);
    $this->get(route('branch.lorry-receipts.print', [$lr]).'?preview_template=standard')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('lorryReceipt.declared_value', '₹1,25,000.00'));
});

test('round trip ownfleet prints each bilty declared value instead of the trip total', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);
    ownFleetDeclaredValueHttpAs($ctx);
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
                'goods_description' => 'Outward cargo',
                'package_count' => 4,
                'actual_weight' => '4000.000',
                'charged_weight' => '4000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => '10000',
                'goods_value' => '250000.00',
                'is_return_leg' => false,
                'is_empty_leg' => false,
            ],
            [
                'from_station_id' => $ctx['toStation']->id,
                'to_station_id' => $ctx['fromStation']->id,
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Return cargo',
                'package_count' => 2,
                'actual_weight' => '2000.000',
                'charged_weight' => '2000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => '8000',
                'goods_value' => '75000.00',
                'is_return_leg' => true,
                'is_empty_leg' => false,
            ],
        ],
    ])->assertRedirect();

    $bilties = LorryReceipt::query()
        ->where('company_id', $ctx['company']->id)
        ->orderBy('trip_sequence_no')
        ->get();

    ownFleetDeclaredValueHttpAs($ctx);
    $this->get(route('branch.lorry-receipts.print', [$bilties[0]]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('lorryReceipt.declared_value', '₹2,50,000.00')
            ->where('tripLorryReceipts.0.declared_value', '₹2,50,000.00')
            ->where('tripLorryReceipts.1.declared_value', '₹75,000.00'));
});

test('multi-point ownfleet bilty prints the total declared value of that bilty', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);
    $customer = tripCreateBillingCustomer($ctx);
    $mid = Station::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'name' => 'Declared Mid Station',
        'is_active' => true,
    ]);

    ownFleetDeclaredValueHttpAs($ctx);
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
                'goods_description' => 'Pickup cargo',
            ],
        ],
        'multi_point_drops' => [
            [
                'drop_code' => 'D001',
                'station_id' => $ctx['toStation']->id,
                'allocations' => [[
                    'pickup_index' => 0,
                    'actual_weight' => '3000.000',
                    'charged_weight' => '3000.000',
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'rate_semantics' => FreightRateSemantics::WeightMt->value,
                    'freight_rate' => '6000',
                    'goods_value' => '120000.00',
                ]],
            ],
            [
                'drop_code' => 'D002',
                'station_id' => $mid->id,
                'allocations' => [[
                    'pickup_index' => 0,
                    'actual_weight' => '2000.000',
                    'charged_weight' => '2000.000',
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'rate_semantics' => FreightRateSemantics::WeightMt->value,
                    'freight_rate' => '4000',
                    'goods_value' => '80000.00',
                ]],
            ],
        ],
    ])->assertRedirect();

    $lr = LorryReceipt::query()
        ->where('company_id', $ctx['company']->id)
        ->whereNull('deleted_at')
        ->firstOrFail();

    ownFleetDeclaredValueHttpAs($ctx);
    $this->get(route('branch.lorry-receipts.print', [$lr]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('lorryReceipt.declared_value', '₹2,00,000.00'));
});
