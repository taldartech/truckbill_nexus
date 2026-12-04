<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Communications\CommunicationCreditService;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationCreditEntryType;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Enquiry\EnquiryBookingDetailsService;
use App\Domains\Enquiry\EnquiryConversionService;
use App\Domains\Enquiry\EnquiryQuotationComparisonService;
use App\Domains\Enquiry\EnquiryQuotationService;
use App\Domains\Enquiry\EnquiryService;
use App\Domains\Enquiry\Enums\EnquiryStatus;
use App\Domains\Enquiry\Exceptions\EnquiryAuthorizationException;
use App\Domains\Enquiry\Exceptions\EnquiryDomainException;
use App\Domains\Enquiry\Webhook\EnquiryWebhookCredentialService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Tax\Exceptions\TaxDomainException;
use App\Models\Branch;
use App\Models\City;
use App\Models\CommunicationConsent;
use App\Models\CommunicationDeliveryRequest;
use App\Models\Company;
use App\Models\CustomerWebSession;
use App\Models\Enquiry;
use App\Models\EnquiryCommunicationLink;
use App\Models\EnquiryConversion;
use App\Models\EnquiryQuotation;
use App\Models\EnquiryQuotationRevision;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\OwnerCatalogueItem;
use App\Models\Party;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\State;
use App\Models\Station;
use App\Models\TdsRule;
use App\Models\User;
use App\Models\Vehicle;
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

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

function bookingHttpAs(User $user, Company $company, Branch $branch): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($company, $branch);
}

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    $this->seed(SubscriptionCatalogueSeeder::class);
    $this->seed(TdsReferenceRulesSeeder::class);
    $this->seed(CommunicationFoundationSeeder::class);
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

/**
 * @return array{
 *   owner: User,
 *   company: Company,
 *   branch: Branch,
 *   customer: Party,
 *   consignor: Party,
 *   consignee: Party,
 *   transporter1: Party,
 *   transporter2: Party,
 *   truckOwner: Party,
 *   driver: Party,
 *   marketVehicle: Vehicle,
 *   goodsType: OwnerCatalogueItem,
 *   truckType: OwnerCatalogueItem,
 *   state: State,
 *   fromCity: City,
 *   toCity: City
 * }
 */
