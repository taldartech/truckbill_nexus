<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/PartloadHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    partloadGrantPermissions();
    tripGrantMany('customer.admin', [
        PermissionCodes::INVOICE_VIEW,
        PermissionCodes::INVOICE_CREATE,
    ]);
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

/**
 * @return array<string, mixed>
 */
function partloadBiltyNextOpsWorkspace(): array
{
    $ctx = tripWorkspace(
        [SubscriptionModule::Partload->value, SubscriptionModule::Broker->value],
        ['challan_main_challan', 'inward_dr', 'invoice'],
    );
    partloadGrantPermissions();
    tripActivate($ctx['company'], $ctx['branch']);

    $customer = app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Partload Customer '.Str::lower(Str::random(4)),
            'contact_number' => '9800099001',
            'state' => 'MH',
            'city' => 'Mumbai',
            'is_gst_applicable' => false,
        ],
        roles: [
            ['role' => PartyRoleType::Customer->value],
            ['role' => PartyRoleType::Consignor->value],
            ['role' => PartyRoleType::Consignee->value],
        ],
        remark: 'Partload customer',
    );

    $transporter = app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Partload Transporter '.Str::lower(Str::random(4)),
            'contact_number' => '9800099002',
            'pan' => 'AABCT9002E',
            'state' => 'MH',
            'city' => 'Mumbai',
            'is_gst_applicable' => false,
        ],
        roles: payeeRolesFor([
            'pan' => 'AABCT9002E',
            'pan_status' => 'active',
            'declaration' => true,
            'tds_percentage' => '1.00',
            'goods_vehicles_count' => 2,
        ]),
        remark: 'Partload transporter',
    );

    $ctx['vehicle']->forceFill([
        'ownership' => VehicleOwnership::Market,
        'owner_party_id' => $transporter->id,
        'truck_type_id' => null,
        'tyre_layout_id' => null,
        'primary_driver_party_id' => null,
    ])->save();

    $ctx['customer'] = $customer;
    $ctx['transporter'] = $transporter;

    return $ctx;
}

function partloadBiltyNextOpsAuth(array $ctx): void
{
    test()->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

it('exposes create challan, loading report, and invoice next steps for a pending TBB bilty', function (): void {
    $ctx = partloadBiltyNextOpsWorkspace();
    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);

    partloadBiltyNextOpsAuth($ctx);

    $this->get(route('branch.partload.bilties.show', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/bilties/show')
            ->where('primaryOperation.kind', 'create_challan')
            ->has('nextOperations', 3)
            ->where('nextOperations.0.kind', 'create_challan')
            ->where('nextOperations.1.kind', 'loading_report')
            ->where('nextOperations.2.kind', 'create_invoice'));
});

it('exposes create challan and loading report without invoice for a pending To Pay bilty', function (): void {
    $ctx = partloadBiltyNextOpsWorkspace();
    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);

    partloadBiltyNextOpsAuth($ctx);

    $this->get(route('branch.partload.bilties.show', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/bilties/show')
            ->where('primaryOperation.kind', 'create_challan')
            ->has('nextOperations', 2)
            ->where('nextOperations.0.kind', 'create_challan')
            ->where('nextOperations.1.kind', 'loading_report'));
});
