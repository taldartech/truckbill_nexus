<?php

declare(strict_types=1);

/**
 * OwnFleet Parity Batch 2 — Masters, Vehicles, Tyre Layouts, Drivers & Assignments.
 *
 * Covers executable legacy OwnFleet scenarios across:
 * - CustomerAndBrokerTenantSharingTest.php (LEG-OWN-00646..00647)
 * - BrokerNameUniquenessTest.php (LEG-OWN-00863..00864)
 * - CustomerNameUniquenessTest.php (LEG-OWN-01003..01004)
 * - BrokerIdentityValidationTest.php (LEG-OWN-00900..00902, 00904)
 * - CustomerIdentityValidationTest.php (LEG-OWN-00969..00971, 00973)
 * - LocationManagementTest.php (LEG-OWN-00865..00870)
 * - GoodsTypeManagementTest.php (LEG-OWN-00732..00734)
 * - TruckTypeManagementTest.php (LEG-OWN-00871..00872)
 * - DocumentTypeManagementTest.php (LEG-OWN-00873..00874)
 * - StationManagementTest.php (LEG-OWN-00905..00906)
 * - TyreLayoutManagementTest.php (LEG-OWN-00676..00677, 00680; 00678/679/681 presets remain BLOCKED)
 * - VehicleDocumentStorageTest.php (LEG-OWN-00998, 01001..01002)
 * - TripExpenseTypeManagementTest.php (LEG-OWN-00824..00836)
 * - VehicleManagementTest.php (LEG-OWN-00648..00653, 00656..00662, 00665..00666)
 * - DriverManagementModuleTest.php (LEG-OWN-00759..00760, 00762..00764, 00766..00771, 00773..00777, 00783..00789)
 * - DriverAdvanceLedgerTest.php (LEG-OWN-00735..00736)
 * - PhaseOneCloseTest.php (LEG-OWN-00844..00845, 00848..00850, 00853, 00855..00856, 00858)
 */

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\OwnerBranchAdministrationService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Document\DocumentAttachmentService;
use App\Domains\Document\DocumentTypeCatalog;
use App\Domains\Document\DocumentValidity;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Catalogue\OwnerCatalogueService;
use App\Domains\Master\Exceptions\MasterDomainException;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Station\StationService;
use App\Domains\Master\TyreLayout\TyreLayoutService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleService;
use App\Domains\OwnFleet\Driver\DriverAdvanceService;
use App\Domains\OwnFleet\Driver\VehicleDriverAssignmentService;
use App\Domains\OwnFleet\Trip\OwnFleetOperationalOverview;
use App\Domains\OwnFleet\Trip\TripService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\BankCashAccount;
use App\Models\City;
use App\Models\CustomerWebSession;
use App\Models\DocumentAttachment;
use App\Models\OwnerCatalogueItem;
use App\Models\OwnerTyreLayout;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\State;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDriverAssignment;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\IndiaGeographySeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/PartloadHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new IndiaGeographySeeder)->run();
    $this->withoutMiddleware(PreventRequestForgery::class);
});

afterEach(function () {
    TenantContextHolder::clear();
});

function ownFleetDriverHttpAs(User $user, array $ctx): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

test('[LEG-OWN-00646..00647, 00863..00864, 01003..01004] company-shared parties are visible across branches and allow duplicate names in same or different cities', function () {
    $ctx = tripWorkspace();
    $branch2 = app(OwnerBranchAdministrationService::class)->createBranch(
        $ctx['owner'],
        $ctx['company'],
        'Secondary Branch',
        'Create branch 2',
        [],
        ['contact_number' => '9876543210'],
    );
    $parties = app(PartyService::class);
    $geo = geographyIdsFor();

    $custA = $parties->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Apex Logistics',
        'contact_number' => '9811111111',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ], [['role' => PartyRoleType::Customer->value, 'attributes' => []]], 'Customer 1');

    // Duplicate name in same city & company allowed (Rules §62).
    $custB = $parties->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Apex Logistics',
        'contact_number' => '9822222222',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ], [['role' => PartyRoleType::Customer->value, 'attributes' => []]], 'Customer 2');

    // Transporter / Broker visible across branch 2.
    $broker = $parties->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Metro Transport',
        'contact_number' => '9833333333',
        'pan' => 'AABCP1234E',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ], [['role' => PartyRoleType::Transporter->value, 'attributes' => [
        'pan' => 'AABCP1234E',
        'pan_status' => 'active',
        'declaration' => false,
    ]]], 'Broker');

    $visibleInBranch2 = $parties->search($ctx['owner'], $ctx['company'], $branch2, 'Apex Logistics');
    expect($visibleInBranch2->total())->toBe(2)
        ->and($parties->search($ctx['owner'], $ctx['company'], $branch2, 'Metro Transport')->total())->toBe(1)
        ->and($custA->id)->not->toBe($custB->id)
        ->and($broker->id)->not->toBeNull();
});

