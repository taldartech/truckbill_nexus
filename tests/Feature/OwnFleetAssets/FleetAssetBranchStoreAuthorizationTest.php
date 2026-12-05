<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Enums\TyreStatus;
use App\Domains\OwnFleetAssets\Enums\WorkshopType;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\OwnFleetAssets\Reporting\FleetAssetReportService;
use App\Domains\OwnFleetAssets\Tyres\TyreService;
use App\Domains\OwnFleetAssets\Workshop\JobCardService;
use App\Domains\OwnFleetAssets\Workshop\WorkshopService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use App\Models\StoreStockBalance;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Hash;

require_once __DIR__.'/../../Support/AccountingHttpHelpers.php';
require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

/**
 * @return list<string>
 */
function p10SecAddonCodes(): array
{
    return [
        'vehicle_documents',
        'tyre',
        'battery',
        'vehicle_maintenance',
        'spare_parts_store',
        'workshop_job_cards',
    ];
}

/**
 * @return array{
 *     ctx: array<string, mixed>,
 *     owner: User,
 *     company: Company,
 *     branchA: Branch,
 *     branchB: Branch,
 *     operatorBranchA: User
 * }
 */
function p10SecTwoBranchWorkspace(): array
{
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], p10SecAddonCodes());
    /** @var User $owner */
    $owner = $ctx['owner'];
    /** @var Company $company */
    $company = $ctx['company'];
    /** @var Branch $branchA */
    $branchA = $ctx['branch'];

    tripGrantMany('customer.operator', [
        PermissionCodes::FLEET_JOB_CARD_MANAGE,
        PermissionCodes::FLEET_MAINTENANCE_COMPLETE,
        PermissionCodes::FLEET_TYRE_MANAGE,
    ]);

    $workspace = app(CompanyWorkspaceService::class);
    test()->actingAs($owner);
    $branchB = $workspace->createBranch($company, 'Branch B', 'Create Branch B for P10-SEC-001', ['code' => 'BRB']);

    $operatorBranchA = User::factory()->customer()->create(['password' => Hash::make('p10-sec-op-a')]);
    $opMembership = $workspace->addMembership($company, $operatorBranchA, 'P10 SEC operator join');
    $opAssignment = $workspace->assignBranch($opMembership, $branchA, 'P10 SEC assign Branch A only');
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $owner,
        $opMembership,
        $branchA,
        $opAssignment,
        Role::query()
            ->where('slug', 'customer.operator')
            ->where('domain', PermissionDomain::Customer->value)
            ->firstOrFail(),
        'Grant Branch A operator',
    );

    return [
        'ctx' => $ctx,
        'owner' => $owner,
        'company' => $company,
        'branchA' => $branchA,
        'branchB' => $branchB,
        'operatorBranchA' => $operatorBranchA,
    ];
}

