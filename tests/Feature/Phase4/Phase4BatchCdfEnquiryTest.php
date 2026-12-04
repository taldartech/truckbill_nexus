<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Communications\CommunicationCreditService;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationCreditEntryType;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Enquiry\EnquiryAssignmentService;
use App\Domains\Enquiry\EnquiryConversionService;
use App\Domains\Enquiry\EnquiryQuotationService;
use App\Domains\Enquiry\EnquiryService;
use App\Domains\Enquiry\Enums\EnquiryStatus;
use App\Domains\Enquiry\Enums\QuotationSelectionStatus;
use App\Domains\Enquiry\Exceptions\EnquiryAuthorizationException;
use App\Domains\Enquiry\Exceptions\EnquiryConflictException;
use App\Domains\Enquiry\Exceptions\EnquiryDomainException;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\Branch;
use App\Models\City;
use App\Models\CommunicationConsent;
use App\Models\CommunicationDeliveryRequest;
use App\Models\Company;
use App\Models\Enquiry;
use App\Models\EnquiryCommunicationLink;
use App\Models\EnquiryConversion;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\OwnerCatalogueItem;
use App\Models\Party;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\State;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Outbox\OutboxMessage;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\CommunicationFoundationSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    $this->seed(SubscriptionCatalogueSeeder::class);
    $this->seed(TdsReferenceRulesSeeder::class);
});

afterEach(function () {
    TenantContextHolder::clear();
});

function cdfGrant(string $roleSlug, string $code): void
{
    $role = Role::query()
        ->where('domain', PermissionDomain::Customer->value)
        ->where('slug', $roleSlug)
        ->firstOrFail();
    $permission = Permission::query()->where('code', $code)->firstOrFail();
    RolePermission::query()->firstOrCreate(
        ['role_id' => $role->id, 'permission_id' => $permission->id],
        ['deactivated_at' => null],
    );
    Cache::flush();
}

/**
 * @return array{
 *     owner: User,
 *     company: Company,
 *     branch: Branch,
 *     member: User,
 *     customer: Party,
 *     truckOwner: Party,
 *     transporter: Party,
 *     truck: OwnerCatalogueItem,
 *     goodsType: OwnerCatalogueItem,
 *     packageType: OwnerCatalogueItem,
 *     vehicle: Vehicle,
 *     enquiry: Enquiry,
 *     otherCompany: Company,
 *     otherBranch: Branch
 * }
 */
/**
 * @return array{state: State, mumbai: City, pune: City}
 */
function cdfEnquiryGeo(): array
{
    $state = State::query()->firstOrCreate(
        ['country_code' => 'IN', 'code' => 'MH'],
        ['id' => (string) Str::uuid(), 'name' => 'Maharashtra', 'gst_code' => '27', 'is_active' => true],
    );

    $city = fn (string $name): City => City::query()->firstOrCreate(
        ['state_id' => $state->id, 'name_normalized' => City::normalizeName($name)],
        ['id' => (string) Str::uuid(), 'name' => $name, 'is_active' => true],
    );

    $mumbai = $city('Mumbai');
    $pune = $city('Pune');

    return compact('state', 'mumbai', 'pune');
}

