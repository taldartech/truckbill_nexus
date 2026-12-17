<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Ulip\Client\UlipClient;
use App\Domains\Ulip\Contracts\UlipTransport;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\DTOs\UlipHttpResponse;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Gateway\UlipGateway;
use App\Models\CustomerWebSession;
use App\Models\Role;
use App\Models\State;
use App\Models\Ulip\UlipApiRequest;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Database\Seeders\UlipApiCatalogueSeeder;
use Illuminate\Support\Facades\Redis;

beforeEach(function (): void {
    Redis::flushdb();
    config(['ulip.enabled' => true]);
    (new RbacSeeder)->run();
    (new UlipApiCatalogueSeeder)->run();
});

function gstCustomer(): array
{
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'GST Lookup Co');
    $branch = $company->branches()->firstOrFail();

    return [$owner, $company, $branch];
}

function actAsGstCustomer(User $user): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
}

test('company owner can review a gstin and an invalid value is not dispatched', function () {
    [$owner, $company, $branch] = gstCustomer();
    $state = State::query()->where('country_code', 'IN')->where('gst_code', '06')->first()
        ?? State::query()->create([
            'name' => 'Haryana',
            'code' => 'HR',
            'gst_code' => '06',
            'country_code' => 'IN',
            'is_active' => true,
        ]);

    actAsGstCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('gstin.lookup'), ['gstin' => 'not-valid'])
        ->assertUnprocessable()
        ->assertJsonPath('status', 'invalid');

    expect(UlipApiRequest::query()->where('api_code', 'GST_01')->where('was_dispatched', true)->count())->toBe(0);

    actAsGstCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('gstin.lookup'), ['gstin' => '06aaxcs8821m1zf'])
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('suggestion.gstin', '06AAXCS8821M1ZF')
        ->assertJsonPath('suggestion.legal_name', 'SAVADIKA RETAIL PRIVATE LIMITED')
        ->assertJsonPath('suggestion.pan', 'AAXCS8821M')
        ->assertJsonPath('suggestion.gst_registration_type', 'regular')
        ->assertJsonPath('suggestion.state_id', $state->id)
        ->assertJsonPath('suggestion.city_id', null)
        ->assertJsonPath('suggestion.is_active', true);

    actAsGstCustomer($owner);
    seedBranchSession($company, $branch);
    $this->postJson(route('gstin.lookup'), ['gstin' => '29ABCDE1234F1Z5'])
        ->assertOk()
        ->assertJsonPath('status', 'no_data');

    actAsGstCustomer($owner);
    seedBranchSession($company, $branch);
    $this->postJson(route('gstin.lookup'), ['gstin' => '07AABCU9603R1ZM'])
        ->assertOk()
        ->assertJsonPath('suggestion.is_active', false)
        ->assertJsonPath('suggestion.registration_status', 'Cancelled');

    actAsGstCustomer($owner);
    seedBranchSession($company, $branch);
    $this->postJson(route('gstin.lookup'), ['gstin' => '27AAPFU0939F1ZV'])
        ->assertOk()
        ->assertJsonPath('status', 'error');
});

test('a branch viewer cannot look up a gstin and cannot run mca', function () {
    [$owner, $company, $branch] = gstCustomer();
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

    actAsGstCustomer($viewer);
    seedBranchSession($company, $branch);

    $this->postJson(route('gstin.lookup'), ['gstin' => '06AAXCS8821M1ZF'])
        ->assertForbidden();

    actAsGstCustomer($viewer);
    seedBranchSession($company, $branch);
    $this->postJson(route('admin.ulip.mca.company'), ['cin' => 'U01100AP2018PTC107442'])
        ->assertForbidden();

    $mca = app(UlipGateway::class)->execute(
        new UlipExecutionContext(
            user: $viewer,
            consumerType: UlipConsumerType::Crm,
            purpose: 'internal_lead_identification',
            correlationId: 'mca-blocked',
            companyId: $company->id,
            branchId: $branch->id,
        ),
        'MCA_03',
        ['cin' => 'U01100AP2018PTC107442'],
    );

    expect($mca->status)->toBe(UlipResultStatus::AccessDenied)
        ->and($mca->wasDispatched)->toBeFalse();
});

test('customer gst verification stays blocked in production until authorized', function () {
    [$owner] = gstCustomer();

    config([
        'app.env' => 'production',
        'ulip.production_enabled' => true,
        'ulip.gst_verification_purpose_enabled' => false,
        'ulip.username' => 'staging-probe-user',
        'ulip.password' => 'staging-probe-password',
        'ulip.base_url' => 'https://www.ulipstaging.dpiit.gov.in',
    ]);

    app()->instance(UlipTransport::class, new class implements UlipTransport
    {
        public function request(string $method, string $path, array $headers, ?array $json): UlipHttpResponse
        {
            return new UlipHttpResponse(200, ['token' => 'not-used'], '');
        }
    });
    app()->forgetInstance(UlipGateway::class);
    app()->forgetInstance(UlipClient::class);

    $result = app(UlipGateway::class)->execute(
        new UlipExecutionContext(
            user: $owner,
            consumerType: UlipConsumerType::Workspace,
            purpose: 'business_gstin_verification',
            correlationId: 'gst-prod',
        ),
        'GST_01',
        ['gstin' => '06AAXCS8821M1ZF'],
    );

    expect($result->status)->toBe(UlipResultStatus::PurposeRejected)
        ->and($result->wasDispatched)->toBeFalse();
});
