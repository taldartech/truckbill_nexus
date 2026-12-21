<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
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
    config([
        'ulip.enabled' => true,
        'inertia.ssr.enabled' => false,
    ]);
    fakeUlipHttp();
    (new RbacSeeder)->run();
    (new UlipApiCatalogueSeeder)->run();
});

function sarathiCustomer(): array
{
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'SARATHI Lookup Co');
    $branch = $company->branches()->firstOrFail();

    return [$owner, $company, $branch];
}

function actAsSarathiCustomer(User $user): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
}

test('company owner can review a driving licence by number and an invalid value is not dispatched', function () {
    [$owner, $company, $branch] = sarathiCustomer();

    actAsSarathiCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('sarathi.lookup'), ['dl_number' => ''])
        ->assertUnprocessable();

    expect(UlipApiRequest::query()->where('api_code', 'SARATHI_02')->where('was_dispatched', true)->count())->toBe(0);

    actAsSarathiCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('sarathi.lookup'), ['dl_number' => 'UP9620110001440'])
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('licence.dl_number', 'UP9620110001440')
        ->assertJsonPath('licence.holder_name', 'RAMSANEHI')
        ->assertJsonPath('licence.status_label', 'Active')
        ->assertJsonPath('licence.is_active', true)
        ->assertJsonPath('licence.transport_valid_to', '2028-02-16')
        ->assertJsonPath('licence.non_transport_valid_to', '2031-04-27')
        ->assertJsonPath('licence.valid_until', '2031-04-27')
        ->assertJsonPath('licence.vehicle_classes.1.description', 'LIGHT MOTOR VEHICLE')
        ->assertJsonPath('licence.source', 'SARATHI_02');
});

test('company owner can review a driving licence with date of birth', function () {
    [$owner, $company, $branch] = sarathiCustomer();

    actAsSarathiCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('sarathi.lookup'), [
        'dl_number' => 'GJ04 20120005008',
        'dob' => '1987-05-26',
        'with_dob' => true,
    ])
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('licence.holder_name', 'RAMSANEHI')
        ->assertJsonPath('licence.dob', '1987-05-26')
        ->assertJsonPath('licence.source', 'SARATHI_01')
        ->assertJsonPath('licence.vehicle_classes.0.description', 'LIGHT MOTOR VEHICLE');
});

test('company owner can review a telangana driving licence and masked fields are omitted', function () {
    [$owner, $company, $branch] = sarathiCustomer();
    $geography = geographyIdsFor('Telangana', 'Hyderabad');

    actAsSarathiCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('sarathi.lookup'), [
        'dl_number' => 'AP01120130018301',
        'telangana' => true,
        'with_dob' => true,
        'dob' => '1987-05-26',
    ])
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('licence.dl_number', 'AP01120130018301')
        ->assertJsonPath('licence.holder_name', null)
        ->assertJsonPath('licence.dob', null)
        ->assertJsonPath('licence.mobile', null)
        ->assertJsonPath('licence.address', '29-4851/3 RAJAMPET COLONY,SECENDERABAD,502001')
        ->assertJsonPath('licence.state_id', $geography['state_id'])
        ->assertJsonPath('licence.state_name', 'Telangana')
        ->assertJsonPath('licence.city_id', $geography['city_id'])
        ->assertJsonPath('licence.city_name', 'Hyderabad')
        ->assertJsonPath('licence.status_label', 'APPROVED')
        ->assertJsonPath('licence.is_active', true)
        ->assertJsonPath('licence.transport_valid_to', '2027-09-25')
        ->assertJsonPath('licence.valid_until', '2027-09-25')
        ->assertJsonPath('licence.source', 'TGSARATHI_01');

    expect(UlipApiRequest::query()->where('api_code', 'TGSARATHI_01')->where('was_dispatched', true)->count())->toBe(1)
        ->and(UlipApiRequest::query()->where('api_code', 'SARATHI_01')->where('was_dispatched', true)->count())->toBe(0);
});

test('driving licence lookup reports no data for an unknown number', function () {
    [$owner, $company, $branch] = sarathiCustomer();

    actAsSarathiCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('sarathi.lookup'), ['dl_number' => 'MH1420990000001'])
        ->assertOk()
        ->assertJsonPath('status', 'no_data');
});

test('party and driver master pages share driving licence lookup when ulip is enabled', function () {
    [$owner, $company, $branch] = sarathiCustomer();

    actAsSarathiCustomer($owner);
    seedBranchSession($company, $branch);

    $party = app(PartyService::class)->create(
        actor: $owner,
        company: $company,
        branch: null,
        attributes: [
            'name' => 'Party Driver',
            'contact_number' => '9123456780',
        ],
        roles: [[
            'role' => PartyRoleType::Driver->value,
            'attributes' => ['driver_type' => 'temporary'],
        ]],
    );

    actAsSarathiCustomer($owner);
    seedBranchSession($company, $branch);

    $this->get(route('branch.parties.create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/masters/parties/form')
            ->where('mode', 'create')
            ->where('ulip.features.sarathi_lookup', true)
            ->where('ulip.features.tgsarathi_lookup', true)
            ->missing('driverMasterContext'));

    actAsSarathiCustomer($owner);
    seedBranchSession($company, $branch);

    $this->get(route('branch.parties.edit', $party))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/masters/parties/form')
            ->where('mode', 'edit')
            ->where('ulip.features.sarathi_lookup', true)
            ->where('ulip.features.tgsarathi_lookup', true)
            ->missing('driverMasterContext'));

    actAsSarathiCustomer($owner);
    seedBranchSession($company, $branch);

    $this->get(route('branch.drivers.create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('ulip.features.sarathi_lookup', true)
            ->where('ulip.features.tgsarathi_lookup', true));
});

test('a branch viewer cannot look up a driving licence', function () {
    [$owner, $company, $branch] = sarathiCustomer();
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

    actAsSarathiCustomer($viewer);
    seedBranchSession($company, $branch);

    $this->postJson(route('sarathi.lookup'), ['dl_number' => 'UP9620110001440'])
        ->assertForbidden();
});

test('customer driving licence verification stays blocked in production until authorized', function () {
    [$owner] = sarathiCustomer();

    config([
        'app.env' => 'production',
        'ulip.production_enabled' => true,
        'ulip.sarathi_verification_purpose_enabled' => false,
        'ulip.username' => 'staging-probe-user',
        'ulip.password' => 'staging-probe-password',
        'ulip.base_url' => 'https://www.ulipstaging.dpiit.gov.in',
    ]);

    $result = app(UlipService::class)->sarathi02(
        new UlipExecutionContext(
            user: $owner,
            consumerType: UlipConsumerType::Workspace,
            purpose: 'business_sarathi_verification',
            correlationId: 'sarathi-prod',
        ),
        'UP9620110001440',
    );

    expect($result->status)->toBe(UlipResultStatus::PurposeRejected)
        ->and($result->wasDispatched)->toBeFalse();
});