function cdfWorkspace(): array
{
    foreach ([
        PermissionCodes::ENQUIRY_VIEW,
        PermissionCodes::ENQUIRY_CREATE,
        PermissionCodes::ENQUIRY_EDIT,
        PermissionCodes::ENQUIRY_ASSIGN,
        PermissionCodes::ENQUIRY_CONVERT,
        PermissionCodes::LR_CREATE,
    ] as $code) {
        cdfGrant('customer.admin', $code);
    }

    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);
    $parties = app(PartyService::class);

    $owner = User::factory()->customer()->create(['password' => Hash::make('secret')]);
    $company = $workspace->createCompany($owner, 'CDF Enquiry Co');
    $branch = $company->branches()->firstOrFail();

    test()->actingAs($owner);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);

    $member = User::factory()->customer()->create();
    $membership = $workspace->addMembership($company, $member, 'Join');
    $assignment = $workspace->assignBranch($membership, $branch, 'Assign');
    $rbac->assignCustomerBranchRole(
        $owner,
        $membership,
        $branch,
        $assignment,
        Role::query()->where('slug', 'customer.admin')->where('domain', PermissionDomain::Customer->value)->firstOrFail(),
        'Admin',
    );

    $goodsType = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $owner->id,
        'catalogue_type' => OwnerCatalogueType::GoodsType->value,
        'code' => 'G-CDF',
        'name' => 'CDF Goods',
        'is_active' => true,
    ]);
    $packageType = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $owner->id,
        'catalogue_type' => OwnerCatalogueType::PackageType->value,
        'code' => 'P-CDF',
        'name' => 'CDF Package',
        'is_active' => true,
    ]);
    $truck = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $owner->id,
        'catalogue_type' => OwnerCatalogueType::TruckType->value,
        'code' => 'T-CDF',
        'name' => 'CDF Truck',
        'is_active' => true,
    ]);

    TenantContextHolder::inject(new TenantContext(
        companyId: $company->id,
        branchId: $branch->id,
        ownerId: (string) $company->owner_user_id,
    ));

    $customer = $parties->create(
        actor: $owner,
        company: $company,
        branch: null,
        attributes: [
            'name' => 'CDF Customer',
            'contact_number' => '9800010001',
            'state' => 'MH',
            'city' => 'Mumbai',
            'is_gst_applicable' => false,
        ],
        roles: [['role' => PartyRoleType::Customer->value, 'attributes' => []]],
        remark: 'Create customer',
    );

    $transporter = $parties->create(
        actor: $owner,
        company: $company,
        branch: null,
        attributes: [
            'name' => 'CDF Transporter',
            'contact_number' => '9800010002',
            'email' => 'cdf-transporter@demo.test',
            'pan' => 'ABCDE1234F',
            'state' => 'MH',
            'city' => 'Thane',
            'is_gst_applicable' => false,
        ],
        roles: [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => [
                'pan' => 'ABCDE1234F',
                'pan_status' => 'active',
                'declaration' => true,
                'goods_vehicles_count' => 2,
            ],
        ]],
        remark: 'Create transporter',
    );

    $truckOwner = $parties->create(
        actor: $owner,
        company: $company,
        branch: null,
        attributes: [
            'name' => 'CDF Truck Owner',
            'contact_number' => '9800010003',
            'pan' => 'OWNER1234A',
            'state' => 'MH',
            'city' => 'Pune',
            'is_gst_applicable' => false,
        ],
        roles: [[
            'role' => PartyRoleType::TruckOwner->value,
            'attributes' => [
                'pan' => 'OWNER1234A',
                'pan_status' => 'active',
                'declaration' => true,
                'goods_vehicles_count' => 1,
            ],
        ]],
        remark: 'Create truck owner',
    );

    $vehicle = Vehicle::query()->create([
        'company_id' => $company->id,
        'branch_id' => null,
        'registration_number' => 'MH12CDF001',
        'is_active' => true,
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => $truckOwner->id,
        'truck_type_id' => $truck->id,
    ]);

    $geo = cdfEnquiryGeo();
    $enquiry = app(EnquiryService::class)->createManual($company, $branch, $owner, [
        'customer_party_id' => $customer->id,
        'from_state_id' => $geo['state']->id,
        'from_city_id' => $geo['mumbai']->id,
        'to_state_id' => $geo['state']->id,
        'to_city_id' => $geo['pune']->id,
        'vehicle_type_id' => $truck->id,
        'vehicle_quantity' => 2,
        'goods_type_id' => $goodsType->id,
        'weight_mt' => 5,
    ]);

    TenantContextHolder::clear();

    $otherOwner = User::factory()->customer()->create();
    $otherCompany = $workspace->createCompany($otherOwner, 'CDF Other Co');
    $otherBranch = $otherCompany->branches()->firstOrFail();

    return [
        'owner' => $owner,
        'company' => $company,
        'branch' => $branch,
        'member' => $member,
        'customer' => $customer,
        'truckOwner' => $truckOwner,
        'transporter' => $transporter,
        'truck' => $truck,
        'goodsType' => $goodsType,
        'packageType' => $packageType,
        'vehicle' => $vehicle,
        'enquiry' => $enquiry,
        'otherCompany' => $otherCompany,
        'otherBranch' => $otherBranch,
    ];
}