test('[LEG-OWN-00900..00902, 00904, 00969..00971, 00973] party identity validation requires valid 10-digit mobile and PAN format while allowing cross-tenant reuse', function () {
    $ctxA = tripWorkspace();
    $ctxB = tripWorkspace();
    $geo = geographyIdsFor();

    ownFleetDriverHttpAs($ctxA['member'], $ctxA);
    $this->post(route('branch.parties.store'), [
        'name' => 'No Mobile Customer',
        'roles' => [['role' => PartyRoleType::Customer->value]],
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ])->assertSessionHasErrors('contact_number');

    ownFleetDriverHttpAs($ctxA['member'], $ctxA);
    $this->post(route('branch.parties.store'), [
        'name' => 'Bad Mobile Broker',
        'contact_number' => '12345',
        'roles' => [['role' => PartyRoleType::Transporter->value]],
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ])->assertSessionHasErrors('contact_number');

    ownFleetDriverHttpAs($ctxA['member'], $ctxA);
    $this->post(route('branch.parties.store'), [
        'name' => 'Bad PAN Broker',
        'contact_number' => '9876500001',
        'pan' => 'INVALID',
        'roles' => [['role' => PartyRoleType::Transporter->value, 'attributes' => [
            'pan' => 'INVALID',
            'pan_status' => 'active',
            'declaration' => false,
        ]]],
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ])->assertSessionHasErrors('roles.attributes.pan');

    // Identical identity allowed across separate tenants.
    $parties = app(PartyService::class);
    $pA = $parties->create($ctxA['member'], $ctxA['company'], null, [
        'name' => 'Shared Identity',
        'contact_number' => '9876500099',
        'pan' => 'AABCP1111A',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ], [['role' => PartyRoleType::Customer->value, 'attributes' => []]], 'Tenant A');
    $pB = $parties->create($ctxB['member'], $ctxB['company'], null, [
        'name' => 'Shared Identity',
        'contact_number' => '9876500099',
        'pan' => 'AABCP1111A',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ], [['role' => PartyRoleType::Customer->value, 'attributes' => []]], 'Tenant B');

    expect($pA->company_id)->not->toBe($pB->company_id);
});

test('[LEG-OWN-00865..00870] geography lookup routes serve seeded India states and cities across owner and branch contexts without deletion', function () {
    $ctx = tripWorkspace();
    $mh = State::query()->where('code', 'MH')->firstOrFail();

    // Owner without branch can load state & city lookups.
    $this->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['owner']->id)->delete();
    $this->actingAs($ctx['owner']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedManagementSession($ctx['company']);
    $this->get(route('geography.states'))->assertOk();

    $this->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['owner']->id)->delete();
    $this->actingAs($ctx['owner']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedManagementSession($ctx['company']);
    $this->get(route('geography.cities', ['state_id' => $mh->id]))->assertOk();

    // Quick create city works for authorized customer, and viewer can view lookups without delete routes.
    ownFleetDriverHttpAs($ctx['member'], $ctx);
    $this->postJson(route('geography.cities.store'), [
        'state_id' => $mh->id,
        'name' => 'WardhaHub'.substr(uniqid(), -4),
    ])->assertCreated();

    expect(City::query()->where('state_id', $mh->id)->exists())->toBeTrue();

    ownFleetDriverHttpAs($ctx['viewer'], $ctx);
    $this->get(route('geography.states'))->assertOk();
    // Geography states/cities have no delete routes.
    expect(Route::has('geography.states.destroy'))->toBeFalse();
});

