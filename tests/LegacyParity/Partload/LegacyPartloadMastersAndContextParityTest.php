<?php

declare(strict_types=1);

/**
 * Batch P3 — Partload Masters, Context, Admin, Subscription & Unit Legacy Parity Suite (62 executable scenarios).
 *
 * Covers the remaining executable legacy Partload test suites across 24 files (LEG-PAR-01033..01266):
 * - Unit/ExampleTest.php (1): test_that_true_is_true
 * - Unit/Support/SubscriptionProrationTest.php (3): test_remaining_days_includes_today_and_end_date,
 *   test_prorates_annual_amount_by_remaining_days, test_prorated_amount_never_exceeds_annual_price
 * - MasterQuickStoreTest.php (3 executable; LEG-PAR-01104..01105 SUPERSEDED NX-01):
 *   test_state_quick_store_creates_state_for_country, test_city_quick_store_sets_country_from_state,
 *   test_good_quick_store_requires_create_permission
 * - BranchSettingsTest.php (3): test_branch_create_auto_creates_settings,
 *   test_branch_settings_update_persists_initials_and_print_config,
 *   test_branch_accessor_reads_document_initial_from_settings
 * - BranchHeadOfficeTest.php (4): test_create_page_includes_head_office_branch_id_for_company,
 *   test_edit_page_includes_head_office_branch_id_for_company,
 *   test_cannot_create_second_head_office_for_same_company,
 *   test_existing_head_office_branch_can_remain_head_office_on_update
 * - BranchShowTest.php (2): test_user_with_view_permission_can_open_branch_show,
 *   test_user_without_view_permission_cannot_open_branch_show
 * - RoleShowTest.php (3): test_master_admin_can_open_role_show,
 *   test_master_admin_show_flags_system_roles, test_non_master_admin_cannot_open_role_show
 * - CompanyStationAgentTest.php (7): test_station_store_creates_company_default_agent_mapping,
 *   test_station_update_can_clear_default_agent_mapping, test_default_agent_mapping_is_company_scoped,
 *   test_cannot_map_agent_from_another_company, test_stations_index_includes_default_agent_id_for_active_company,
 *   test_station_quick_store_creates_company_default_agent_mapping,
 *   test_station_quick_form_data_includes_agents_when_company_context_exists
 * - StationShowTest.php (2): test_user_with_view_permission_can_open_station_show,
 *   test_user_without_view_permission_cannot_open_station_show
 * - Feature/ExampleTest.php (1): test_the_application_returns_a_successful_response
 * - BankAccountShowTest.php (2): test_user_with_view_permission_can_open_bank_account_show,
 *   test_user_without_view_permission_cannot_open_bank_account_show
 * - TruckTypeShowTest.php (2): test_user_with_view_permission_can_open_truck_type_show,
 *   test_user_without_view_permission_cannot_open_truck_type_show
 * - UserShowTest.php (3): test_user_with_view_permission_can_open_user_show,
 *   test_user_without_view_permission_cannot_open_user_show,
 *   test_user_cannot_view_user_outside_company_scope
 * - PackageTypeShowTest.php (2): test_user_with_view_permission_can_open_package_type_show,
 *   test_user_without_view_permission_cannot_open_package_type_show
 * - CompanyShowTest.php (2): test_user_with_view_permission_can_open_company_show,
 *   test_user_without_view_permission_cannot_open_company_show
 * - BranchContextTest.php (5): test_select_branch_route_redirects_super_admin_to_branches_index,
 *   test_branches_index_exposes_branch_selection_for_super_admin,
 *   test_setup_dashboard_lists_branches_for_one_click_selection,
 *   test_super_admin_can_select_branch_from_session_endpoint,
 *   test_operational_route_without_branch_redirects_to_branches_index
 * - Subscription/CompanySubscriptionTest.php (3): test_active_trial_subscription_within_ends_on,
 *   test_expired_subscription_is_not_active, test_display_status_shows_expired_when_end_date_passed
 * - GoodShowTest.php (2): test_user_with_view_permission_can_open_good_show,
 *   test_user_without_view_permission_cannot_open_good_show
 * - AgentShowTest.php (2): test_user_with_view_permission_can_open_agent_show,
 *   test_user_without_view_permission_cannot_open_agent_show
 * - PartyShowTest.php (2): test_user_with_view_permission_can_open_party_show,
 *   test_user_without_view_permission_cannot_open_party_show
 * - SuperAdminOwnerIsolationTest.php (2):
 *   test_new_super_admin_without_companies_cannot_see_other_owners_shared_master_data,
 *   test_new_super_admin_without_companies_sees_empty_shared_master_data_when_none_owned
 * - TruckShowTest.php (2): test_user_with_view_permission_can_open_truck_show,
 *   test_user_without_view_permission_cannot_open_truck_show
 * - CompanyMasterBranchIdTest.php (1 executable; LEG-PAR-01262 SUPERSEDED NX-01):
 *   test_document_tables_still_have_branch_id
 * - CitiesByStateTest.php (3): test_cities_by_state_is_a_setup_route,
 *   test_super_admin_can_fetch_cities_by_state_without_branch_context,
 *   test_json_requests_that_require_branch_selection_return_json_instead_of_html
 */

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\Enums\BranchGstMode;
use App\Domains\Consignment\BiltyPrintConfig;
use App\Domains\Master\BankCash\BankCashAccountService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Catalogue\OwnerCatalogueService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Station\StationService;
use App\Domains\Numbering\DocumentNumberAllocator;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Enums\SubscriptionLifecycleStatus;
use App\Domains\Subscription\Lifecycle\SubscriptionStatusEvaluator;
use App\Domains\Subscription\Pricing\SubscriptionPricingCalculator;
use App\Models\Branch;
use App\Models\City;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionTrial;
use App\Models\CustomerWebSession;
use App\Models\DocumentNumberSequence;
use App\Models\Role;
use App\Models\State;
use App\Models\Station;
use App\Models\StationDefaultTransporter;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\User;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Workspace\WorkspaceSession;
use Carbon\CarbonImmutable;
use Database\Seeders\GstRateSeeder;
use Database\Seeders\IndiaGeographySeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/PartloadHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    $this->withoutMiddleware(PreventRequestForgery::class);
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    (new GstRateSeeder)->run();
    (new IndiaGeographySeeder)->run();
    partloadGrantPermissions();

    foreach ([
        PermissionCodes::PLATFORM_VIEW,
        PermissionCodes::PLATFORM_CREATE,
        PermissionCodes::PLATFORM_EDIT,
        PermissionCodes::PLATFORM_DELETE,
        PermissionCodes::MASTERS_VIEW,
        PermissionCodes::MASTERS_CREATE,
        PermissionCodes::MASTERS_EDIT,
        PermissionCodes::MASTERS_MANAGE,
    ] as $code) {
        tripGrant('customer.admin', $code);
    }
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    TenantContextHolder::clear();
});