function cdfActivate(array $ctx): void
{
    TenantContextHolder::inject(new TenantContext(
        companyId: $ctx['company']->id,
        branchId: $ctx['branch']->id,
        ownerId: (string) $ctx['company']->owner_user_id,
    ));
}

test('website enquiry can be assigned to branch with history', function () {
    $ctx = cdfWorkspace();
    $unassigned = Enquiry::factory()->forCompany($ctx['company'])->unassigned()->create();

    cdfActivate($ctx);
    $updated = app(EnquiryAssignmentService::class)->assign($ctx['company'], $ctx['branch'], $unassigned, $ctx['owner'], [
        'to_branch_id' => $ctx['branch']->id,
        'to_assigned_user_id' => $ctx['member']->id,
        'remark' => 'Assign to operations desk',
    ]);

    expect($updated->branch_id)->toBe($ctx['branch']->id)
        ->and($updated->assigned_user_id)->toBe($ctx['member']->id)
        ->and($updated->assignmentHistories)->toHaveCount(1)
        ->and($updated->status)->toBe(EnquiryStatus::UnderReview);
});

test('duplicate quotation for transporter is rejected', function () {
    $ctx = cdfWorkspace();
    $quotations = app(EnquiryQuotationService::class);
    cdfActivate($ctx);

    $quotations->create($ctx['company'], $ctx['branch'], $ctx['enquiry'], $ctx['owner'], [
        'transporter_party_id' => $ctx['transporter']->id,
        'quoted_freight' => 12000,
    ]);

    expect(fn () => $quotations->create($ctx['company'], $ctx['branch'], $ctx['enquiry'], $ctx['owner'], [
        'transporter_party_id' => $ctx['transporter']->id,
        'quoted_freight' => 15000,
    ]))->toThrow(EnquiryConflictException::class);
});

test('preferred quotation selection updates status and deselects others', function () {
    $ctx = cdfWorkspace();
    $quotations = app(EnquiryQuotationService::class);
    cdfActivate($ctx);

    $first = $quotations->create($ctx['company'], $ctx['branch'], $ctx['enquiry'], $ctx['owner'], [
        'transporter_party_id' => $ctx['transporter']->id,
        'quoted_freight' => 10000,
    ]);

    $otherTransporter = app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'CDF Transporter B',
            'contact_number' => '9800010003',
            'pan' => 'BCDEF1234G',
            'state' => 'MH',
            'city' => 'Nashik',
            'is_gst_applicable' => false,
        ],
        roles: [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => [
                'pan' => 'BCDEF1234G',
                'pan_status' => 'active',
                'declaration' => true,
                'goods_vehicles_count' => 1,
            ],
        ]],
        remark: 'Second transporter',
    );

    $second = $quotations->create($ctx['company'], $ctx['branch'], $ctx['enquiry'], $ctx['owner'], [
        'transporter_party_id' => $otherTransporter->id,
        'quoted_freight' => 9000,
    ]);

    $enquiry = $quotations->selectPreferred($ctx['company'], $ctx['branch'], $ctx['enquiry'], $first, $ctx['owner']);

    expect($enquiry->status)->toBe(EnquiryStatus::Selected)
        ->and($first->fresh()->selection_status)->toBe(QuotationSelectionStatus::Preferred)
        ->and($second->fresh()->selection_status)->toBe(QuotationSelectionStatus::NotSelected);
});

test('broadcast request enqueues outbox only', function () {
    $this->seed(CommunicationFoundationSeeder::class);
    $ctx = cdfWorkspace();
    cdfActivate($ctx);

    CommunicationConsent::query()->create([
        'company_id' => $ctx['company']->id,
        'subject_type' => 'party',
        'subject_id' => $ctx['transporter']->id,
        'channel' => CommunicationChannel::Email->value,
        'status' => 'granted',
        'consented_at' => now(),
    ]);
    app(CommunicationCreditService::class)->record(
        $ctx['company'],
        CommunicationChannel::Email,
        CommunicationCreditEntryType::Included,
        10_000_000,
        referenceType: 'test',
        referenceId: $ctx['company']->id,
        actor: $ctx['owner'],
        settlementKey: 'cdf-email-test:'.$ctx['company']->id,
    );

    $request = app(EnquiryQuotationService::class)->requestBroadcast($ctx['company'], $ctx['branch'], $ctx['enquiry'], $ctx['owner'], [
        'transporter_party_ids' => [$ctx['transporter']->id],
        'channels' => ['email'],
        'idempotency_key' => 'broadcast-'.Str::uuid(),
    ]);

    expect($request->status->value)->toBe('queued')
        ->and(CommunicationDeliveryRequest::query()->where('subject_id', $ctx['enquiry']->id)->exists())->toBeTrue()
        ->and(EnquiryCommunicationLink::query()->where('enquiry_id', $ctx['enquiry']->id)->exists())->toBeTrue()
        ->and(OutboxMessage::query()->where('event_type', 'quotation.broadcast.requested')->exists())->toBeTrue();
});