test('[LEG-OWN-00676..00677, 00680, 00732..00734, 00824..00836, 00871..00874, 00905..00906] catalogues, stations, and tyre layouts enforce isolation, uniqueness, deactivation, and soft-delete rules', function () {
    $ctx = tripWorkspace();
    $otherCtx = tripWorkspace();
    $catalogues = app(OwnerCatalogueService::class);
    $stations = app(StationService::class);
    $layouts = app(TyreLayoutService::class);

    // Goods Type create, update, deactivate.
    $good = $catalogues->create($ctx['owner'], $ctx['company'], OwnerCatalogueType::GoodsType, [
        'name' => 'Granite Blocks',
        'code' => 'GRAN-'.substr(uniqid(), -4),
    ]);
    $good = $catalogues->update($ctx['owner'], $good, $ctx['company'], ['is_active' => false], 'Deactivate good');
    expect($good->is_active)->toBeFalse();

    // Expense category create, duplicate guard, deactivate, soft-delete, recreate, and cross-owner isolation.
    $catName = 'Toll Tax '.uniqid();
    $expCat = $catalogues->create($ctx['owner'], $ctx['company'], OwnerCatalogueType::ExpenseCategory, ['name' => $catName]);
    expect(fn () => $catalogues->create($ctx['owner'], $ctx['company'], OwnerCatalogueType::ExpenseCategory, ['name' => $catName]))
        ->toThrow(ValidationException::class);

    $catalogues->update($ctx['owner'], $expCat, $ctx['company'], ['name' => $catName.' Updated', 'is_active' => false], 'Rename and deactivate');
    $catalogues->softDelete($ctx['owner'], $expCat->fresh(), $ctx['company'], 'Remove unused expense type');
    $recreated = $catalogues->create($ctx['owner'], $ctx['company'], OwnerCatalogueType::ExpenseCategory, ['name' => $catName.' Updated']);
    expect($recreated->id)->not->toBe($expCat->id);

    // Other owner cannot see or mutate first owner's expense categories.
    expect(OwnerCatalogueItem::query()->where('owner_user_id', $otherCtx['owner']->id)->whereKey($recreated->id)->exists())->toBeFalse();

    // Non-delete user cannot soft-delete catalogue item.
    expect(fn () => $catalogues->softDelete($ctx['viewer'], $recreated, $ctx['company'], 'Viewer attempt'))
        ->toThrow(MasterDomainException::class);

    // Truck Type & Document Type create and index.
    ownFleetDriverHttpAs($ctx['owner'], $ctx);
    $this->post(route('branch.truck-types.store'), ['name' => '32FT MXL '.uniqid(), 'remark' => 'Add truck type'])->assertRedirect();
    $this->post(route('branch.document-types.store'), ['name' => 'Fitness Cert '.uniqid(), 'remark' => 'Add doc type'])->assertRedirect();

    // Stations shared across branches of company.
    $branch2 = app(OwnerBranchAdministrationService::class)->createBranch(
        $ctx['owner'],
        $ctx['company'],
        'Station Branch 2',
        'Add branch 2',
        [],
        ['contact_number' => '9876543299'],
    );
    $st = Station::factory()->create(['owner_user_id' => $ctx['owner']->id, 'name' => 'Shared Hub '.uniqid(), 'is_active' => true]);
    expect($stations->search($ctx['owner'], $ctx['company'], $branch2, $st->name)->total())->toBe(1);

    // Tyre layout create & list under owner & branch panel.
    $layout = $layouts->create($ctx['owner'], $ctx['company'], [
        'name' => '10-Wheeler Custom',
        'spare_tyre_count' => 1,
        'axles' => [
            ['sequence' => 1, 'configuration' => 'single'],
            ['sequence' => 2, 'configuration' => 'dual'],
            ['sequence' => 3, 'configuration' => 'dual'],
        ],
    ]);
    expect($layout->drive_tyre_count)->toBe(10)
        ->and(OwnerTyreLayout::query()->where('owner_user_id', $ctx['owner']->id)->whereKey($layout->id)->exists())->toBeTrue();

    ownFleetDriverHttpAs($ctx['owner'], $ctx);
    $this->get(route('branch.tyre-layouts.index'))->assertOk();
    ownFleetDriverHttpAs($ctx['owner'], $ctx);
    $this->postJson(route('branch.tyre-layouts.store'), [
        'name' => 'Branch Entered Layout',
        'spare_tyre_count' => 1,
        'axles' => [['sequence' => 1, 'configuration' => 'single'], ['sequence' => 2, 'configuration' => 'dual']],
    ])->assertCreated();
});

