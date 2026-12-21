<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\UlipService;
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

function ewaybillCustomer(): array
{
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'E-Way Lookup Co');
    $branch = $company->branches()->firstOrFail();

    return [$owner, $company, $branch];
}

function actAsEwaybillCustomer(User $user): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
}

test('company owner can review an e-way bill and an invalid value is not dispatched', function () {
    [$owner, $company, $branch] = ewaybillCustomer();

    actAsEwaybillCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('ewaybill.lookup'), ['ewb_no' => '12345'])
        ->assertUnprocessable()
        ->assertJsonPath('status', 'invalid');

    expect(UlipApiRequest::query()->where('api_code', 'EWAYBILL_01')->where('was_dispatched', true)->count())->toBe(0);

    actAsEwaybillCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('ewaybill.lookup'), ['ewb_no' => '101000609218'])
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('bill.ewb_no', '101000609218')
        ->assertJsonPath('bill.status', 'ACT')
        ->assertJsonPath('bill.status_label', 'Active')
        ->assertJsonPath('bill.is_active', true)
        ->assertJsonPath('bill.is_expired', true)
        ->assertJsonPath('bill.can_apply_dates', false)
        ->assertJsonPath('bill.from_pincode', '301404')
        ->assertJsonPath('bill.to_pincode', '302014')
        ->assertJsonPath('bill.eway_bill_date', '29/11/2017 04:30:00 PM')
        ->assertJsonPath('bill.valid_upto', '11/12/2017 11:59:00 PM')
        ->assertJsonPath('bill.ewb_date', '2017-11-29')
        ->assertJsonPath('bill.valid_until', '2017-12-11')
        ->assertJsonPath('bill.vehicles.0.vehicle_no', 'RJ14CG4508')
        ->assertJsonPath('bill.vehicles.0.trans_mode_label', 'Road');
});

test('e-way bill lookup marks an active unexpired bill as applicable', function () {
    [$owner, $company, $branch] = ewaybillCustomer();

    actAsEwaybillCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('ewaybill.lookup'), ['ewb_no' => '101000609220'])
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('bill.status', 'ACT')
        ->assertJsonPath('bill.is_active', true)
        ->assertJsonPath('bill.is_expired', false)
        ->assertJsonPath('bill.can_apply_dates', true)
        ->assertJsonPath('bill.ewb_date', '2027-01-01')
        ->assertJsonPath('bill.valid_until', '2027-01-10');
});

test('e-way bill lookup keeps a cancelled bill visible and does not mark it applicable', function () {
    [$owner, $company, $branch] = ewaybillCustomer();

    actAsEwaybillCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('ewaybill.lookup'), ['ewb_no' => '101000609219'])
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('bill.status', 'CNL')
        ->assertJsonPath('bill.status_label', 'Cancelled')
        ->assertJsonPath('bill.is_active', false)
        ->assertJsonPath('bill.can_apply_dates', false);
});

test('e-way bill lookup reports no data for an unknown number', function () {
    [$owner, $company, $branch] = ewaybillCustomer();

    actAsEwaybillCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('ewaybill.lookup'), ['ewb_no' => '111111111111'])
        ->assertOk()
        ->assertJsonPath('status', 'no_data');
});

test('a branch viewer cannot look up an e-way bill', function () {
    [$owner, $company, $branch] = ewaybillCustomer();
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

    actAsEwaybillCustomer($viewer);
    seedBranchSession($company, $branch);

    $this->postJson(route('ewaybill.lookup'), ['ewb_no' => '101000609218'])
        ->assertForbidden();
});

test('customer e-way bill lookup stays blocked in production until authorized', function () {
    [$owner] = ewaybillCustomer();

    config([
        'app.env' => 'production',
        'ulip.production_enabled' => true,
        'ulip.ewaybill_lookup_purpose_enabled' => false,
        'ulip.username' => 'staging-probe-user',
        'ulip.password' => 'staging-probe-password',
        'ulip.base_url' => 'https://www.ulipstaging.dpiit.gov.in',
    ]);

    $result = app(UlipService::class)->ewaybill01(
        new UlipExecutionContext(
            user: $owner,
            consumerType: UlipConsumerType::Workspace,
            purpose: 'business_ewaybill_lookup',
            correlationId: 'ewaybill-prod',
        ),
        '101000609218',
    );

    expect($result->status)->toBe(UlipResultStatus::PurposeRejected)
        ->and($result->wasDispatched)->toBeFalse();
});

test('an internal user cannot call the workspace e-way bill lookup route', function () {
    $admin = User::factory()->internal()->superAdmin()->create();

    $this->actingAs($admin)
        ->postJson(route('ewaybill.lookup'), ['ewb_no' => '101000609218'])
        ->assertForbidden();
});