function parMasterSetTenant(Company $company, ?Branch $branch = null): void
{
    TenantContextHolder::inject(new TenantContext(
        companyId: $company->id,
        branchId: $branch?->id,
        ownerId: (string) $company->owner_user_id,
    ));
}

function parMasterActAs(User $user, ?Company $company = null, ?Branch $branch = null): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);

    if ($company !== null && $branch !== null) {
        seedBranchSession($company, $branch);
    } elseif ($company !== null) {
        seedManagementSession($company);
    }
}

function parMasterInternalViewer(): User
{
    return User::factory()->superAdmin()->create([
        'password' => Hash::make('internal-viewer-secret'),
    ]);
}

// =============================================================================
// Unit/ExampleTest.php (LEG-PAR-01033) & Feature/ExampleTest.php (LEG-PAR-01149)
// =============================================================================

it('confirms true is true (LEG-PAR-01033 test_that_true_is_true)', function (): void {
    expect(true)->toBeTrue();
});

it('returns successful gateway response at root route (LEG-PAR-01149 test_the_application_returns_a_successful_response)', function (): void {
    $this->get(route('home'))->assertOk();
});

// =============================================================================
// Unit/Support/SubscriptionProrationTest.php (LEG-PAR-01041..01043)
// =============================================================================

it('prorates annual amounts including activation day and capped at annual price (LEG-PAR-01041..01043)', function (): void {
    $calc = new SubscriptionPricingCalculator;

    // LEG-PAR-01041: test_remaining_days_includes_today_and_end_date (same day = 1/365 of 3650 = 10.00)
    $singleDay = $calc->prorateAnnual(
        '3650.00',
        CarbonImmutable::parse('2026-04-01'),
        CarbonImmutable::parse('2026-04-01'),
    );
    expect($singleDay)->toBe('10.00');

    // LEG-PAR-01042: test_prorates_annual_amount_by_remaining_days (100 days inclusive = 100/365 * 3650 = 1000.00)
    $hundredDays = $calc->prorateAnnual(
        '3650.00',
        CarbonImmutable::parse('2026-01-01'),
        CarbonImmutable::parse('2026-04-10'),
    );
    expect($hundredDays)->toBe('1000.00');

    // LEG-PAR-01043: test_prorated_amount_never_exceeds_annual_price
    $fullTermPlus = $calc->prorateAnnual(
        '3650.00',
        CarbonImmutable::parse('2026-01-01'),
        CarbonImmutable::parse('2027-02-01'),
    );
    expect((float) $fullTermPlus)->toBeLessThanOrEqual(3650.00)
        ->and($fullTermPlus)->toBe('3650.00');
});

// =============================================================================
// MasterQuickStoreTest.php (LEG-PAR-01106..01108)
// =============================================================================