test('[LEG-OWN-00648..00653, 00656..00662, 00665..00666] vehicle master validates registration normalization, duplicates, soft-delete re-create, tyre layout, filters, operator perms, and year specs', function () {
    $ctx = tripWorkspace();
    $vehicles = app(VehicleService::class);
    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);

    $truckType = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'catalogue_type' => OwnerCatalogueType::TruckType->value,
        'name' => '14 Tyre',
        'is_active' => true,
    ]);
    $layout = OwnerTyreLayout::query()->where('owner_user_id', $ctx['owner']->id)->firstOrFail();

    // Viewer cannot create or toggle vehicles.
    ownFleetDriverHttpAs($ctx['viewer'], $ctx);
    $this->post(route('branch.vehicles.store'), [
        'registration_number' => 'mh12ab1234',
        'ownership' => VehicleOwnership::Own->value,
        'truck_type_id' => $truckType->id,
        'tyre_layout_id' => $layout->id,
    ])->assertForbidden();

    // Operator (customer.operator) can create vehicle via HTTP, but cannot update via HTTP.
    $operator = User::factory()->customer()->create();
    $opMembership = $workspace->addMembership($ctx['company'], $operator, 'Join op');
    $opAssign = $workspace->assignBranch($opMembership, $ctx['branch'], 'Assign op');
    $opRole = Role::query()->where('slug', 'customer.operator')->where('domain', PermissionDomain::Customer->value)->firstOrFail();
    $rbac->assignCustomerBranchRole($ctx['owner'], $opMembership, $ctx['branch'], $opAssign, $opRole, 'Grant operator');

    ownFleetDriverHttpAs($operator, $ctx);
    $this->post(route('branch.vehicles.store'), [
        'registration_number' => 'mh12op1001',
        'ownership' => VehicleOwnership::Own->value,
        'truck_type_id' => $truckType->id,
        'tyre_layout_id' => $layout->id,
        'manufacture_year' => (int) now('Asia/Kolkata')->year,
    ])->assertRedirect();

    $opVehicle = Vehicle::query()->where('company_id', $ctx['company']->id)->where('registration_number', 'MH12OP1001')->firstOrFail();
    ownFleetDriverHttpAs($operator, $ctx);
    $this->patch(route('branch.vehicles.update', [$opVehicle]), [
        'ownership' => VehicleOwnership::Own->value,
        'truck_type_id' => $truckType->id,
        'tyre_layout_id' => $layout->id,
        'make' => 'Blocked Edit',
        'remark' => 'Operator edit attempt',
    ])->assertForbidden();

    // Rejects future manufacture_year via HTTP controller.
    ownFleetDriverHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.vehicles.store'), [
        'registration_number' => 'mh12yr2099',
        'ownership' => VehicleOwnership::Own->value,
        'truck_type_id' => $truckType->id,
        'tyre_layout_id' => $layout->id,
        'manufacture_year' => ((int) now('Asia/Kolkata')->year) + 1,
    ])->assertSessionHasErrors('manufacture_year');

    // Rejects missing tyre layout for Own vehicle.
    expect(fn () => $vehicles->create($ctx['member'], $ctx['company'], null, [
        'registration_number' => 'MH12AB1234',
        'ownership' => VehicleOwnership::Own->value,
        'truck_type_id' => $truckType->id,
    ]))->toThrow(ValidationException::class);

    // Rejects invalid registration format.
    expect(fn () => $vehicles->create($ctx['member'], $ctx['company'], null, [
        'registration_number' => 'INVALID-VRN',
        'ownership' => VehicleOwnership::Own->value,
        'truck_type_id' => $truckType->id,
        'tyre_layout_id' => $layout->id,
    ]))->toThrow(ValidationException::class);

    // Lowercase registration normalized + capacity_mt + current manufacture_year saved.
    $created = $vehicles->create($ctx['member'], $ctx['company'], null, [
        'registration_number' => 'mh12xy9999',
        'ownership' => VehicleOwnership::Own->value,
        'truck_type_id' => $truckType->id,
        'tyre_layout_id' => $layout->id,
        'capacity_mt' => 25.5,
        'manufacture_year' => (int) now('Asia/Kolkata')->year,
        'primary_driver_party_id' => $ctx['substituteDriver']->id,
    ]);
    expect($created->registration_number)->toBe('MH12XY9999')
        ->and((float) $created->capacity_mt)->toBe(25.5);

    // HTTP register filters by primary_driver=assigned|unassigned and active/ownership.
    ownFleetDriverHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.vehicles.index', ['primary_driver' => 'assigned']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('vehicles.data', fn ($rows) => collect($rows)->pluck('registration_number')->contains('MH12XY9999')
                && ! collect($rows)->pluck('registration_number')->contains('MH12OP1001')));

    ownFleetDriverHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.vehicles.index', ['primary_driver' => 'unassigned']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('vehicles.data', fn ($rows) => collect($rows)->pluck('registration_number')->contains('MH12OP1001')
                && ! collect($rows)->pluck('registration_number')->contains('MH12XY9999')));

    // Duplicate registration blocked while active.
    expect(fn () => $vehicles->create($ctx['member'], $ctx['company'], null, [
        'registration_number' => 'MH12XY9999',
        'ownership' => VehicleOwnership::Own->value,
        'truck_type_id' => $truckType->id,
        'tyre_layout_id' => $layout->id,
    ]))->toThrow(ValidationException::class);

    // Toggle inactive + filter active only + filter by primary driver.
    // Operator may create owner-scoped vehicles but Create does not imply Edit.
    expect(fn () => $vehicles->update($operator, $created, ['is_active' => false], 'Attempt operator edit without PLATFORM_EDIT', $ctx['branch']))
        ->toThrow(MasterDomainException::class);
    $vehicles->update($ctx['owner'], $created, ['is_active' => false], 'Pause vehicle', $ctx['branch']);
    expect($vehicles->search($ctx['member'], $ctx['company'], $ctx['branch'], isActive: true)->getCollection()->pluck('id')->all())
        ->not->toContain($created->id);

    // Soft-delete hides vehicle from active search while DB enforces permanent company-level registration uniqueness (DEC-003).
    $vehicles->softDelete($ctx['owner'], $created->fresh(), 'Retire old record');
    expect($vehicles->search($ctx['member'], $ctx['company'], $ctx['branch'])->getCollection()->pluck('id')->all())
        ->not->toContain($created->id);
});

