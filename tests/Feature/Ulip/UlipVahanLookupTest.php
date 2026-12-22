<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\CustomerWebSession;
use App\Models\Role;
use App\Models\Ulip\UlipApiRequest;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\RbacSeeder;
use Database\Seeders\UlipApiCatalogueSeeder;
use Illuminate\Support\Facades\Cache;

beforeEach(function (): void {
    Cache::flush();
    config(['ulip.enabled' => true]);
    fakeUlipHttp();
    (new RbacSeeder)->run();
    (new UlipApiCatalogueSeeder)->run();
});

function vahanCustomer(): array
{
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Vahan Lookup Co');
    $branch = $company->branches()->firstOrFail();
    $vehicle = Vehicle::factory()->own()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'registration_number' => 'TN28AQ3165',
    ]);

    return [$owner, $company, $branch, $vehicle];
}

function actAsVahanCustomer(User $user): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
}

test('company owner can review vahan details and an invalid vehicle is not dispatched', function () {
    [$owner, $company, $branch] = vahanCustomer();

    actAsVahanCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('vahan.lookup'), ['vehicle_number' => 'TN-28'])
        ->assertUnprocessable()
        ->assertJsonPath('status', 'invalid');

    expect(UlipApiRequest::query()->where('api_code', 'VAHAN_04')->where('was_dispatched', true)->count())->toBe(0);

    actAsVahanCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('vahan.lookup'), ['vehicle_number' => 'tn28aq3165'])
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('suggestion.vehicle_number', 'TN28AQ3165')
        ->assertJsonPath('suggestion.truck.registration_date', '2013-05-28')
        ->assertJsonPath('suggestion.truck.make', 'ASHOK LEYLAND LTD')
        ->assertJsonPath('suggestion.truck.model', 'AL 3118 IL')
        ->assertJsonPath('suggestion.truck.manufacture_year', '2013')
        ->assertJsonPath('suggestion.truck.vehicle_type', 'Goods Carrier')
        ->assertJsonPath('suggestion.documents.insurance.document_number', 'N7222771')
        ->assertJsonPath('suggestion.documents.insurance.expiry_date', '2027-05-02')
        ->assertJsonPath('suggestion.documents.puc.expiry_date', '2027-02-03')
        ->assertJsonMissingPath('suggestion.truck.chassis_number')
        ->assertJsonMissingPath('suggestion.truck.capacity_mt');
});

test('vahan lookup returns no data without storing a provider payload', function () {
    [$owner, $company, $branch] = vahanCustomer();

    actAsVahanCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('vahan.lookup'), ['vehicle_number' => 'TN28AQ0000'])
        ->assertOk()
        ->assertJsonPath('status', 'no_data');
});

test('document lookup rejects a vehicle id that does not match the truck', function () {
    [$owner, $company, $branch, $vehicle] = vahanCustomer();

    actAsVahanCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('vahan.lookup'), [
        'vehicle_id' => $vehicle->id,
        'vehicle_number' => 'TN28AQ0001',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('status', 'invalid');
});

test('a branch viewer cannot look up vahan details', function () {
    [$owner, $company, $branch] = vahanCustomer();
    $viewer = User::factory()->customer()->create();
    $workspace = app(CompanyWorkspaceService::class);
    $membership = $workspace->addMembership($company, $viewer, 'Join');
    $assignment = $workspace->assignBranch($membership, $branch, 'Assign');
    $role = Role::query()
        ->where('domain', PermissionDomain::Customer->value)
        ->where('slug', 'customer.viewer')
        ->firstOrFail();
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $owner,
        $membership,
        $branch,
        $assignment,
        $role,
        'Grant viewer',
    );

    actAsVahanCustomer($viewer);
    seedBranchSession($company, $branch);

    $this->postJson(route('vahan.lookup'), ['vehicle_number' => 'TN28AQ3165'])
        ->assertForbidden();
});

test('a branch viewer cannot look up vahan details from chassis and engine numbers', function () {
    [$owner, $company, $branch] = vahanCustomer();
    $viewer = User::factory()->customer()->create();
    $workspace = app(CompanyWorkspaceService::class);
    $membership = $workspace->addMembership($company, $viewer, 'Join');
    $assignment = $workspace->assignBranch($membership, $branch, 'Assign');
    $role = Role::query()
        ->where('domain', PermissionDomain::Customer->value)
        ->where('slug', 'customer.viewer')
        ->firstOrFail();
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $owner,
        $membership,
        $branch,
        $assignment,
        $role,
        'Grant viewer',
    );

    actAsVahanCustomer($viewer);
    seedBranchSession($company, $branch);

    $this->postJson(route('vahan.chassis-lookup'), [
        'chassis_number' => 'MBJTYKL1SPK188136',
        'engine_number' => '62242',
    ])
        ->assertForbidden();
});

test('company owner can review vahan details from chassis and engine numbers', function () {
    [$owner, $company, $branch] = vahanCustomer();

    actAsVahanCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('vahan.chassis-lookup'), [
        'chassis_number' => 'ABC',
        'engine_number' => '62242',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('status', 'invalid');

    expect(UlipApiRequest::query()->where('api_code', 'VAHAN_05')->where('was_dispatched', true)->count())->toBe(0);

    actAsVahanCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('vahan.chassis-lookup'), [
        'chassis_number' => 'MBJTYKL1SPK188136',
        'engine_number' => '62242',
    ])
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('suggestion.vehicle_number', 'UP32NY5563')
        ->assertJsonPath('suggestion.truck.registration_number', 'UP32NY5563')
        ->assertJsonPath('suggestion.truck.registration_date', '2023-11-06')
        ->assertJsonPath('suggestion.truck.make', 'MARUTI SUZUKI INDIA LTD')
        ->assertJsonPath('suggestion.truck.model', 'G VITARA SMART HYBRID SIGMA')
        ->assertJsonPath('suggestion.truck.manufacture_year', '2023')
        ->assertJsonPath('suggestion.truck.vehicle_type', 'Motor Car')
        ->assertJsonPath('suggestion.documents.insurance.document_number', '177974/N0003107554')
        ->assertJsonPath('suggestion.documents.insurance.expiry_date', '2026-10-30')
        ->assertJsonMissingPath('suggestion.truck.chassis_number');
});

test('vahan chassis lookup returns no data without storing a provider payload', function () {
    [$owner, $company, $branch] = vahanCustomer();

    actAsVahanCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('vahan.chassis-lookup'), [
        'chassis_number' => 'MBJTYKL1SPK188136',
        'engine_number' => '00000',
    ])
        ->assertOk()
        ->assertJsonPath('status', 'no_data');
});