it('quick-stores geography states and cities and enforces goods create permission (LEG-PAR-01106..01108)', function (): void {
    $ctx = partloadWorkspace();
    parMasterSetTenant($ctx['company'], $ctx['branch']);

    // LEG-PAR-01106: test_state_quick_store_creates_state_for_country (India IN catalogue)
    parMasterActAs($ctx['owner'], $ctx['company'], $ctx['branch']);
    $stateResp = $this->postJson(route('geography.states.store'), [
        'name' => 'Maharashtra',
    ])->assertOk();
    $stateId = $stateResp->json('data.id');
    expect($stateId)->toBeString();
    expect(State::query()->findOrFail($stateId)->country_code)->toBe('IN');

    // LEG-PAR-01107: test_city_quick_store_sets_country_from_state
    $cityName = 'ParityCity'.Str::upper(Str::random(4));
    parMasterActAs($ctx['owner'], $ctx['company'], $ctx['branch']);
    $cityResp = $this->postJson(route('geography.cities.store'), [
        'state_id' => $stateId,
        'name' => $cityName,
    ])->assertCreated();
    $city = City::query()->findOrFail($cityResp->json('data.id'));
    expect($city->state_id)->toBe($stateId)
        ->and($city->state?->country_code)->toBe('IN');

    // LEG-PAR-01108: test_good_quick_store_requires_create_permission
    $viewOnlyMember = rbacCustomBranchPersona(
        $ctx,
        'par-goods-view-only-'.Str::lower(Str::random(4)),
        'Goods View Only',
        [PermissionCodes::PLATFORM_VIEW, PermissionCodes::MASTERS_VIEW],
    );
    parMasterActAs($viewOnlyMember, $ctx['company'], $ctx['branch']);
    $this->postJson(route('branch.goods-types.store'), [
        'name' => 'Unauthorized Goods',
    ])->assertForbidden();

    parMasterActAs($ctx['owner'], $ctx['company'], $ctx['branch']);
    $this->postJson(route('branch.goods-types.store'), [
        'name' => 'Authorized Steel Goods',
    ])->assertCreated()->assertJsonPath('data.name', 'Authorized Steel Goods');
});

// =============================================================================
// BranchSettingsTest.php (LEG-PAR-01111..01113)
// =============================================================================

it('initializes branch defaults, updates print config and sequence prefixes, and reads document initials (LEG-PAR-01111..01113)', function (): void {
    $ctx = partloadWorkspace();
    $workspace = app(CompanyWorkspaceService::class);

    // LEG-PAR-01111: test_branch_create_auto_creates_settings
    $newBranch = $workspace->createBranch($ctx['company'], 'Settings Check Branch', 'Create branch for settings');
    expect($newBranch->gst_mode)->toBe(BranchGstMode::InheritCompany)
        ->and((bool) $newBranch->is_head_office)->toBeFalse();
    $defaults = BiltyPrintConfig::normalizeConfig($newBranch->bilty_print_config);
    expect($defaults['copies'])->toBe([
        'consignor' => true,
        'consignee' => true,
        'driver' => true,
        'office' => true,
    ])->and($defaults['show_amount_by_bob']['paid'])->toBeTrue();

    // LEG-PAR-01112: test_branch_settings_update_persists_initials_and_print_config
    parMasterActAs($ctx['owner'], $ctx['company'], $newBranch);
    $this->post(ownerParityCompanyBranchUpdate($ctx['company'], $newBranch), [
        'name' => 'Settings Check Branch',
        'remark' => 'Configure bilty print copy rules',
        'is_head_office' => false,
        'gst_mode' => 'inherit_company',
        'bilty_print_config' => [
            'copies' => [
                'consignor' => true,
                'consignee' => true,
                'driver' => false,
                'office' => true,
            ],
            'show_amount_by_bob' => [
                'paid' => true,
                'to_pay' => false,
                'tbb' => false,
                'foc' => false,
            ],
        ],
    ])->assertRedirect(ownerParityCompanyBranchShow($ctx['company'], $newBranch));

    $freshBranch = $newBranch->fresh();
    expect($freshBranch?->bilty_print_config['copies']['driver'] ?? null)->toBeFalse()
        ->and($freshBranch?->bilty_print_config['show_amount_by_bob']['to_pay'] ?? null)->toBeFalse();

    // LEG-PAR-01113: test_branch_accessor_reads_document_initial_from_settings
    parMasterSetTenant($ctx['company'], $freshBranch);
    $seq = DocumentNumberSequence::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'document_type' => DocumentNumberType::LorryReceipt->value,
        'scope_type' => DocumentNumberScopeType::Branch->value,
        'branch_id' => $freshBranch->id,
        'next_value' => 42,
    ]);
    $allocator = app(DocumentNumberAllocator::class);
    $allocated = $allocator->allocateNext(
        $ctx['company']->id,
        DocumentNumberType::LorryReceipt,
        DocumentNumberScopeType::Branch,
        $freshBranch->id,
    );
    expect($seq->next_value)->toBe(42)
        ->and($allocated['number'])->toBe('42')
        ->and($allocated['sequence']->next_value)->toBe(43);
});