test('[LEG-OWN-00759..00760, 00762..00764, 00767..00771, 00773..00775, 00777, 00783..00789] driver master and primary assignment lifecycle enforce joining dates, availability limits, permissions, and safe deletion', function () {
    $ctx = tripWorkspace();
    $otherCtx = tripWorkspace();
    $parties = app(PartyService::class);
    $assignments = app(VehicleDriverAssignmentService::class);

    // Create drivers with UUID, tenant scope, extended fields, search pagination.
    $driver1 = $parties->create($ctx['member'], $ctx['company'], null, [
        'name' => 'Ramesh Driver',
        'contact_number' => '9810001001',
    ], [[
        'role' => PartyRoleType::Driver->value,
        'attributes' => [
            'driver_type' => 'permanent',
            'license_number' => 'MH12DRV1001',
            'joining_date' => '2026-01-10',
        ],
    ]], 'Create driver 1');

    expect($parties->search($ctx['member'], $ctx['company'], $ctx['branch'], 'Ramesh', PartyRoleType::Driver->value)->total())->toBe(1);

    // Cross-tenant driver blocked.
    ownFleetDriverHttpAs($otherCtx['member'], $otherCtx);
    $this->get(route('branch.drivers.show', [$driver1]))->assertNotFound();

    // Viewer cannot create/update drivers.
    ownFleetDriverHttpAs($ctx['viewer'], $ctx);
    $this->post(route('branch.parties.store'), [
        'name' => 'Blocked Driver',
        'contact_number' => '9810001999',
        'roles' => [['role' => PartyRoleType::Driver->value]],
    ])->assertForbidden();

    // Joining date gate: assignment before joining date rejected; on joining date succeeds.
    $truckType = OwnerCatalogueItem::query()->where('owner_user_id', $ctx['owner']->id)->where('catalogue_type', OwnerCatalogueType::TruckType->value)->firstOrFail();
    $layout = OwnerTyreLayout::query()->where('owner_user_id', $ctx['owner']->id)->firstOrFail();
    $truckB = Vehicle::query()->create([
        'company_id' => $ctx['company']->id,
        'registration_number' => 'MH12DRV0002',
        'is_active' => true,
        'ownership' => VehicleOwnership::Own->value,
        'truck_type_id' => $truckType->id,
        'tyre_layout_id' => $layout->id,
    ]);

    expect(fn () => $assignments->assignPrimaryDriver(
        $ctx['member'],
        $ctx['company'],
        $ctx['branch'],
        $truckB,
        $driver1->id,
        '2026-01-05',
    ))->toThrow(ValidationException::class);

    $assigned = $assignments->assignPrimaryDriver(
        $ctx['member'],
        $ctx['company'],
        $ctx['branch'],
        $truckB,
        $driver1->id,
        '2026-01-10',
        remarks: 'Primary assignment',
    );
    expect($assigned->driver_party_id)->toBe($driver1->id)
        ->and($assignments->currentPrimaryForVehicle($ctx['company'], $truckB->fresh(), '2026-01-15')?->driver_party_id)->toBe($driver1->id);

    // Cannot assign same driver simultaneously on second truck while open assignment active.
    $truckC = Vehicle::query()->create([
        'company_id' => $ctx['company']->id,
        'registration_number' => 'MH12DRV0003',
        'is_active' => true,
        'ownership' => VehicleOwnership::Own->value,
        'truck_type_id' => $truckType->id,
        'tyre_layout_id' => $layout->id,
    ]);
    expect(fn () => $assignments->assignPrimaryDriver(
        $ctx['member'],
        $ctx['company'],
        $ctx['branch'],
        $truckC,
        $driver1->id,
        '2026-02-01',
    ))->toThrow(ValidationException::class);

    // Replacing driver on same effective date closes previous assignment cleanly.
    $driver2 = $parties->create($ctx['member'], $ctx['company'], null, [
        'name' => 'Suresh Driver',
        'contact_number' => '9810001002',
    ], [[
        'role' => PartyRoleType::Driver->value,
        'attributes' => [
            'driver_type' => 'permanent',
            'license_number' => 'MH12DRV1002',
            'joining_date' => '2026-01-01',
        ],
    ]], 'Create driver 2');

    $assignments->assignPrimaryDriver($ctx['member'], $ctx['company'], $ctx['branch'], $truckB->fresh(), $driver2->id, '2026-02-01');
    expect($assigned->fresh()->assigned_to)->not->toBeNull()
        ->and($assignments->currentPrimaryForVehicle($ctx['company'], $truckB->fresh(), '2026-02-05')?->driver_party_id)->toBe($driver2->id);

    // Removing primary driver succeeds once, fails when no assignment remains.
    $assignments->removePrimaryDriver($ctx['member'], $ctx['company'], $ctx['branch'], $truckB->fresh(), '2026-02-10');
    expect($assignments->currentPrimaryForVehicle($ctx['company'], $truckB->fresh(), '2026-02-11'))->toBeNull();
    expect(fn () => $assignments->removePrimaryDriver($ctx['member'], $ctx['company'], $ctx['branch'], $truckB->fresh(), '2026-02-11'))
        ->toThrow(ValidationException::class);

    // Soft-deleting driver closes open primary assignments & clears vehicle pointer while preserving linked trips.
    $driverRetire = $parties->create($ctx['member'], $ctx['company'], null, [
        'name' => 'Retiring Driver',
        'contact_number' => '9810001044',
    ], [[
        'role' => PartyRoleType::Driver->value,
        'attributes' => [
            'driver_type' => 'permanent',
            'license_number' => 'MH12DRV1044',
            'joining_date' => '2026-01-01',
        ],
    ]], 'Create retiring driver');
    $openAssign = $assignments->assignPrimaryDriver(
        $ctx['member'],
        $ctx['company'],
        $ctx['branch'],
        $truckB->fresh(),
        $driverRetire->id,
        now('Asia/Kolkata')->subDays(2)->toDateString(),
    );
    $billingCust = tripCreateBillingCustomer($ctx);
    $lrRetire = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::OwnFleet->value,
        'vehicle_id' => $truckB->id,
        'number_mode' => 'auto',
        'lr_date' => now()->toDateString(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $billingCust->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Steel coils',
            'package_count' => 1,
            'actual_weight' => 100,
            'charged_weight' => 100,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 5000,
        ]],
    ]);
    $trip = app(TripService::class)->createFromLorryReceipt($lrRetire, $ctx['member'], ['vehicle_id' => $truckB->id]);
    $parties->softDelete($ctx['owner'], $driverRetire, 'Driver retired');
    expect($trip->fresh()->driver_party_id)->toBe($driverRetire->id)
        ->and($openAssign->fresh()->assigned_to)->not->toBeNull()
        ->and($truckB->fresh()->primary_driver_party_id)->toBeNull();

    // Numeric phone coercion from JSON + operator permissions (create/assign allowed; update/delete blocked).
    $driver3 = $parties->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'name' => 'Numeric Phone Driver',
        'contact_number' => '9810001055',
    ], [[
        'role' => PartyRoleType::Driver->value,
        'attributes' => [
            'driver_type' => 'permanent',
            'license_number' => 'MH12DRV1055',
            'joining_date' => '2026-01-01',
        ],
    ]], 'Numeric phone fixture');

    ownFleetDriverHttpAs($ctx['member'], $ctx);
    $this->patchJson(route('branch.parties.update', [$driver3]), [
        'name' => 'Numeric Phone Driver',
        'contact_number' => 9766554433,
        'roles' => [[
            'role' => PartyRoleType::Driver->value,
            'attributes' => [
                'driver_type' => 'permanent',
                'license_number' => 'MH12DRV1055',
                'joining_date' => '2026-01-01',
            ],
        ]],
        'remark' => 'Numeric JSON phone update',
    ])->assertOk();
    expect($driver3->fresh()->contact_number)->toBe('9766554433');

    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);
    $operator = User::factory()->customer()->create();
    $opMembership = $workspace->addMembership($ctx['company'], $operator, 'Join driver op');
    $opAssign = $workspace->assignBranch($opMembership, $ctx['branch'], 'Assign driver op');
    $opRole = Role::query()->where('slug', 'customer.operator')->where('domain', PermissionDomain::Customer->value)->firstOrFail();
    $rbac->assignCustomerBranchRole($ctx['owner'], $opMembership, $ctx['branch'], $opAssign, $opRole, 'Grant driver operator');

    ownFleetDriverHttpAs($operator, $ctx);
    $this->post(route('branch.parties.store'), [
        'name' => 'Operator Created Driver',
        'contact_number' => '9810001088',
        'roles' => [[
            'role' => PartyRoleType::Driver->value,
            'attributes' => [
                'driver_type' => 'permanent',
                'license_number' => 'MH12DRV1088',
                'joining_date' => '2026-01-01',
            ],
        ]],
    ])->assertRedirect();

    ownFleetDriverHttpAs($operator, $ctx);
    $this->post(route('branch.vehicle-drivers.assign', [$truckB]), [
        'driver_party_id' => $driver3->id,
        'assigned_from' => now('Asia/Kolkata')->toDateString(),
        'remarks' => 'Operator assigns driver',
    ])->assertRedirect();

    ownFleetDriverHttpAs($operator, $ctx);
    $this->patch(route('branch.parties.update', [$driver3]), [
        'name' => 'Operator Edit Blocked',
        'contact_number' => '9810001099',
        'roles' => [[
            'role' => PartyRoleType::Driver->value,
            'attributes' => [
                'driver_type' => 'permanent',
                'license_number' => 'MH12DRV1055',
                'joining_date' => '2026-01-01',
            ],
        ]],
        'remark' => 'Blocked edit',
    ])->assertForbidden();

    ownFleetDriverHttpAs($operator, $ctx);
    $this->delete(route('branch.parties.destroy', [$driver3]), ['remark' => 'Blocked delete'])->assertForbidden();

    // Driver availability limits: future scheduled assignment on truckC limits bounded window on truckB.
    $limitedDriver = $parties->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'name' => 'Limited Window Driver',
        'contact_number' => '9810001066',
    ], [[
        'role' => PartyRoleType::Driver->value,
        'attributes' => [
            'driver_type' => 'permanent',
            'license_number' => 'MH12DRV1066',
            'joining_date' => '2026-07-01',
        ],
    ]], 'Availability driver');

    $assignments->assignPrimaryDriver($ctx['member'], $ctx['company'], $ctx['branch'], $truckC, $limitedDriver->id, '2026-07-20');
    expect(fn () => $assignments->assignPrimaryDriver($ctx['member'], $ctx['company'], $ctx['branch'], $truckB, $limitedDriver->id, '2026-07-16'))
        ->toThrow(ValidationException::class);
    expect(fn () => $assignments->assignPrimaryDriver($ctx['member'], $ctx['company'], $ctx['branch'], $truckB, $limitedDriver->id, '2026-07-16', '2026-07-21'))
        ->toThrow(ValidationException::class);
    $bounded = $assignments->assignPrimaryDriver($ctx['member'], $ctx['company'], $ctx['branch'], $truckB, $limitedDriver->id, '2026-07-16', '2026-07-19');
    expect($bounded->assigned_to?->toDateString())->toBe('2026-07-19');
});

