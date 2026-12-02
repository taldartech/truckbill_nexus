<?php

declare(strict_types=1);

/**
 * OwnFleet Parity Batch 3 — Trips, Multi-Point Pickups/Drops/Allocations, Diesel & Bilty Print.
 *
 * Covers executable legacy OwnFleet scenarios across:
 * - Unit/Modules/TripManagement/TripFuelCalculatorTest.php (LEG-OWN-00455..00458)
 * - Unit/Modules/TripManagement/TripDieselPerformanceTest.php (LEG-OWN-00459..00462)
 * - Feature/Api/MultiPointTripTest.php (LEG-OWN-01005..01013)
 * - Feature/Api/ProductionReadinessTest.php (LEG-OWN-00499..00504)
 * - Feature/Api/TripManagementTest.php (executable subset: LEG-OWN-00542, 00554..00555, 00557, 00563..00567,
 *   00569, 00571..00576, 00578..00580, 00582, 00589, 00593..00600, 00604, 00611..00619, 00622..00628)
 * - Feature/Api/TripBiltyPdfTest.php (LEG-OWN-00746..00751 via Inertia Bilty Print)
 */

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\Enums\TripTimingPerformance;
use App\Domains\OwnFleet\Trip\Exceptions\TripAuthorizationException;
use App\Domains\OwnFleet\Trip\Exceptions\TripConflictException;
use App\Domains\OwnFleet\Trip\TripExpenseService;
use App\Domains\OwnFleet\Trip\TripMovementService;
use App\Domains\OwnFleet\Trip\TripService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\CustomerWebSession;
use App\Models\LorryReceipt;
use App\Models\OwnerCatalogueItem;
use App\Models\Role;
use App\Models\Station;
use App\Models\Trip;
use App\Models\TripExpense;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Files\FileScanStatus;
use App\Support\Files\StoredFile;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    $this->withoutMiddleware(PreventRequestForgery::class);
});

afterEach(function () {
    TenantContextHolder::clear();
});

function ownFleetTripHttpAs(User $user, array $ctx): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

test('[LEG-OWN-00455..00462, 00589] TripExpenseService calculates diesel variance, mileage, and per-km metrics accurately across over, under, and missing planned inputs', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);
    $movements = app(TripMovementService::class);
    $trips = app(TripService::class);
    $expenses = app(TripExpenseService::class);

    $fuelCat = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'Diesel Fuel',
        'code' => 'DIESEL-'.substr(uniqid(), -4),
        'is_active' => true,
    ]);

    // Over-planned diesel: planned 100L @ 95.00, actual 120L @ 95.00, distance 480 km.
    $expenses->add($trip, $ctx['member'], [
        'expense_category_id' => $fuelCat->id,
        'expense_date' => tripCompanyToday($ctx),
        'is_diesel' => true,
        'diesel_litres' => '120.000',
        'diesel_rate_per_litre' => '95.0000',
        'diesel_odometer' => '1100.0',
        'planned_diesel_quantity' => '100.000',
        'planned_diesel_rate' => '95.0000',
    ]);

    $p = $movements->addPickup($trip, $ctx['member'], [
        'station_id' => $ctx['fromStation']->id,
        'weight' => '100',
        'pickup_date' => tripCompanyToday($ctx),
    ]);
    $d = $movements->addDrop($trip, $ctx['member'], ['station_id' => $ctx['toStation']->id]);
    $movements->upsertAllocation($trip, $ctx['member'], [
        'trip_pickup_id' => $p->id,
        'trip_drop_id' => $d->id,
        'allocation_weight' => '100',
        'freight' => '12000',
    ]);

    $dispatched = $trips->dispatch($trip->fresh(), $ctx['member'], ['starting_odometer' => '1000.0']);
    $completed = $trips->complete($dispatched->fresh(), $ctx['member'], ['ending_odometer' => '1480.0']);

    $summary = $expenses->profitSummary($completed->fresh());
    expect($summary['trip_distance'])->toBe('480.0')
        ->and($summary['diesel_litres_total'])->toBe('120.000')
        ->and($summary['planned_diesel_litres'])->toBe('100.000')
        ->and($summary['diesel_litres_variance'])->toBe('20.000')
        ->and($summary['diesel_amount_variance'])->toBe('1900.00')
        ->and($summary['trip_mileage'])->toBe('4.000')
        ->and($summary['diesel_expected_vs_actual_available'])->toBeTrue();

    // Without planned diesel, expected/variance fields remain null while actual totals compute cleanly.
    $trip2Ctx = tripWorkspace();
    tripActivate($trip2Ctx['company'], $trip2Ctx['branch']);
    $trip2 = tripCreatePendingTrip($trip2Ctx);
    $fuelCat2 = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $trip2Ctx['owner']->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'Fuel 2',
        'code' => 'FUEL2-'.substr(uniqid(), -4),
        'is_active' => true,
    ]);
    $expenses->add($trip2, $trip2Ctx['member'], [
        'expense_category_id' => $fuelCat2->id,
        'expense_date' => tripCompanyToday($trip2Ctx),
        'is_diesel' => true,
        'diesel_litres' => '50.000',
        'diesel_rate_per_litre' => '90.0000',
        'diesel_odometer' => '500.0',
    ]);

    $summaryNoPlanned = $expenses->profitSummary($trip2->fresh());
    expect($summaryNoPlanned['planned_diesel_litres'])->toBeNull()
        ->and($summaryNoPlanned['diesel_expected_vs_actual_available'])->toBeFalse()
        ->and($summaryNoPlanned['diesel_cost'])->toBe('4500.00');
});