function setupBrokerBookingWorkspace(): array
{
    $workspace = app(CompanyWorkspaceService::class);
    $parties = app(PartyService::class);
    $vehicles = app(VehicleService::class);

    $owner = User::factory()->customer()->create(['password' => Hash::make('secret')]);
    $company = $workspace->createCompany($owner, 'Booking Flow Co '.Str::random(5));
    $branch = $company->branches()->firstOrFail();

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
        ['state_id' => $state->id, 'name_normalized' => City::normalizeName('Pune')],
        ['id' => (string) Str::uuid(), 'name' => 'Pune', 'is_active' => true],
    );

    $goodsType = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $owner->id,
        'catalogue_type' => OwnerCatalogueType::GoodsType->value,
        'code' => 'G-'.Str::upper(Str::random(4)),
        'name' => 'Steel Coils',
        'is_active' => true,
    ]);
    $truckType = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $owner->id,
        'catalogue_type' => OwnerCatalogueType::TruckType->value,
        'code' => 'T-'.Str::upper(Str::random(4)),
        'name' => '32FT MXL',
        'is_active' => true,
    ]);

    $customer = $parties->create($owner, $company, null, [
        'name' => 'Apex Industries',
        'contact_number' => '9811111111',
        'email' => 'apex@customer.test',
        'state' => 'MH',
        'city' => 'Mumbai',
        'is_gst_applicable' => false,
    ], [['role' => PartyRoleType::Customer->value, 'attributes' => []]], 'Customer');

    $consignor = $parties->create($owner, $company, null, [
        'name' => 'Apex Plant',
        'contact_number' => '9811111112',
        'state' => 'MH',
        'city' => 'Mumbai',
        'is_gst_applicable' => false,
    ], [['role' => PartyRoleType::Consignor->value, 'attributes' => []]], 'Consignor');

    $consignee = $parties->create($owner, $company, null, [
        'name' => 'Apex Warehouse',
        'contact_number' => '9811111113',
        'state' => 'MH',
        'city' => 'Pune',
        'is_gst_applicable' => false,
    ], [['role' => PartyRoleType::Consignee->value, 'attributes' => []]], 'Consignee');

    $transporter1 = $parties->create($owner, $company, null, [
        'name' => 'Alpha Roadlines',
        'contact_number' => '9822222221',
        'email' => 'alpha@roadlines.test',
        'pan' => 'AAACA1111A',
        'state' => 'MH',
        'city' => 'Mumbai',
        'is_gst_applicable' => false,
    ], [[
        'role' => PartyRoleType::Transporter->value,
        'attributes' => ['pan' => 'AAACA1111A', 'pan_status' => 'active', 'declaration' => true, 'goods_vehicles_count' => 2],
    ]], 'Transporter 1');

    $transporter2 = $parties->create($owner, $company, null, [
        'name' => 'Beta Carriers',
        'contact_number' => '9822222222',
        'email' => 'beta@carriers.test',
        'pan' => 'AAACB2222B',
        'state' => 'MH',
        'city' => 'Pune',
        'is_gst_applicable' => false,
    ], [[
        'role' => PartyRoleType::Transporter->value,
        'attributes' => ['pan' => 'AAACB2222B', 'pan_status' => 'active', 'declaration' => true, 'goods_vehicles_count' => 3],
    ]], 'Transporter 2');

    $truckOwner = $parties->create($owner, $company, null, [
        'name' => 'Fleet Owner Only',
        'contact_number' => '9833333333',
        'pan' => 'AAACC3333C',
        'state' => 'MH',
        'city' => 'Pune',
        'is_gst_applicable' => false,
    ], [[
        'role' => PartyRoleType::TruckOwner->value,
        'attributes' => ['pan' => 'AAACC3333C', 'pan_status' => 'active', 'declaration' => true, 'goods_vehicles_count' => 1],
    ]], 'Truck Owner');

    $driver = $parties->create($owner, $company, null, [
        'name' => 'Ramesh Temporary',
        'contact_number' => '9844444444',
        'state' => 'MH',
        'city' => 'Mumbai',
        'is_gst_applicable' => false,
    ], [[
        'role' => PartyRoleType::Driver->value,
        'attributes' => ['driver_type' => 'temporary', 'license_number' => 'MH1220260001'],
    ]], 'Driver');

    $marketVehicle = $vehicles->create($owner, $company, null, [
        'registration_number' => 'MH12TR'.random_int(1000, 9999),
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => $truckOwner->id,
        'truck_type_id' => $truckType->id,
        'is_active' => true,
    ], 'Market truck');

    foreach ([$transporter1, $transporter2] as $party) {
        foreach ([CommunicationChannel::WhatsApp, CommunicationChannel::Sms, CommunicationChannel::Email] as $ch) {
            CommunicationConsent::query()->create([
                'company_id' => $company->id,
                'subject_type' => 'party',
                'subject_id' => $party->id,
                'channel' => $ch->value,
                'status' => 'granted',
                'consented_at' => now(),
            ]);
        }
    }

    $credits = app(CommunicationCreditService::class);
    foreach ([CommunicationChannel::WhatsApp, CommunicationChannel::Sms, CommunicationChannel::Email] as $ch) {
        $credits->record(
            $company,
            $ch,
            CommunicationCreditEntryType::Included,
            25_000_000,
            referenceType: 'test',
            referenceId: $company->id,
            actor: $owner,
            settlementKey: 'test-credit-'.$company->id.'-'.$ch->value,
        );
    }

    return compact(
        'owner', 'company', 'branch', 'customer', 'consignor', 'consignee',
        'transporter1', 'transporter2', 'truckOwner', 'driver', 'marketVehicle',
        'goodsType', 'truckType', 'state', 'fromCity', 'toCity'
    );
}

