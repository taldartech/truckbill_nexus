<?php

/**
 * Legacy parity coverage for Broker Masters, Catalogues, Admin Summary Dashboard, & Selectors:
 * - legacy/truckbill_broker/tests/Feature/Master/PumpQuickAddTest.php (LEG-BRO-00203 .. LEG-BRO-00204)
 * - legacy/truckbill_broker/tests/Feature/Master/MasterFieldsTest.php (LEG-BRO-00205 .. LEG-BRO-00214)
 * - legacy/truckbill_broker/tests/Feature/Master/TruckTypeTest.php (LEG-BRO-00215 .. LEG-BRO-00220)
 * - legacy/truckbill_broker/tests/Feature/Master/TransporterMasterTest.php (LEG-BRO-00221 .. LEG-BRO-00226)
 * - legacy/truckbill_broker/tests/Feature/Master/MasterPanelSummaryDashboardTest.php (LEG-BRO-00227 .. LEG-BRO-00233)
 * - legacy/truckbill_broker/tests/Feature/Master/LocationQuickAddTest.php (LEG-BRO-00234 .. LEG-BRO-00235)
 * - legacy/truckbill_broker/tests/Feature/Api/Select2SearchTest.php (LEG-BRO-00260 .. LEG-BRO-00265)
 */

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\City;
use App\Models\CustomerWebSession;
use App\Models\OwnerCatalogueItem;
use App\Models\Party;
use App\Models\Role;
use App\Models\State;
use App\Models\User;
use App\Support\Audit\AuditEntry;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    tripGrant('customer.admin', PermissionCodes::PLATFORM_DELETE);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    TenantContextHolder::clear();
});

/**
 * @param  array<string, mixed>  $ctx
 */
function masterCatalogActAs(array $ctx, string|User $user = 'member'): User
{
    $actor = is_string($user) ? $ctx[$user] : $user;
    test()->withoutMiddleware(PreventRequestForgery::class);
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $actor->id)->delete();
    test()->actingAs($actor);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    return $actor;
}

/**
 * @return array{state: State, city: City}
 */
function masterCatalogGeo(): array
{
    $state = State::query()->firstOrCreate(
        ['code' => 'GJ'],
        [
            'id' => (string) Str::uuid(),
            'name' => 'Gujarat',
            'gst_code' => '24',
            'country_code' => 'IN',
            'is_active' => true,
        ],
    );

    $city = City::query()->firstOrCreate(
        ['state_id' => $state->id, 'name' => 'Ahmedabad'],
        [
            'id' => (string) Str::uuid(),
            'is_active' => true,
        ],
    );

    return ['state' => $state, 'city' => $city];
}

// ---------------------------------------------------------------------------
// PumpQuickAddTest (LEG-BRO-00203 .. LEG-BRO-00204)
// ---------------------------------------------------------------------------

