<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\Enums\BranchGstMode;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Models\Branch;
use App\Models\State;
use App\Models\User;
use App\Support\Audit\AuditEntry;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Workspace\WorkspaceSession;
use Database\Seeders\IndiaGeographySeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    TenantContextHolder::clear();
    $this->seed(IndiaGeographySeeder::class);
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function loginOwnerProfileCustomer(User $user, string $password = 'owner-secret'): TestResponse
{
    if (auth()->check()) {
        test()->post(route('logout'));
    }

    $response = test()->post(route('login.store'), [
        'email' => $user->email,
        'password' => $password,
    ]);
    $response->assertRedirect();
    foreach ($response->headers->getCookies() as $cookie) {
        test()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }

    return $response;
}

test('owner can update branch profile including geography and gst mode', function (): void {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Branch Profile Co');
    /** @var Branch $branch */
    $branch = app(CompanyWorkspaceService::class)->createBranch(
        $company,
        'Ops Branch',
        'Initial create',
        [
            'is_head_office' => false,
            'gst_mode' => BranchGstMode::InheritCompany,
        ],
    );

    $state = State::query()->where('code', 'MH')->firstOrFail();
    $city = $state->cities()->where('is_active', true)->firstOrFail();

    loginOwnerProfileCustomer($owner);

    $this->post(route('owner.companies.branches.update', ['company' => $company, 'branch' => $branch]), [
        'name' => 'Ops Branch Updated',
        'remark' => 'Complete profile',
        'contact_number' => '9876543210',
        'is_head_office' => '0',
        'address' => '12 Warehouse Road',
        'state_id' => $state->id,
        'city_id' => $city->id,
        'pin' => '400001',
        'gst_mode' => 'independent',
        'gst_registration_type' => GstRegistrationType::Regular->value,
        'tax_liability' => TaxLiability::Fcm->value,
        'gstin' => '27AAAAA0000A1Z5',
    ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('owner.companies.branches.show', ['company' => $company, 'branch' => $branch]));

    expect(session(WorkspaceSession::COMPANY_KEY))->toBeNull();

    $this->get(route('owner.companies.branches.show', ['company' => $company, 'branch' => $branch]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/branches/show')
            ->where('branch.name', 'Ops Branch Updated')
            ->where('branch.gst_mode', 'independent')
            ->where('branch.gstin', '27AAAAA0000A1Z5'));

    $branch->refresh();

    expect($branch->name)->toBe('Ops Branch Updated')
        ->and($branch->contact_number)->toBe('9876543210')
        ->and($branch->address)->toBe('12 Warehouse Road')
        ->and($branch->state_id)->toBe($state->id)
        ->and($branch->city_id)->toBe($city->id)
        ->and($branch->state)->toBe($state->name)
        ->and($branch->city)->toBe($city->name)
        ->and($branch->gst_mode)->toBe(BranchGstMode::Independent)
        ->and($branch->gst_registration_type)->toBe(GstRegistrationType::Regular)
        ->and($branch->tax_liability)->toBe(TaxLiability::Fcm)
        ->and($branch->gstin)->toBe('27AAAAA0000A1Z5')
        ->and(AuditEntry::query()
            ->where('company_id', $company->id)
            ->where('subject_type', Branch::class)
            ->where('subject_id', $branch->id)
            ->exists())->toBeTrue();
});