test('API intake preserves backward contract, matches existing customer without duplicates, and rejects invalid credentials', function (): void {
    $ctx = setupBrokerBookingWorkspace();

    $createdCred = app(EnquiryWebhookCredentialService::class)->create($ctx['company'], $ctx['owner'], 'site-v1');
    $token = $createdCred['plain_token'];

    $headers = fn (string $bearer, array $extra = []): array => array_merge([
        'Authorization' => 'Bearer '.$bearer,
        'Accept' => 'application/json',
        'Idempotency-Key' => (string) Str::uuid(),
        'X-TruckBill-Timestamp' => (string) time(),
        'X-TruckBill-Nonce' => (string) Str::uuid(),
    ], $extra);

    $invalid = $this->postJson('/api/v1/enquiries', [
        'external_reference' => 'API-BAD-001',
        'customer_name' => 'Unknown',
        'customer_phone' => '9999999999',
        'pickup_location' => 'Mumbai',
        'delivery_location' => 'Pune',
        'vehicle_type_id' => $ctx['truckType']->id,
        'vehicle_quantity' => 1,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'goods_description' => 'Steel',
            'actual_weight' => 5000,
        ]],
    ], $headers('tb_enq_wrong_secret_token_value'));
    $invalid->assertUnauthorized();
    expect(Enquiry::query()->where('company_id', $ctx['company']->id)->count())->toBe(0);

    $beforePartyCount = Party::query()->where('company_id', $ctx['company']->id)->count();

    // Matches existing customer unambiguously by mobile without creating duplicate Party rows.
    $response = $this->postJson('/api/v1/enquiries', [
        'external_reference' => 'API-MATCH-001',
        'customer_name' => 'Apex Industries',
        'customer_phone' => '9811111111',
        'customer_email' => 'apex@customer.test',
        'pickup_location' => 'Mumbai Port',
        'delivery_location' => 'Pune Chakan',
        'vehicle_type_id' => $ctx['truckType']->id,
        'special_requirements' => 'Tarpaulin covered, side loading',
        'vehicle_quantity' => 1,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'goods_description' => 'Steel Coils',
            'actual_weight' => 10000,
        ]],
    ], $headers($token));
    $response->assertCreated();

    $enquiry = Enquiry::query()->where('company_id', $ctx['company']->id)->firstOrFail();
    expect($enquiry->status)->toBe(EnquiryStatus::New)
        ->and($enquiry->customer_party_id)->toBe($ctx['customer']->id)
        ->and($enquiry->pending_master_resolution)->toBeNull()
        ->and($enquiry->special_requirements)->toBe('Tarpaulin covered, side loading')
        ->and(Party::query()->where('company_id', $ctx['company']->id)->count())->toBe($beforePartyCount);

    // Replay with the same Idempotency-Key returns existing enquiry without duplicating.
    $idemKey = (string) Str::uuid();
    $freshPayload = [
        'external_reference' => 'API-MATCH-002',
        'customer_name' => 'Apex Industries',
        'customer_phone' => '9811111111',
        'pickup_location' => 'Mumbai Port',
        'delivery_location' => 'Pune Chakan',
        'vehicle_type_id' => $ctx['truckType']->id,
        'vehicle_quantity' => 1,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'goods_description' => 'Steel Coils',
            'actual_weight' => 10000,
        ]],
    ];
    $first = $this->postJson('/api/v1/enquiries', $freshPayload, $headers($token, ['Idempotency-Key' => $idemKey]))->assertCreated();
    $replay = $this->postJson('/api/v1/enquiries', $freshPayload, $headers($token, ['Idempotency-Key' => $idemKey]))->assertOk();
    expect($replay->json('data.id'))->toBe($first->json('data.id'))
        ->and(Enquiry::query()->where('company_id', $ctx['company']->id)->count())->toBe(2);

    // Unmatched customer retains submitted details without auto-creating duplicate Party masters.
    $unmatched = $this->postJson('/api/v1/enquiries', [
        'external_reference' => 'API-NEWLEAD-003',
        'customer_name' => 'Fresh Lead Transport Co',
        'customer_phone' => '9777777777',
        'pickup_location' => 'Nashik',
        'delivery_location' => 'Surat',
        'vehicle_type_id' => $ctx['truckType']->id,
        'vehicle_quantity' => 1,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'goods_description' => 'Pallets',
            'actual_weight' => 3000,
        ]],
    ], $headers($token));
    $unmatched->assertCreated();

    $unmatchedEnquiry = Enquiry::query()->where('external_reference', 'API-NEWLEAD-003')->firstOrFail();
    expect($unmatchedEnquiry->customer_party_id)->toBeNull()
        ->and($unmatchedEnquiry->external_customer_name)->toBe('Fresh Lead Transport Co')
        ->and($unmatchedEnquiry->external_customer_phone)->toBe('9777777777')
        ->and(Party::query()->where('company_id', $ctx['company']->id)->count())->toBe($beforePartyCount);
});

