<?php

/**
 * Phase 5 (OwnFleet) and Phase 6 (Broker) RBAC certification — forged HTTP mutations.
 *
 * Complements ModulePermissionHttpDenialTest, OwnerOperationalPermissionHttpTest,
 * SubscriptionRoleCombinationTest, OwnFleetNoFreightViewTest, and Broker service suites.
 *
 * Invariants:
 * - Server-side denials must not mutate durable state.
 * - Verified Company Owner receives full Customer-domain operational permissions
 *   for subscribed modules; unsubscribed modules and cross-company mutations remain denied.
 * - Ordinary users require both role permissions and company subscription entitlements.
 * - No-Freight personas: financial amounts absent from Inertia props (server redaction).
 */

use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\Rbac\PermissionCodes;
use App\Models\BrokerInvoice;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\TransporterVoucher;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

test('owner designation allows subscribed branch mutations without branch role while unsubscribed and cross-tenant writes stay denied', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);
    $otherOwner = User::factory()->customer()->create();

    expect(app(CompanyAccessService::class)->canViewBranchOperationsPanel(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
    ))->toBeTrue();

    rbacHttpAs($ctx['owner'], $ctx);
    test()->get(route('dashboard'))->assertOk();

    // Subscribed OwnFleet mutation succeeds for Owner without an ordinary branch role.
    rbacHttpAs($ctx['owner'], $ctx);
    test()->post(route('branch.trips.cancel', $trip), [
        'cancellation_remark' => 'Owner operational cancel',
    ])->assertRedirect();

    expect($trip->fresh()->status)->toBe(TripStatus::Cancelled);

    // Cross-company Owner/user cannot cancel another company's trip.
    $pending = tripCreatePendingTrip($ctx);
    $otherCompany = app(CompanyWorkspaceService::class)->createCompany($otherOwner, 'Foreign Cancel Co');
    $otherBranch = $otherCompany->branches()->firstOrFail();
    rbacHttpAs($otherOwner, ['company' => $otherCompany, 'branch' => $otherBranch]);
    test()->post(route('branch.trips.cancel', $pending), [
        'cancellation_remark' => 'Cross-tenant forged cancel',
    ])->assertNotFound();
    expect($pending->fresh()->status)->toBe(TripStatus::Pending);
});

test('branch operator without trip.create cannot forge atomic ownfleet bilty and trip', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx, 'AAECP1111Z');
    rbacRevokeRolePermission('customer.operator', PermissionCodes::TRIP_CREATE);
    $operator = rbacBranchPersona($ctx, 'customer.operator', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::TRIP_VIEW,
    ]);

    $beforeLrs = LorryReceipt::query()->count();
    $beforeTrips = Trip::query()->count();
    rbacHttpAs($operator, $ctx);
    rbacExpectHttpDenied(test()->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'number_mode' => 'auto',
        'lr_date' => now()->toDateString(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $customer->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Denied operator atomic cargo',
            'package_count' => 1,
            'actual_weight' => 1000,
            'charged_weight' => 1000,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 500,
            'goods_value' => 500,
        ]],
    ]));

    expect(LorryReceipt::query()->count())->toBe($beforeLrs)
        ->and(Trip::query()->count())->toBe($beforeTrips);
});

test('viewer forged trip cancel and individual invoice create leave durable state unchanged', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $customer = tripCreateBillingCustomer($ctx);
    $trip = tripCreatePendingTrip($ctx);
    $lr = $trip->lorryReceipt()->firstOrFail();
    tripAssignBillingCustomer($lr, $customer, $ctx);
    tripCompleteTrip($ctx, $trip->fresh());
    $status = app(LorryReceiptOperationalStatusService::class);
    $status->changeStatus($lr->fresh(), $ctx['member'], [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
    ]);
    $status->changeStatus($lr->fresh(), $ctx['member'], [
        'status' => LrStatus::Delivered->value,
        'ending_odometer' => '1150',
    ]);

    $pending = tripCreatePendingTrip($ctx);
    $pendingStatus = $pending->fresh()->status;
    $invoiceBefore = BrokerInvoice::query()->count();

    rbacHttpAs($ctx['viewer'], $ctx);
    rbacExpectHttpDenied(test()->post(route('branch.trips.cancel', $pending), [
        'cancellation_remark' => 'Forged viewer cancel',
    ]));
    expect($pending->fresh()->status)->toBe($pendingStatus);

    rbacHttpAs($ctx['viewer'], $ctx);
    $invoiceResponse = test()->post(route('branch.ftl-invoices.store'), [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->fresh()->id],
        'invoice_number' => 'FORGED-INV',
        'suggested_invoice_number' => 'FORGED-INV',
        'invoice_date' => tripCompanyToday($ctx),
    ]);

    expect(BrokerInvoice::query()->count())->toBe($invoiceBefore);
    $invoiceResponse->assertForbidden();
});