test('P10-SEC-001 cross-company owners cannot mutate another company job card or tyre', function (): void {
    $addons = p10SecAddonCodes();
    $companyA = tripWorkspace([SubscriptionModule::OwnFleet->value], $addons);
    $companyB = tripWorkspace([SubscriptionModule::OwnFleet->value], $addons);

    /** @var User $ownerA */
    $ownerA = $companyA['owner'];
    /** @var Company $coA */
    $coA = $companyA['company'];
    $branchA = $companyA['branch'];
    /** @var User $ownerB */
    $ownerB = $companyB['owner'];
    /** @var Company $coB */
    $coB = $companyB['company'];
    $branchB = $companyB['branch'];

    test()->actingAs($ownerA);
    $vendorA = app(PartyService::class)->create(
        $ownerA,
        $coA,
        $branchA,
        ['name' => 'Vendor A', 'contact_person' => 'Vendor A Contact', 'contact_number' => '9800111001'],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );
    $workshopA = app(WorkshopService::class)->create($ownerA, $coA, $branchA, [
        'code' => 'WS-A',
        'name' => 'Workshop A',
        'workshop_type' => WorkshopType::External->value,
        'vendor_party_id' => $vendorA->id,
    ]);

    /** @var Vehicle $vehicleA */
    $vehicleA = $companyA['vehicle'];
    $vehicleA->forceFill([
        'branch_id' => $branchA->id,
        'current_odometer_km' => '80000.0',
    ])->save();

    $jobCards = app(JobCardService::class);
    $jobCardA = $jobCards->create($ownerA, $coA, $branchA, [
        'vehicle_id' => $vehicleA->id,
        'workshop_id' => $workshopA->id,
        'reported_issues' => 'Company A confidential job',
        'opening_odometer_km' => '80000',
    ]);

    $storeA = app(FleetStoreService::class)->create($ownerA, $coA, $branchA, [
        'store_code' => 'STR-SEC-A',
        'name' => 'Store A',
        'branch_id' => $branchA->id,
    ]);
    $tyreSku = app(SparePartService::class)->create($ownerA, $coA, $branchA, [
        'part_code' => 'TYR-SEC-A',
        'name' => 'Sec Test Tyre SKU',
        'part_classification' => SparePartClassification::Tyre->value,
        'unit_of_measurement' => 'piece',
    ]);
    $tyreA = app(TyreService::class)->registerTyre($ownerA, $coA, $branchA, [
        'serial_number' => 'CROSS-CO-TYRE-001',
        'spare_part_id' => $tyreSku->id,
        'store_id' => $storeA->id,
        'record_store_receipt' => true,
        'brand' => 'MRF',
        'size' => '10.00R20',
        'purchase_cost' => '15000.00',
    ]);

    expect(fn () => $jobCards->startWork($ownerB, $coB, $branchB, $jobCardA))
        ->toThrow(AuthorizationException::class);

    $vehicleB = Vehicle::factory()->create([
        'company_id' => $coB->id,
        'branch_id' => $branchB->id,
        'registration_number' => 'MH12OTH0001',
        'ownership' => VehicleOwnership::Own->value,
        'tyre_layout_id' => $vehicleA->tyre_layout_id,
        'is_active' => true,
        'current_odometer_km' => '40000.0',
    ]);
    $positions = app(TyreService::class)->positionsForVehicle($vehicleB);
    $positionKey = $positions[0]['position_key'];

    expect(fn () => app(TyreService::class)->install($ownerB, $coB, $branchB, $tyreA, $vehicleB, $positionKey, [
        'installed_at' => CompanyBusinessClock::today($coB),
        'odometer_km' => '40000',
    ]))->toThrow(AuthorizationException::class);

    expect($tyreA->fresh()->status)->toBe(TyreStatus::InStock);
});

test('P10-SEC-001 branch-A-only operator cannot mutate branch-B job card', function (): void {
    $ws = p10SecTwoBranchWorkspace();
    $owner = $ws['owner'];
    $company = $ws['company'];
    $branchA = $ws['branchA'];
    $branchB = $ws['branchB'];
    $operatorA = $ws['operatorBranchA'];

    test()->actingAs($owner);
    $vendorB = app(PartyService::class)->create(
        $owner,
        $company,
        $branchB,
        ['name' => 'Vendor B', 'contact_person' => 'Vendor B Contact', 'contact_number' => '9800222002'],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );
    $workshopB = app(WorkshopService::class)->create($owner, $company, $branchB, [
        'code' => 'WS-B',
        'name' => 'Branch B Workshop',
        'workshop_type' => WorkshopType::External->value,
        'vendor_party_id' => $vendorB->id,
    ]);

    $vehicleB = Vehicle::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branchB->id,
        'registration_number' => 'MH12BRB0101',
        'ownership' => VehicleOwnership::Own->value,
        'tyre_layout_id' => $ws['ctx']['vehicle']->tyre_layout_id,
        'is_active' => true,
        'current_odometer_km' => '60000.0',
    ]);

    $jobCards = app(JobCardService::class);
    $jobCardB = $jobCards->create($owner, $company, $branchB, [
        'vehicle_id' => $vehicleB->id,
        'workshop_id' => $workshopB->id,
        'reported_issues' => 'Branch B restricted job',
        'opening_odometer_km' => '60000',
    ]);

    expect($jobCardB->branch_id)->toBe($branchB->id);

    expect(fn () => $jobCards->startWork($operatorA, $company, $branchA, $jobCardB))
        ->toThrow(AuthorizationException::class);

    expect(fn () => $jobCards->complete($operatorA, $company, $branchA, $jobCardB, [
        'completed_date' => '2026-12-05',
        'closing_odometer_km' => '60010',
        'force_incomplete_tasks' => true,
    ]))->toThrow(AuthorizationException::class);
});