test('option c conversion creates n lrs with reconciliation and idempotency', function () {
    $ctx = cdfWorkspace();
    cdfActivate($ctx);

    $quotations = app(EnquiryQuotationService::class);
    $quote = $quotations->create($ctx['company'], $ctx['branch'], $ctx['enquiry'], $ctx['owner'], [
        'transporter_party_id' => $ctx['transporter']->id,
        'quoted_freight' => 20000,
        'extra_charges_amount' => 1000,
    ]);
    $quotations->selectPreferred($ctx['company'], $ctx['branch'], $ctx['enquiry'], $quote, $ctx['owner']);

    $conversion = app(EnquiryConversionService::class);
    $preview = $conversion->preview($ctx['company'], $ctx['branch'], $ctx['enquiry']->fresh());
    expect($preview['eligible'])->toBeTrue();

    $payload = [
        'workflow_context' => 'broker',
        'vehicle_id' => $ctx['vehicle']->id,
        'customer_freight_total' => 26000,
        'idempotency_key' => 'conv-'.$ctx['enquiry']->id,
        'vehicles' => collect($preview['suggested_vehicles'])->map(fn (array $vehicle): array => [
            'goods' => $vehicle['goods'],
        ])->all(),
    ];

    $result = $conversion->convert($ctx['company'], $ctx['branch'], $ctx['enquiry']->fresh(), $ctx['owner'], $payload);

    expect($result['lorry_receipts'])->toHaveCount(2)
        ->and($result['lorry_hires'])->toHaveCount(2)
        ->and($result['lorry_receipts'][0]->intended_payee_type)->toBe('agency')
        ->and($result['lorry_receipts'][0]->intended_payee_party_id)->toBe($ctx['transporter']->id)
        ->and($result['lorry_hires'][0]->transporter_party_id)->toBe($ctx['transporter']->id)
        ->and($result['lorry_receipts'][1]->intended_payee_type)->toBe('agency')
        ->and($result['lorry_receipts'][1]->intended_payee_party_id)->toBe($ctx['transporter']->id)
        ->and($result['lorry_hires'][1]->transporter_party_id)->toBe($ctx['transporter']->id)
        ->and(EnquiryConversion::query()->where('enquiry_id', $ctx['enquiry']->id)->count())->toBe(1)
        ->and($ctx['enquiry']->fresh()->status)->toBe(EnquiryStatus::Converted)
        ->and(LorryReceipt::query()->where('company_id', $ctx['company']->id)->count())->toBe(2)
        ->and(LorryHire::query()->where('company_id', $ctx['company']->id)->count())->toBe(2)
        ->and(Trip::query()->where('company_id', $ctx['company']->id)->count())->toBe(0);

    $again = $conversion->convert($ctx['company'], $ctx['branch'], $ctx['enquiry']->fresh(), $ctx['owner'], $payload);
    expect($again['conversion']->id)->toBe($result['conversion']->id)
        ->and(LorryReceipt::query()->where('company_id', $ctx['company']->id)->count())->toBe(2)
        ->and(LorryHire::query()->where('company_id', $ctx['company']->id)->count())->toBe(2);
});

