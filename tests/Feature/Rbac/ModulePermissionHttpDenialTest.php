<?php

/**
 * Module permission HTTP denials must not mutate durable state.
 */

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\CustomerWebSession;
use App\Models\Enquiry;
use App\Models\LorryReceipt;
use App\Models\Role;
use App\Models\Trip;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

function moduleHttpAs(User $user, array $ctx): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

function assignViewerOnly(array $ctx): User
{
    return $ctx['viewer'];
}

test('viewer without trip.create cannot create ownfleet bilty and trip atomically', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx, 'AADCP1234Z');
    $beforeLrs = LorryReceipt::query()->count();
    $beforeTrips = Trip::query()->count();

    moduleHttpAs(assignViewerOnly($ctx), $ctx);

    $response = test()->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'number_mode' => 'auto',
        'lr_date' => now()->toDateString(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $customer->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Denied viewer cargo',
            'package_count' => 1,
            'actual_weight' => 1000,
            'charged_weight' => 1000,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 500,
            'goods_value' => 500,
        ]],
    ]);

    expect(in_array($response->status(), [403, 302], true))->toBeTrue()
        ->and(LorryReceipt::query()->count())->toBe($beforeLrs)
        ->and(Trip::query()->count())->toBe($beforeTrips);
});

test('viewer without enquiry.create cannot store enquiry', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    // Ensure Broker module for enquiries if required — workspace may be OwnFleet-only.
    tripActivatePaidModules($ctx['owner'], $ctx['company'], [
        SubscriptionModule::OwnFleet->value,
        SubscriptionModule::Broker->value,
    ]);

    $before = Enquiry::query()->count();
    moduleHttpAs($ctx['viewer'], $ctx);

    $response = test()->post(route('branch.enquiries.store'), [
        'source' => 'phone',
        'pickup_location' => 'Pune',
        'delivery_location' => 'Mumbai',
        'vehicle_quantity' => 1,
    ]);

    expect(in_array($response->status(), [403, 302, 422], true))->toBeTrue()
        ->and(Enquiry::query()->count())->toBe($before);
});

test('operator without lr.view is forbidden on LR index', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);
    $operator = User::factory()->customer()->create(['password' => Hash::make('op-secret')]);
    $membership = $workspace->addMembership($ctx['company'], $operator, 'Join op');
    $assignment = $workspace->assignBranch($membership, $ctx['branch'], 'HO');
    $rbac->assignCustomerBranchRole(
        $ctx['owner'],
        $membership,
        $ctx['branch'],
        $assignment,
        Role::query()
            ->where('slug', 'customer.operator')
            ->where('domain', PermissionDomain::Customer->value)
            ->firstOrFail(),
        'Operator without lr.view',
    );

    rbacRevokeRolePermission('customer.operator', PermissionCodes::LR_VIEW);

    expect(
        app(PermissionAuthorizer::class)->allowsCustomer(
            $operator,
            PermissionCodes::LR_VIEW,
            $ctx['company'],
            $ctx['branch'],
        ),
    )->toBeFalse();

    moduleHttpAs($operator, $ctx);

    $response = test()->get(route('branch.lorry-receipts.index'));
    expect(in_array($response->status(), [403, 302], true))->toBeTrue();
});
