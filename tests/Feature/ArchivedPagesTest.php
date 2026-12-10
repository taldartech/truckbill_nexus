<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\LorryHire\LorryHireCancellationService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleService;
use App\Domains\OwnFleet\Trip\TripService;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\CustomerWebSession;
use App\Models\LorryReceipt;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    $this->withoutMiddleware(PreventRequestForgery::class);
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function archivedActAs(array $ctx, ?User $user = null): void
{
    $actor = $user ?? $ctx['member'];
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $actor->id)->delete();
    test()->actingAs($actor);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

test('archived trips page lists soft-deleted trips, excludes active trips, and opens read-only archived detail', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);

    $deletedTrip = tripCreatePendingTrip($ctx);
    app(TripService::class)->softDelete($deletedTrip, $ctx['member']);

    $lrDeletedTrip = tripCreatePendingTrip($ctx);
    $lrForCascade = $lrDeletedTrip->lorryReceipt()->firstOrFail();
    app(LorryReceiptService::class)->softDelete($lrForCascade, $ctx['member'], 'Duplicate LR booking');

    $activeTrip = tripCreatePendingTrip($ctx);

    archivedActAs($ctx);
    $this->get(route('branch.trips.archived'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/trips/archived')
            ->has('trips.data', 2)
            ->where('trips.data.0.deletion_reason', fn ($r) => is_string($r) && $r !== '')
            ->where('trips.data.1.deletion_reason', fn ($r) => is_string($r) && $r !== ''));

    // Active trip must 404 on archived show route.
    archivedActAs($ctx);
    $this->get(route('branch.trips.archived.show', [$activeTrip->id]))->assertNotFound();

    // Archived trip renders read-only show page with mutation flags disabled.
    archivedActAs($ctx);
    $this->get(route('branch.trips.archived.show', [$deletedTrip->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/trips/show')
            ->where('trip.id', $deletedTrip->id)
            ->where('is_archived', true)
            ->where('permissions.can_edit', false)
            ->where('permissions.can_dispatch', false)
            ->where('permissions.can_complete', false)
            ->where('permissions.can_cancel', false)
            ->where('permissions.can_delete', false)
            ->where('permissions.can_create_invoice', false));

    // Trip deleted via LR cascade also resolves its LR audit remark and renders read-only.
    archivedActAs($ctx);
    $this->get(route('branch.trips.archived.show', [$lrDeletedTrip->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/trips/show')
            ->where('is_archived', true)
            ->where('archived_info.remark', 'Duplicate LR booking'));
});

test('archived invoices page lists deleted ownfleet and broker invoices and renders read-only details', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value, SubscriptionModule::Broker->value], ['lorry_hire_voucher', 'invoice']);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    brokerGrantLorryHirePermissions();
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantInvoicePermissions();

    $customer = tripCreateBillingCustomer($ctx);

    // 1. Deleted OwnFleet FTL customer invoice + 1 active OwnFleet FTL customer invoice
    $trip1 = tripCreatePendingTrip($ctx);
    $lr1 = $trip1->lorryReceipt()->firstOrFail();
    tripAssignBillingCustomer($lr1, $customer, $ctx);
    tripCompleteTrip($ctx, $trip1->fresh());
    $lr1->forceFill([
        'status' => LrStatus::Delivered,
        'delivered_at' => now(),
    ])->save();

    $trip2 = tripCreatePendingTrip($ctx);
    $lr2 = $trip2->lorryReceipt()->firstOrFail();
    tripAssignBillingCustomer($lr2, $customer, $ctx);
    tripCompleteTrip($ctx, $trip2->fresh());
    $lr2->forceFill([
        'status' => LrStatus::Delivered,
        'delivered_at' => now(),
    ])->save();

    $ftlInvoiceService = app(FtlInvoiceService::class);
    $brokerInvoiceService = app(BrokerInvoiceService::class);

    $deletedOwnFleetInvoice = $ftlInvoiceService->create(
        $ctx['member'],
        $ctx['company'],
        $ctx['branch'],
        [
            'billing_customer_party_id' => $customer->id,
            'lorry_receipt_ids' => [$lr2->fresh()->id],
            'invoice_number' => '1',
            'suggested_invoice_number' => '1',
            'invoice_date' => '2026-12-01',
            'credit_days' => 30,
        ],
    );
    $brokerInvoiceService->softDelete($deletedOwnFleetInvoice, $ctx['member'], 'Wrong OwnFleet billing');

    $activeOwnFleetInvoice = $ftlInvoiceService->create(
        $ctx['member'],
        $ctx['company'],
        $ctx['branch'],
        [
            'billing_customer_party_id' => $customer->id,
            'lorry_receipt_ids' => [$lr1->fresh()->id],
            'invoice_number' => '2',
            'suggested_invoice_number' => '2',
            'invoice_date' => '2026-12-02',
            'credit_days' => 30,
        ],
    );

    // 2. Deleted BrokerInvoice
    $hire = brokerCreateLorryHire($ctx);
    brokerSetBillingCustomer($hire->lorryReceipt, $ctx, $customer);
    brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-ARC-1');
    $deletedBrokerInvoice = $brokerInvoiceService->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$hire->lorry_receipt_id],
    ]);
    $brokerInvoiceService->softDelete($deletedBrokerInvoice, $ctx['member'], 'Wrong billing rate');

    archivedActAs($ctx);
    $this->get(route('branch.invoices.archived'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/invoices/archived')
            ->has('invoices.data', 2));

    // Active invoice must 404 on archived show route.
    archivedActAs($ctx);
    $this->get(route('branch.broker.invoices.archived.show', [$activeOwnFleetInvoice->id]))->assertNotFound();

    // Deleted OwnFleet BrokerInvoice opens read-only with lines preserved.
    archivedActAs($ctx);
    $this->get(route('branch.broker.invoices.archived.show', [$deletedOwnFleetInvoice->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/invoices/show')
            ->where('invoice.id', $deletedOwnFleetInvoice->id)
            ->where('is_archived', true)
            ->where('permissions.can_edit', false)
            ->where('permissions.can_cancel', false)
            ->where('permissions.can_delete', false)
            ->where('permissions.can_record_payment', false)
            ->has('invoice.lines', 1));

    // Deleted BrokerInvoice opens read-only with remark preserved.
    archivedActAs($ctx);
    $this->get(route('branch.broker.invoices.archived.show', [$deletedBrokerInvoice->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/invoices/show')
            ->where('invoice.id', $deletedBrokerInvoice->id)
            ->where('is_archived', true)
            ->where('archived_info.remark', 'Delete Broker customer invoice: Wrong billing rate')
            ->where('permissions.can_edit', false)
            ->where('permissions.can_cancel', false)
            ->where('permissions.can_delete', false)
            ->where('permissions.can_record_payment', false));
});

test('archived trucks page lists soft-deleted vehicles, enforces tenant isolation, and opens read-only detail', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripGrantMany('customer.admin', [
        PermissionCodes::PLATFORM_VIEW,
        PermissionCodes::PLATFORM_CREATE,
        PermissionCodes::PLATFORM_DELETE,
        PermissionCodes::MASTERS_VIEW,
    ]);

    $vehicleService = app(VehicleService::class);
    $activeVehicle = $ctx['vehicle'];
    $deletedVehicle = $vehicleService->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'registration_number' => 'MH12AB1002',
        'ownership' => VehicleOwnership::Own->value,
        'vehicle_type' => 'truck',
        'truck_type_id' => $ctx['vehicle']->truck_type_id,
        'tyre_layout_id' => $ctx['vehicle']->tyre_layout_id,
    ]);
    archivedActAs($ctx);
    $vehicleService->softDelete($ctx['member'], $deletedVehicle, 'Vehicle sold');

    archivedActAs($ctx);
    $this->get(route('branch.vehicles.archived'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/masters/vehicles/archived')
            ->has('vehicles.data', 1)
            ->where('vehicles.data.0.id', $deletedVehicle->id)
            ->where('vehicles.data.0.deletion_reason', 'Vehicle sold')
            ->where('vehicles.data.0.deleted_by_name', $ctx['member']->name));

    // Active vehicle must 404 on archived show route.
    archivedActAs($ctx);
    $this->get(route('branch.vehicles.archived.show', [$activeVehicle->id]))->assertNotFound();

    // Archived vehicle renders read-only show page.
    archivedActAs($ctx);
    $this->get(route('branch.vehicles.archived.show', [$deletedVehicle->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/masters/vehicles/show')
            ->where('vehicle.id', $deletedVehicle->id)
            ->where('is_archived', true)
            ->where('archived_info.remark', 'Vehicle sold')
            ->where('permissions.can_edit', false)
            ->where('permissions.can_delete', false));

    // Cross-company archived vehicle must 404.
    $other = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($other['company'], $other['branch']);
    $otherDeleted = Vehicle::factory()->create([
        'company_id' => $other['company']->id,
        'branch_id' => $other['branch']->id,
        'registration_number' => 'GJ01ZZ9999',
        'ownership' => VehicleOwnership::Own->value,
    ]);
    $otherDeleted->delete();

    archivedActAs($ctx);
    $this->get(route('branch.vehicles.archived.show', [$otherDeleted->id]))->assertNotFound();
});

test('ownfleet_trips navigation flag is enabled only when ownfleet trips capability is active', function (): void {
    $ownFleetCtx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ownFleetCtx['company'], $ownFleetCtx['branch']);

    archivedActAs($ownFleetCtx, $ownFleetCtx['owner']);
    $this->get(route('branch.dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('workspace.navigation.ownfleet_trips', true)
            ->where('workspace.navigation.archived_trips', true)
            ->where('workspace.navigation.customer_invoices', true)
            ->where('workspace.navigation.masters_vehicles', true));

    $brokerCtx = tripWorkspace([SubscriptionModule::Broker->value]);
    tripActivate($brokerCtx['company'], $brokerCtx['branch']);

    archivedActAs($brokerCtx, $brokerCtx['owner']);
    $this->get(route('branch.dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('workspace.navigation.ownfleet_trips', false)
            ->where('workspace.navigation.archived_trips', true)
            ->where('workspace.navigation.masters_vehicles', true));
});

test('archived trips page includes deleted broker entries for broker-only companies and opens read-only archived bilty show', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    brokerGrantLorryHirePermissions();
    tripGrant('customer.admin', PermissionCodes::LR_DELETE);

    $deletedPendingLr = brokerCreateBrokerLr($ctx);
    archivedActAs($ctx);
    $this->delete(route('branch.lorry-receipts.destroy', [$deletedPendingLr->id]), [
        'remark' => 'Wrong broker booking',
    ])->assertRedirect(route('branch.lorry-receipts.index'));

    $hire = brokerCreateLorryHire($ctx);
    $hire->forceFill(['hire_number' => 'LH-ARCHIVE-901'])->save();
    $hireLr = $hire->lorryReceipt()->firstOrFail();
    archivedActAs($ctx);
    app(LorryHireCancellationService::class)->cancel($hire, $ctx['member'], [
        'reason' => 'Truck unavailable',
        'settle_outstanding' => false,
    ]);
    app(LorryReceiptService::class)->softDelete($hireLr->fresh(), $ctx['member'], 'Cancelled broker entry');

    $activeLr = brokerCreateBrokerLr($ctx);

    archivedActAs($ctx);
    $this->get(route('branch.lorry-receipts.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('urls.archived_trips', route('branch.trips.archived', absolute: false)));

    archivedActAs($ctx);
    $this->get(route('branch.trips.archived'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/trips/archived')
            ->where('permissions.can_filter_workflow', false)
            ->has('trips.data', 2)
            ->where('trips.data.0.workflow_context', 'broker')
            ->where('trips.data.0.deleted_by_name', $ctx['member']->name)
            ->where('trips.data.1.workflow_context', 'broker'));

    archivedActAs($ctx);
    $this->get(route('branch.trips.archived', ['q' => $hire->hire_number]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('trips.data', 1)
            ->where('trips.data.0.id', $hireLr->id)
            ->where('trips.data.0.hire_number', $hire->hire_number)
            ->where('trips.data.0.deleted_by_name', $ctx['member']->name)
            ->where('trips.data.0.deletion_reason', 'Cancelled broker entry'));

    // Active Broker LR must 404 on archived show route.
    archivedActAs($ctx);
    $this->get(route('branch.lorry-receipts.archived.show', [$activeLr->id]))->assertNotFound();

    // Archived Broker LR opens read-only show page with mutation flags disabled.
    archivedActAs($ctx);
    $this->get(route('branch.lorry-receipts.archived.show', [$hireLr->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/lorry-receipts/show')
            ->where('is_archived', true)
            ->where('archived_info.remark', 'Cancelled broker entry')
            ->where('archived_info.deleted_by_name', $ctx['member']->name)
            ->where('lorryReceipt.id', $hireLr->id)
            ->where('linkedLorryHire.hire_number', $hire->hire_number)
            ->where('permissions.can_edit', false)
            ->where('permissions.can_cancel', false)
            ->where('permissions.can_delete', false));

    // Cross-company archived Broker LR must 404.
    $otherCtx = brokerWorkspace();
    tripActivate($otherCtx['company'], $otherCtx['branch']);
    $otherLr = brokerCreateBrokerLr($otherCtx);
    app(LorryReceiptService::class)->softDelete($otherLr, $otherCtx['member'], 'Other tenant delete');

    archivedActAs($ctx);
    $this->get(route('branch.lorry-receipts.archived.show', [$otherLr->id]))->assertNotFound();
});

test('combined ownfleet and broker company shows both in archived trips and filters by workflow without duplicating ownfleet bilties', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value, SubscriptionModule::Broker->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    brokerGrantLorryHirePermissions();

    $ownFleetTrip = tripCreatePendingTrip($ctx);
    $ownFleetLr = $ownFleetTrip->lorryReceipt()->firstOrFail();
    app(LorryReceiptService::class)->softDelete($ownFleetLr, $ctx['member'], 'OwnFleet bilty cancelled');

    $brokerLr = brokerCreateBrokerLr($ctx);
    app(LorryReceiptService::class)->softDelete($brokerLr, $ctx['member'], 'Broker bilty cancelled');

    archivedActAs($ctx);
    $this->get(route('branch.trips.archived'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/trips/archived')
            ->where('permissions.can_filter_workflow', true)
            ->has('trips.data', 2));

    archivedActAs($ctx);
    $this->get(route('branch.trips.archived', ['workflow' => 'broker']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('trips.data', 1)
            ->where('trips.data.0.id', $brokerLr->id)
            ->where('trips.data.0.workflow_context', 'broker'));

    archivedActAs($ctx);
    $this->get(route('branch.trips.archived', ['workflow' => 'own_fleet']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('trips.data', 1)
            ->where('trips.data.0.id', $ownFleetTrip->id)
            ->where('trips.data.0.workflow_context', 'own_fleet'));
});

function archivedCreatePartloadLr(array $ctx): LorryReceipt
{
    $party = app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Partload Test Customer',
            'contact_number' => '9800088001',
            'state' => 'MH',
            'city' => 'Pune',
            'is_gst_applicable' => false,
        ],
        roles: [
            ['role' => PartyRoleType::Customer->value],
            ['role' => PartyRoleType::Consignor->value],
            ['role' => PartyRoleType::Consignee->value],
        ],
        remark: 'Partload archived test customer',
    );

    return app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Partload->value,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $party->id,
        'consignor_party_id' => $party->id,
        'consignee_party_id' => $party->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::ToPay->value,
        'goods' => [
            [
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Cartons',
                'package_count' => 3,
                'actual_weight' => '120.00',
                'charged_weight' => '120.00',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => '1500.00',
            ],
        ],
    ]);
}

test('archived trips page lists soft-deleted partload bilties for partload-only company and opens read-only archived detail', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::Partload->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::LR_DELETE,
    ]);

    archivedActAs($ctx);
    $deletedPlLr = archivedCreatePartloadLr($ctx);
    app(LorryReceiptService::class)->softDelete($deletedPlLr, $ctx['member'], 'Wrong partload booking');

    $activePlLr = archivedCreatePartloadLr($ctx);

    archivedActAs($ctx);
    $this->get(route('branch.trips.archived'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/trips/archived')
            ->where('workspace.navigation.archived_trips', true)
            ->where('permissions.can_filter_workflow', false)
            ->where('urls.bilty_register', route('branch.partload.bilties.index', absolute: false))
            ->has('trips.data', 1)
            ->where('trips.data.0.id', $deletedPlLr->id)
            ->where('trips.data.0.workflow_context', 'partload')
            ->where('trips.data.0.workflow_label', 'Partload')
            ->where('trips.data.0.deletion_reason', 'Wrong partload booking')
            ->where('trips.data.0.show_url', route('branch.partload.bilties.archived.show', [$deletedPlLr->id], absolute: false)));

    archivedActAs($ctx);
    $this->get(route('branch.partload.bilties.archived.show', [$deletedPlLr->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('partload/bilties/show')
            ->where('is_archived', true)
            ->where('archived_info.remark', 'Wrong partload booking')
            ->where('archived_info.deleted_by_name', $ctx['member']->name)
            ->where('bilty.id', $deletedPlLr->id)
            ->where('urls.index', route('branch.trips.archived', absolute: false))
            ->where('urls.edit', null)
            ->where('urls.cancel', null)
            ->where('urls.destroy', null)
            ->where('urls.print', null)
            ->where('documentDrawer', null)
            ->where('communication', null));

    archivedActAs($ctx);
    $this->get(route('branch.partload.bilties.archived.show', [$activePlLr->id]))->assertNotFound();
});

test('combined ownfleet, broker, and partload company shows all three in archived trips and filters by workflow=partload', function (): void {
    $ctx = tripWorkspace([
        SubscriptionModule::OwnFleet->value,
        SubscriptionModule::Broker->value,
        SubscriptionModule::Partload->value,
    ]);
    tripActivate($ctx['company'], $ctx['branch']);
    brokerGrantLorryHirePermissions();

    $ownFleetTrip = tripCreatePendingTrip($ctx);
    app(TripService::class)->softDelete($ownFleetTrip, $ctx['member'], 'OwnFleet cancelled');

    $brokerLr = brokerCreateBrokerLr($ctx);
    app(LorryReceiptService::class)->softDelete($brokerLr, $ctx['member'], 'Broker cancelled');

    $partloadLr = archivedCreatePartloadLr($ctx);
    app(LorryReceiptService::class)->softDelete($partloadLr, $ctx['member'], 'Partload cancelled');

    archivedActAs($ctx);
    $this->get(route('branch.trips.archived'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_filter_workflow', true)
            ->has('trips.data', 3));

    archivedActAs($ctx);
    $this->get(route('branch.trips.archived', ['workflow' => 'partload']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('trips.data', 1)
            ->where('trips.data.0.id', $partloadLr->id)
            ->where('trips.data.0.workflow_context', 'partload'));
});