test('[LEG-BRO-00203] pump quick add stores pump vendor party and returns json payload', function () {
    $ctx = brokerWorkspace();
    $geo = masterCatalogGeo();
    masterCatalogActAs($ctx, 'member');

    $this->postJson(route('branch.parties.store'), [
        'name' => 'Highway Pump',
        'contact_person' => 'Ravi',
        'contact_number' => '9876543210',
        'address' => 'Near toll',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
        'roles' => [['role' => PartyRoleType::PumpVendor->value, 'attributes' => []]],
    ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Highway Pump')
        ->assertJsonPath('data.contact_person', 'Ravi');

    $party = Party::query()->where('company_id', $ctx['company']->id)->where('name', 'Highway Pump')->with('roles')->firstOrFail();
    expect($party->contact_number)->toBe('9876543210')
        ->and($party->roles->pluck('role')->all())->toContain(PartyRoleType::PumpVendor->value);
});

test('[LEG-BRO-00204] pump quick add rejects invalid inputs with json 422 validation errors', function () {
    $ctx = brokerWorkspace();
    masterCatalogActAs($ctx, 'member');

    $this->postJson(route('branch.parties.store'), [
        'name' => 'Bad Contact Pump',
        'contact_person' => 'New',
        'contact_number' => '12345',
        'roles' => [['role' => PartyRoleType::PumpVendor->value, 'attributes' => []]],
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['contact_number']);
});

// ---------------------------------------------------------------------------
// MasterFieldsTest (LEG-BRO-00205 .. LEG-BRO-00214)
// ---------------------------------------------------------------------------

test('[LEG-BRO-00205] customer operator can quick create canonical state and city under India', function () {
    $ctx = brokerWorkspace();
    masterCatalogActAs($ctx, 'member');

    $stateResponse = $this->postJson(route('geography.states.store'), [
        'name' => 'Gujarat',
        'code' => 'GJ',
    ])->assertOk()->assertJsonPath('data.code', 'GJ');

    $stateId = $stateResponse->json('data.id');

    masterCatalogActAs($ctx, 'member');
    $this->postJson(route('geography.cities.store'), [
        'state_id' => $stateId,
        'name' => 'Rajkot QuickAdd',
    ])->assertCreated()->assertJsonPath('data.name', 'Rajkot QuickAdd');

    expect(State::query()->where('code', 'GJ')->where('country_code', 'IN')->exists())->toBeTrue()
        ->and(City::query()->where('state_id', $stateId)->where('name', 'Rajkot QuickAdd')->exists())->toBeTrue();
});

test('[LEG-BRO-00206] customer operator cannot edit or toggle platform states or cities', function () {
    $ctx = brokerWorkspace();
    $geo = masterCatalogGeo();

    masterCatalogActAs($ctx, 'member');
    $this->get(route('admin.states.index'))->assertForbidden();

    masterCatalogActAs($ctx, 'member');
    $this->post(route('admin.states.store'), ['name' => 'TestState', 'code' => 'TS', 'gst_code' => '99'])->assertForbidden();

    masterCatalogActAs($ctx, 'member');
    $this->post(route('admin.states.toggle', [$geo['state']]))->assertForbidden();

    masterCatalogActAs($ctx, 'member');
    $this->get(route('admin.cities.index'))->assertForbidden();

    masterCatalogActAs($ctx, 'member');
    $this->post(route('admin.cities.store'), ['name' => 'TestCity', 'state_id' => $geo['state']->id])->assertForbidden();

    masterCatalogActAs($ctx, 'member');
    $this->post(route('admin.cities.toggle', [$geo['city']]))->assertForbidden();
});

test('[LEG-BRO-00207] internal super admin can create and toggle platform states and cities', function () {
    $sa = User::factory()->superAdmin()->create();
    $this->withoutMiddleware(PreventRequestForgery::class);
    $this->actingAs($sa);

    $this->from(route('admin.states.index'))
        ->post(route('admin.states.store'), [
            'name' => 'Custom Platform State',
            'code' => 'CP',
            'gst_code' => '96',
        ])->assertRedirect(route('admin.states.index'));

    $state = State::query()->where('code', 'CP')->firstOrFail();

    $this->from(route('admin.cities.index'))
        ->post(route('admin.cities.store'), [
            'name' => 'Custom Platform City',
            'state_id' => $state->id,
        ])->assertRedirect(route('admin.cities.index'));

    $city = City::query()->where('state_id', $state->id)->where('name', 'Custom Platform City')->firstOrFail();

    $this->post(route('admin.cities.toggle', [$city]), [
        'remark' => 'Deactivate custom platform city for test',
    ])->assertRedirect();
    expect($city->fresh()->is_active)->toBeFalse();

    $this->post(route('admin.states.toggle', [$state]), [
        'remark' => 'Deactivate custom platform state for test',
    ])->assertRedirect();
    expect($state->fresh()->is_active)->toBeFalse();
});

test('[LEG-BRO-00208] customer owner can quick create canonical geography but cannot administer platform locations', function () {
    $ctx = brokerWorkspace();
    masterCatalogActAs($ctx, 'owner');

    $stateRes = $this->postJson(route('geography.states.store'), [
        'name' => 'Maharashtra',
        'code' => 'MH',
    ])->assertOk();

    masterCatalogActAs($ctx, 'owner');
    $this->postJson(route('geography.cities.store'), [
        'name' => 'Nashik QuickAdd',
        'state_id' => $stateRes->json('data.id'),
    ])->assertCreated();

    masterCatalogActAs($ctx, 'owner');
    $this->get(route('admin.states.index'))->assertForbidden();

    masterCatalogActAs($ctx, 'owner');
    $this->post(route('admin.states.toggle', [$stateRes->json('data.id')]))->assertForbidden();

    masterCatalogActAs($ctx, 'owner');
    $this->get(route('admin.cities.index'))->assertForbidden();
});

test('[LEG-BRO-00209] platform states default to India and render admin states inertia view', function () {
    $sa = User::factory()->superAdmin()->create();
    masterCatalogGeo();
    $this->withoutMiddleware(PreventRequestForgery::class);
    $this->actingAs($sa);

    $this->get(route('admin.states.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/states')
            ->where('states.0.country_code', 'IN'));
});

test('[LEG-BRO-00210] platform cities render under state master in admin cities inertia view', function () {
    $sa = User::factory()->superAdmin()->create();
    masterCatalogGeo();
    $this->withoutMiddleware(PreventRequestForgery::class);
    $this->actingAs($sa);

    $this->get(route('admin.cities.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/cities')
            ->has('states'));
});

test('[LEG-BRO-00211] customer geography is locked to canonical indian catalogue without country crud', function () {
    $ctx = brokerWorkspace();
    masterCatalogActAs($ctx, 'member');

    $this->postJson(route('geography.states.store'), [
        'name' => 'Imaginary Country State',
        'code' => 'ZZ',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);
});

test('[LEG-BRO-00212] viewer role can view masters but cannot mutate them', function () {
    $ctx = brokerWorkspace();

    masterCatalogActAs($ctx, 'viewer');
    $this->get(route('branch.parties.index'))->assertOk();

    masterCatalogActAs($ctx, 'viewer');
    $this->get(route('branch.goods-types.index'))->assertOk();

    masterCatalogActAs($ctx, 'viewer');
    $this->getJson(route('geography.states'))->assertOk();

    masterCatalogActAs($ctx, 'viewer');
    $this->post(route('branch.parties.store'), [
        'name' => 'Blocked Party',
        'roles' => [['role' => PartyRoleType::Customer->value]],
    ])->assertForbidden();

    masterCatalogActAs($ctx, 'viewer');
    $this->post(route('branch.goods-types.store'), [
        'name' => 'Blocked Goods',
    ])->assertForbidden();

    masterCatalogActAs($ctx, 'viewer');
    $this->post(route('admin.states.store'), [
        'name' => 'Blocked State',
        'code' => 'BS',
        'gst_code' => '95',
    ])->assertForbidden();
});

test('[LEG-BRO-00213] pump vendor party crud succeeds for authorized operator', function () {
    $ctx = brokerWorkspace();
    $geo = masterCatalogGeo();

    masterCatalogActAs($ctx, 'member');
    $this->post(route('branch.parties.store'), [
        'name' => 'HP Pump',
        'contact_person' => 'John',
        'contact_number' => '9999999999',
        'address' => 'Test pump',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
        'roles' => [['role' => PartyRoleType::PumpVendor->value, 'attributes' => []]],
    ])->assertRedirect();

    $pump = Party::query()->where('company_id', $ctx['company']->id)->where('name', 'HP Pump')->firstOrFail();

    masterCatalogActAs($ctx, 'member');
    $this->patch(route('branch.parties.update', [$pump]), [
        'name' => 'HP Pump Updated',
        'remark' => 'Updated name',
    ])->assertRedirect(route('branch.parties.show', [$pump], false));

    expect($pump->fresh()->name)->toBe('HP Pump Updated');

    masterCatalogActAs($ctx, 'member');
    $this->delete(route('branch.parties.destroy', [$pump]), [
        'remark' => 'Closed pump',
    ])->assertRedirect(route('branch.parties.index', false));

    expect(Party::query()->whereKey($pump->id)->exists())->toBeFalse();
});

test('[LEG-BRO-00214] goods type master crud succeeds for company owner', function () {
    $ctx = brokerWorkspace();

    masterCatalogActAs($ctx, 'owner');
    $this->post(route('branch.goods-types.store'), [
        'name' => 'Steel Rods',
    ])->assertRedirect(route('branch.goods-types.index', false));

    $item = OwnerCatalogueItem::query()
        ->where('owner_user_id', $ctx['company']->owner_user_id)
        ->where('catalogue_type', OwnerCatalogueType::GoodsType->value)
        ->where('name', 'Steel Rods')
        ->firstOrFail();

    masterCatalogActAs($ctx, 'owner');
    $this->patch(route('branch.catalogues.update', [$item]), [
        'name' => 'Steel Rods Heavy',
        'remark' => 'Renamed goods type',
    ])->assertRedirect();

    expect($item->fresh()->name)->toBe('Steel Rods Heavy');
});

// ---------------------------------------------------------------------------
// TruckTypeTest (LEG-BRO-00215 .. LEG-BRO-00220)
// ---------------------------------------------------------------------------

test('[LEG-BRO-00215] authorized user can view truck types on ownfleet enabled company and broker only is forbidden', function () {
    $brokerOnly = brokerWorkspace();
    masterCatalogActAs($brokerOnly, 'owner');
    $this->get(route('branch.truck-types.index'))->assertForbidden();

    $combined = tripWorkspace([SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value]);
    masterCatalogActAs($combined, 'owner');
    $this->get(route('branch.truck-types.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/masters/catalogue-type/index')
            ->where('catalogue.type', OwnerCatalogueType::TruckType->value));
});

test('[LEG-BRO-00216] owner can create and store truck type', function () {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value]);
    masterCatalogActAs($ctx, 'owner');

    $this->post(route('branch.truck-types.store'), [
        'name' => 'Flatbed',
    ])->assertRedirect(route('branch.truck-types.index', false));

    expect(OwnerCatalogueItem::query()
        ->where('owner_user_id', $ctx['company']->owner_user_id)
        ->where('catalogue_type', OwnerCatalogueType::TruckType->value)
        ->where('name', 'Flatbed')
        ->exists())->toBeTrue();
});

test('[LEG-BRO-00217] owner can edit and update truck type with remark', function () {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value]);
    masterCatalogActAs($ctx, 'owner');

    $this->post(route('branch.truck-types.store'), ['name' => 'Flatbed'])->assertRedirect();
    $item = OwnerCatalogueItem::query()
        ->where('owner_user_id', $ctx['company']->owner_user_id)
        ->where('name', 'Flatbed')
        ->firstOrFail();

    masterCatalogActAs($ctx, 'owner');
    $this->patch(route('branch.catalogues.update', [$item]), [
        'name' => 'Flatbed XL',
        'remark' => 'Updated body size',
    ])->assertRedirect();

    expect($item->fresh()->name)->toBe('Flatbed XL');
});