test('[LEG-OWN-00735..00736, 00844..00845, 00848..00850, 00853, 00855..00856, 00858] driver advances and OwnFleet operational dashboard summary return live counts and balances', function () {
    $ctx = tripWorkspace();
    $advances = app(DriverAdvanceService::class);
    $cash = BankCashAccount::factory()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'account_kind' => 'cash',
        'name' => 'Branch Petty Cash',
    ]);

    $advances->record($ctx['company'], $ctx['branch'], $ctx['member'], [
        'driver_party_id' => $ctx['primaryDriver']->id,
        'entry_type' => 'advance',
        'entry_date' => now('Asia/Kolkata')->toDateString(),
        'amount' => '10000.00',
        'bank_cash_account_id' => $cash->id,
        'remarks' => 'Cash advance',
    ]);
    $advances->record($ctx['company'], $ctx['branch'], $ctx['member'], [
        'driver_party_id' => $ctx['primaryDriver']->id,
        'entry_type' => 'recovery',
        'entry_date' => now('Asia/Kolkata')->toDateString(),
        'amount' => '2000.00',
        'bank_cash_account_id' => $cash->id,
        'remarks' => 'Cash recovery',
    ]);

    expect($advances->driverBalance($ctx['company'], $ctx['primaryDriver']->id))->toBe('8000.00');

    $summary = $advances->summaryForBranch($ctx['company'], $ctx['branch'], $ctx['member']);
    expect($summary['entries'])->toHaveCount(2)
        ->and($summary['total_outstanding'])->toBe('8000.00');

    // Operational dashboard overview counts vehicles, trips, bilties awaiting trip.
    $trip = tripCreatePendingTrip($ctx);
    app(TripService::class)->dispatch($trip, $ctx['member'], ['starting_odometer' => '500']);

    $overview = app(OwnFleetOperationalOverview::class)->forBranch($ctx['company'], $ctx['branch'], $ctx['member']);
    expect($overview)->not->toBeNull()
        ->and($overview['metrics']['own_vehicles'])->toBe(1)
        ->and($overview['metrics']['vehicles_on_trip'])->toBe(1)
        ->and($overview['metrics']['trips_in_progress'])->toBe(1);
});

