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

function echallanCustomer(): array
{
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Echallan Lookup Co');
    $branch = $company->branches()->firstOrFail();

    return [$owner, $company, $branch];
}

function actAsEchallanCustomer(User $user): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
}

test('company owner can review e-challan details and an invalid vehicle is not dispatched', function () {
    [$owner, $company, $branch] = echallanCustomer();

    actAsEchallanCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('echallan.lookup'), ['vehicle_number' => 'KL-15'])
        ->assertUnprocessable()
        ->assertJsonPath('status', 'invalid');

    expect(UlipApiRequest::query()->where('api_code', 'ECHALLAN_01')->where('was_dispatched', true)->count())->toBe(0);

    actAsEchallanCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('echallan.lookup'), ['vehicle_number' => 'kl150000'])
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('result.vehicle_number', 'KL150000')
        ->assertJsonPath('result.pending.0.challan_no', 'KL548476230713105383')
        ->assertJsonPath('result.pending.0.dl_no', 'KL0120230001234')
        ->assertJsonPath('result.disposed.0.challan_no', 'KL48648220311113821');

    actAsEchallanCustomer($owner);
    seedBranchSession($company, $branch);
    $this->postJson(route('echallan.lookup'), ['vehicle_number' => 'KL07CD9999'])
        ->assertOk()
        ->assertJsonPath('status', 'no_data');
});

test('a branch viewer cannot look up e-challan details', function () {
    [$owner, $company, $branch] = echallanCustomer();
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

    actAsEchallanCustomer($viewer);
    seedBranchSession($company, $branch);

    $this->postJson(route('echallan.lookup'), ['vehicle_number' => 'KL150000'])
        ->assertForbidden();
});