test('P10-SEC-001 branch-A operator cannot install tyre stocked at branch-B store and stock stays unchanged', function (): void {
    $ws = p10SecTwoBranchWorkspace();
    $owner = $ws['owner'];
    $company = $ws['company'];
    $branchA = $ws['branchA'];
    $branchB = $ws['branchB'];
    $operatorA = $ws['operatorBranchA'];

    $storeService = app(FleetStoreService::class);
    $storeB = $storeService->create($owner, $company, $branchB, [
        'store_code' => 'STR-B-TYRE',
        'name' => 'Branch B Tyre Store',
        'branch_id' => $branchB->id,
    ]);

    $tyreSku = app(SparePartService::class)->create($owner, $company, $branchA, [
        'part_code' => 'TYR-BRANCH-SEC',
        'name' => 'Branch Security Tyre',
        'part_classification' => SparePartClassification::Tyre->value,
        'unit_of_measurement' => 'piece',
    ]);

    $tyreService = app(TyreService::class);
    $tyre = $tyreService->registerTyre($owner, $company, $branchB, [
        'serial_number' => 'BRANCH-STORE-SEC-001',
        'spare_part_id' => $tyreSku->id,
        'store_id' => $storeB->id,
        'record_store_receipt' => true,
        'brand' => 'Apollo',
        'size' => '10.00R20',
        'purchase_cost' => '18000.00',
    ]);

    $balance = StoreStockBalance::query()
        ->where('store_id', $storeB->id)
        ->where('spare_part_id', $tyreSku->id)
        ->firstOrFail();
    expect((string) $balance->physical_qty)->toBe('1.000');

    $vehicleA = Vehicle::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branchA->id,
        'registration_number' => 'MH12BRA0102',
        'ownership' => VehicleOwnership::Own->value,
        'tyre_layout_id' => $ws['ctx']['vehicle']->tyre_layout_id,
        'is_active' => true,
        'current_odometer_km' => '70000.0',
    ]);
    $positionKey = $tyreService->positionsForVehicle($vehicleA)[0]['position_key'];

    expect(fn () => $tyreService->install($operatorA, $company, $branchA, $tyre, $vehicleA, $positionKey, [
        'installed_at' => '2026-12-05',
        'odometer_km' => '70000',
    ]))->toThrow(AuthorizationException::class);

    $balance->refresh();
    expect((string) $balance->physical_qty)->toBe('1.000')
        ->and($tyre->fresh()->status)->toBe(TyreStatus::InStock);
});

test('P10-SEC-001 vehicle_costs report requires FLEET_EXPENSE_VIEW', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], p10SecAddonCodes());
    /** @var Company $company */
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    $reportOnlyViewer = rbacCustomBranchPersona(
        $ctx,
        'p10-sec-report-no-expense',
        'Fleet Report Without Expense View',
        [PermissionCodes::FLEET_REPORT_VIEW],
    );

    expect(fn () => app(FleetAssetReportService::class)->build(
        $reportOnlyViewer,
        $company,
        $branch,
        'vehicle_costs',
        [],
        25,
    ))->toThrow(AuthorizationException::class);
});
