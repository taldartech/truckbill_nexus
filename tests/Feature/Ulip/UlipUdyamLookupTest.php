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
use App\Models\State;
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

function udyamCustomer(): array
{
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Udyam Lookup Co');
    $branch = $company->branches()->firstOrFail();

    return [$owner, $company, $branch];
}

function actAsUdyamCustomer(User $user): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
}

test('company owner can review a udyam number and an invalid value is not dispatched', function () {
    [$owner, $company, $branch] = udyamCustomer();
    $state = State::query()->where('country_code', 'IN')->where('code', 'AP')->first()
        ?? State::query()->create([
            'name' => 'Andhra Pradesh',
            'code' => 'AP',
            'gst_code' => '37',
            'country_code' => 'IN',
            'is_active' => true,
        ]);

    actAsUdyamCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('udyam.lookup'), ['udyam_no' => 'not-valid'])
        ->assertUnprocessable()
        ->assertJsonPath('status', 'invalid');

    expect(UlipApiRequest::query()->where('api_code', 'UDYAM_01')->where('was_dispatched', true)->count())->toBe(0);

    actAsUdyamCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('udyam.lookup'), ['udyam_no' => 'udyam-ap-01-0019566'])
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('suggestion.udyam_no', 'UDYAM-AP-01-0019566')
        ->assertJsonPath('suggestion.enterprise_name', 'SHRI DEVARAKONDA VENKATESH')
        ->assertJsonPath('suggestion.owner_name', 'SHRI DEVARAKONDA VENKATESH')
        ->assertJsonPath('suggestion.email', 'sv.netcentre143@gmail.com')
        ->assertJsonPath('suggestion.address', '4/440, Tarimela, 515611')
        ->assertJsonPath('suggestion.pincode', '515611')
        ->assertJsonPath('suggestion.state_id', $state->id)
        ->assertJsonPath('suggestion.enterprise_type', 'Micro')
        ->assertJsonMissingPath('suggestion.gender')
        ->assertJsonMissingPath('suggestion.social_category');

    actAsUdyamCustomer($owner);
    seedBranchSession($company, $branch);
    $this->postJson(route('udyam.lookup'), ['udyam_no' => 'UDYAM-AP-01-0000001'])
        ->assertOk()
        ->assertJsonPath('status', 'no_data');

    actAsUdyamCustomer($owner);
    seedBranchSession($company, $branch);
    $this->postJson(route('udyam.lookup'), ['udyam_no' => 'UDYAM-AP-01-0099999'])
        ->assertOk()
        ->assertJsonPath('status', 'error');
});

test('a company owner can look up a udyam number before a company session exists', function () {
    $owner = User::factory()->customer()->create();

    actAsUdyamCustomer($owner);

    $this->postJson(route('udyam.lookup'), ['udyam_no' => 'UDYAM-AP-01-0019566'])
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('suggestion.enterprise_name', 'SHRI DEVARAKONDA VENKATESH')
        ->assertJsonPath('suggestion.pincode', '515611');
});

test('udyam lookup rejects a client-supplied company id', function () {
    [$owner, $company] = udyamCustomer();

    actAsUdyamCustomer($owner);

    $this->postJson(route('udyam.lookup'), [
        'udyam_no' => 'UDYAM-AP-01-0019566',
        'company_id' => $company->id,
    ])
        ->assertForbidden();
});

test('a branch viewer cannot look up a udyam number', function () {
    [$owner, $company, $branch] = udyamCustomer();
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

    actAsUdyamCustomer($viewer);
    seedBranchSession($company, $branch);

    $this->postJson(route('udyam.lookup'), ['udyam_no' => 'UDYAM-AP-01-0019566'])
        ->assertForbidden();
});

test('customer udyam lookup stays blocked in production until authorized', function () {
    [$owner] = udyamCustomer();

    config([
        'app.env' => 'production',
        'ulip.production_enabled' => true,
        'ulip.udyam_verification_purpose_enabled' => false,
        'ulip.username' => 'staging-probe-user',
        'ulip.password' => 'staging-probe-password',
        'ulip.base_url' => 'https://www.ulipstaging.dpiit.gov.in',
    ]);

    $result = app(UlipService::class)->udyam01(
        new UlipExecutionContext(
            user: $owner,
            consumerType: UlipConsumerType::Workspace,
            purpose: 'business_udyam_verification',
            correlationId: 'udyam-prod',
        ),
        'UDYAM-AP-01-0019566',
    );

    expect($result->status)->toBe(UlipResultStatus::PurposeRejected)
        ->and($result->wasDispatched)->toBeFalse();
});

test('an internal user cannot call the workspace udyam lookup route', function () {
    $admin = User::factory()->internal()->superAdmin()->create();

    $this->actingAs($admin)
        ->postJson(route('udyam.lookup'), ['udyam_no' => 'UDYAM-AP-01-0019566'])
        ->assertForbidden();
});