test('[LEG-BRO-00218] owner can soft delete truck type with remark', function () {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value]);
    masterCatalogActAs($ctx, 'owner');

    $this->post(route('branch.truck-types.store'), ['name' => 'Flatbed Delete'])->assertRedirect();
    $item = OwnerCatalogueItem::query()
        ->where('owner_user_id', $ctx['company']->owner_user_id)
        ->where('name', 'Flatbed Delete')
        ->firstOrFail();

    masterCatalogActAs($ctx, 'owner');
    $this->delete(route('branch.catalogues.destroy', [$item]), [
        'remark' => 'No longer used',
    ])->assertRedirect();

    expect(OwnerCatalogueItem::query()->whereKey($item->id)->exists())->toBeFalse()
        ->and(OwnerCatalogueItem::withTrashed()->whereKey($item->id)->exists())->toBeTrue()
        ->and(AuditEntry::query()->where('subject_type', OwnerCatalogueItem::class)->where('subject_id', $item->id)->where('remark', 'No longer used')->exists())->toBeTrue();
});

test('[LEG-BRO-00219] truck type store rejects duplicate name within owner scope', function () {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value]);
    masterCatalogActAs($ctx, 'owner');

    $this->post(route('branch.truck-types.store'), ['name' => 'Flatbed Dup'])->assertRedirect();

    masterCatalogActAs($ctx, 'owner');
    $this->from(route('branch.truck-types.index'))
        ->post(route('branch.truck-types.store'), ['name' => 'Flatbed Dup'])
        ->assertSessionHasErrors('name');

    expect(OwnerCatalogueItem::query()
        ->where('owner_user_id', $ctx['company']->owner_user_id)
        ->where('name', 'Flatbed Dup')
        ->count())->toBe(1);
});

