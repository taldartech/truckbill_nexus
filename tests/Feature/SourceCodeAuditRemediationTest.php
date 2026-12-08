<?php

declare(strict_types=1);

require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../Support/PlatformSupportTicketHelpers.php';
require_once __DIR__.'/../Support/RbacPersonaHelpers.php';

use App\Domains\Broker\Voucher\VoucherPaymentService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Crm\Enums\SupportTicketStatus as CrmSupportTicketStatus;
use App\Domains\Crm\Exceptions\CrmDomainException;
use App\Domains\Crm\SupportTicketService as CrmSupportTicketService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleetAssets\Enums\WorkshopType;
use App\Domains\OwnFleetAssets\Workshop\JobCardService;
use App\Domains\OwnFleetAssets\Workshop\WorkshopService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\PermissionMasterService;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Support\Enums\SupportTicketSource;
use App\Domains\Support\SupportTicketService;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\SupportCategorySeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new SupportCategorySeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('AUD-SUP-001 CRM routes cannot show or mutate non-crm_compat platform tickets', function (): void {
    platformSupportTestBootstrap();

    $ctx = platformSupportIsolatedCompany();
    $branchTicket = app(SupportTicketService::class)->createCustomerTicket(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
        SupportTicketSource::Branch,
        [
            'category_id' => platformSupportCategory()->id,
            'subject' => 'Branch customer ticket',
            'description' => 'Must stay outside CRM dual path',
            'priority' => 'normal',
        ],
    );

    $sa = User::factory()->superAdmin()->create([
        'password' => Hash::make('sa-secret'),
    ]);
    $crmOnly = User::factory()->internal()->create([
        'password' => Hash::make('crm-only-secret'),
    ]);
    $role = app(PermissionMasterService::class)->createRole($sa, [
        'domain' => PermissionDomain::Internal->value,
        'name' => 'CRM Dual Path Audit',
        'slug' => 'internal.crm_dual_path_audit',
        'description' => 'CRM without platform support manage',
    ]);
    foreach ([
        PermissionCodes::INTERNAL_CRM_VIEW,
        PermissionCodes::INTERNAL_CRM_CREATE,
        PermissionCodes::INTERNAL_CRM_EDIT,
        PermissionCodes::INTERNAL_CRM_MANAGE,
    ] as $code) {
        $permission = Permission::query()->where('code', $code)->firstOrFail();
        app(PermissionMasterService::class)->assignPermissionToRole($sa, $role, $permission, 'Grant '.$code);
    }
    app(RoleAssignmentService::class)->assignInternalRole($sa, $crmOnly, $role, 'Assign CRM dual-path role');

    $this->actingAs($crmOnly)
        ->get(route('admin.crm.tickets.show', $branchTicket))
        ->assertNotFound();

    $this->actingAs($crmOnly)
        ->post(route('admin.crm.tickets.transition', $branchTicket), [
            'status' => CrmSupportTicketStatus::InProgress->value,
            'remark' => 'Should not mutate branch ticket',
        ])
        ->assertNotFound();

    expect(fn () => app(CrmSupportTicketService::class)->transition(
        $crmOnly,
        $branchTicket,
        CrmSupportTicketStatus::InProgress,
        'Service path must also reject',
    ))->toThrow(CrmDomainException::class, 'CRM compatibility');

    expect($branchTicket->fresh()->status->value)->toBe('open');
});

test('AUD-FLEET-001 branch-restricted operator cannot show print or pdf foreign-branch job card', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], [
        'vehicle_documents',
        'tyre',
        'battery',
        'vehicle_maintenance',
        'spare_parts_store',
        'workshop_job_cards',
    ]);
    /** @var User $owner */
    $owner = $ctx['owner'];
    $company = $ctx['company'];
    $branchA = $ctx['branch'];

    tripGrantMany('customer.operator', [
        PermissionCodes::FLEET_MAINTENANCE_VIEW,
        PermissionCodes::FLEET_JOB_CARD_MANAGE,
    ]);

    $workspace = app(CompanyWorkspaceService::class);
    $this->actingAs($owner);
    $branchB = $workspace->createBranch($company, 'Audit Branch B', 'Audit second branch', ['code' => 'AUD-B']);

    $operatorA = User::factory()->customer()->create(['password' => Hash::make('audit-op-a')]);
    $membership = $workspace->addMembership($company, $operatorA, 'Join audit operator');
    $assignment = $workspace->assignBranch($membership, $branchA, 'Assign Branch A only');
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $owner,
        $membership,
        $branchA,
        $assignment,
        Role::query()
            ->where('slug', 'customer.operator')
            ->where('domain', PermissionDomain::Customer->value)
            ->firstOrFail(),
        'Grant Branch A operator',
    );

    $vendorB = app(PartyService::class)->create(
        $owner,
        $company,
        $branchB,
        ['name' => 'Audit Vendor B', 'contact_person' => 'Vendor B', 'contact_number' => '9800333003'],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );
    $workshopB = app(WorkshopService::class)->create($owner, $company, $branchB, [
        'code' => 'WS-AUD-B',
        'name' => 'Audit Workshop B',
        'workshop_type' => WorkshopType::External->value,
        'vendor_party_id' => $vendorB->id,
    ]);

    $vehicleB = Vehicle::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branchB->id,
        'registration_number' => 'MH12AUD0101',
        'ownership' => VehicleOwnership::Own->value,
        'tyre_layout_id' => $ctx['vehicle']->tyre_layout_id,
        'is_active' => true,
        'current_odometer_km' => '50000.0',
    ]);

    $jobCardB = app(JobCardService::class)->create($owner, $company, $branchB, [
        'vehicle_id' => $vehicleB->id,
        'workshop_id' => $workshopB->id,
        'reported_issues' => 'Confidential Branch B job',
        'opening_odometer_km' => '50000',
    ]);

    rbacHttpAs($operatorA, ['company' => $company, 'branch' => $branchA]);
    $this->get(route('branch.fleet.job-cards.show', [$jobCardB]))->assertForbidden();

    rbacHttpAs($operatorA, ['company' => $company, 'branch' => $branchA]);
    $this->get(route('branch.fleet.job-cards.print', [$jobCardB]))->assertForbidden();

    rbacHttpAs($operatorA, ['company' => $company, 'branch' => $branchA]);
    $this->get(route('branch.fleet.job-cards.pdf', [$jobCardB]))->assertForbidden();
});

test('AUD-FIN-001 voucher payment amount normalization rejects float drift paths and non-numeric input', function (): void {
    $service = app(VoucherPaymentService::class);
    $method = new ReflectionMethod(VoucherPaymentService::class, 'validatedLineAmounts');
    $method->setAccessible(true);

    $amounts = $method->invoke($service, [
        ['lorry_hire_id' => '00000000-0000-0000-0000-000000000001', 'amount' => '1234567890123.45'],
        ['lorry_hire_id' => '00000000-0000-0000-0000-000000000002', 'amount' => '10.005'],
    ]);

    expect($amounts)->toBe(['1234567890123.45', '10.01']);

    expect(fn () => $method->invoke($service, [
        ['lorry_hire_id' => '00000000-0000-0000-0000-000000000003', 'amount' => 'not-a-number'],
    ]))->toThrow(ValidationException::class);
});
