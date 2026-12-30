<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Ulip\Access\UlipFeatureAvailability;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipImplementationStatus;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\UlipService;
use App\Models\CustomerWebSession;
use App\Models\Ulip\UlipApi;
use App\Models\Ulip\UlipApiRequest;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Database\Seeders\UlipApiCatalogueSeeder;
use Illuminate\Support\Facades\Cache;

beforeEach(function (): void {
    Cache::flush();
    config(['inertia.ssr.enabled' => false]);
    fakeUlipHttp();
    config(['inertia.ssr.enabled' => false]);
    (new RbacSeeder)->run();
    (new UlipApiCatalogueSeeder)->run();
});

function ulipVisibilityAdmin(): User
{
    return User::factory()->internal()->superAdmin()->create();
}

function actAsUlipCustomer(User $user): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
}

test('disabled ulip hides shared features and rejects admin and gst routes', function (): void {
    config(['ulip.enabled' => false]);

    $admin = ulipVisibilityAdmin();
    $this->actingAs($admin)
        ->get(route('admin.ulip.mca.index'))
        ->assertNotFound();

    $this->actingAs($admin)
        ->get(route('admin.ulip.catalogue'))
        ->assertNotFound();

    $this->actingAs($admin)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('ulip.enabled', false)
            ->where('ulip.features.gstin_lookup', false)
            ->where('ulip.features.ewaybill_lookup', false)
            ->where('ulip.features.sarathi_lookup', false)
            ->where('ulip.features.tgsarathi_lookup', false)
            ->where('ulip.features.udyam_lookup', false)
            ->where('ulip.features.echallan_lookup', false)
            ->where('ulip.features.mca', false)
            ->where('ulip.features.vahan_lookup', false)
            ->where('ulip.features.vahan_chassis_lookup', false)
            ->where('ulip.features.tgvahan_lookup', false));

    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Visibility Co');
    $branch = $company->branches()->firstOrFail();
    actAsUlipCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('gstin.lookup'), ['gstin' => '06AAXCS8821M1ZF'])
        ->assertNotFound();

    actAsUlipCustomer($owner);
    seedBranchSession($company, $branch);
    $this->postJson(route('ewaybill.lookup'), ['ewb_no' => '101000609218'])
        ->assertNotFound();

    actAsUlipCustomer($owner);
    seedBranchSession($company, $branch);
    $this->postJson(route('sarathi.lookup'), ['dl_number' => 'UP9620110001440'])
        ->assertNotFound();

    actAsUlipCustomer($owner);
    seedBranchSession($company, $branch);
    $this->postJson(route('udyam.lookup'), ['udyam_no' => 'UDYAM-AP-01-0019566'])
        ->assertNotFound();

    actAsUlipCustomer($owner);
    seedBranchSession($company, $branch);
    $this->postJson(route('echallan.lookup'), [
        'vehicle_id' => '00000000-0000-0000-0000-000000000001',
        'vehicle_number' => 'KL150000',
    ])
        ->assertNotFound();

    actAsUlipCustomer($owner);
    seedBranchSession($company, $branch);
    $this->postJson(route('vahan.lookup'), ['vehicle_number' => 'TN28AQ3165'])
        ->assertNotFound();

    actAsUlipCustomer($owner);
    seedBranchSession($company, $branch);
    $this->postJson(route('vahan.chassis-lookup'), [
        'chassis_number' => 'MBJTYKL1SPK188136',
        'engine_number' => '62242',
    ])
        ->assertNotFound();

    actAsUlipCustomer($owner);
    seedBranchSession($company, $branch);
    $this->postJson(route('tgvahan.lookup'), ['vehicle_number' => 'TG08T1024'])
        ->assertNotFound();

    $result = app(UlipService::class)->gst01(
        new UlipExecutionContext(
            user: $admin,
            consumerType: UlipConsumerType::InternalAdmin,
            purpose: 'internal_staging_test',
            correlationId: 'disabled-module',
        ),
        '06AAXCS8821M1ZF',
    );

    expect($result->status)->toBe(UlipResultStatus::ModuleDisabled)
        ->and($result->wasDispatched)->toBeFalse()
        ->and(UlipApiRequest::query()->where('api_code', 'GST_01')->where('was_dispatched', true)->count())->toBe(0);
});