test('[LEG-BRO-00220] branch viewer can view truck types but cannot mutate them', function () {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value]);
    masterCatalogActAs($ctx, 'owner');
    $this->post(route('branch.truck-types.store'), ['name' => 'Flatbed View Only'])->assertRedirect();
    $item = OwnerCatalogueItem::query()->where('owner_user_id', $ctx['company']->owner_user_id)->where('name', 'Flatbed View Only')->firstOrFail();

    masterCatalogActAs($ctx, 'viewer');
    $this->get(route('branch.truck-types.index'))->assertOk();

    masterCatalogActAs($ctx, 'viewer');
    $this->post(route('branch.truck-types.store'), ['name' => 'Tanker'])->assertForbidden();

    masterCatalogActAs($ctx, 'viewer');
    $this->patch(route('branch.catalogues.update', [$item]), ['name' => 'Tanker XL', 'remark' => 'Deny'])->assertForbidden();

    masterCatalogActAs($ctx, 'viewer');
    $this->delete(route('branch.catalogues.destroy', [$item]), ['remark' => 'Deny'])->assertForbidden();
});

// ---------------------------------------------------------------------------
// TransporterMasterTest adapted to Unified Party (LEG-BRO-00221 .. LEG-BRO-00226)
// ---------------------------------------------------------------------------

test('[LEG-BRO-00221] [NX-01] authorized operator manages company scoped transporter party lifecycle', function () {
    $ctx = brokerWorkspace();
    $geo = masterCatalogGeo();

    masterCatalogActAs($ctx, 'member');
    $this->get(route('branch.parties.index'))->assertOk();

    masterCatalogActAs($ctx, 'member');
    $this->post(route('branch.parties.store'), [
        'name' => 'Alpha Logistics',
        'email' => 'alpha@example.com',
        'pan' => 'AABCF1234E',
        'address' => 'Main Road',
        'contact_number' => '9876543210',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
        'roles' => [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => ['pan_status' => 'active', 'declaration' => '0'],
        ]],
    ])->assertRedirect();

    $party = Party::query()->where('company_id', $ctx['company']->id)->where('name', 'Alpha Logistics')->firstOrFail();

    masterCatalogActAs($ctx, 'member');
    $this->patch(route('branch.parties.update', [$party]), [
        'name' => 'Alpha Logistics Pvt Ltd',
        'email' => 'alpha.updated@example.com',
        'address' => 'Updated Address',
        'remark' => 'PAN deactivated',
        'roles' => [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => ['pan_status' => 'inactive', 'declaration' => '0'],
        ]],
    ])->assertRedirect(route('branch.parties.show', [$party], false));

    $party->refresh();
    $party->load('roles');
    $role = $party->roles->firstWhere('role', PartyRoleType::Transporter->value);

    expect($party->name)->toBe('Alpha Logistics Pvt Ltd')
        ->and($party->email)->toBe('alpha.updated@example.com')
        ->and($role?->role_attributes['pan_status'] ?? null)->toBe('inactive');
});