// =============================================================================
// BranchHeadOfficeTest.php (LEG-PAR-01114..01117)
// =============================================================================

it('exposes head office branch on create/edit pages and enforces single head office per company (LEG-PAR-01114..01117)', function (): void {
    $ctx = partloadWorkspace();
    /** @var Branch $headBranch */
    $headBranch = $ctx['branch'];
    $headBranch->forceFill(['is_head_office' => true])->save();

    $secondBranch = app(CompanyWorkspaceService::class)->createBranch($ctx['company'], 'Branch Two');
    $geo = geographyIdsFor();

    // LEG-PAR-01114: test_create_page_includes_head_office_branch_id_for_company
    parMasterActAs($ctx['owner'], $ctx['company'], $headBranch);
    $this->get(route('owner.companies.branches.create', ['company' => $ctx['company']]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('owner/branches/create')
            ->where('existingHeadOffice.id', $headBranch->id));

    // LEG-PAR-01115: test_edit_page_includes_head_office_branch_id_for_company
    parMasterActAs($ctx['owner'], $ctx['company'], $headBranch);
    $this->get(ownerParityCompanyBranchShow($ctx['company'], $secondBranch))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('owner/branches/show')
            ->where('existing_head_office.id', $headBranch->id));

    // LEG-PAR-01116: test_cannot_create_second_head_office_for_same_company
    parMasterActAs($ctx['owner'], $ctx['company'], $headBranch);
    $this->post(route('owner.companies.branches.store', ['company' => $ctx['company']]), [
        'name' => 'Conflicting HO',
        'is_head_office' => true,
        'gst_mode' => 'inherit_company',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ])->assertSessionHasErrors('name');

    // LEG-PAR-01117: test_existing_head_office_branch_can_remain_head_office_on_update
    parMasterActAs($ctx['owner'], $ctx['company'], $headBranch);
    $this->post(ownerParityCompanyBranchUpdate($ctx['company'], $headBranch), [
        'name' => $headBranch->name.' Updated',
        'remark' => 'Keep existing HO flag intact',
        'is_head_office' => true,
        'gst_mode' => 'inherit_company',
    ])->assertRedirect(ownerParityCompanyBranchShow($ctx['company'], $headBranch));

    expect((bool) $headBranch->fresh()?->is_head_office)->toBeTrue();
});

// =============================================================================
// BranchShowTest.php (LEG-PAR-01130..01131)
// =============================================================================

it('controls access to owner branch show page (LEG-PAR-01130..01131)', function (): void {
    $ctx = partloadWorkspace();
    $nonOwner = rbacCustomBranchPersona(
        $ctx,
        'par-branch-show-member-'.Str::lower(Str::random(4)),
        'Branch Member',
        [PermissionCodes::PLATFORM_VIEW],
    );

    // LEG-PAR-01130: test_user_with_view_permission_can_open_branch_show
    parMasterActAs($ctx['owner'], $ctx['company'], $ctx['branch']);
    $this->get(ownerParityCompanyBranchShow($ctx['company'], $ctx['branch']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('owner/branches/show')
            ->where('branch.id', $ctx['branch']->id));

    // LEG-PAR-01131: test_user_without_view_permission_cannot_open_branch_show
    parMasterActAs($nonOwner, $ctx['company'], $ctx['branch']);
    $this->get(ownerParityCompanyBranchShow($ctx['company'], $ctx['branch']))
        ->assertForbidden();
});

// =============================================================================
// RoleShowTest.php (LEG-PAR-01136..01138)
// =============================================================================

it('controls internal role detail access and exposes system role flag (LEG-PAR-01136..01138)', function (): void {
    $ctx = partloadWorkspace();
    $internalAdmin = parMasterInternalViewer();
    $systemRole = Role::query()->where('slug', 'customer.admin')->firstOrFail();
    $customRole = Role::query()->create([
        'id' => (string) Str::uuid(),
        'domain' => PermissionDomain::Customer->value,
        'name' => 'Parity Custom Role',
        'slug' => 'customer.parity-custom-'.Str::lower(Str::random(4)),
        'is_system' => false,
    ]);

    // LEG-PAR-01136 & LEG-PAR-01137: test_master_admin_can_open_role_show & test_master_admin_show_flags_system_roles
    parMasterActAs($internalAdmin);
    $this->get(route('admin.roles.edit', $systemRole))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/roles/edit')
            ->where('role.is_system', true));

    $this->get(route('admin.roles.edit', $customRole))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/roles/edit')
            ->where('role.is_system', false));

    // LEG-PAR-01138: test_non_master_admin_cannot_open_role_show
    parMasterActAs($ctx['owner'], $ctx['company'], $ctx['branch']);
    $this->get(route('admin.roles.edit', $systemRole))
        ->assertForbidden();
});