test('enquiry conversion using pay to owner resolves the market truck owner and rejects quotation transporter promotion', function () {
    $ctx = cdfWorkspace();
    cdfActivate($ctx);

    $quotations = app(EnquiryQuotationService::class);
    $quote = $quotations->create($ctx['company'], $ctx['branch'], $ctx['enquiry'], $ctx['owner'], [
        'transporter_party_id' => $ctx['transporter']->id,
        'quoted_freight' => 22000,
    ]);
    $quotations->selectPreferred($ctx['company'], $ctx['branch'], $ctx['enquiry'], $quote, $ctx['owner']);

    $conversion = app(EnquiryConversionService::class);
    $preview = $conversion->preview($ctx['company'], $ctx['branch'], $ctx['enquiry']->fresh());
    $vehiclesPayload = collect($preview['suggested_vehicles'])
        ->map(fn (array $vehicle): array => ['goods' => $vehicle['goods']])
        ->all();

    $result = $conversion->convert($ctx['company'], $ctx['branch'], $ctx['enquiry']->fresh(), $ctx['owner'], [
        'workflow_context' => 'broker',
        'vehicle_id' => $ctx['vehicle']->id,
        'customer_freight_total' => 28000,
        'intended_payee_type' => 'owner',
        'idempotency_key' => 'conv-owner-'.$ctx['enquiry']->id,
        'vehicles' => $vehiclesPayload,
    ]);

    expect($result['lorry_receipts'])->toHaveCount(2)
        ->and($result['lorry_hires'])->toHaveCount(2)
        ->and($result['lorry_receipts'][0]->intended_payee_type)->toBe('owner')
        ->and($result['lorry_receipts'][0]->intended_payee_party_id)->toBe($ctx['truckOwner']->id)
        ->and($result['lorry_hires'][0]->transporter_party_id)->toBe($ctx['truckOwner']->id)
        ->and($result['lorry_receipts'][1]->intended_payee_type)->toBe('owner')
        ->and($result['lorry_receipts'][1]->intended_payee_party_id)->toBe($ctx['truckOwner']->id);
});

test('enquiry conversion using agency persists agency pay to type and transporter party', function () {
    $ctx = cdfWorkspace();
    cdfActivate($ctx);

    $quotations = app(EnquiryQuotationService::class);
    $quote = $quotations->create($ctx['company'], $ctx['branch'], $ctx['enquiry'], $ctx['owner'], [
        'transporter_party_id' => $ctx['transporter']->id,
        'quoted_freight' => 19500,
    ]);
    $quotations->selectPreferred($ctx['company'], $ctx['branch'], $ctx['enquiry'], $quote, $ctx['owner']);

    $conversion = app(EnquiryConversionService::class);
    $preview = $conversion->preview($ctx['company'], $ctx['branch'], $ctx['enquiry']->fresh());
    $vehiclesPayload = collect($preview['suggested_vehicles'])
        ->map(fn (array $vehicle): array => ['goods' => $vehicle['goods']])
        ->all();

    $result = $conversion->convert($ctx['company'], $ctx['branch'], $ctx['enquiry']->fresh(), $ctx['owner'], [
        'workflow_context' => 'broker',
        'vehicle_id' => $ctx['vehicle']->id,
        'customer_freight_total' => 25000,
        'intended_payee_type' => 'agency',
        'intended_payee_party_id' => $ctx['transporter']->id,
        'idempotency_key' => 'conv-agency-'.$ctx['enquiry']->id,
        'vehicles' => $vehiclesPayload,
    ]);

    expect($result['lorry_receipts'])->toHaveCount(2)
        ->and($result['lorry_hires'])->toHaveCount(2)
        ->and($result['lorry_receipts'][0]->intended_payee_type)->toBe('agency')
        ->and($result['lorry_receipts'][0]->intended_payee_party_id)->toBe($ctx['transporter']->id)
        ->and($result['lorry_hires'][0]->transporter_party_id)->toBe($ctx['transporter']->id)
        ->and($result['lorry_receipts'][0]->intended_payee_party_id)->not->toBe($ctx['truckOwner']->id);
});

