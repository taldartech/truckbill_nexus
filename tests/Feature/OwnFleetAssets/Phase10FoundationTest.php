<?php

declare(strict_types=1);

use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleOptionQuery;
use App\Domains\OwnFleet\Trip\TripService;
use App\Domains\OwnFleetAssets\Enums\VehicleOperationalStatus;
use App\Domains\OwnFleetAssets\Odometer\VehicleOdometerService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleOdometerLog;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('phase 10 asset capabilities require ownfleet parent and explicit add-ons or trial without auto-granting existing ownfleet customers', function (): void {
    $resolver = app(CompanyCapabilityResolver::class);

    // 1. Existing OwnFleet-only customer WITHOUT Phase 10 add-ons must NOT receive asset add-on capabilities automatically
    $ownFleetOnly = tripWorkspace([SubscriptionModule::OwnFleet->value], []);
    CompanyCapabilityResolver::invalidate($ownFleetOnly['company']);

    expect($resolver->allowsMutate($ownFleetOnly['company'], CompanyCapabilities::OWNFLEET_TRIPS))->toBeTrue()
        ->and($resolver->allowsMutate($ownFleetOnly['company'], CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS))->toBeFalse()
        ->and($resolver->allowsMutate($ownFleetOnly['company'], CompanyCapabilities::OWNFLEET_TYRES))->toBeFalse()
        ->and($resolver->allowsMutate($ownFleetOnly['company'], CompanyCapabilities::OWNFLEET_BATTERIES))->toBeFalse()
        ->and($resolver->allowsMutate($ownFleetOnly['company'], CompanyCapabilities::OWNFLEET_MAINTENANCE))->toBeFalse()
        ->and($resolver->allowsMutate($ownFleetOnly['company'], CompanyCapabilities::OWNFLEET_INVENTORY))->toBeFalse()
        ->and($resolver->allowsMutate($ownFleetOnly['company'], CompanyCapabilities::OWNFLEET_WORKSHOP_JOB_CARDS))->toBeFalse();

    // 2. OwnFleet customer WITH all Phase 10 add-ons gets full access
    $ownFleetAssets = tripWorkspace(
        [SubscriptionModule::OwnFleet->value],
        ['vehicle_documents', 'tyre', 'battery', 'vehicle_maintenance', 'spare_parts_store', 'workshop_job_cards'],
    );
    CompanyCapabilityResolver::invalidate($ownFleetAssets['company']);

    expect($resolver->allowsMutate($ownFleetAssets['company'], CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS))->toBeTrue()
        ->and($resolver->allowsMutate($ownFleetAssets['company'], CompanyCapabilities::OWNFLEET_TYRES))->toBeTrue()
        ->and($resolver->allowsMutate($ownFleetAssets['company'], CompanyCapabilities::OWNFLEET_BATTERIES))->toBeTrue()
        ->and($resolver->allowsMutate($ownFleetAssets['company'], CompanyCapabilities::OWNFLEET_MAINTENANCE))->toBeTrue()
        ->and($resolver->allowsMutate($ownFleetAssets['company'], CompanyCapabilities::OWNFLEET_INVENTORY))->toBeTrue()
        ->and($resolver->allowsMutate($ownFleetAssets['company'], CompanyCapabilities::OWNFLEET_WORKSHOP_JOB_CARDS))->toBeTrue()
        ->and($resolver->allowsMutate($ownFleetAssets['company'], CompanyCapabilities::ACCOUNTING))->toBeFalse();

    // 3. Broker-only company cannot contract OwnFleet asset add-ons nor access asset capabilities
    expect(fn () => tripWorkspace([SubscriptionModule::Broker->value], ['tyre', 'vehicle_documents']))
        ->toThrow(SubscriptionDomainException::class);

    $brokerOnly = tripWorkspace([SubscriptionModule::Broker->value], []);
    CompanyCapabilityResolver::invalidate($brokerOnly['company']);
    expect($resolver->allowsMutate($brokerOnly['company'], CompanyCapabilities::OWNFLEET_TYRES))->toBeFalse()
        ->and($resolver->allowsMutate($brokerOnly['company'], CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS))->toBeFalse();

    // 4. Active first-company Trial unlocks OwnFleet asset capabilities while keeping Accounting gated
    $trialOwner = User::factory()->customer()->create();
    $trialCompany = app(CompanyWorkspaceService::class)->createCompany($trialOwner, 'Phase 10 Trial Co');
    CompanyCapabilityResolver::invalidate($trialCompany);

    expect($resolver->allowsMutate($trialCompany, CompanyCapabilities::OWNFLEET_TYRES))->toBeTrue()
        ->and($resolver->allowsMutate($trialCompany, CompanyCapabilities::OWNFLEET_INVENTORY))->toBeTrue()
        ->and($resolver->allowsMutate($trialCompany, CompanyCapabilities::ACCOUNTING))->toBeFalse();
});