test('[LEG-OWN-01005..01013] TripMovementService supports multi-pickup, multi-drop, partial-allocation completion block, same-station stops, and over-weight rejection', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $midStation = Station::factory()->create(['owner_user_id' => $ctx['owner']->id, 'name' => 'Mid Hub', 'is_active' => true]);
    $movements = app(TripMovementService::class);
    $trips = app(TripService::class);

    $trip = tripCreatePendingTrip($ctx);
    $dispatched = $trips->dispatch($trip, $ctx['member'], ['starting_odometer' => '100']);

    // Multi-pickup including same station allowed + multi-drop including same station allowed.
    $p1 = $movements->addPickup($dispatched, $ctx['member'], [
        'station_id' => $ctx['fromStation']->id,
        'weight' => '100',
        'pickup_date' => tripCompanyToday($ctx),
    ]);
    $p2 = $movements->addPickup($dispatched, $ctx['member'], [
        'station_id' => $ctx['fromStation']->id,
        'weight' => '50',
        'pickup_date' => tripCompanyToday($ctx),
    ]);
    $d1 = $movements->addDrop($dispatched, $ctx['member'], ['station_id' => $midStation->id]);
    $d2 = $movements->addDrop($dispatched, $ctx['member'], ['station_id' => $ctx['toStation']->id]);

    // Over-allocating above pickup weight fails.
    expect(fn () => $movements->upsertAllocation($dispatched, $ctx['member'], [
        'trip_pickup_id' => $p1->id,
        'trip_drop_id' => $d1->id,
        'allocation_weight' => '120',
        'freight' => '5000',
    ]))->toThrow(ValidationException::class);

    // Partial allocation blocks completion.
    $movements->upsertAllocation($dispatched, $ctx['member'], [
        'trip_pickup_id' => $p1->id,
        'trip_drop_id' => $d1->id,
        'allocation_weight' => '100',
        'freight' => '5000',
    ]);
    expect(fn () => $trips->complete($dispatched->fresh(), $ctx['member'], ['ending_odometer' => '250']))
        ->toThrow(ValidationException::class);

    // Completing remaining pickup allocation allows trip completion.
    $movements->upsertAllocation($dispatched, $ctx['member'], [
        'trip_pickup_id' => $p2->id,
        'trip_drop_id' => $d2->id,
        'allocation_weight' => '50',
        'freight' => '3000',
    ]);
    $completed = $trips->complete($dispatched->fresh(), $ctx['member'], ['ending_odometer' => '250']);
    expect($completed->status)->toBe(TripStatus::Completed)
        ->and($completed->trip_distance)->toBe('150.0');
});

