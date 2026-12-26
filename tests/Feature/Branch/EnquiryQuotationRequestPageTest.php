<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Enquiry\EnquiryService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Branch;
use App\Models\City;
use App\Models\Company;
use App\Models\CustomerWebSession;
use App\Models\Enquiry;
use App\Models\OwnerCatalogueItem;
use App\Models\Party;
use App\Models\State;
use App\Models\User;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\CommunicationFoundationSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    $this->seed(SubscriptionCatalogueSeeder::class);
    $this->seed(CommunicationFoundationSeeder::class);
    tripGrantMany('customer.admin', [
        PermissionCodes::ENQUIRY_VIEW,
        PermissionCodes::ENQUIRY_CREATE,
        PermissionCodes::ENQUIRY_EDIT,
        PermissionCodes::QUOTATION_BROADCAST,
        PermissionCodes::QUOTATION_VIEW,
        PermissionCodes::QUOTATION_CREATE,
    ]);
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

/**
 * @return array{owner: User, company: Company, branch: Branch, enquiry: Enquiry, transporter: Party}
 */
function quotationPageWorkspace(): array
{
    $workspace = app(CompanyWorkspaceService::class);
    $parties = app(PartyService::class);

    $owner = User::factory()->customer()->create(['password' => Hash::make('secret')]);
    $company = $workspace->createCompany($owner, 'Quote Page Co '.Str::random(4));
    $branch = $company->branches()->firstOrFail();

    tripActivatePaidModules($owner, $company, [SubscriptionModule::Broker->value]);

    TenantContextHolder::inject(new TenantContext(
        companyId: $company->id,
        branchId: $branch->id,
        ownerId: (string) $company->owner_user_id,
    ));

    $state = State::query()->firstOrCreate(
        ['country_code' => 'IN', 'code' => 'MH'],
        ['id' => (string) Str::uuid(), 'name' => 'Maharashtra', 'gst_code' => '27', 'is_active' => true],
    );
    $fromCity = City::query()->firstOrCreate(
        ['state_id' => $state->id, 'name_normalized' => City::normalizeName('Mumbai')],
        ['id' => (string) Str::uuid(), 'name' => 'Mumbai', 'is_active' => true],
    );
    $toCity = City::query()->firstOrCreate(
        ['state_id' => $state->id, 'name_normalized' => City::normalizeName('Nashik')],
        ['id' => (string) Str::uuid(), 'name' => 'Nashik', 'is_active' => true],
    );

    $goodsType = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $owner->id,
        'catalogue_type' => OwnerCatalogueType::GoodsType->value,
        'code' => 'G-'.Str::upper(Str::random(4)),
        'name' => 'Cement Bags',
        'is_active' => true,
    ]);
    $truckType = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $owner->id,
        'catalogue_type' => OwnerCatalogueType::TruckType->value,
        'code' => 'T-'.Str::upper(Str::random(4)),
        'name' => '20FT',
        'is_active' => true,
    ]);

    $customer = $parties->create($owner, $company, null, [
        'name' => 'Quote Customer',
        'contact_number' => '9810000001',
        'state' => 'MH',
        'city' => 'Mumbai',
        'is_gst_applicable' => false,
    ], [['role' => PartyRoleType::Customer->value, 'attributes' => []]], 'Customer');

    $transporter = $parties->create($owner, $company, null, [
        'name' => 'Quote Transporter',
        'contact_number' => '9820000001',
        'email' => 'quote.transporter@example.test',
        'pan' => 'AAACQ1111Q',
        'state' => 'MH',
        'city' => 'Pune',
        'is_gst_applicable' => false,
    ], [[
        'role' => PartyRoleType::Transporter->value,
        'attributes' => [
            'pan' => 'AAACQ1111Q',
            'pan_status' => 'active',
            'declaration' => true,
            'goods_vehicles_count' => 2,
        ],
    ]], 'Transporter');

    $enquiry = app(EnquiryService::class)->createManual($company, $branch, $owner, [
        'customer_party_id' => $customer->id,
        'from_state_id' => $state->id,
        'from_city_id' => $fromCity->id,
        'to_state_id' => $state->id,
        'to_city_id' => $toCity->id,
        'vehicle_type_id' => $truckType->id,
        'vehicle_quantity' => 1,
        'goods_type_id' => $goodsType->id,
        'weight_mt' => '12.5',
    ]);

    return compact('owner', 'company', 'branch', 'enquiry', 'transporter');
}

function quotationPageHttpAs(User $user, Company $company, Branch $branch): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($company, $branch);
}

test('request quotations opens dedicated page for authorized owner', function (): void {
    $ctx = quotationPageWorkspace();
    quotationPageHttpAs($ctx['owner'], $ctx['company'], $ctx['branch']);

    $this->get(route('branch.enquiries.quotation-requests.create', $ctx['enquiry']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/enquiries/request-quotations')
            ->where('enquiry.id', $ctx['enquiry']->id)
            ->has('quotation_comm')
            ->has('urls.transporters_search')
            ->has('urls.quotation_requests_store'));
});

test('unrelated customer cannot open quotation request page', function (): void {
    $ctx = quotationPageWorkspace();
    $outsider = User::factory()->customer()->create(['password' => Hash::make('secret')]);
    quotationPageHttpAs($outsider, $ctx['company'], $ctx['branch']);

    $this->get(route('branch.enquiries.quotation-requests.create', $ctx['enquiry']))
        ->assertRedirect(route('workspace.landing'));
});