test('phase 10 granular permissions enforce operator vs admin vs viewer and no-freight masking', function (): void {
    $ctx = tripWorkspace(
        [SubscriptionModule::OwnFleet->value],
        ['vehicle_documents', 'tyre', 'battery', 'vehicle_maintenance', 'spare_parts_store', 'workshop_job_cards'],
    );
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    $authorizer = app(PermissionAuthorizer::class);
    $resolver = app(CompanyCapabilityResolver::class);

    $operator = rbacBranchPersona($ctx, 'customer.operator');
    $viewer = rbacBranchPersona($ctx, 'customer.viewer');
    $noFreightViewer = rbacBranchPersona($ctx, 'customer.viewer_no_freight');

    tripGrantMany('customer.operator', [
        PermissionCodes::FLEET_DOCUMENT_VIEW,
        PermissionCodes::FLEET_TYRE_VIEW,
        PermissionCodes::FLEET_MAINTENANCE_VIEW,
        PermissionCodes::FLEET_INVENTORY_VIEW,
        PermissionCodes::FLEET_INVENTORY_ISSUE,
        PermissionCodes::FLEET_EXPENSE_VIEW,
        PermissionCodes::FLEET_REPORT_VIEW,
    ]);
    tripGrantMany('customer.viewer', [
        PermissionCodes::FLEET_DOCUMENT_VIEW,
        PermissionCodes::FLEET_TYRE_VIEW,
        PermissionCodes::FLEET_MAINTENANCE_VIEW,
        PermissionCodes::FLEET_INVENTORY_VIEW,
        PermissionCodes::FLEET_EXPENSE_VIEW,
        PermissionCodes::FLEET_REPORT_VIEW,
    ]);
    tripGrantMany('customer.viewer_no_freight', [
        PermissionCodes::FLEET_DOCUMENT_VIEW,
        PermissionCodes::FLEET_MAINTENANCE_VIEW,
        PermissionCodes::FLEET_REPORT_VIEW,
    ]);

    expect($authorizer->allowsCustomer($ctx['owner'], PermissionCodes::FLEET_FINANCIAL_APPROVE, $company, $branch))->toBeTrue()
        ->and($authorizer->allowsCustomer($operator, PermissionCodes::FLEET_INVENTORY_ISSUE, $company, $branch))->toBeTrue()
        ->and($authorizer->allowsCustomer($operator, PermissionCodes::FLEET_INVENTORY_ADJUST, $company, $branch))->toBeFalse()
        ->and($authorizer->allowsCustomer($operator, PermissionCodes::FLEET_FINANCIAL_APPROVE, $company, $branch))->toBeFalse()
        ->and($authorizer->allowsCustomer($viewer, PermissionCodes::FLEET_INVENTORY_ISSUE, $company, $branch))->toBeFalse();

    $noFreightNav = $resolver->navigationForUser($noFreightViewer, $company, $branch);
    expect($noFreightNav['fleet_documents'])->toBeTrue()
        ->and($noFreightNav['fleet_report_vehicle_costs'])->toBeFalse();
});

test('vehicle odometer service rejects unjustified backward movement, audits meter replacements, and enforces blocking maintenance trip guard', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['vehicle_maintenance']);
    $company = $ctx['company'];
    $branch = $ctx['branch'];
    $owner = $ctx['owner'];
    /** @var Vehicle $vehicle */
    $vehicle = $ctx['vehicle'];
    app(CompanyAccessService::class)->activateContext($owner, $company, $branch);

    $odometer = app(VehicleOdometerService::class);
    $odometer->recordReading($company, $branch, $vehicle, $owner, 12500.5, 'maintenance');
    expect($vehicle->fresh()->current_odometer_km)->toBe('12500.5');

    // Backward odometer without correction flag is rejected
    expect(fn () => $odometer->recordReading($company, $branch, $vehicle->fresh(), $owner, 12400.0, 'maintenance'))
        ->toThrow(ValidationException::class);

    // Meter replacement without remark is rejected
    expect(fn () => $odometer->recordReading($company, $branch, $vehicle->fresh(), $owner, 100.0, 'meter_replacement', isMeterCorrection: true))
        ->toThrow(ValidationException::class);

    // Audited meter replacement succeeds and logs delta
    $replacement = $odometer->recordReading(
        $company,
        $branch,
        $vehicle->fresh(),
        $owner,
        150.0,
        'meter_replacement',
        isMeterCorrection: true,
        remark: 'Replaced defective speedometer assembly at 12500.5 km',
    );

    expect($replacement->is_meter_correction)->toBeTrue()
        ->and($vehicle->fresh()->current_odometer_km)->toBe('150.0')
        ->and(VehicleOdometerLog::query()->where('vehicle_id', $vehicle->id)->count())->toBe(2);

    // Blocking maintenance status marks vehicle ineligible for normal Trip creation unless explicitly overridden with remark
    $vehicle->forceFill(['operational_status' => VehicleOperationalStatus::UnderMaintenance])->save();

    $options = app(VehicleOptionQuery::class)->forBranch($company, $branch, ownerships: [VehicleOwnership::Own], withTripEligibility: true);
    $found = collect($options)->firstWhere('id', $vehicle->id);
    expect($found['selectable'])->toBeFalse()
        ->and($found['operational_status'])->toBe('under_maintenance');

    $lr = tripCreateOwnFleetLr($ctx);

    expect(fn () => app(TripService::class)->createFromLorryReceipt($lr, $owner, [
        'vehicle_id' => $vehicle->id,
    ]))->toThrow(ValidationException::class);

    $trip = app(TripService::class)->createFromLorryReceipt($lr, $owner, [
        'vehicle_id' => $vehicle->id,
        'allow_maintenance_override' => true,
        'maintenance_override_remark' => 'Emergency dispatch approved by fleet manager after inspection',
    ]);

    expect($trip->vehicle_id)->toBe($vehicle->id);
});