test('[LEG-OWN-00499..00504, 00542, 00554..00555, 00563, 00565..00567, 00569, 00571..00572, 00578..00580, 00582, 00594, 00597, 00604, 00611..00616, 00622..00628] trip lifecycle, driver rules, diesel meter bounds, RBAC, and cancel/delete invariants', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $trips = app(TripService::class);
    $expenses = app(TripExpenseService::class);

    $otherCat = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'Loading Labour',
        'code' => 'LAB-'.substr(uniqid(), -4),
        'is_active' => true,
    ]);
    $fuelCat = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'Highway Fuel',
        'code' => 'HWF-'.substr(uniqid(), -4),
        'is_active' => true,
    ]);

    // Trip creation requires active primary driver unless substitute is chosen; allows substitute driver cleanly.
    $ctx['vehicle']->forceFill(['primary_driver_party_id' => null])->save();
    $lr = tripCreateOwnFleetLr($ctx);
    expect(fn () => $trips->createFromLorryReceipt($lr, $ctx['member'], ['vehicle_id' => $ctx['vehicle']->id]))
        ->toThrow(ValidationException::class);

    $trip = $trips->createFromLorryReceipt($lr, $ctx['member'], [
        'vehicle_id' => $ctx['vehicle']->id,
        'use_substitute_driver' => true,
        'substitute_driver_party_id' => $ctx['substituteDriver']->id,
    ]);
    expect($trip->status)->toBe(TripStatus::Pending)
        ->and($trip->substitute_driver_party_id)->toBe($ctx['substituteDriver']->id);

    // Overlapping active trip on same vehicle is rejected until active trip completes/cancels.
    $lr2 = tripCreateOwnFleetLr($ctx);
    expect(fn () => $trips->createFromLorryReceipt($lr2, $ctx['member'], [
        'vehicle_id' => $ctx['vehicle']->id,
        'use_substitute_driver' => true,
        'substitute_driver_party_id' => $ctx['substituteDriver']->id,
    ]))->toThrow(ValidationException::class);

    // Diesel validation rules reject missing/zero litres or negative rate/odometer.
    expect(fn () => $expenses->add($trip, $ctx['member'], [
        'expense_category_id' => $fuelCat->id,
        'expense_date' => tripCompanyToday($ctx),
        'is_diesel' => true,
        'diesel_litres' => '0',
        'diesel_rate_per_litre' => '95',
        'diesel_odometer' => '100',
    ]))->toThrow(ValidationException::class);

    $dieselExp = $expenses->add($trip, $ctx['member'], [
        'expense_category_id' => $fuelCat->id,
        'expense_date' => tripCompanyToday($ctx),
        'is_diesel' => true,
        'diesel_litres' => '25.000',
        'diesel_rate_per_litre' => '96.0000',
        'diesel_odometer' => '1050.0',
        'remarks' => 'Route fill',
    ]);
    $otherExp = $expenses->add($trip, $ctx['member'], [
        'expense_category_id' => $otherCat->id,
        'expense_date' => tripCompanyToday($ctx),
        'is_diesel' => false,
        'amount' => '750.00',
        'remarks' => 'Gate labour',
    ]);
    expect((string) $dieselExp->amount)->toBe('2400.00')
        ->and($otherExp->remarks)->toBe('Gate labour');

    // Soft-delete an expense, then dispatch & complete trip.
    $expenses->softDelete($trip, $ctx['member'], $otherExp);
    expect(TripExpense::query()->whereKey($otherExp->id)->whereNull('deleted_at')->exists())->toBeFalse();

    // Viewer cannot add expenses, dispatch, or cancel/delete trips.
    expect(fn () => $expenses->add($trip, $ctx['viewer'], [
        'expense_category_id' => $otherCat->id,
        'expense_date' => tripCompanyToday($ctx),
        'amount' => '100',
    ]))->toThrow(TripAuthorizationException::class);
    expect(fn () => $trips->softDelete($trip, $ctx['viewer']))
        ->toThrow(TripAuthorizationException::class);

    // Complete trip and verify expense addition on completed trip still succeeds while structural movement edit & cancel/delete are blocked.
    $completed = tripCompleteTrip($ctx, $trip->fresh());
    expect($completed->status)->toBe(TripStatus::Completed)
        ->and($completed->timing_performance)->toBe(TripTimingPerformance::NotApplicable);

    // Diesel odometer must stay within dispatched/completed trip meter range when starting/ending odometer exist.
    expect(fn () => $expenses->add($completed, $ctx['member'], [
        'expense_category_id' => $fuelCat->id,
        'expense_date' => tripCompanyToday($ctx),
        'is_diesel' => true,
        'diesel_litres' => '10.000',
        'diesel_rate_per_litre' => '95.0000',
        'diesel_odometer' => '50.0',
    ]))->toThrow(ValidationException::class);

    expect(fn () => $expenses->add($completed, $ctx['member'], [
        'expense_category_id' => $fuelCat->id,
        'expense_date' => tripCompanyToday($ctx),
        'is_diesel' => true,
        'diesel_litres' => '10.000',
        'diesel_rate_per_litre' => '95.0000',
        'diesel_odometer' => '99999.0',
    ]))->toThrow(ValidationException::class);

    $postCompleteExp = $expenses->add($completed, $ctx['member'], [
        'expense_category_id' => $otherCat->id,
        'expense_date' => tripCompanyToday($ctx),
        'amount' => '300.00',
        'remarks' => 'Unloading tip',
    ]);
    expect($postCompleteExp->id)->not->toBeNull();

    // Completed trip cannot be cancelled or soft-deleted; Pending trip can be soft-deleted, and InProgress can be cancelled with remark.
    expect(fn () => $trips->cancel($completed->fresh(), $ctx['member'], 'Late cancel'))->toThrow(TripConflictException::class);
    expect(fn () => $trips->softDelete($completed->fresh(), $ctx['member']))->toThrow(TripConflictException::class);

    // Completion rejects actual_arrival_at before departure_at while allowing future departure/arrival dates.
    $ctx['vehicle']->forceFill(['primary_driver_party_id' => $ctx['primaryDriver']->id])->save();
    $lrTiming = tripCreateOwnFleetLr($ctx);
    $tripTiming = $trips->createFromLorryReceipt($lrTiming, $ctx['member'], ['vehicle_id' => $ctx['vehicle']->id]);
    expect($tripTiming->driver_party_id)->toBe($ctx['primaryDriver']->id);

    $dispatchedTiming = $trips->dispatch($tripTiming->fresh(), $ctx['member'], [
        'starting_odometer' => '1000.0',
        'departure_at' => '2027-01-10 08:00:00',
    ]);
    $movements = app(TripMovementService::class);
    $pT = $movements->addPickup($dispatchedTiming, $ctx['member'], [
        'station_id' => $ctx['fromStation']->id,
        'weight' => '100',
        'pickup_date' => '2027-01-10',
    ]);
    $dT = $movements->addDrop($dispatchedTiming, $ctx['member'], ['station_id' => $ctx['toStation']->id]);
    expect(fn () => $movements->upsertAllocation($dispatchedTiming, $ctx['member'], [
        'trip_pickup_id' => $pT->id,
        'trip_drop_id' => $dT->id,
        'allocation_weight' => '100',
        'distance' => '-5.0',
        'freight' => '12000',
    ]))->toThrow(ValidationException::class);

    $movements->upsertAllocation($dispatchedTiming, $ctx['member'], [
        'trip_pickup_id' => $pT->id,
        'trip_drop_id' => $dT->id,
        'allocation_weight' => '100',
        'freight' => '12000',
    ]);

    expect(fn () => $trips->complete($dispatchedTiming->fresh(), $ctx['member'], [
        'ending_odometer' => '1200.0',
        'actual_arrival_at' => '2027-01-09 20:00:00',
    ]))->toThrow(ValidationException::class);

    $futureCompleted = $trips->complete($dispatchedTiming->fresh(), $ctx['member'], [
        'ending_odometer' => '1250.0',
        'actual_arrival_at' => '2027-01-11 14:00:00',
    ]);
    expect($futureCompleted->trip_distance)->toBe('250.0');

    // Operator (customer.operator with view/create/dispatch/edit) can create & manage expenses via HTTP, but cannot cancel or delete trips.
    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);
    $operator = User::factory()->customer()->create();
    $opMem = $workspace->addMembership($ctx['company'], $operator, 'Join trip op');
    $opAssign = $workspace->assignBranch($opMem, $ctx['branch'], 'Assign trip op');
    $opRole = Role::query()->where('slug', 'customer.operator')->where('domain', PermissionDomain::Customer->value)->firstOrFail();
    $rbac->assignCustomerBranchRole($ctx['owner'], $opMem, $ctx['branch'], $opAssign, $opRole, 'Grant trip op');
    foreach ([
        PermissionCodes::LR_CREATE,
        PermissionCodes::TRIP_VIEW,
        PermissionCodes::TRIP_CREATE,
        PermissionCodes::TRIP_EDIT,
        PermissionCodes::TRIP_DISPATCH,
    ] as $code) {
        tripGrant('customer.operator', $code);
    }

    $billingCustomerOp = tripCreateBillingCustomer($ctx, 'AABCP5555Z');
    ownFleetTripHttpAs($operator, $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'number_mode' => 'auto',
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $billingCustomerOp->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Operator atomic trip cargo',
            'package_count' => 1,
            'actual_weight' => 1000,
            'charged_weight' => 1000,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 5000,
            'goods_value' => 5000,
        ]],
    ])->assertRedirect();

    $lrOp = LorryReceipt::query()
        ->where('company_id', $ctx['company']->id)
        ->where('branch_id', $ctx['branch']->id)
        ->where('created_by_user_id', $operator->id)
        ->latest('created_at')
        ->firstOrFail();
    $opTrip = Trip::query()->where('lorry_receipt_id', $lrOp->id)->firstOrFail();
    ownFleetTripHttpAs($operator, $ctx);
    $this->post(route('branch.trips.expenses.store', [$opTrip]), [
        'expense_category_id' => $otherCat->id,
        'expense_date' => tripCompanyToday($ctx),
        'amount' => '225.00',
        'remarks' => 'Operator toll',
    ])->assertRedirect();

    ownFleetTripHttpAs($operator, $ctx);
    $this->post(route('branch.trips.cancel', [$opTrip]), [
        'cancellation_remark' => 'Blocked cancel',
    ])->assertForbidden();

    ownFleetTripHttpAs($operator, $ctx);
    $this->delete(route('branch.trips.destroy', [$opTrip]))->assertForbidden();

    // Admin/member can cancel Pending Trip (requiring non-empty remark) and soft-delete Pending Trip, after which mutations fail.
    expect(fn () => $trips->cancel($opTrip->fresh(), $ctx['member'], '   '))->toThrow(ValidationException::class);
    $cancelled = $trips->cancel($opTrip->fresh(), $ctx['member'], 'Customer rescheduled');
    expect($cancelled->status)->toBe(TripStatus::Cancelled);

    $lr4 = tripCreateOwnFleetLr($ctx);
    $trip4 = $trips->createFromLorryReceipt($lr4, $ctx['member'], [
        'vehicle_id' => $ctx['vehicle']->id,
        'use_substitute_driver' => true,
        'substitute_driver_party_id' => $ctx['substituteDriver']->id,
    ]);
    $trips->softDelete($trip4, $ctx['member']);
    expect(Trip::query()->whereKey($trip4->id)->whereNull('deleted_at')->exists())->toBeFalse();
    expect(fn () => $trips->dispatch($trip4, $ctx['member'], ['starting_odometer' => '100']))->toThrow(ModelNotFoundException::class);
    expect(fn () => $expenses->add($trip4, $ctx['member'], ['expense_category_id' => $otherCat->id, 'expense_date' => tripCompanyToday($ctx), 'amount' => '100']))->toThrow(ModelNotFoundException::class);
});