test('enquiry conversion supports dual role party as truck owner or agency with single identity', function () {
    $ctx = cdfWorkspace();
    cdfActivate($ctx);

    $dualParty = app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'CDF Dual Role Partner',
            'contact_number' => '9800010090',
            'pan' => 'DUALP1234Z',
            'state' => 'MH',
            'city' => 'Pune',
            'is_gst_applicable' => false,
        ],
        roles: [
            [
                'role' => PartyRoleType::TruckOwner->value,
                'attributes' => ['pan' => 'DUALP1234Z', 'pan_status' => 'active', 'declaration' => true, 'goods_vehicles_count' => 2],
            ],
            [
                'role' => PartyRoleType::Transporter->value,
                'attributes' => ['pan' => 'DUALP1234Z', 'pan_status' => 'active', 'declaration' => true, 'goods_vehicles_count' => 2],
            ],
        ],
        remark: 'Dual role party',
    );

    $dualVehicle = app(VehicleService::class)->create($ctx['owner'], $ctx['company'], null, [
        'registration_number' => 'MH12DL1234',
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => $dualParty->id,
        'truck_type_id' => $ctx['truck']->id,
        'is_active' => true,
    ], 'Dual market vehicle');

    $quotations = app(EnquiryQuotationService::class);
    $quote = $quotations->create($ctx['company'], $ctx['branch'], $ctx['enquiry'], $ctx['owner'], [
        'transporter_party_id' => $dualParty->id,
        'quoted_freight' => 18000,
    ]);
    $quotations->selectPreferred($ctx['company'], $ctx['branch'], $ctx['enquiry'], $quote, $ctx['owner']);

    $conversion = app(EnquiryConversionService::class);
    $preview = $conversion->preview($ctx['company'], $ctx['branch'], $ctx['enquiry']->fresh());
    $vehiclesPayload = collect($preview['suggested_vehicles'])
        ->map(fn (array $vehicle): array => ['goods' => $vehicle['goods']])
        ->all();

    $ownerResult = $conversion->convert($ctx['company'], $ctx['branch'], $ctx['enquiry']->fresh(), $ctx['owner'], [
        'workflow_context' => 'broker',
        'vehicle_id' => $dualVehicle->id,
        'customer_freight_total' => 24000,
        'intended_payee_type' => 'owner',
        'idempotency_key' => 'conv-dual-owner-'.$ctx['enquiry']->id,
        'vehicles' => $vehiclesPayload,
    ]);
    expect($ownerResult['lorry_receipts'][0]->intended_payee_type)->toBe('owner')
        ->and($ownerResult['lorry_receipts'][0]->intended_payee_party_id)->toBe($dualParty->id);

    $geo = cdfEnquiryGeo();
    $secondEnquiry = app(EnquiryService::class)->createManual($ctx['company'], $ctx['branch'], $ctx['owner'], [
        'customer_party_id' => $ctx['customer']->id,
        'from_state_id' => $geo['state']->id,
        'from_city_id' => $geo['mumbai']->id,
        'to_state_id' => $geo['state']->id,
        'to_city_id' => $geo['pune']->id,
        'vehicle_type_id' => $ctx['truck']->id,
        'vehicle_quantity' => 1,
        'goods_type_id' => $ctx['goodsType']->id,
        'weight_mt' => 4,
    ]);
    $quote2 = $quotations->create($ctx['company'], $ctx['branch'], $secondEnquiry, $ctx['owner'], [
        'transporter_party_id' => $dualParty->id,
        'quoted_freight' => 15000,
    ]);
    $quotations->selectPreferred($ctx['company'], $ctx['branch'], $secondEnquiry->fresh(), $quote2, $ctx['owner']);

    $agencyCustomer = app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'CDF Agency Dual Consignor',
            'contact_number' => '9800010099',
            'state' => 'MH',
            'city' => 'Mumbai',
            'is_gst_applicable' => false,
        ],
        roles: [
            ['role' => PartyRoleType::Customer->value, 'attributes' => []],
            ['role' => PartyRoleType::Consignor->value, 'attributes' => []],
            ['role' => PartyRoleType::Consignee->value, 'attributes' => []],
        ],
        remark: 'Agency shipper/receiver',
    );

    $agencyResult = $conversion->convert($ctx['company'], $ctx['branch'], $secondEnquiry->fresh(), $ctx['owner'], [
        'workflow_context' => 'broker',
        'idempotency_key' => 'conv-dual-agency-'.$secondEnquiry->id,
        'booking_details' => [
            'billing_customer_party_id' => $agencyCustomer->id,
            'consignor_party_id' => $agencyCustomer->id,
            'consignee_party_id' => $agencyCustomer->id,
            'vehicle_id' => $dualVehicle->id,
            'goods' => [[
                'goods_type_id' => $ctx['goodsType']->id,
                'goods_description' => 'Dual party agency goods',
                'actual_weight' => '4000',
                'charged_weight' => '4000',
                'freight_rate_type' => 'fixed_amount',
                'freight_rate' => '21000.00',
            ]],
            'lorry_hire_goods_lines' => [[
                'goods_type_id' => $ctx['goodsType']->id,
                'goods_description' => 'Agreed hire',
                'actual_weight' => '4000',
                'charged_weight' => '4000',
                'freight_rate_type' => 'fixed_amount',
                'freight_rate' => '15000.00',
            ]],
        ],
    ]);
    expect($agencyResult['lorry_receipts'][0]->intended_payee_type)->toBe('agency')
        ->and($agencyResult['lorry_receipts'][0]->intended_payee_party_id)->toBe($dualParty->id)
        ->and($agencyResult['lorry_hires'][0]->transporter_party_id)->toBe($dualParty->id);
});