test('transporter search filters active transporters only, sends sanitized phase 9 quotation requests, compares quotations, and negotiates finalization', function (): void {
    $ctx = setupBrokerBookingWorkspace();
    bookingHttpAs($ctx['owner'], $ctx['company'], $ctx['branch']);

    // Remote transporter endpoint excludes Customer and TruckOwner-only parties.
    $searchRes = $this->getJson(route('branch.enquiries.transporters'));
    $searchRes->assertOk();
    $names = collect($searchRes->json('data'))->pluck('name')->all();
    expect($names)->toContain('Alpha Roadlines', 'Beta Carriers')
        ->and($names)->not->toContain('Apex Industries', 'Fleet Owner Only', 'Ramesh Temporary');

    TenantContextHolder::inject(new TenantContext(
        companyId: $ctx['company']->id,
        branchId: $ctx['branch']->id,
        ownerId: (string) $ctx['company']->owner_user_id,
    ));

    $enquiry = app(EnquiryService::class)->createManual($ctx['company'], $ctx['branch'], $ctx['owner'], [
        'customer_party_id' => $ctx['customer']->id,
        'consignor_party_id' => $ctx['consignor']->id,
        'consignee_party_id' => $ctx['consignee']->id,
        'from_state_id' => $ctx['state']->id,
        'from_city_id' => $ctx['fromCity']->id,
        'to_state_id' => $ctx['state']->id,
        'to_city_id' => $ctx['toCity']->id,
        'vehicle_type_id' => $ctx['truckType']->id,
        'vehicle_quantity' => 1,
        'goods_type_id' => $ctx['goodsType']->id,
        'weight_mt' => '10',
        'special_requirements' => 'Waterproof body',
    ]);

    $quotations = app(EnquiryQuotationService::class);
    $reqResult = $quotations->requestQuotations($ctx['company'], $ctx['branch'], $enquiry, $ctx['owner'], [
        'transporter_party_ids' => [$ctx['transporter1']->id, $ctx['transporter2']->id],
        'channels' => ['email'],
    ]);

    expect($enquiry->fresh()->status)->toBe(EnquiryStatus::QuotationRequested)
        ->and($reqResult['links'])->toHaveCount(2)
        ->and(CommunicationDeliveryRequest::query()->where('subject_id', $enquiry->id)->count())->toBe(2);

    $link = EnquiryCommunicationLink::query()->where('enquiry_id', $enquiry->id)->firstOrFail();
    expect($link->message_preview)->toContain($enquiry->enquiry_number)
        ->and($link->message_preview)->not->toContain('billing freight')
        ->and($link->message_preview)->not->toContain('Apex Industries');

    // Record requested quote & direct manual revision.
    $q1 = $quotations->create($ctx['company'], $ctx['branch'], $enquiry->fresh(), $ctx['owner'], [
        'transporter_party_id' => $ctx['transporter1']->id,
        'quoted_freight' => 20000,
        'rate_basis' => FreightRateType::FixedAmount->value,
        'expected_delivery_duration' => 'Tomorrow 9 AM',
    ]);
    $q2 = $quotations->create($ctx['company'], $ctx['branch'], $enquiry->fresh(), $ctx['owner'], [
        'transporter_party_id' => $ctx['transporter2']->id,
        'quoted_freight' => 2100,
        'rate_basis' => FreightRateType::PerActualWeight->value,
        'rate_semantics' => 'weight_mt',
    ]);

    expect($enquiry->fresh()->status)->toBe(EnquiryStatus::QuotationsReceived)
        ->and($q1->source)->toBe('requested');

    // Revise q1 with mandatory remark (no duplicate active rows, snapshot preserved).
    $revised = $quotations->update($ctx['company'], $ctx['branch'], $enquiry->fresh(), $q1, $ctx['owner'], [
        'quoted_freight' => 19500,
        'rate_basis' => FreightRateType::FixedAmount->value,
    ], 'Revised rate on phone call');

    expect((string) $revised->quoted_freight)->toBe('19500.00')
        ->and($revised->revision_count)->toBe(1)
        ->and(EnquiryQuotationRevision::query()->where('quotation_id', $q1->id)->count())->toBe(1)
        ->and(EnquiryQuotation::query()->where('enquiry_id', $enquiry->id)->where('transporter_party_id', $ctx['transporter1']->id)->count())->toBe(1);

    // Comparison compares 19500 fixed vs 2100/MT * 10MT = 21000; lowest comparable is q1.
    $comp = app(EnquiryQuotationComparisonService::class)->analyze($enquiry->fresh('quotations', 'goodsRows'));
    expect($comp['lowest_quotation_id'])->toBe($q1->id)
        ->and($comp['by_quotation_id'][$q2->id]['comparable_total'])->toBe('21000.00');

    // Finalize with negotiated freight (preserves original quoted_freight = 19500).
    $finalizedEnquiry = $quotations->finalizeTransporter(
        $ctx['company'],
        $ctx['branch'],
        $enquiry->fresh(),
        $q1->fresh(),
        $ctx['owner'],
        agreedFreight: 18500,
        remark: 'Negotiated down to 18500',
    );
    expect($finalizedEnquiry->status)->toBe(EnquiryStatus::Selected)
        ->and((string) $q1->fresh()->quoted_freight)->toBe('19500.00')
        ->and((string) $q1->fresh()->agreed_freight)->toBe('18500.00');
});