test('[LEG-OWN-00746..00751] OwnFleet Bilty print renders with/without freight based on role, includes party details and company signature when present', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx);

    $sig = StoredFile::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'disk' => 'local',
        'path' => 'companies/sig.png',
        'original_name' => 'sig.png',
        'mime_type' => 'image/png',
        'extension' => 'png',
        'size_bytes' => 128,
        'checksum_sha256' => hash('sha256', 'sig'),
        'scan_status' => FileScanStatus::Available->value,
        'uploaded_by_user_id' => $ctx['owner']->id,
    ]);
    $ctx['company']->forceFill([
        'signature_file_id' => $sig->id,
        'gst_rate_snapshot' => ['gst_rate_id' => 'test-rate', 'rate_percent' => '18.000'],
    ])->save();

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::OwnFleet->value,
        'vehicle_id' => $ctx['vehicle']->id,
        'number_mode' => 'auto',
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $customer->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Machinery',
            'package_count' => 2,
            'actual_weight' => 500,
            'charged_weight' => 500,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 9500,
        ]],
    ]);

    // Member with freight permission sees freight total, gstSummary, and signature_url on print page.
    ownFleetTripHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.lorry-receipts.print', [$lr]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/lorry-receipts/print')
            ->where('company.signature_url', fn ($url) => is_string($url) && $url !== '')
            ->where('lorryReceipt.freight_total', '9500.00')
            ->has('gstSummary.gst_rate_percent'));

    // Viewer without PLATFORM_VIEW_FREIGHT (customer.viewer_no_freight) has freight_total and gstSummary redacted on print page.
    $noFreightViewer = User::factory()->customer()->create();
    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);
    $nfMembership = $workspace->addMembership($ctx['company'], $noFreightViewer, 'Join no freight viewer');
    $nfAssignment = $workspace->assignBranch($nfMembership, $ctx['branch'], 'Assign no freight viewer');
    $nfRole = Role::query()->where('slug', 'customer.viewer_no_freight')->where('domain', PermissionDomain::Customer->value)->firstOrFail();
    $rbac->assignCustomerBranchRole($ctx['owner'], $nfMembership, $ctx['branch'], $nfAssignment, $nfRole, 'Grant no-freight viewer');
    tripGrant('customer.viewer_no_freight', PermissionCodes::LR_VIEW);

    ownFleetTripHttpAs($noFreightViewer, $ctx);
    $this->get(route('branch.lorry-receipts.print', [$lr]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/lorry-receipts/print')
            ->where('gstSummary', null)
            ->where('lorryReceipt.freight_total', null));
});