test('enabled ulip shares only catalogue-enabled features', function (): void {
    config(['ulip.enabled' => true]);

    UlipApi::query()->where('code', 'GST_01')->update([
        'is_enabled' => false,
        'implementation_status' => UlipImplementationStatus::Implemented,
    ]);

    $admin = ulipVisibilityAdmin();
    $this->actingAs($admin)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('ulip.enabled', true)
            ->where('ulip.features.gstin_lookup', false)
            ->where('ulip.features.ewaybill_lookup', true)
            ->where('ulip.features.sarathi_lookup', true)
            ->where('ulip.features.sarathi_number_lookup', true)
            ->where('ulip.features.sarathi_dob_lookup', true)
            ->where('ulip.features.tgsarathi_lookup', true)
            ->where('ulip.features.udyam_lookup', true)
            ->where('ulip.features.echallan_lookup', true)
            ->where('ulip.features.mca', true)
            ->where('ulip.features.vahan_lookup', true)
            ->where('ulip.features.vahan_chassis_lookup', true)
            ->where('ulip.features.tgvahan_lookup', true));

    $this->actingAs($admin)
        ->get(route('admin.ulip.mca.index'))
        ->assertOk();

    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Gst Off Co');
    $branch = $company->branches()->firstOrFail();
    actAsUlipCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('gstin.lookup'), ['gstin' => '06AAXCS8821M1ZF'])
        ->assertNotFound();

    expect(app(UlipFeatureAvailability::class)->featureAvailable(UlipFeatureAvailability::FEATURE_GSTIN_LOOKUP))->toBeFalse()
        ->and(app(UlipFeatureAvailability::class)->featureAvailable(UlipFeatureAvailability::FEATURE_MCA))->toBeTrue();
});

test('enabled gst feature allows gst lookup when catalogue permits it', function (): void {
    config(['ulip.enabled' => true]);

    UlipApi::query()->where('code', 'GST_01')->update([
        'is_enabled' => true,
        'implementation_status' => UlipImplementationStatus::Implemented,
    ]);

    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Gst On Co');
    $branch = $company->branches()->firstOrFail();
    actAsUlipCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('gstin.lookup'), ['gstin' => '06AAXCS8821M1ZF'])
        ->assertOk()
        ->assertJsonPath('status', 'success');
});

test('enabled e-way bill feature allows lookup when catalogue permits it', function (): void {
    config(['ulip.enabled' => true]);

    UlipApi::query()->where('code', 'EWAYBILL_01')->update([
        'is_enabled' => true,
        'implementation_status' => UlipImplementationStatus::Implemented,
    ]);

    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Eway On Co');
    $branch = $company->branches()->firstOrFail();
    actAsUlipCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('ewaybill.lookup'), ['ewb_no' => '101000609218'])
        ->assertOk()
        ->assertJsonPath('status', 'success');
});

test('enabled sarathi feature allows lookup when catalogue permits it', function (): void {
    config(['ulip.enabled' => true]);

    UlipApi::query()->whereIn('code', ['SARATHI_01', 'SARATHI_02'])->update([
        'is_enabled' => true,
        'implementation_status' => UlipImplementationStatus::Implemented,
    ]);

    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Sarathi On Co');
    $branch = $company->branches()->firstOrFail();
    actAsUlipCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('sarathi.lookup'), ['dl_number' => 'UP9620110001440'])
        ->assertOk()
        ->assertJsonPath('status', 'success');
});

test('enabled udyam feature allows lookup when catalogue permits it', function (): void {
    config(['ulip.enabled' => true]);

    UlipApi::query()->where('code', 'UDYAM_01')->update([
        'is_enabled' => true,
        'implementation_status' => UlipImplementationStatus::Implemented,
    ]);

    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Udyam On Co');
    $branch = $company->branches()->firstOrFail();
    actAsUlipCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('udyam.lookup'), ['udyam_no' => 'UDYAM-AP-01-0019566'])
        ->assertOk()
        ->assertJsonPath('status', 'success');
});