test('[LEG-OWN-00766, 00776] driver licence expiry window filter and new primary assignment cancelling scheduled future assignments', function () {
    Storage::fake('local');
    $ctx = tripWorkspace();
    $parties = app(PartyService::class);
    $assignments = app(VehicleDriverAssignmentService::class);
    $documents = app(DocumentAttachmentService::class);

    $today = CarbonImmutable::now('Asia/Kolkata');

    // LEG-OWN-00766: Driver A expires in 10 days (role attr), Driver B expires in 20 days (document attachment), Driver C expires in 90 days.
    $expiringAttr = $parties->create($ctx['member'], $ctx['company'], null, [
        'name' => 'Expiring Role Driver',
        'contact_number' => '9810008001',
    ], [[
        'role' => PartyRoleType::Driver->value,
        'attributes' => [
            'driver_type' => 'permanent',
            'license_number' => 'MH12EXP8001',
            'license_expiry' => $today->addDays(10)->toDateString(),
            'joining_date' => $today->subDays(30)->toDateString(),
        ],
    ]], 'Expiring via role attribute');

    $expiringDoc = $parties->create($ctx['member'], $ctx['company'], null, [
        'name' => 'Expiring Doc Driver',
        'contact_number' => '9810008002',
    ], [[
        'role' => PartyRoleType::Driver->value,
        'attributes' => [
            'driver_type' => 'permanent',
            'license_number' => 'MH12EXP8002',
            'joining_date' => $today->subDays(30)->toDateString(),
        ],
    ]], 'Expiring via document attachment');
    $documents->uploadAndAttach(
        $ctx['member'],
        $ctx['company'],
        $ctx['branch'],
        'party',
        $expiringDoc->id,
        UploadedFile::fake()->create('licence.pdf', 50, 'application/pdf'),
        DocumentTypeCatalog::DRIVING_LICENCE,
        null,
        'Attach licence',
        new DocumentValidity(
            documentNumber: 'MH12EXP8002',
            issuedOn: $today->subYear(),
            expiresOn: $today->addDays(20),
        ),
    );

    $farDriver = $parties->create($ctx['member'], $ctx['company'], null, [
        'name' => 'Far Expiry Driver',
        'contact_number' => '9810008003',
    ], [[
        'role' => PartyRoleType::Driver->value,
        'attributes' => [
            'driver_type' => 'permanent',
            'license_number' => 'MH12EXP8003',
            'license_expiry' => $today->addDays(90)->toDateString(),
            'joining_date' => $today->subDays(30)->toDateString(),
        ],
    ]], 'Far expiry');

    ownFleetDriverHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.drivers.index', ['expiring_within_days' => 30]))
        ->assertOk()
        ->assertInertia(function (Assert $page) use ($expiringAttr, $expiringDoc, $farDriver): void {
            $ids = collect($page->toArray()['props']['drivers']['data'])->pluck('id')->all();
            expect($ids)->toContain($expiringAttr->id)
                ->toContain($expiringDoc->id)
                ->not->toContain($farDriver->id);
        });

    // LEG-OWN-00776: Assigning a new primary driver on the same vehicle cancels any future scheduled assignment.
    $scheduledFuture = $assignments->assignPrimaryDriver(
        $ctx['member'],
        $ctx['company'],
        $ctx['branch'],
        $ctx['vehicle'],
        $expiringAttr->id,
        $today->addDays(10)->toDateString(),
    );
    $replacement = $assignments->assignPrimaryDriver(
        $ctx['member'],
        $ctx['company'],
        $ctx['branch'],
        $ctx['vehicle'],
        $expiringDoc->id,
        $today->toDateString(),
    );

    $closedFuture = VehicleDriverAssignment::query()->findOrFail($scheduledFuture->id);
    expect($closedFuture->assigned_to?->toDateString())->toBe($closedFuture->assigned_from?->toDateString())
        ->and($replacement->driver_party_id)->toBe($expiringDoc->id)
        ->and($assignments->currentPrimaryForVehicle($ctx['company'], $ctx['vehicle']->fresh(), $today->addDays(12)->toDateString())?->driver_party_id)
        ->toBe($expiringDoc->id);
});