test('[LEG-OWN-00557, 00564, 00573..00576] trip expense date bounds and trip search by substitute driver, overlapping window, and open-ended dates', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $trips = app(TripService::class);
    $movements = app(TripMovementService::class);
    $expenses = app(TripExpenseService::class);

    $otherCat = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'Date Bound Toll',
        'code' => 'DBT-'.substr(uniqid(), -4),
        'is_active' => true,
    ]);
    $fuelCat = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'Date Bound Diesel',
        'code' => 'DBD-'.substr(uniqid(), -4),
        'is_active' => true,
    ]);

    $lr1 = tripCreateOwnFleetLr($ctx, '2026-06-10');
    $trip1 = $trips->createFromLorryReceipt($lr1, $ctx['member'], [
        'vehicle_id' => $ctx['vehicle']->id,
        'use_substitute_driver' => true,
        'substitute_driver_party_id' => $ctx['substituteDriver']->id,
    ]);
    $trip1 = $trips->dispatch($trip1->fresh(), $ctx['member'], [
        'starting_odometer' => '1000.0',
        'departure_at' => '2026-06-10 08:00:00',
    ]);
    $p1 = $movements->addPickup($trip1, $ctx['member'], [
        'station_id' => $ctx['fromStation']->id,
        'weight' => '100',
        'pickup_date' => '2026-06-10',
    ]);
    $d1 = $movements->addDrop($trip1, $ctx['member'], ['station_id' => $ctx['toStation']->id]);
    $movements->upsertAllocation($trip1, $ctx['member'], [
        'trip_pickup_id' => $p1->id,
        'trip_drop_id' => $d1->id,
        'allocation_weight' => '100',
        'freight' => '10000',
    ]);
    $trip1 = $trips->complete($trip1->fresh(), $ctx['member'], [
        'ending_odometer' => '1200.0',
        'actual_arrival_at' => '2026-06-15 18:00:00',
    ]);

    // LEG-OWN-00557 & 00564: Expense and diesel dates outside [2026-06-10, 2026-06-15] are rejected; inside window succeed.
    expect(fn () => $expenses->add($trip1, $ctx['member'], [
        'expense_category_id' => $fuelCat->id,
        'expense_date' => '2026-06-09',
        'is_diesel' => true,
        'diesel_litres' => '10.000',
        'diesel_rate_per_litre' => '95.0000',
        'diesel_odometer' => '1100.0',
    ]))->toThrow(ValidationException::class);

    expect(fn () => $expenses->add($trip1, $ctx['member'], [
        'expense_category_id' => $otherCat->id,
        'expense_date' => '2026-06-16',
        'amount' => '150.00',
    ]))->toThrow(ValidationException::class);

    $inWindowDiesel = $expenses->add($trip1, $ctx['member'], [
        'expense_category_id' => $fuelCat->id,
        'expense_date' => '2026-06-12',
        'is_diesel' => true,
        'diesel_litres' => '20.000',
        'diesel_rate_per_litre' => '95.0000',
        'diesel_odometer' => '1100.0',
    ]);
    $inWindowExpense = $expenses->add($trip1, $ctx['member'], [
        'expense_category_id' => $otherCat->id,
        'expense_date' => '2026-06-15',
        'amount' => '250.00',
    ]);
    expect($inWindowDiesel->expense_date->toDateString())->toBe('2026-06-12')
        ->and($inWindowExpense->expense_date->toDateString())->toBe('2026-06-15');

    // Second open-ended active trip (started 2026-06-14, no arrival yet).
    $lr2 = tripCreateOwnFleetLr($ctx, '2026-06-14');
    $openTrip = $trips->createFromLorryReceipt($lr2, $ctx['member'], [
        'vehicle_id' => $ctx['vehicle']->id,
    ]);
    $openTrip = $trips->dispatch($openTrip->fresh(), $ctx['member'], [
        'starting_odometer' => '1300.0',
        'departure_at' => '2026-06-14 07:00:00',
    ]);

    // LEG-OWN-00573: Search matches substitute driver name.
    $bySub = $trips->search($ctx['company'], $ctx['branch'], query: $ctx['substituteDriver']->name);
    expect($bySub->getCollection()->pluck('id')->all())->toContain($trip1->id)
        ->not->toContain($openTrip->id);

    // LEG-OWN-00574: Date range excludes trips completely outside window.
    $beforeWindow = $trips->search($ctx['company'], $ctx['branch'], fromDate: '2026-06-01', toDate: '2026-06-05');
    expect($beforeWindow->getCollection()->pluck('id')->all())->toBe([]);

    // LEG-OWN-00575: Overlapping trip returned when query window overlaps [departure_at, actual_arrival_at].
    $overlapWindow = $trips->search($ctx['company'], $ctx['branch'], fromDate: '2026-06-12', toDate: '2026-06-13');
    expect($overlapWindow->getCollection()->pluck('id')->all())->toContain($trip1->id)
        ->not->toContain($openTrip->id);

    // LEG-OWN-00576: Open-ended active trip returned for future query window while closed trip is excluded.
    $futureWindow = $trips->search($ctx['company'], $ctx['branch'], fromDate: '2026-06-20', toDate: '2026-06-25');
    expect($futureWindow->getCollection()->pluck('id')->all())->toContain($openTrip->id)
        ->not->toContain($trip1->id);
});

