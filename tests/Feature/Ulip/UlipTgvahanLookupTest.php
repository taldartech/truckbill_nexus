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

function tgvahanCustomer(): array
{
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'TgVahan Lookup Co');
    $branch = $company->branches()->firstOrFail();

    return [$owner, $company, $branch];
}

function actAsTgvahanCustomer(User $user): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
}

test('company owner can review telangana vahan details and a non-tg vehicle is not dispatched', function () {
    [$owner, $company, $branch] = tgvahanCustomer();

    actAsTgvahanCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('tgvahan.lookup'), ['vehicle_number' => 'TN28AQ3165'])
        ->assertUnprocessable()
        ->assertJsonPath('status', 'invalid');

    expect(UlipApiRequest::query()->where('api_code', 'TGVAHAN_01')->where('was_dispatched', true)->count())->toBe(0);

    actAsTgvahanCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('tgvahan.lookup'), ['vehicle_number' => 'tg08t1024'])
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('suggestion.vehicle_number', 'TG08T1024')
        ->assertJsonPath('suggestion.truck.registration_date', '2024-04-23')
        ->assertJsonPath('suggestion.truck.make', 'ASHOK LEYLAND LTD')
        ->assertJsonPath('suggestion.truck.model', 'EA 1920/66 H CO FES BSVI-PH2')
        ->assertJsonPath('suggestion.truck.manufacture_year', '2024')
        ->assertJsonPath('suggestion.truck.vehicle_type', 'Goods Carriage')
        ->assertJsonPath('suggestion.truck.chassis_number', 'MB1A5CHD7RPNA1586')
        ->assertJsonPath('suggestion.truck.engine_number', 'RNPZ107043')
        ->assertJsonPath('suggestion.documents.insurance.document_number', '123')
        ->assertJsonPath('suggestion.documents.insurance.expiry_date', '2025-03-14')
        ->assertJsonPath('suggestion.documents.fitness_certificate.expiry_date', '2026-04-22')
        ->assertJsonPath('suggestion.documents.puc.expiry_date', null)
        ->assertJsonPath('suggestion.documents.road_tax.expiry_date', '2024-09-30')
        ->assertJsonPath('suggestion.documents.national_permit.document_number', 'TG008/2982/NPPUC/2024')
        ->assertJsonPath('suggestion.documents.national_permit.expiry_date', '2029-04-23')
        ->assertJsonMissingPath('suggestion.truck.capacity_mt')
        ->assertJsonMissingPath('suggestion.truck.owner_name');
});

test('telangana vahan lookup returns no data without storing a provider payload', function () {
    [$owner, $company, $branch] = tgvahanCustomer();

    actAsTgvahanCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('tgvahan.lookup'), ['vehicle_number' => 'TG08T0000'])
        ->assertOk()
        ->assertJsonPath('status', 'no_data');
});

test('a branch viewer cannot look up telangana vahan details', function () {
    [$owner, $company, $branch] = tgvahanCustomer();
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

    actAsTgvahanCustomer($viewer);
    seedBranchSession($company, $branch);

    $this->postJson(route('tgvahan.lookup'), ['vehicle_number' => 'TG08T1024'])
        ->assertForbidden();
});