test('enquiry conversion handles market truck without associated owner by rejecting pay to owner and allowing agency', function () {
    $ctx = cdfWorkspace();
    cdfActivate($ctx);

    $ownerlessVehicle = app(VehicleService::class)->create($ctx['owner'], $ctx['company'], null, [
        'registration_number' => 'MH12NW1234',
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => null,
        'truck_type_id' => $ctx['truck']->id,
        'is_active' => true,
    ], 'Ownerless market vehicle');

    $quotations = app(EnquiryQuotationService::class);
    $quote = $quotations->create($ctx['company'], $ctx['branch'], $ctx['enquiry'], $ctx['owner'], [
        'transporter_party_id' => $ctx['transporter']->id,
        'quoted_freight' => 16000,
    ]);
    $quotations->selectPreferred($ctx['company'], $ctx['branch'], $ctx['enquiry'], $quote, $ctx['owner']);

    $conversion = app(EnquiryConversionService::class);
    $preview = $conversion->preview($ctx['company'], $ctx['branch'], $ctx['enquiry']->fresh());
    $vehiclesPayload = collect($preview['suggested_vehicles'])
        ->map(fn (array $vehicle): array => ['goods' => $vehicle['goods']])
        ->all();

    expect(fn () => $conversion->convert($ctx['company'], $ctx['branch'], $ctx['enquiry']->fresh(), $ctx['owner'], [
        'workflow_context' => 'broker',
        'vehicle_id' => $ownerlessVehicle->id,
        'customer_freight_total' => 23000,
        'intended_payee_type' => 'owner',
        'idempotency_key' => 'conv-ownerless-fail-'.$ctx['enquiry']->id,
        'vehicles' => $vehiclesPayload,
    ]))->toThrow(ValidationException::class, 'no Truck Owner');

    $agencyResult = $conversion->convert($ctx['company'], $ctx['branch'], $ctx['enquiry']->fresh(), $ctx['owner'], [
        'workflow_context' => 'broker',
        'vehicle_id' => $ownerlessVehicle->id,
        'customer_freight_total' => 23000,
        'idempotency_key' => 'conv-ownerless-agency-'.$ctx['enquiry']->id,
        'vehicles' => $vehiclesPayload,
    ]);
    expect($agencyResult['lorry_receipts'])->toHaveCount(2)
        ->and($agencyResult['lorry_hires'])->toHaveCount(2)
        ->and($agencyResult['lorry_receipts'][0]->intended_payee_type)->toBe('agency')
        ->and($agencyResult['lorry_receipts'][0]->intended_payee_party_id)->toBe($ctx['transporter']->id);
});