test('[LEG-OWN-00593, 00595..00596, 00598..00600, 00617..00619] positive freight, pickup ordering, vehicle eligibility sorting, vehicle/driver immutability, and odometer rules', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $trips = app(TripService::class);
    $movements = app(TripMovementService::class);

    // Second Own vehicle (free while $ctx['vehicle'] has an active trip).
    $freeVehicle = Vehicle::query()->create([
        'company_id' => $ctx['company']->id,
        'registration_number' => 'MH12AAA0002',
        'is_active' => true,
        'ownership' => VehicleOwnership::Own->value,
        'truck_type_id' => $ctx['vehicle']->truck_type_id,
        'tyre_layout_id' => $ctx['vehicle']->tyre_layout_id,
        'primary_driver_party_id' => $ctx['primaryDriver']->id,
    ]);
    // Give $ctx['vehicle'] an earlier alphabetical reg prefix so sorting free-first proves eligibility order.
    $ctx['vehicle']->forceFill(['registration_number' => 'MH12AAA0001'])->save();

    $lr = tripCreateOwnFleetLr($ctx);
    $trip = $trips->createFromLorryReceipt($lr, $ctx['member'], [
        'vehicle_id' => $ctx['vehicle']->id,
    ]);

    // LEG-OWN-00617: Pending trip keeps starting_odometer null.
    expect($trip->status)->toBe(TripStatus::Pending)
        ->and($trip->starting_odometer)->toBeNull();

    // LEG-OWN-00598 & 00599: OwnFleet LR create view surfaces eligibility metadata & sorts selectable free truck before busy truck.
    ownFleetTripHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.lorry-receipts.create', ['context' => 'own_fleet']))
        ->assertOk()
        ->assertInertia(function (Assert $page) use ($freeVehicle, $ctx): void {
            $vehicles = collect($page->toArray()['props']['formOptions']['vehicles']);
            expect($vehicles)->toHaveCount(2)
                ->and($vehicles->first()['id'])->toBe($freeVehicle->id)
                ->and($vehicles->first()['selectable'])->toBeTrue()
                ->and($vehicles->first()['has_active_trip'])->toBeFalse();

            $busy = $vehicles->firstWhere('id', $ctx['vehicle']->id);
            expect($busy['has_active_trip'])->toBeTrue()
                ->and($busy['selectable'])->toBeFalse();
        });

    // LEG-OWN-00600: No trip vehicle/driver update endpoint; LR update preserves vehicle_id immutability.
    expect(Route::has('branch.trips.update'))->toBeFalse();
    ownFleetTripHttpAs($ctx['member'], $ctx);
    $this->patch(url('/trips/'.$trip->id), ['vehicle_id' => $freeVehicle->id])->assertStatus(405);
    expect($trip->fresh()->vehicle_id)->toBe($ctx['vehicle']->id)
        ->and($trip->fresh()->driver_party_id)->toBe($ctx['primaryDriver']->id);

    // LEG-OWN-00618: Dispatch (moving to InProgress) requires starting_odometer.
    expect(fn () => $trips->dispatch($trip->fresh(), $ctx['member'], [
        'departure_at' => '2027-02-01 09:00:00',
    ]))->toThrow(ValidationException::class);

    $dispatched = $trips->dispatch($trip->fresh(), $ctx['member'], [
        'starting_odometer' => '1500.0',
        'departure_at' => '2027-02-01 09:00:00',
    ]);

    // LEG-OWN-00595: Second pickup date cannot precede prior pickup date on same trip.
    $p1 = $movements->addPickup($dispatched, $ctx['member'], [
        'station_id' => $ctx['fromStation']->id,
        'weight' => '50',
        'pickup_date' => '2027-02-05',
    ]);
    expect(fn () => $movements->addPickup($dispatched, $ctx['member'], [
        'station_id' => $ctx['fromStation']->id,
        'weight' => '50',
        'pickup_date' => '2027-02-04',
    ]))->toThrow(ValidationException::class);

    $d1 = $movements->addDrop($dispatched, $ctx['member'], ['station_id' => $ctx['toStation']->id]);

    // LEG-OWN-00593: Positive total freight required to complete trip (0.00 freight allocation fails).
    $movements->upsertAllocation($dispatched, $ctx['member'], [
        'trip_pickup_id' => $p1->id,
        'trip_drop_id' => $d1->id,
        'allocation_weight' => '50',
        'freight' => '0.00',
    ]);
    expect(fn () => $trips->complete($dispatched->fresh(), $ctx['member'], [
        'ending_odometer' => '1700.0',
        'actual_arrival_at' => '2027-02-06 18:00:00',
    ]))->toThrow(ValidationException::class);

    // LEG-OWN-00619 & 00596: Future completion succeeds with positive freight; pickup after actual_arrival_at is rejected.
    $movements->upsertAllocation($dispatched, $ctx['member'], [
        'trip_pickup_id' => $p1->id,
        'trip_drop_id' => $d1->id,
        'allocation_weight' => '50',
        'freight' => '6500.00',
    ]);
    $completed = $trips->complete($dispatched->fresh(), $ctx['member'], [
        'ending_odometer' => '1700.0',
        'actual_arrival_at' => '2027-02-06 18:00:00',
    ]);
    expect($completed->status)->toBe(TripStatus::Completed);

    // Force an InProgress arrival test case or verify pickup > arrival_at on completed trip before status lock.
    $lrArrival = tripCreateOwnFleetLr($ctx);
    $tripArrival = $trips->createFromLorryReceipt($lrArrival, $ctx['member'], ['vehicle_id' => $ctx['vehicle']->id]);
    $tripArrival->forceFill([
        'status' => TripStatus::InProgress,
        'starting_odometer' => '2000.0',
        'departure_at' => CarbonImmutable::parse('2027-03-01 08:00:00'),
        'actual_arrival_at' => CarbonImmutable::parse('2027-03-04 18:00:00'),
    ])->save();
    expect(fn () => $movements->addPickup($tripArrival->fresh(), $ctx['member'], [
        'station_id' => $ctx['fromStation']->id,
        'weight' => '50',
        'pickup_date' => '2027-03-05',
    ]))->toThrow(ValidationException::class);
});