test('transporter change resets transporter specific booking details and atomic conversion rolls back cleanly on lorry hire failure before succeeding on retry', function (): void {
    $ctx = setupBrokerBookingWorkspace();

    $enquiry = app(EnquiryService::class)->createManual($ctx['company'], $ctx['branch'], $ctx['owner'], [
        'customer_party_id' => $ctx['customer']->id,
        'consignor_party_id' => $ctx['consignor']->id,
        'consignee_party_id' => $ctx['consignee']->id,
        'from_state_id' => $ctx['state']->id,
        'from_city_id' => $ctx['fromCity']->id,
        'to_state_id' => $ctx['state']->id,
        'to_city_id' => $ctx['toCity']->id,
        'vehicle_type_id' => $ctx['truckType']->id,
        'vehicle_quantity' => 1,
        'goods_type_id' => $ctx['goodsType']->id,
        'weight_mt' => '10',
    ]);

    $quotations = app(EnquiryQuotationService::class);
    $q1 = $quotations->create($ctx['company'], $ctx['branch'], $enquiry, $ctx['owner'], [
        'transporter_party_id' => $ctx['transporter1']->id,
        'quoted_freight' => 19000,
    ]);
    $q2 = $quotations->create($ctx['company'], $ctx['branch'], $enquiry->fresh(), $ctx['owner'], [
        'transporter_party_id' => $ctx['transporter2']->id,
        'quoted_freight' => 18000,
    ]);
    $quotations->finalizeTransporter($ctx['company'], $ctx['branch'], $enquiry->fresh(), $q1, $ctx['owner'], 18500);

    $detailsService = app(EnquiryBookingDetailsService::class);

    // Save draft with customer freight & vehicle; incomplete lorry hire leaves BookingDetailsPending when vehicle missing, or complete when present.
    $detailsService->saveDraft($ctx['company'], $ctx['branch'], $enquiry->fresh(), $ctx['owner'], [
        'billing_customer_party_id' => $ctx['customer']->id,
        'consignor_party_id' => $ctx['consignor']->id,
        'consignee_party_id' => $ctx['consignee']->id,
        'vehicle_id' => '',
        'driver_party_id' => $ctx['driver']->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'goods_description' => 'Steel Coils',
            'actual_weight' => '10000',
            'charged_weight' => '10000',
            'freight_rate_type' => 'fixed_amount',
            'freight_rate' => '25000.00',
        ]],
    ]);
    expect($enquiry->fresh()->status)->toBe(EnquiryStatus::BookingDetailsPending);

    // Reject confidential field in pending details request.
    expect(fn () => $detailsService->requestPendingDetails($ctx['company'], $ctx['branch'], $enquiry->fresh(), $ctx['owner'], [
        'channel' => 'whatsapp',
        'requested_fields' => ['customer_freight'],
    ]))->toThrow(ValidationException::class);

    // Send valid pending details request.
    $pendingLink = $detailsService->requestPendingDetails($ctx['company'], $ctx['branch'], $enquiry->fresh(), $ctx['owner'], [
        'channel' => 'email',
        'requested_fields' => ['truck_number', 'driver_name'],
    ]);
    expect($pendingLink->request_kind)->toBe(EnquiryCommunicationLink::KIND_PENDING_DETAILS_REQUEST);

    // Change finalized transporter to q2 -> clears vehicle, driver, and hire freight; preserves Customer Freight (25000).
    $detailsService->saveDraft($ctx['company'], $ctx['branch'], $enquiry->fresh(), $ctx['owner'], [
        'vehicle_id' => $ctx['marketVehicle']->id,
    ]);
    $quotations->changeFinalizedTransporter($ctx['company'], $ctx['branch'], $enquiry->fresh(), $q2, $ctx['owner'], 'Switched to lower carrier', 17500);

    $afterSwitch = $enquiry->fresh();
    expect($afterSwitch->status)->toBe(EnquiryStatus::Selected)
        ->and($afterSwitch->booking_details['vehicle_id'] ?? null)->toBeNull()
        ->and($afterSwitch->booking_details['driver_party_id'] ?? null)->toBeNull()
        ->and($afterSwitch->booking_details['goods'][0]['freight_rate'])->toBe('25000.00');

    // Fill complete valid booking details for conversion.
    $detailsService->saveDraft($ctx['company'], $ctx['branch'], $afterSwitch, $ctx['owner'], [
        'vehicle_id' => $ctx['marketVehicle']->id,
        'driver_party_id' => $ctx['driver']->id,
    ]);

    // Force a controlled Lorry Hire failure (missing TDS rule -> TaxDomainException inside atomic transaction).
    TdsRule::query()->delete();
    expect(fn () => app(EnquiryConversionService::class)->convert($ctx['company'], $ctx['branch'], $enquiry->fresh(), $ctx['owner'], [
        'workflow_context' => LrWorkflowContext::Broker->value,
        'idempotency_key' => 'atomic-fail-key',
    ]))->toThrow(TaxDomainException::class);

    // Zero partial Bilty or Lorry Hire or Conversion may remain!
    expect(LorryReceipt::query()->where('company_id', $ctx['company']->id)->count())->toBe(0)
        ->and(LorryHire::query()->where('company_id', $ctx['company']->id)->count())->toBe(0)
        ->and(EnquiryConversion::query()->where('enquiry_id', $enquiry->id)->count())->toBe(0)
        ->and($enquiry->fresh()->status)->not->toBe(EnquiryStatus::Converted);

    // Restore TDS rules and retry cleanly -> atomically creates 1 Bilty + 1 Lorry Hire with separated freight (25000 vs 17500).
    $this->seed(TdsReferenceRulesSeeder::class);
    $result = app(EnquiryConversionService::class)->convert($ctx['company'], $ctx['branch'], $enquiry->fresh(), $ctx['owner'], [
        'workflow_context' => LrWorkflowContext::Broker->value,
        'idempotency_key' => 'atomic-success-key',
    ]);

    expect($result['lorry_receipts'])->toHaveCount(1)
        ->and($result['lorry_hires'])->toHaveCount(1)
        ->and((string) $result['lorry_receipts'][0]->freight_total)->toBe('25000.00')
        ->and((string) $result['lorry_hires'][0]->freight_total)->toBe('17500.00')
        ->and($result['lorry_receipts'][0]->intended_payee_type)->toBe('agency')
        ->and($result['lorry_receipts'][0]->intended_payee_party_id)->toBe($ctx['transporter2']->id)
        ->and($result['lorry_hires'][0]->transporter_party_id)->toBe($ctx['transporter2']->id)
        ->and($enquiry->fresh()->status)->toBe(EnquiryStatus::Converted);

    // Repeated call with same idempotency_key returns existing records cleanly; new key throws 409 Conflict; changing finalized transporter after conversion fails.
    $idempotentReplay = app(EnquiryConversionService::class)->convert($ctx['company'], $ctx['branch'], $enquiry->fresh(), $ctx['owner'], [
        'workflow_context' => LrWorkflowContext::Broker->value,
        'idempotency_key' => 'atomic-success-key',
    ]);
    expect($idempotentReplay['conversion']->id)->toBe($result['conversion']->id)
        ->and(LorryReceipt::query()->where('company_id', $ctx['company']->id)->count())->toBe(1)
        ->and(LorryHire::query()->where('company_id', $ctx['company']->id)->count())->toBe(1);

    expect(fn () => app(EnquiryConversionService::class)->convert($ctx['company'], $ctx['branch'], $enquiry->fresh(), $ctx['owner'], [
        'workflow_context' => LrWorkflowContext::Broker->value,
        'idempotency_key' => 'different-key',
    ]))->toThrow(ValidationException::class);

    expect(fn () => $quotations->changeFinalizedTransporter($ctx['company'], $ctx['branch'], $enquiry->fresh(), $q1, $ctx['owner'], 'Late switch'))
        ->toThrow(EnquiryDomainException::class);
});