test('[LEG-BRO-00222] [NX-01] unified transporter party stores without email keeping email null', function () {
    $ctx = brokerWorkspace();
    $geo = masterCatalogGeo();
    masterCatalogActAs($ctx, 'member');

    $this->post(route('branch.parties.store'), [
        'name' => 'No Email Transport',
        'pan' => 'AABCF1234E',
        'contact_number' => '9876543210',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
        'roles' => [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => ['pan_status' => 'active', 'declaration' => '0'],
        ]],
    ])->assertRedirect();

    $party = Party::query()->where('company_id', $ctx['company']->id)->where('name', 'No Email Transport')->firstOrFail();
    expect($party->email)->toBeNull();
});

test('[LEG-BRO-00223] unauthorized viewer cannot mutate or edit transporter party', function () {
    $ctx = brokerWorkspace();
    $geo = masterCatalogGeo();
    $party = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Protected Transporter',
        'pan' => 'AABCF1234E',
        'contact_number' => '9876543210',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
    ], [['role' => PartyRoleType::Transporter->value, 'attributes' => ['pan_status' => 'active', 'declaration' => false]]], 'Init');

    masterCatalogActAs($ctx, 'viewer');
    $this->get(route('branch.parties.edit', [$party]))->assertForbidden();

    masterCatalogActAs($ctx, 'viewer');
    $this->patch(route('branch.parties.update', [$party]), ['name' => 'Hacked', 'remark' => 'Deny'])->assertForbidden();

    masterCatalogActAs($ctx, 'viewer');
    $this->delete(route('branch.parties.destroy', [$party]), ['remark' => 'Deny'])->assertForbidden();
});

test('[LEG-BRO-00224] dependency guard blocks removing transporter role when linked to active lorry hire', function () {
    $ctx = brokerWorkspace();
    $lr = brokerCreateBrokerLr($ctx);
    $hire = app(LorryHireService::class)->createFromLorryReceipt($lr, $ctx['member'], [
        'goods_lines' => brokerGoodsPayloadFromLr($lr, [['rate' => 5000]]),
    ]);
    $transporter = Party::query()->findOrFail($hire->transporter_party_id);

    masterCatalogActAs($ctx, 'member');

    $this->from(route('branch.parties.edit', [$transporter]))
        ->patch(route('branch.parties.update', [$transporter]), [
            'remark' => 'Attempt remove transporter role',
            'roles' => [['role' => PartyRoleType::Customer->value, 'attributes' => []]],
        ])
        ->assertSessionHasErrors('roles');

    expect($transporter->roles()->where('role', PartyRoleType::Transporter->value)->whereNull('deactivated_at')->exists())->toBeTrue();
});

test('[LEG-BRO-00225] unlinked transporter party can be soft deleted with remark', function () {
    $ctx = brokerWorkspace();
    $geo = masterCatalogGeo();
    $party = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Unlinked Transporter',
        'pan' => 'AABCF1234E',
        'contact_number' => '9876543219',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
    ], [['role' => PartyRoleType::Transporter->value, 'attributes' => ['pan_status' => 'active', 'declaration' => false]]], 'Init');

    masterCatalogActAs($ctx, 'member');

    $this->delete(route('branch.parties.destroy', [$party]), [
        'remark' => 'Unused party',
    ])->assertRedirect(route('branch.parties.index', false));

    expect(Party::query()->whereKey($party->id)->exists())->toBeFalse()
        ->and(Party::withTrashed()->whereKey($party->id)->exists())->toBeTrue();
});

test('[LEG-BRO-00226] party detail page displays active roles and profile sections', function () {
    $ctx = brokerWorkspace();
    $geo = masterCatalogGeo();
    $party = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Detail Transporter Co',
        'pan' => 'ABCPD1234Q',
        'contact_number' => '9876543222',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
    ], [['role' => PartyRoleType::Transporter->value, 'attributes' => ['pan_status' => 'active', 'declaration' => false]]], 'Init');

    masterCatalogActAs($ctx, 'member');

    $this->get(route('branch.parties.show', [$party]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/masters/parties/show')
            ->where('party.name', 'Detail Transporter Co')
            ->where('party.roles.0', PartyRoleType::Transporter->label())
            ->has('party.sections'));
});