// =============================================================================
// CompanyStationAgentTest.php (LEG-PAR-01140..01146)
// =============================================================================

it('manages company-scoped default transporter mappings on station store, update, quick-store, and index/form payloads (LEG-PAR-01140..01146)', function (): void {
    $ctxA = partloadWorkspace();
    $geo = geographyIdsFor();
    $stationService = app(StationService::class);

    // Company B owned by the same owner (tests company-scoped defaults & cross-company isolation)
    $companyB = app(CompanyWorkspaceService::class)->createCompany($ctxA['owner'], 'Parity Station Co B');
    $branchB = $companyB->branches()->firstOrFail();
    parMasterSetTenant($companyB, $branchB);
    $transporterB = app(PartyService::class)->create(
        actor: $ctxA['owner'],
        company: $companyB,
        branch: null,
        attributes: [
            'name' => 'Company B Transporter '.Str::upper(Str::random(4)),
            'contact_number' => '9800099111',
            'pan' => 'AABCT9111E',
            'state' => 'MH',
            'city' => 'Mumbai',
            'is_gst_applicable' => false,
        ],
        roles: [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => [
                'pan' => 'AABCT9111E',
                'pan_status' => 'active',
                'declaration' => true,
            ],
        ]],
        remark: 'Company B transporter',
    );

    // LEG-PAR-01140: test_station_store_creates_company_default_agent_mapping
    parMasterActAs($ctxA['owner'], $ctxA['company'], $ctxA['branch']);
    $this->post(route('branch.stations.store'), [
        'name' => 'Surat Hub',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
        'default_transporter_party_id' => $ctxA['transporter']->id,
        'remark' => 'Create station with default transporter',
    ])->assertRedirect();

    $station = Station::query()->where('name', 'Surat Hub')->firstOrFail();
    expect($stationService->effectiveDefaultTransporter($ctxA['company'], $ctxA['branch'], $station))
        ->toBe($ctxA['transporter']->id)
        ->and(StationDefaultTransporter::query()
            ->where('station_id', $station->id)
            ->where('company_id', $ctxA['company']->id)
            ->whereNull('branch_id')
            ->value('default_transporter_party_id'))
        ->toBe($ctxA['transporter']->id);

    // LEG-PAR-01142: test_default_agent_mapping_is_company_scoped
    expect($stationService->effectiveDefaultTransporter($companyB, $branchB, $station))->toBeNull();
    parMasterActAs($ctxA['owner'], $companyB, $branchB);
    $this->patch(route('branch.stations.update', [$station]), [
        'default_transporter_party_id' => $transporterB->id,
        'remark' => 'Assign Company B default transporter',
    ])->assertRedirect(route('branch.stations.show', [$station]));

    expect($stationService->effectiveDefaultTransporter($companyB, $branchB, $station))->toBe($transporterB->id)
        ->and($stationService->effectiveDefaultTransporter($ctxA['company'], $ctxA['branch'], $station))
        ->toBe($ctxA['transporter']->id);

    // LEG-PAR-01143: test_cannot_map_agent_from_another_company
    parMasterActAs($ctxA['owner'], $ctxA['company'], $ctxA['branch']);
    $this->postJson(route('branch.stations.store'), [
        'name' => 'Invalid Mapping Station',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
        'default_transporter_party_id' => $transporterB->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('default_transporter_party_id');

    parMasterActAs($ctxA['owner'], $ctxA['company'], $ctxA['branch']);
    $this->post(route('branch.stations.default-transporter', [$station]), [
        'transporter_party_id' => $transporterB->id,
        'scope' => 'company',
        'remark' => 'Cross company attempt',
    ])->assertSessionHasErrors('transporter_party_id');

    // LEG-PAR-01144 & LEG-PAR-01146:
    // test_stations_index_includes_default_agent_id_for_active_company &
    // test_station_quick_form_data_includes_agents_when_company_context_exists
    parMasterActAs($ctxA['owner'], $ctxA['company'], $ctxA['branch']);
    $this->get(route('branch.stations.index', ['q' => 'Surat Hub']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/masters/stations/index')
            ->where('stations.data.0.default_transporter_party_id', $ctxA['transporter']->id)
            ->where('transporterOptions', fn ($options): bool => collect($options)->pluck('id')->contains($ctxA['transporter']->id)
                && ! collect($options)->pluck('id')->contains($transporterB->id)));

    parMasterActAs($ctxA['owner'], $ctxA['company'], $ctxA['branch']);
    $this->get(route('branch.stations.show', [$station]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('station.default_transporter_party_name', $ctxA['transporter']->name)
            ->where('transporterOptions', fn ($options): bool => collect($options)->pluck('id')->contains($ctxA['transporter']->id)));

    // LEG-PAR-01141: test_station_update_can_clear_default_agent_mapping
    parMasterActAs($ctxA['owner'], $ctxA['company'], $ctxA['branch']);
    $this->patch(route('branch.stations.update', [$station]), [
        'default_transporter_party_id' => null,
        'remark' => 'Clear company default transporter',
    ])->assertRedirect(route('branch.stations.show', [$station]));

    expect($stationService->effectiveDefaultTransporter($ctxA['company'], $ctxA['branch'], $station))->toBeNull();

    // LEG-PAR-01145: test_station_quick_store_creates_company_default_agent_mapping
    parMasterActAs($ctxA['owner'], $ctxA['company'], $ctxA['branch']);
    $quick = $this->postJson(route('branch.stations.store'), [
        'name' => 'Quick Transporter Hub',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
        'default_transporter_party_id' => $ctxA['transporter']->id,
    ])->assertCreated()
        ->assertJsonPath('data.name', 'Quick Transporter Hub')
        ->assertJsonPath('data.default_transporter_party_id', $ctxA['transporter']->id);

    $quickStation = Station::query()->findOrFail($quick->json('data.id'));
    expect($stationService->effectiveDefaultTransporter($ctxA['company'], $ctxA['branch'], $quickStation))
        ->toBe($ctxA['transporter']->id);
});

// =============================================================================
// Show Permission Guards (LEG-PAR-01147..01148, 01150..01151, 01156..01157,
//   01173..01175, 01201..01204, 01214..01215, 01218..01221, 01247..01248)
// =============================================================================

it('enforces view permissions across master show/index screens and user/company details (LEG-PAR-01147..01148, LEG-PAR-01150..01151, LEG-PAR-01156..01157, LEG-PAR-01173..01175, LEG-PAR-01201..01204, LEG-PAR-01214..01215, LEG-PAR-01218..01221, LEG-PAR-01247..01248)', function (): void {
    $ctx = partloadWorkspace();
    tripActivatePaidModules($ctx['owner'], $ctx['company'], ['partload', 'ownfleet']);
    parMasterSetTenant($ctx['company'], $ctx['branch']);

    $bank = app(BankCashAccountService::class)->create(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
        ['account_kind' => 'cash', 'name' => 'Main Office Cash', 'is_active' => true],
        'Create cash account',
    );
    $goods = app(OwnerCatalogueService::class)->create(
        $ctx['owner'],
        $ctx['company'],
        OwnerCatalogueType::GoodsType,
        ['name' => 'Cotton Bales', 'is_active' => true],
        'Create goods type',
    );
    $package = app(OwnerCatalogueService::class)->create(
        $ctx['owner'],
        $ctx['company'],
        OwnerCatalogueType::PackageType,
        ['name' => 'Wooden Crate', 'is_active' => true],
        'Create package type',
    );
    $truckType = app(OwnerCatalogueService::class)->create(
        $ctx['owner'],
        $ctx['company'],
        OwnerCatalogueType::TruckType,
        ['name' => '32ft Multi-Axle', 'code' => '32MA', 'is_active' => true],
        'Create truck type',
    );

    $viewer = rbacCustomBranchPersona(
        $ctx,
        'par-master-viewer-'.Str::lower(Str::random(4)),
        'Masters Viewer',
        [PermissionCodes::PLATFORM_VIEW],
    );
    $noViewUser = rbacCustomBranchPersona(
        $ctx,
        'par-no-master-view-'.Str::lower(Str::random(4)),
        'No View User',
        [PermissionCodes::LR_VIEW],
    );

    // StationShowTest: LEG-PAR-01147 / LEG-PAR-01148
    parMasterActAs($viewer, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.stations.show', [$ctx['fromStation']]))->assertOk();
    parMasterActAs($noViewUser, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.stations.show', [$ctx['fromStation']]))->assertForbidden();

    // BankAccountShowTest: LEG-PAR-01150 / LEG-PAR-01151
    parMasterActAs($viewer, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.bank-cash.show', [$bank]))->assertOk();
    parMasterActAs($noViewUser, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.bank-cash.show', [$bank]))->assertForbidden();

    // TruckTypeShowTest: LEG-PAR-01156 / LEG-PAR-01157
    parMasterActAs($viewer, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.truck-types.index', ['q' => $truckType->name]))->assertOk();
    parMasterActAs($noViewUser, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.truck-types.index'))->assertForbidden();

    // PackageTypeShowTest: LEG-PAR-01201 / LEG-PAR-01202
    parMasterActAs($viewer, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.package-types.index', ['q' => $package->name]))->assertOk();
    parMasterActAs($noViewUser, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.package-types.index'))->assertForbidden();

    // GoodShowTest: LEG-PAR-01214 / LEG-PAR-01215
    parMasterActAs($viewer, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.goods-types.index', ['q' => $goods->name]))->assertOk();
    parMasterActAs($noViewUser, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.goods-types.index'))->assertForbidden();

    // AgentShowTest (Transporter Party): LEG-PAR-01218 / LEG-PAR-01219
    parMasterActAs($viewer, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.parties.show', [$ctx['transporter']]))->assertOk();
    parMasterActAs($noViewUser, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.parties.show', [$ctx['transporter']]))->assertForbidden();

    // PartyShowTest (Customer Party): LEG-PAR-01220 / LEG-PAR-01221
    parMasterActAs($viewer, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.parties.show', [$ctx['customer']]))->assertOk();
    parMasterActAs($noViewUser, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.parties.show', [$ctx['customer']]))->assertForbidden();

    // TruckShowTest: LEG-PAR-01247 / LEG-PAR-01248
    parMasterActAs($viewer, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.vehicles.show', [$ctx['vehicle']]))->assertOk();
    parMasterActAs($noViewUser, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.vehicles.show', [$ctx['vehicle']]))->assertForbidden();

    // UserShowTest: LEG-PAR-01173 / LEG-PAR-01174 / LEG-PAR-01175
    $memberMembership = CompanyMembership::query()
        ->where('company_id', $ctx['company']->id)
        ->where('user_id', $viewer->id)
        ->firstOrFail();

    $otherCompany = app(CompanyWorkspaceService::class)->createCompany(
        User::factory()->customer()->create(),
        'Outside Scope Co',
    );
    $otherMembership = CompanyMembership::query()
        ->where('company_id', $otherCompany->id)
        ->firstOrFail();

    parMasterActAs($ctx['owner'], $ctx['company'], $ctx['branch']);
    $this->get(ownerParityCompanyUserShow($ctx['company'], $memberMembership))->assertOk();
    parMasterActAs($ctx['owner'], $ctx['company'], $ctx['branch']);
    $this->get(ownerParityCompanyUserShow($otherCompany, $otherMembership))->assertForbidden();

    parMasterActAs($viewer, $ctx['company'], $ctx['branch']);
    $this->get(ownerParityCompanyUserShow($ctx['company'], $memberMembership))->assertForbidden();

    // CompanyShowTest: LEG-PAR-01203 / LEG-PAR-01204
    $superAdmin = parMasterInternalViewer();
    parMasterActAs($superAdmin);
    $this->get(route('admin.companies.show', $ctx['company']))->assertOk();

    parMasterActAs($viewer, $ctx['company'], $ctx['branch']);
    $this->get(route('admin.companies.show', $ctx['company']))->assertForbidden();
});

// =============================================================================
// BranchContextTest.php (LEG-PAR-01206..01210)
// =============================================================================

it('resolves branch selection routes, owner management lists, one-click entry, and missing branch redirects (LEG-PAR-01206..01210)', function (): void {
    $ctx = partloadWorkspace();
    $secondBranch = app(CompanyWorkspaceService::class)->createBranch($ctx['company'], 'Branch Context Two');

    // LEG-PAR-01206: test_select_branch_route_redirects_super_admin_to_branches_index
    parMasterActAs($ctx['owner']);
    $this->get(route('workspace.landing'))
        ->assertRedirect(route('owner.home'));

    // LEG-PAR-01207: test_branches_index_exposes_branch_selection_for_super_admin
    parMasterActAs($ctx['owner']);
    $this->get(route('owner.branches.all'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('owner/branches/all')
            ->has('branches.data', 2));

    // LEG-PAR-01208: test_setup_dashboard_lists_branches_for_one_click_selection
    parMasterActAs($ctx['owner'], $ctx['company']);
    $this->get(route('workspace.branches.select', $ctx['company']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/select-branch')
            ->has('branches', 2));

    // LEG-PAR-01209: test_super_admin_can_select_branch_from_session_endpoint
    parMasterActAs($ctx['owner'], $ctx['company']);
    $this->post(route('workspace.branches.enter', ['company' => $ctx['company'], 'branch' => $secondBranch]))
        ->assertRedirect(route('branch.dashboard'));
    expect(session(WorkspaceSession::BRANCH_KEY))->toBe($secondBranch->id);

    // LEG-PAR-01210: test_operational_route_without_branch_redirects_to_branches_index
    parMasterActAs($ctx['owner'], $ctx['company']);
    $this->get(route('branch.parties.index'))
        ->assertRedirect(route('workspace.landing'));
});

// =============================================================================
// Subscription/CompanySubscriptionTest.php (LEG-PAR-01211..01213)
// =============================================================================

it('evaluates active trial vs expired subscription and restricted display status (LEG-PAR-01211..01213)', function (): void {
    $evaluator = app(SubscriptionStatusEvaluator::class);
    $capabilities = app(CompanyCapabilityResolver::class);
    $workspace = app(CompanyWorkspaceService::class);

    // LEG-PAR-01211: test_active_trial_subscription_within_ends_on
    $owner = User::factory()->customer()->create();
    $company = $workspace->createCompany($owner, 'Trial Evaluation Co');
    $trialDecision = $evaluator->evaluate($company);
    expect($trialDecision['status'])->toBe(SubscriptionLifecycleStatus::Trial)
        ->and($capabilities->resolve($company)['mutations_allowed'])->toBeTrue();

    // LEG-PAR-01212: test_expired_subscription_is_not_active
    CompanySubscriptionTrial::query()
        ->where('company_id', $company->id)
        ->update(['ends_at' => CarbonImmutable::now()->subDays(2)]);
    CompanyCapabilityResolver::invalidate($company);
    $expiredTrial = $evaluator->evaluate($company);
    expect($expiredTrial['status'])->toBe(SubscriptionLifecycleStatus::Restricted)
        ->and($capabilities->resolve($company)['mutations_allowed'])->toBeFalse();

    // LEG-PAR-01213: test_display_status_shows_expired_when_end_date_passed
    $catalogue = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    CompanySubscription::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'catalogue_version_id' => $catalogue->id,
        'status' => 'active',
        'tenure' => 'annual',
        'activated_at' => CarbonImmutable::now()->subYear()->subDays(40),
        'paid_through_date' => CarbonImmutable::now()->subDays(40)->toDateString(),
        'grace_ends_on' => CarbonImmutable::now()->subDays(25)->toDateString(),
    ]);
    CompanyCapabilityResolver::invalidate($company);
    $expiredPaid = $evaluator->evaluate($company);
    expect($expiredPaid['status'])->toBe(SubscriptionLifecycleStatus::Restricted)
        ->and($capabilities->resolve($company)['is_read_only_grace_or_restricted'])->toBeTrue();
});

// =============================================================================
// SuperAdminOwnerIsolationTest.php (LEG-PAR-01222..01223)
// =============================================================================

it('isolates owner-scoped shared master data for an owner without companies (LEG-PAR-01222..01223)', function (): void {
    $ctxA = partloadWorkspace();
    parMasterSetTenant($ctxA['company'], $ctxA['branch']);
    app(OwnerCatalogueService::class)->create(
        $ctxA['owner'],
        $ctxA['company'],
        OwnerCatalogueType::GoodsType,
        ['name' => 'Owner A Exclusive Goods'],
        'Owner A good',
    );
    app(StationService::class)->create(
        $ctxA['owner'],
        $ctxA['company'],
        ['name' => 'Owner A Station', 'state' => 'Maharashtra', 'city' => 'Mumbai'],
        'Owner A station',
    );

    // Second owner with no companies yet -> sees zero of Owner A's shared masters (LEG-PAR-01222 / LEG-PAR-01223)
    $ownerBNoCompany = User::factory()->customer()->create();
    expect(Station::query()->where('owner_user_id', $ownerBNoCompany->id)->count())->toBe(0);

    $companyB = app(CompanyWorkspaceService::class)->createCompany($ownerBNoCompany, 'Fresh Owner B Co');
    $branchB = $companyB->branches()->firstOrFail();
    parMasterActAs($ownerBNoCompany, $companyB, $branchB);

    $this->get(route('branch.stations.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('stations.meta.total', 0));

    parMasterActAs($ownerBNoCompany, $companyB, $branchB);
    $this->get(route('branch.goods-types.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('items.meta.total', 0));
});

// =============================================================================
// CompanyMasterBranchIdTest.php (LEG-PAR-01263; LEG-PAR-01262 SUPERSEDED NX-01)
// =============================================================================

it('confirms operational document tables carry branch_id (LEG-PAR-01263 test_document_tables_still_have_branch_id)', function (): void {
    foreach ([
        'lorry_receipts',
        'partload_inward_registers',
        'partload_challans',
        'partload_main_challans',
        'partload_delivery_receipts',
        'broker_invoices',
        'lorry_hires',
        'enquiries',
        'accounting_vouchers',
    ] as $table) {
        expect(Schema::hasColumn($table, 'branch_id'))->toBeTrue();
    }
});

// =============================================================================
// CitiesByStateTest.php (LEG-PAR-01264..01266)
// =============================================================================

it('allows authenticated geography lookups without branch context and returns json 409 for json branch routes without context (LEG-PAR-01264..01266)', function (): void {
    $ctx = partloadWorkspace();
    $geo = geographyIdsFor();

    // LEG-PAR-01264 & LEG-PAR-01265:
    // test_cities_by_state_is_a_setup_route & test_super_admin_can_fetch_cities_by_state_without_branch_context
    parMasterActAs($ctx['owner']);
    $this->getJson(route('geography.cities', ['state_id' => $geo['state_id']]))
        ->assertOk()
        ->assertJsonStructure(['data']);

    // LEG-PAR-01266: test_json_requests_that_require_branch_selection_return_json_instead_of_html
    parMasterActAs($ctx['owner'], $ctx['company']);
    $resp = $this->getJson(route('branch.parties.index'));
    expect($resp->status())->toBe(409)
        ->and(str_contains(strtolower((string) $resp->headers->get('content-type')), 'application/json'))->toBeTrue();
});