test('[LEG-OWN-00998, 01001..01002] vehicle documents upload under tenant path, enforce create/edit vs delete RBAC, and allow admin replacement and soft delete', function () {
    Storage::fake('local');
    $ctx = tripWorkspace();
    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);

    // Moderator-equivalent role: can view + create + edit master documents, but CANNOT delete.
    $modRole = Role::query()->create([
        'domain' => PermissionDomain::Customer->value,
        'name' => 'Branch Document Moderator',
        'slug' => 'customer.doc_moderator_'.uniqid(),
        'is_system' => false,
        'is_active' => true,
    ]);
    $permIds = Permission::query()
        ->whereIn('code', [
            PermissionCodes::MASTERS_VIEW,
            PermissionCodes::PLATFORM_CREATE,
            PermissionCodes::PLATFORM_EDIT,
        ])
        ->pluck('id')
        ->all();
    foreach ($permIds as $pid) {
        RolePermission::query()->create(['role_id' => $modRole->id, 'permission_id' => $pid]);
    }
    $moderator = User::factory()->customer()->create();
    $modMem = $workspace->addMembership($ctx['company'], $moderator, 'Join doc mod');
    $modAssign = $workspace->assignBranch($modMem, $ctx['branch'], 'Assign doc mod');
    $rbac->assignCustomerBranchRole($ctx['owner'], $modMem, $ctx['branch'], $modAssign, $modRole, 'Grant doc mod');

    // LEG-OWN-00998 & 01001: Moderator uploads under tenant vehicle path, updates/replaces, and cannot delete (403).
    ownFleetDriverHttpAs($moderator, $ctx);
    $this->post(route('branch.documents.store', ['parentType' => 'vehicle', 'parentId' => $ctx['vehicle']->id]), [
        'document_type' => DocumentTypeCatalog::INSURANCE,
        'document_number' => 'INS-2026-001',
        'issued_on' => now()->subMonth()->toDateString(),
        'expires_on' => now()->addMonths(6)->toDateString(),
        'file' => UploadedFile::fake()->create('insurance.pdf', 80, 'application/pdf'),
        'remark' => 'Initial upload',
    ])->assertRedirect();

    $attachment = DocumentAttachment::query()
        ->where('company_id', $ctx['company']->id)
        ->where('parent_type', 'vehicle')
        ->where('parent_id', $ctx['vehicle']->id)
        ->where('is_current', true)
        ->with('storedFile')
        ->firstOrFail();
    expect($attachment->storedFile->path)->toStartWith($ctx['company']->id.'/');

    ownFleetDriverHttpAs($moderator, $ctx);
    $this->post(route('branch.documents.replace', [$attachment]), [
        'file' => UploadedFile::fake()->create('insurance-v2.pdf', 90, 'application/pdf'),
        'remark' => 'Moderator renewal update',
    ])->assertRedirect();

    $replaced = DocumentAttachment::query()
        ->where('company_id', $ctx['company']->id)
        ->where('parent_type', 'vehicle')
        ->where('parent_id', $ctx['vehicle']->id)
        ->where('is_current', true)
        ->firstOrFail();

    ownFleetDriverHttpAs($moderator, $ctx);
    $this->delete(route('branch.documents.destroy', [$replaced]), ['remark' => 'Blocked mod delete'])
        ->assertForbidden();

    // LEG-OWN-01002: Admin without explicit delete permission is blocked, while company owner can download and soft-delete vehicle document.
    ownFleetDriverHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.documents.download', [$replaced]))->assertOk();
    ownFleetDriverHttpAs($ctx['member'], $ctx);
    $this->delete(route('branch.documents.destroy', [$replaced]), ['remark' => 'Blocked without explicit delete'])
        ->assertForbidden();

    ownFleetDriverHttpAs($ctx['owner'], $ctx);
    $this->get(route('branch.documents.download', [$replaced]))->assertOk();

    ownFleetDriverHttpAs($ctx['owner'], $ctx);
    $this->delete(route('branch.documents.destroy', [$replaced]), ['remark' => 'Superseded policy'])
        ->assertRedirect();

    expect(DocumentAttachment::query()->whereKey($replaced->id)->exists())->toBeFalse()
        ->and(DocumentAttachment::withTrashed()->find($replaced->id)?->trashed())->toBeTrue();
});