// ---------------------------------------------------------------------------
// MasterPanelSummaryDashboardTest (LEG-BRO-00227 .. LEG-BRO-00233)
// ---------------------------------------------------------------------------

test('[LEG-BRO-00227] internal super admin can access summary dashboard', function () {
    $sa = User::factory()->superAdmin()->create();
    $this->actingAs($sa);

    $this->get(route('admin.summary-dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('admin/summary-dashboard'));
});

test('[LEG-BRO-00228] internal user without onboarding permission cannot access summary dashboard', function () {
    $sa = User::factory()->superAdmin()->create();
    $supportRole = Role::query()->where('slug', 'internal.support_executive')->where('domain', PermissionDomain::Internal->value)->firstOrFail();
    $salesUser = app(RoleAssignmentService::class)->createInternalUser($sa, [
        'name' => 'Support Restricted',
        'email' => 'support-summary-denied@example.com',
        'password' => 'password',
    ], $supportRole);

    $this->actingAs($salesUser);

    $this->get(route('admin.summary-dashboard'))->assertForbidden();
});

test('[LEG-BRO-00229] customer admin and owner cannot access internal summary dashboard', function () {
    $ctx = brokerWorkspace();

    masterCatalogActAs($ctx, 'member');
    $this->get(route('admin.summary-dashboard'))->assertForbidden();

    masterCatalogActAs($ctx, 'owner');
    $this->get(route('admin.summary-dashboard'))->assertForbidden();
});

test('[LEG-BRO-00230] guest is redirected from summary dashboard to login', function () {
    $this->get(route('admin.summary-dashboard'))->assertRedirect(route('login'));
});

test('[LEG-BRO-00231] summary dashboard defaults date range to current month', function () {
    $sa = User::factory()->superAdmin()->create();
    $this->actingAs($sa);

    $this->get(route('admin.summary-dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.from_date', Carbon::now()->startOfMonth()->toDateString())
            ->where('filters.to_date', Carbon::now()->endOfMonth()->toDateString()));
});

test('[LEG-BRO-00232] owner filter scopes summary dashboard to owned companies', function () {
    $sa = User::factory()->superAdmin()->create();
    $ctxA = brokerWorkspace();
    $ctxB = brokerWorkspace();
    $ctxA['company']->forceFill(['name' => 'Alpha Logistics Summary'])->save();
    $ctxB['company']->forceFill(['name' => 'Beta Transport Summary'])->save();

    $lrA = brokerCreateBrokerLr($ctxA);
    app(LorryHireService::class)->createFromLorryReceipt($lrA, $ctxA['member'], [
        'goods_lines' => brokerGoodsPayloadFromLr($lrA, [['rate' => 4000]]),
    ]);

    $this->actingAs($sa);

    $this->get(route('admin.summary-dashboard', [
        'owner_user_id' => $ctxA['owner']->id,
        'from_date' => Carbon::now()->startOfMonth()->toDateString(),
        'to_date' => Carbon::now()->endOfMonth()->toDateString(),
    ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('companyBreakdown', 1)
            ->where('companyBreakdown.0.name', 'Alpha Logistics Summary')
            ->where('companyBreakdown.0.lrs_count', 1)
            ->where('companyBreakdown.0.hires_count', 1)
            ->where('kpis.total_lrs', 1)
            ->where('kpis.total_hires', 1));
});

test('[LEG-BRO-00233] company filter intersects with owner selection on summary dashboard', function () {
    $sa = User::factory()->superAdmin()->create();
    $ctxA = brokerWorkspace();
    $ctxA['company']->forceFill(['name' => 'One Co Summary'])->save();

    $secondCompany = app(CompanyWorkspaceService::class)->createCompany($ctxA['owner'], 'Two Co Summary');
    $secondBranch = $secondCompany->branches()->firstOrFail();
    tripActivatePaidModules($ctxA['owner'], $secondCompany, [SubscriptionModule::Broker->value]);
    $ctxASecond = array_merge($ctxA, [
        'company' => $secondCompany,
        'branch' => $secondBranch,
    ]);

    brokerCreateBrokerLr($ctxA);
    brokerCreateBrokerLr($ctxASecond);

    $this->actingAs($sa);

    $this->get(route('admin.summary-dashboard', [
        'owner_user_id' => $ctxA['owner']->id,
        'customer_company' => $ctxA['company']->id,
        'from_date' => Carbon::now()->startOfMonth()->toDateString(),
        'to_date' => Carbon::now()->endOfMonth()->toDateString(),
    ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.customer_company', $ctxA['company']->id)
            ->has('companyBreakdown', 1)
            ->where('companyBreakdown.0.name', 'One Co Summary')
            ->where('kpis.total_lrs', 1));
});

// ---------------------------------------------------------------------------
// LocationQuickAddTest (LEG-BRO-00234 .. LEG-BRO-00235)
// ---------------------------------------------------------------------------

test('[LEG-BRO-00234] ajax store creates state for quick add', function () {
    $ctx = brokerWorkspace();
    masterCatalogActAs($ctx, 'member');

    $this->postJson(route('geography.states.store'), [
        'name' => 'Gujarat',
        'code' => 'GJ',
    ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Gujarat')
        ->assertJsonPath('data.code', 'GJ');

    expect(State::query()->where('name', 'Gujarat')->where('code', 'GJ')->exists())->toBeTrue();
});

test('[LEG-BRO-00235] ajax store creates city for quick add', function () {
    $ctx = brokerWorkspace();
    $geo = masterCatalogGeo();
    masterCatalogActAs($ctx, 'member');

    $this->postJson(route('geography.cities.store'), [
        'name' => 'Surat QuickAdd',
        'state_id' => $geo['state']->id,
    ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Surat QuickAdd')
        ->assertJsonPath('data.state_id', $geo['state']->id);

    expect(City::query()->where('name', 'Surat QuickAdd')->where('state_id', $geo['state']->id)->exists())->toBeTrue();
});

// ---------------------------------------------------------------------------
// Select2SearchTest (LEG-BRO-00260 .. LEG-BRO-00265)
// ---------------------------------------------------------------------------

test('[LEG-BRO-00260] drivers search returns company scoped options', function () {
    $ctxA = brokerWorkspace();
    $ctxB = brokerWorkspace();
    $geo = masterCatalogGeo();

    app(PartyService::class)->create($ctxA['owner'], $ctxA['company'], null, [
        'name' => 'Alpha Driver',
        'contact_number' => '9000000001',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
    ], [['role' => PartyRoleType::Driver->value, 'attributes' => ['driver_type' => 'temporary']]], 'Init');

    app(PartyService::class)->create($ctxB['owner'], $ctxB['company'], null, [
        'name' => 'Alpha Other',
        'contact_number' => '9000000002',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
    ], [['role' => PartyRoleType::Driver->value, 'attributes' => ['driver_type' => 'temporary']]], 'Init');

    masterCatalogActAs($ctxA, 'member');

    $res = $this->getJson(route('branch.parties.options', ['role' => PartyRoleType::Driver->value, 'q' => 'Alpha', 'limit' => 20]))
        ->assertOk()
        ->assertJsonStructure(['data' => [['id', 'name', 'short_name']], 'meta' => ['count', 'limit', 'q']]);

    $names = collect($res->json('data'))->pluck('name')->all();
    expect($names)->toContain('Alpha Driver')
        ->not->toContain('Alpha Other');
});

test('[LEG-BRO-00261] transporters options search returns company scoped options', function () {
    $ctxA = brokerWorkspace();
    $ctxB = brokerWorkspace();
    $geo = masterCatalogGeo();

    app(PartyService::class)->create($ctxA['owner'], $ctxA['company'], null, [
        'name' => 'Owner Alpha',
        'short_name' => 'OWNR',
        'pan' => 'AABCF1234E',
        'contact_number' => '9888888888',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
    ], [['role' => PartyRoleType::Transporter->value, 'attributes' => ['pan_status' => 'active', 'declaration' => false]]], 'Init');

    app(PartyService::class)->create($ctxB['owner'], $ctxB['company'], null, [
        'name' => 'Owner Other',
        'pan' => 'PQRSX1234Z',
        'contact_number' => '9777777777',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
    ], [['role' => PartyRoleType::Transporter->value, 'attributes' => ['pan_status' => 'active', 'declaration' => false]]], 'Init');

    masterCatalogActAs($ctxA, 'member');

    $res = $this->getJson(route('branch.parties.options', ['role' => PartyRoleType::Transporter->value, 'q' => 'Owner', 'limit' => 20]))
        ->assertOk();

    $names = collect($res->json('data'))->pluck('name')->all();
    expect($names)->toContain('Owner Alpha')
        ->not->toContain('Owner Other');
});

test('[LEG-BRO-00262] transporter options include short name for display', function () {
    $ctx = brokerWorkspace();
    $geo = masterCatalogGeo();

    app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Agency Alpha',
        'short_name' => 'AGCY',
        'pan' => 'AABCF5678G',
        'contact_number' => '9666666666',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
    ], [['role' => PartyRoleType::Transporter->value, 'attributes' => ['pan_status' => 'active', 'declaration' => false]]], 'Init');

    masterCatalogActAs($ctx, 'member');

    $res = $this->getJson(route('branch.parties.options', ['role' => PartyRoleType::Transporter->value, 'q' => 'Agency', 'limit' => 20]))
        ->assertOk();

    $match = collect($res->json('data'))->firstWhere('name', 'Agency Alpha');
    expect($match)->not->toBeNull()
        ->and($match['short_name'])->toBe('AGCY');
});

test('[LEG-BRO-00263] transporter search returns all active transporters company scoped', function () {
    $ctxA = brokerWorkspace();
    $ctxB = brokerWorkspace();
    $geo = masterCatalogGeo();

    app(PartyService::class)->create($ctxA['owner'], $ctxA['company'], null, [
        'name' => 'VoucherSearch Alpha Co',
        'pan' => 'AABCF1111A',
        'contact_number' => '9111111111',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
    ], [['role' => PartyRoleType::Transporter->value, 'attributes' => ['pan_status' => 'active', 'declaration' => false]]], 'Init');

    app(PartyService::class)->create($ctxA['owner'], $ctxA['company'], null, [
        'name' => 'VoucherSearch Beta Co',
        'pan' => 'AABCF2222B',
        'contact_number' => '9222222222',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
    ], [['role' => PartyRoleType::Transporter->value, 'attributes' => ['pan_status' => 'active', 'declaration' => false]]], 'Init');

    app(PartyService::class)->create($ctxB['owner'], $ctxB['company'], null, [
        'name' => 'VoucherSearch Other Co',
        'pan' => 'AABCF3333C',
        'contact_number' => '9333333333',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
    ], [['role' => PartyRoleType::Transporter->value, 'attributes' => ['pan_status' => 'active', 'declaration' => false]]], 'Init');

    masterCatalogActAs($ctxA, 'member');

    $res = $this->getJson(route('branch.parties.options', ['role' => PartyRoleType::Transporter->value, 'q' => 'VoucherSearch', 'limit' => 20]))
        ->assertOk();

    $names = collect($res->json('data'))->pluck('name')->all();
    expect($names)->toContain('VoucherSearch Alpha Co', 'VoucherSearch Beta Co')
        ->not->toContain('VoucherSearch Other Co');
});

test('[LEG-BRO-00264] cities search filters by state and query name', function () {
    $ctx = brokerWorkspace();
    $geo = masterCatalogGeo();

    City::query()->create(['id' => (string) Str::uuid(), 'state_id' => $geo['state']->id, 'name' => 'VoucherFilterCity Alpha', 'is_active' => true]);
    City::query()->create(['id' => (string) Str::uuid(), 'state_id' => $geo['state']->id, 'name' => 'VoucherFilterCity Beta', 'is_active' => true]);

    masterCatalogActAs($ctx, 'member');

    $res = $this->getJson(route('geography.cities', ['state_id' => $geo['state']->id, 'q' => 'VoucherFilterCity']))
        ->assertOk()
        ->assertJsonStructure(['data' => [['id', 'name', 'state_id']]]);

    $names = collect($res->json('data'))->pluck('name')->all();
    expect($names)->toContain('VoucherFilterCity Alpha', 'VoucherFilterCity Beta');
});

test('[LEG-BRO-00265] consignees search matches name address and city without cross company leaks', function () {
    $ctxA = brokerWorkspace();
    $ctxB = brokerWorkspace();

    $state = State::query()->firstOrCreate(
        ['code' => 'UK'],
        ['id' => (string) Str::uuid(), 'name' => 'Uttarakhand', 'gst_code' => '05', 'country_code' => 'IN', 'is_active' => true],
    );
    $city = City::query()->firstOrCreate(
        ['state_id' => $state->id, 'name' => 'UniqueVikasNagar'],
        ['id' => (string) Str::uuid(), 'is_active' => true],
    );

    app(PartyService::class)->create($ctxA['owner'], $ctxA['company'], null, [
        'name' => 'Vikas Trading Co',
        'address' => 'Plot 1',
        'state_id' => $state->id,
        'city_id' => $city->id,
        'contact_number' => '9000000001',
    ], [['role' => PartyRoleType::Customer->value]], 'Init');

    app(PartyService::class)->create($ctxA['owner'], $ctxA['company'], null, [
        'name' => 'Plain Name Ltd',
        'address' => 'Near UniqueVikasNagar warehouse',
        'state' => 'Uttarakhand',
        'city' => 'Dehradun',
        'contact_number' => '9000000002',
    ], [['role' => PartyRoleType::Customer->value]], 'Init');

    app(PartyService::class)->create($ctxB['owner'], $ctxB['company'], null, [
        'name' => 'Vikas Other Co',
        'address' => 'Elsewhere',
        'state' => 'Uttarakhand',
        'city' => 'Haridwar',
        'contact_number' => '9000000003',
    ], [['role' => PartyRoleType::Customer->value]], 'Init');

    masterCatalogActAs($ctxA, 'member');

    $res = $this->getJson(route('branch.parties.options', ['role' => PartyRoleType::Customer->value, 'q' => 'Vikas', 'limit' => 20]))
        ->assertOk();

    $names = collect($res->json('data'))->pluck('name')->all();
    expect($names)->toContain('Vikas Trading Co', 'Plain Name Ltd')
        ->not->toContain('Vikas Other Co');
});
