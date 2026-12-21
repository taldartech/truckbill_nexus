<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\Exceptions\PartyDomainException;
use App\Domains\Master\Party\PartyService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\Enquiry;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\Role;
use App\Models\User;
use App\Support\Audit\AuditEntry;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

function actingAsCustomer(User $user): void
{
    // Flush session so Customer single-session claim can rebind for the new actor.
    test()->flushSession();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
}

beforeEach(function () {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

function partyCustomerRole(string $slug): Role
{
    return Role::query()
        ->where('domain', PermissionDomain::Customer->value)
        ->where('slug', $slug)
        ->firstOrFail();
}

function partyWorkspace(): array
{
    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);

    $owner = User::factory()->customer()->create(['password' => Hash::make('owner-secret')]);
    $company = $workspace->createCompany($owner, 'Party Co');
    $branch = $company->branches()->firstOrFail();

    $member = User::factory()->customer()->create(['password' => Hash::make('member-secret')]);
    $membership = $workspace->addMembership($company, $member, 'Join');
    $memberAssignment = $workspace->assignBranch($membership, $branch, 'Assign');
    $rbac->assignCustomerBranchRole(
        $owner,
        $membership,
        $branch,
        $memberAssignment,
        partyCustomerRole('customer.admin'),
        'Grant admin',
    );

    $viewer = User::factory()->customer()->create(['password' => Hash::make('viewer-secret')]);
    $viewerMembership = $workspace->addMembership($company, $viewer, 'Join viewer');
    $viewerAssignment = $workspace->assignBranch($viewerMembership, $branch, 'Assign viewer');
    $rbac->assignCustomerBranchRole(
        $owner,
        $viewerMembership,
        $branch,
        $viewerAssignment,
        partyCustomerRole('customer.viewer'),
        'Grant viewer',
    );

    $otherOwner = User::factory()->customer()->create();
    $otherCompany = $workspace->createCompany($otherOwner, 'Other Co');
    $otherBranch = $otherCompany->branches()->firstOrFail();

    return compact('owner', 'company', 'branch', 'member', 'viewer', 'otherOwner', 'otherCompany', 'otherBranch');
}

test('owner can create multi-role party and retain role details on removal', function () {
    ['owner' => $owner, 'company' => $company] = partyWorkspace();
    $this->actingAs($owner);

    $party = app(PartyService::class)->create(
        actor: $owner,
        company: $company,
        branch: null,
        attributes: [
            'name' => 'Acme Traders',
            'contact_person' => 'Acme Desk',
            'contact_number' => '9876543210',
            'state' => 'Maharashtra',
            'city' => 'Pune',
        ],
        roles: [
            ['role' => PartyRoleType::Customer->value, 'attributes' => []],
            ['role' => PartyRoleType::GeneralVendor->value, 'attributes' => []],
        ],
    );

    expect($party->roles)->toHaveCount(2)
        ->and($party->branch_id)->toBeNull();

    $vendor = $party->roles()->where('role', PartyRoleType::GeneralVendor->value)->firstOrFail();
    app(PartyService::class)->update(
        $owner,
        $party,
        [],
        'Remove vendor role',
        [['role' => PartyRoleType::Customer->value, 'attributes' => []]],
    );

    expect($vendor->fresh()->deactivated_at)->not->toBeNull()
        ->and($vendor->fresh()->role_attributes)->toBeArray()
        ->and($party->roles()->whereNull('deactivated_at')->count())->toBe(1)
        ->and(AuditEntry::query()->where('subject_id', $vendor->id)->where('remark', 'Remove vendor role')->exists())->toBeTrue();
});

test('party endpoints enforce permissions and hide cross-company records', function () {
    [
        'owner' => $owner,
        'company' => $company,
        'branch' => $branch,
        'member' => $member,
        'viewer' => $viewer,
        'otherCompany' => $otherCompany,
        'otherBranch' => $otherBranch,
    ] = partyWorkspace();

    actingAsCustomer($member);
    seedBranchSession($company, $branch);
    $this->postJson(route('branch.parties.store'), [
        'name' => 'Branch Party',
        'contact_number' => '9999999999',
        'state' => 'Gujarat',
        'city' => 'Surat',
        'roles' => [
            ['role' => 'customer', 'attributes' => []],
        ],
    ])->assertCreated();

    actingAsCustomer($viewer);
    seedBranchSession($company, $branch);
    $this->postJson(route('branch.parties.store'), [
        'name' => 'Denied',
        'roles' => [['role' => 'customer', 'attributes' => []]],
    ])->assertForbidden();

    $partyId = Party::query()->where('company_id', $company->id)->value('id');

    expect(fn () => app(PartyService::class)->search($member, $otherCompany, $otherBranch))
        ->toThrow(PartyDomainException::class);

    actingAsCustomer($owner);
    seedBranchSession($company, $branch);
    $this->getJson(route('branch.parties.index').'?q=Branch')
        ->assertOk()
        ->assertJsonPath('data.0.name', 'Branch Party');

    expect(Party::query()->where('company_id', $otherCompany->id)->whereKey($partyId)->exists())->toBeFalse();
});

test('party store rejects a contact number that is not a ten digit mobile', function () {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = partyWorkspace();
    actingAsCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('branch.parties.store'), [
        'name' => 'Short Mobile Party',
        'contact_number' => '98765',
        'roles' => [['role' => 'customer', 'attributes' => []]],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['contact_number' => 'Enter a valid 10-digit mobile number.']);

    expect(Party::query()->where('name', 'Short Mobile Party')->exists())->toBeFalse();
});

test('transporter role requires approved fields', function () {
    ['owner' => $owner, 'company' => $company] = partyWorkspace();
    $this->actingAs($owner);

    expect(fn () => app(PartyService::class)->create(
        actor: $owner,
        company: $company,
        branch: null,
        attributes: ['name' => 'Truck Co', 'contact_number' => '9000000000', 'state' => 'MH', 'city' => 'Nagpur'],
        roles: [['role' => PartyRoleType::Transporter->value, 'attributes' => ['pan' => 'ABCDE1234F']]],
    ))->toThrow(ValidationException::class);
});

test('json party store returns option payload for quick create', function () {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = partyWorkspace();
    actingAsCustomer($owner);
    seedBranchSession($company, $branch);

    $response = $this->postJson(route('branch.parties.store'), [
        'name' => 'Quick Customer',
        'contact_number' => '9888777666',
        'state' => 'Maharashtra',
        'city' => 'Pune',
        'roles' => [
            ['role' => 'customer', 'attributes' => []],
        ],
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.name', 'Quick Customer')
        ->assertJsonStructure([
            'data' => ['id', 'name', 'contact_number', 'city', 'state'],
        ]);
});

test('edit adds roles and blocks removing a role that existing records depend on', function () {
    ['owner' => $owner, 'company' => $company] = partyWorkspace();
    $this->actingAs($owner);
    $service = app(PartyService::class);

    $party = $service->create(
        actor: $owner,
        company: $company,
        branch: null,
        attributes: ['name' => 'Linked Customer', 'contact_number' => '9876500000', 'state' => 'Maharashtra', 'city' => 'Pune'],
        roles: [['role' => PartyRoleType::Customer->value, 'attributes' => []]],
    );
    Enquiry::factory()->create(['company_id' => $company->id, 'customer_party_id' => $party->id]);

    $service->update($owner, $party, ['contact_person' => 'Linked Desk'], 'Add vendor', [
        ['role' => PartyRoleType::Customer->value, 'attributes' => []],
        ['role' => PartyRoleType::GeneralVendor->value, 'attributes' => []],
    ]);
    expect($party->roles()->whereNull('deactivated_at')->pluck('role')->sort()->values()->all())
        ->toBe(['customer', 'general_vendor']);

    try {
        $service->update($owner, $party, [], 'Drop customer', [
            ['role' => PartyRoleType::GeneralVendor->value, 'attributes' => []],
        ]);
        $this->fail('Expected the dependent customer role to be protected.');
    } catch (ValidationException $e) {
        expect($e->errors()['roles'][0])->toContain('Customer role cannot be removed')
            ->toContain('enquiries');
    }

    expect($party->roles()->where('role', 'customer')->value('deactivated_at'))->toBeNull()
        ->and(AuditEntry::query()->where('subject_type', PartyRole::class)->where('remark', 'Add vendor')->exists())->toBeTrue();
});

test('edit requires at least one role when roles are submitted', function () {
    ['owner' => $owner, 'company' => $company] = partyWorkspace();
    $this->actingAs($owner);

    $party = app(PartyService::class)->create(
        actor: $owner,
        company: $company,
        branch: null,
        attributes: ['name' => 'Solo', 'contact_number' => '9876511111', 'state' => 'Maharashtra', 'city' => 'Pune'],
        roles: [['role' => PartyRoleType::Customer->value, 'attributes' => []]],
    );

    expect(fn () => app(PartyService::class)->update($owner, $party, [], 'Clear roles', []))
        ->toThrow(ValidationException::class);
});

test('standalone party role endpoints are removed', function () {
    expect(Route::has('branch.parties.roles.assign'))->toBeFalse()
        ->and(Route::has('branch.parties.roles.remove'))->toBeFalse();
});