test('enquiry quotations remain transporter only and conversion rejects invalid payee roles without auto granting roles', function () {
    $ctx = cdfWorkspace();
    cdfActivate($ctx);

    $quotations = app(EnquiryQuotationService::class);

    // Truck Owner without Transporter role cannot quote on an enquiry.
    expect(fn () => $quotations->create($ctx['company'], $ctx['branch'], $ctx['enquiry'], $ctx['owner'], [
        'transporter_party_id' => $ctx['truckOwner']->id,
        'quoted_freight' => 17000,
    ]))->toThrow(ValidationException::class, 'active Transporter role');

    $quote = $quotations->create($ctx['company'], $ctx['branch'], $ctx['enquiry'], $ctx['owner'], [
        'transporter_party_id' => $ctx['transporter']->id,
        'quoted_freight' => 17500,
    ]);
    $quotations->selectPreferred($ctx['company'], $ctx['branch'], $ctx['enquiry'], $quote, $ctx['owner']);

    $conversion = app(EnquiryConversionService::class);
    $preview = $conversion->preview($ctx['company'], $ctx['branch'], $ctx['enquiry']->fresh());
    $vehiclesPayload = collect($preview['suggested_vehicles'])
        ->map(fn (array $vehicle): array => ['goods' => $vehicle['goods']])
        ->all();

    // Passing Transporter-only party as Owner payee must fail without auto-granting TruckOwner.
    expect(fn () => $conversion->convert($ctx['company'], $ctx['branch'], $ctx['enquiry']->fresh(), $ctx['owner'], [
        'workflow_context' => 'broker',
        'vehicle_id' => $ctx['vehicle']->id,
        'customer_freight_total' => 22000,
        'intended_payee_type' => 'owner',
        'intended_payee_party_id' => $ctx['transporter']->id,
        'idempotency_key' => 'conv-invalid-owner-'.$ctx['enquiry']->id,
        'vehicles' => $vehiclesPayload,
    ]))->toThrow(ValidationException::class);

    // Legacy / misconfigured vehicle with Transporter-only owner must still reject Owner Pay To cleanly.
    $legacyInvalidVehicle = Vehicle::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => null,
        'registration_number' => 'MH12BADOWN',
        'is_active' => true,
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => $ctx['transporter']->id,
        'truck_type_id' => $ctx['truck']->id,
    ]);
    expect(fn () => $conversion->convert($ctx['company'], $ctx['branch'], $ctx['enquiry']->fresh(), $ctx['owner'], [
        'workflow_context' => 'broker',
        'vehicle_id' => $legacyInvalidVehicle->id,
        'customer_freight_total' => 22000,
        'intended_payee_type' => 'owner',
        'idempotency_key' => 'conv-legacy-bad-owner-'.$ctx['enquiry']->id,
        'vehicles' => $vehiclesPayload,
    ]))->toThrow(ValidationException::class, 'active Truck Owner role');

    // Passing TruckOwner-only party as Agency payee must fail without auto-granting Transporter.
    expect(fn () => $conversion->convert($ctx['company'], $ctx['branch'], $ctx['enquiry']->fresh(), $ctx['owner'], [
        'workflow_context' => 'broker',
        'vehicle_id' => $ctx['vehicle']->id,
        'customer_freight_total' => 22000,
        'intended_payee_type' => 'agency',
        'intended_payee_party_id' => $ctx['truckOwner']->id,
        'idempotency_key' => 'conv-invalid-agency-'.$ctx['enquiry']->id,
        'vehicles' => $vehiclesPayload,
    ]))->toThrow(ValidationException::class, 'active Transporter role');

    expect($ctx['transporter']->roles()->where('role', PartyRoleType::TruckOwner->value)->exists())->toBeFalse()
        ->and($ctx['truckOwner']->roles()->where('role', PartyRoleType::Transporter->value)->exists())->toBeFalse();
});

test('tenant isolation blocks cross company conversion preview', function () {
    $ctx = cdfWorkspace();
    TenantContextHolder::inject(new TenantContext(
        companyId: $ctx['otherCompany']->id,
        branchId: $ctx['otherBranch']->id,
        ownerId: (string) $ctx['otherCompany']->owner_user_id,
    ));

    $conversion = app(EnquiryConversionService::class);

    expect(fn () => $conversion->preview($ctx['otherCompany'], $ctx['otherBranch'], $ctx['enquiry']))
        ->toThrow(EnquiryAuthorizationException::class);
});

test('assignment tenant isolation rejects foreign branch context', function () {
    $ctx = cdfWorkspace();
    $unassigned = Enquiry::factory()->forCompany($ctx['company'])->unassigned()->create();

    expect(fn () => app(EnquiryAssignmentService::class)->assign(
        $ctx['company'],
        $ctx['otherBranch'],
        $unassigned,
        $ctx['owner'],
        ['to_branch_id' => $ctx['branch']->id, 'remark' => 'Cross branch attempt'],
    ))->toThrow(EnquiryDomainException::class);
});