test('security enforces broker entitlement, combined bilty plus lorry hire permissions, and cross company isolation', function (): void {
    $ctx = setupBrokerBookingWorkspace();

    $otherOwner = User::factory()->customer()->create();
    $otherCompany = app(CompanyWorkspaceService::class)->createCompany($otherOwner, 'Foreign Co');
    $otherBranch = $otherCompany->branches()->firstOrFail();

    TenantContextHolder::inject(new TenantContext($otherCompany->id, $otherBranch->id, (string) $otherCompany->owner_user_id));
    $foreignTruck = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $otherOwner->id,
        'catalogue_type' => OwnerCatalogueType::TruckType->value,
        'code' => 'T-FOR',
        'name' => 'Foreign Truck',
        'is_active' => true,
    ]);
    $foreignVehicle = app(VehicleService::class)->create($otherOwner, $otherCompany, null, [
        'registration_number' => 'MH14FR9999',
        'ownership' => VehicleOwnership::Market->value,
        'truck_type_id' => $foreignTruck->id,
        'is_active' => true,
    ], 'Foreign market truck');

    TenantContextHolder::inject(new TenantContext($ctx['company']->id, $ctx['branch']->id, (string) $ctx['company']->owner_user_id));

    $enquiry = app(EnquiryService::class)->createManual($ctx['company'], $ctx['branch'], $ctx['owner'], [
        'customer_party_id' => $ctx['customer']->id,
        'consignor_party_id' => $ctx['consignor']->id,
        'consignee_party_id' => $ctx['consignee']->id,
        'from_state_id' => $ctx['state']->id,
        'from_city_id' => $ctx['fromCity']->id,
        'to_state_id' => $ctx['state']->id,
        'to_city_id' => $ctx['toCity']->id,
        'vehicle_type_id' => $ctx['truckType']->id,
        'vehicle_quantity' => 1,
        'goods_type_id' => $ctx['goodsType']->id,
        'weight_mt' => '8',
    ]);
    $quotations = app(EnquiryQuotationService::class);
    $quote = $quotations->create($ctx['company'], $ctx['branch'], $enquiry, $ctx['owner'], [
        'transporter_party_id' => $ctx['transporter1']->id,
        'quoted_freight' => 15000,
    ]);
    $quotations->finalizeTransporter($ctx['company'], $ctx['branch'], $enquiry->fresh(), $quote, $ctx['owner']);

    // Cross-company vehicle rejected cleanly.
    expect(fn () => app(EnquiryBookingDetailsService::class)->saveDraft($ctx['company'], $ctx['branch'], $enquiry->fresh(), $ctx['owner'], [
        'vehicle_id' => $foreignVehicle->id,
    ]))->toThrow(ValidationException::class);

    // User with enquiry.convert + lr.create but WITHOUT broker.lorry_hire.create cannot perform Broker conversion.
    $limitedUser = User::factory()->customer()->create();
    $workspace = app(CompanyWorkspaceService::class);
    $membership = $workspace->addMembership($ctx['company'], $limitedUser, 'Join');
    $assignment = $workspace->assignBranch($membership, $ctx['branch'], 'Assign');

    $customRole = Role::query()->create([
        'id' => (string) Str::uuid(),
        'slug' => 'limited.convert.only.'.Str::random(5),
        'name' => 'Limited Convert Without Hire',
        'domain' => PermissionDomain::Customer->value,
        'is_system' => false,
    ]);
    foreach ([
        PermissionCodes::PLATFORM_VIEW,
        PermissionCodes::ENQUIRY_VIEW,
        PermissionCodes::ENQUIRY_CONVERT,
        PermissionCodes::LR_CREATE,
    ] as $code) {
        $perm = Permission::query()->where('code', $code)->firstOrFail();
        RolePermission::query()->create(['role_id' => $customRole->id, 'permission_id' => $perm->id]);
    }
    app(RoleAssignmentService::class)->assignCustomerBranchRole($ctx['owner'], $membership, $ctx['branch'], $assignment, $customRole, 'Test');

    app(EnquiryBookingDetailsService::class)->saveDraft($ctx['company'], $ctx['branch'], $enquiry->fresh(), $ctx['owner'], [
        'vehicle_id' => $ctx['marketVehicle']->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'actual_weight' => '8000',
            'charged_weight' => '8000',
            'freight_rate_type' => 'fixed_amount',
            'freight_rate' => '21000.00',
        ]],
    ]);

    expect(fn () => app(EnquiryConversionService::class)->convert($ctx['company'], $ctx['branch'], $enquiry->fresh(), $limitedUser, [
        'workflow_context' => LrWorkflowContext::Broker->value,
        'idempotency_key' => 'missing-hire-perm',
    ]))->toThrow(EnquiryAuthorizationException::class);

    // Register filter & No-Freight View enforcement via HTTP Inertia endpoint.
    $noFreightUser = User::factory()->customer()->create();
    $nfMembership = $workspace->addMembership($ctx['company'], $noFreightUser, 'Join');
    $nfAssignment = $workspace->assignBranch($nfMembership, $ctx['branch'], 'Assign');
    $nfRole = Role::query()->create([
        'id' => (string) Str::uuid(),
        'slug' => 'enquiry.no.freight.'.Str::random(5),
        'name' => 'No Freight Enquiry Viewer',
        'domain' => PermissionDomain::Customer->value,
        'is_system' => false,
    ]);
    foreach ([
        PermissionCodes::PLATFORM_VIEW,
        PermissionCodes::ENQUIRY_VIEW,
        PermissionCodes::LR_VIEW,
    ] as $code) {
        $perm = Permission::query()->where('code', $code)->firstOrFail();
        RolePermission::query()->create(['role_id' => $nfRole->id, 'permission_id' => $perm->id]);
    }
    app(RoleAssignmentService::class)->assignCustomerBranchRole($ctx['owner'], $nfMembership, $ctx['branch'], $nfAssignment, $nfRole, 'No Freight');

    bookingHttpAs($noFreightUser, $ctx['company'], $ctx['branch']);

    $this->get(route('branch.enquiries.index', ['status' => EnquiryStatus::Selected->value]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/enquiries/index')
            ->where('enquiries.data.0.enquiry_number', $enquiry->enquiry_number)
            ->where('enquiries.data.0.primary_action.label', 'Complete Booking Details')
        );

    bookingHttpAs($noFreightUser, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.enquiries.show', $enquiry))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/enquiries/show')
            ->where('capabilities.view_freight', false)
            ->where('enquiry.quotations.0.quoted_freight', null)
            ->where('booking_details.financial_summary.visible', false)
            ->where('booking_details.financial_summary.customer_freight_total', null)
            ->where('booking_details.financial_summary.transporter_freight_total', null)
        );

    // Company without Broker entitlement cannot run Broker enquiry conversion (OwnFleet stays unaffected).
    TenantContextHolder::inject(new TenantContext(
        companyId: $ctx['company']->id,
        branchId: $ctx['branch']->id,
        ownerId: (string) $ctx['company']->owner_user_id,
    ));
    tripActivatePaidModules($ctx['owner'], $ctx['company'], [SubscriptionModule::OwnFleet->value]);
    expect(fn () => app(EnquiryConversionService::class)->convert($ctx['company'], $ctx['branch'], $enquiry->fresh(), $ctx['owner'], [
        'workflow_context' => LrWorkflowContext::Broker->value,
        'idempotency_key' => 'no-broker-entitlement',
    ]))->toThrow(EnquiryAuthorizationException::class);

    // OwnFleet enquiry conversion still creates only Bilty without forcing a Lorry Hire (§46).
    $fromStation = Station::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'name' => 'Own Origin Hub',
        'is_active' => true,
    ]);
    $toStation = Station::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'name' => 'Own Dest Hub',
        'is_active' => true,
    ]);
    $tyreLayout = createOwnerTyreLayout($ctx['owner'], '6x2');
    $ownVehicle = app(VehicleService::class)->create($ctx['owner'], $ctx['company'], null, [
        'registration_number' => 'MH12OW0001',
        'ownership' => VehicleOwnership::Own->value,
        'truck_type_id' => $ctx['truckType']->id,
        'tyre_layout_id' => $tyreLayout->id,
        'is_active' => true,
    ], 'Own truck');
    $ownEnquiry = app(EnquiryService::class)->createManual($ctx['company'], $ctx['branch'], $ctx['owner'], [
        'customer_party_id' => $ctx['customer']->id,
        'consignor_party_id' => $ctx['consignor']->id,
        'consignee_party_id' => $ctx['consignee']->id,
        'from_state_id' => $ctx['state']->id,
        'from_city_id' => $ctx['fromCity']->id,
        'to_state_id' => $ctx['state']->id,
        'to_city_id' => $ctx['toCity']->id,
        'vehicle_type_id' => $ctx['truckType']->id,
        'vehicle_quantity' => 1,
        'goods_type_id' => $ctx['goodsType']->id,
        'weight_mt' => '6',
    ]);
    $ownGoodsRow = $ownEnquiry->goodsRows()->firstOrFail();
    $ownResult = app(EnquiryConversionService::class)->convert($ctx['company'], $ctx['branch'], $ownEnquiry, $ctx['owner'], [
        'workflow_context' => LrWorkflowContext::OwnFleet->value,
        'idempotency_key' => 'ownfleet-preserved',
        'billing_party_id' => $ctx['customer']->id,
        'consignor_party_id' => $ctx['consignor']->id,
        'consignee_party_id' => $ctx['consignee']->id,
        'vehicle_id' => $ownVehicle->id,
        'from_station_id' => $fromStation->id,
        'to_station_id' => $toStation->id,
        'vehicles' => [[
            'vehicle_id' => $ownVehicle->id,
            'goods' => [[
                'goods_row_id' => $ownGoodsRow->id,
                'actual_weight' => 6000,
                'charged_weight' => 6000,
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => 14000,
            ]],
        ]],
    ]);
    expect($ownResult['lorry_receipts'])->toHaveCount(1)
        ->and($ownResult['lorry_hires'])->toHaveCount(0);
});