test('custom role with trip view only cannot forge dispatch', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);
    $dispatchOnlyViewer = rbacCustomBranchPersona(
        $ctx,
        'customer.cert_trip_view_only',
        'Cert trip view only',
        [PermissionCodes::TRIP_VIEW],
    );

    $beforeStatus = $trip->fresh()->status;
    rbacHttpAs($dispatchOnlyViewer, $ctx);
    rbacExpectHttpDenied(test()->post(route('branch.trips.dispatch', $trip), [
        'starting_odometer' => 100,
    ]));

    expect($trip->fresh()->status)->toBe($beforeStatus)
        ->and($trip->fresh()->status)->toBe(TripStatus::Pending);
});

test('branch admin may dispatch when entitled', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);

    rbacHttpAs($ctx['member'], $ctx);
    test()->post(route('branch.trips.dispatch', $trip), [
        'starting_odometer' => 50,
    ])->assertRedirect();

    expect($trip->fresh()->status)->toBe(TripStatus::InProgress);
});

test('viewer and operator forged broker lorry hire and voucher writes are denied', function () {
    brokerGrantLorryHirePermissions();
    tripGrant('customer.viewer', PermissionCodes::BROKER_VOUCHER_VIEW);

    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $lr = brokerCreateBrokerLr($ctx);
    $hire = brokerCreateLorryHire($ctx);

    $hireBeforeStatus = $hire->fresh()->status;
    $hireCount = LorryHire::query()->count();
    $voucherCount = TransporterVoucher::query()->count();

    rbacRevokeRolePermission('customer.operator', PermissionCodes::BROKER_VOUCHER_CREATE);
    $operator = rbacBranchPersona($ctx, 'customer.operator', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::BROKER_LORRY_HIRE_VIEW,
    ]);

    rbacHttpAs($ctx['viewer'], $ctx);
    rbacExpectHttpDenied(test()->post(route('branch.broker.lorry-hires.store-from-lr', $lr), [
        'goods_lines' => brokerGoodsPayloadFromLr($lr),
    ]));
    expect(LorryHire::query()->count())->toBe($hireCount);

    rbacHttpAs($ctx['viewer'], $ctx);
    rbacExpectHttpDenied(test()->post(route('branch.broker.lorry-hires.cancel', $hire), [
        'reason' => 'Forged viewer cancel',
        'settle_outstanding' => false,
    ]));
    expect($hire->fresh()->status)->toBe($hireBeforeStatus);

    rbacHttpAs($operator, $ctx);
    $voucherResponse = test()->post(route('branch.broker.vouchers.store'), [
        'lines' => [['lorry_hire_id' => $hire->id, 'amount' => '100.00']],
        'payment_type' => 'advance',
        'payment_mode' => 'cash',
        'voucher_date' => now()->toDateString(),
    ]);
    expect(in_array($voucherResponse->status(), [403, 302, 422], true))->toBeTrue()
        ->and(TransporterVoucher::query()->count())->toBe($voucherCount);
});

test('owner without branch role can create subscribed broker lorry hire while unsubscribed ownfleet stays denied', function () {
    brokerGrantLorryHirePermissions();

    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $lr = brokerCreateBrokerLr($ctx);

    $before = LorryHire::query()->count();
    rbacHttpAs($ctx['owner'], $ctx);
    test()->post(route('branch.broker.lorry-hires.store-from-lr', $lr), [
        'goods_lines' => brokerGoodsPayloadFromLr($lr),
    ])->assertRedirect();

    expect(LorryHire::query()->count())->toBe($before + 1);

    // Unsubscribed OwnFleet bilty/trip creation remains blocked even for the Owner.
    rbacHttpAs($ctx['owner'], $ctx);
    $ownVehicle = Vehicle::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => null,
        'registration_number' => 'MH12OWNUNSUB1',
        'is_active' => true,
        'ownership' => VehicleOwnership::Own->value,
    ]);
    $beforeTrips = Trip::query()->count();
    rbacExpectHttpDenied(test()->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ownVehicle->id,
        'number_mode' => 'auto',
        'lr_date' => now()->toDateString(),
        'billing_customer_party_id' => $lr->billing_customer_party_id,
        'goods' => [[
            'goods_type_id' => $lr->goodsRows()->firstOrFail()->goods_type_id,
            'package_type_id' => $lr->goodsRows()->firstOrFail()->package_type_id,
            'goods_description' => 'Unsubscribed OwnFleet cargo',
            'package_count' => 1,
            'actual_weight' => 1000,
            'charged_weight' => 1000,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 500,
        ]],
    ]));
    expect(Trip::query()->count())->toBe($beforeTrips);
});

test('no-freight viewer and operator receive null broker lorry hire freight on show', function () {
    brokerGrantLorryHirePermissions();
    foreach ([
        PermissionCodes::BROKER_LORRY_HIRE_VIEW,
    ] as $code) {
        tripGrant('customer.viewer_no_freight', $code);
        tripGrant('customer.operator_no_freight', $code);
    }

    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);

    $nfViewer = rbacBranchPersona($ctx, 'customer.viewer_no_freight');
    $nfOperator = rbacBranchPersona($ctx, 'customer.operator_no_freight');

    rbacHttpAs($nfViewer, $ctx);
    test()->get(route('branch.broker.lorry-hires.show', $hire))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('lorryHire.freight_total', null));

    rbacHttpAs($nfOperator, $ctx);
    test()->get(route('branch.broker.lorry-hires.show', $hire))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('lorryHire.freight_total', null));
});
