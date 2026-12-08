<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleet\Invoice\TripInvoicePaymentService;
use App\Domains\OwnFleet\Invoice\TripInvoiceService;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Invoice\PartloadInvoiceService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\BankCashAccount;
use App\Models\BrokerInvoice;
use App\Models\CustomerWebSession;
use App\Models\LorryReceipt;
use App\Models\PartloadInvoice;
use App\Models\PartloadInvoiceLine;
use App\Models\TripInvoice;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditEntry;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/PartloadHelpers.php';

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

function unifiedDeleteWorkspace(): array
{
    $ctx = tripWorkspace(
        [
            SubscriptionModule::OwnFleet->value,
            SubscriptionModule::Broker->value,
            SubscriptionModule::Partload->value,
        ],
        [
            'lorry_hire_voucher',
            'invoice',
            'challan_main_challan',
            'inward_dr',
            'accounting',
        ],
    );

    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    brokerGrantLorryHirePermissions();
    brokerGrantInvoicePermissions();
    partloadGrantPermissions();

    tripGrantMany('customer.admin', [
        PermissionCodes::INVOICE_DELETE,
        PermissionCodes::INVOICE_CANCEL,
        PermissionCodes::PAYMENT_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);

    $ctx['customer'] = tripCreateBillingCustomer($ctx);

    return $ctx;
}

function unifiedDeleteActAs(array $ctx, ?User $user = null): void
{
    $actor = $user ?? $ctx['member'];
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $actor->id)->delete();
    test()->actingAs($actor);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

function createBrokerUnpaidInvoice(array $ctx, string $manualNumber, string $invoiceDate): array
{
    $market = brokerCreateTransporterAndMarketVehicle($ctx);
    $lr = brokerCreateBrokerLrOnVehicle($ctx, $market['vehicle']);
    app(LorryHireService::class)->createFromLorryReceipt(
        $lr,
        $ctx['member'],
        brokerHirePayloadFromLr($lr),
    );
    $delivered = brokerDeliverLr($lr->fresh(), $ctx);

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $delivered->billing_customer_party_id,
        'lorry_receipt_ids' => [$delivered->id],
        'manual_invoice_number' => $manualNumber,
        'invoice_date' => $invoiceDate,
    ]);

    return [$invoice, $delivered];
}

function createOwnFleetUnpaidInvoice(array $ctx, string $manualNumber, string $invoiceDate): TripInvoice
{
    $ownVehicle = Vehicle::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'registration_number' => 'MH12OF'.random_int(1000, 9999),
        'ownership' => VehicleOwnership::Own->value,
        'truck_type_id' => $ctx['vehicle']->truck_type_id,
        'primary_driver_party_id' => $ctx['vehicle']->primary_driver_party_id,
        'is_active' => true,
    ]);

    $tripCtx = $ctx;
    $tripCtx['vehicle'] = $ownVehicle;
    $trip = tripCreatePendingTrip($tripCtx);
    $lr = $trip->lorryReceipt()->firstOrFail();
    tripAssignBillingCustomer($lr, $ctx['customer'], $tripCtx);
    tripCompleteTrip($tripCtx, $trip->fresh());

    return app(TripInvoiceService::class)->createIndividual(
        $ctx['company'],
        $ctx['branch'],
        $ctx['member'],
        $lr->fresh()->id,
        [
            'number_mode' => 'manual',
            'manual_number' => $manualNumber,
            'invoice_date' => $invoiceDate,
        ],
    );
}

function createPartloadUnpaidInvoice(array $ctx, string $invoiceDate): array
{
    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $invoice = app(PartloadInvoiceService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => $invoiceDate,
    ]);

    return [$invoice, $lr];
}

it('allows deleting only the single latest unpaid invoice across Broker, OwnFleet, and Partload and advances eligibility after deletion', function (): void {
    $ctx = unifiedDeleteWorkspace();
    $today = tripCompanyToday($ctx);
    $day1 = now('Asia/Kolkata')->subDays(3)->toDateString();
    $day2 = now('Asia/Kolkata')->subDays(2)->toDateString();
    $day3 = $today;

    [$brokerInvoice, $brokerLr] = createBrokerUnpaidInvoice($ctx, 'BRK-UNIFIED-1', $day1);
    $ownFleetInvoice = createOwnFleetUnpaidInvoice($ctx, 'OF-UNIFIED-2', $day2);
    [$partloadInvoice, $partloadLr] = createPartloadUnpaidInvoice($ctx, $day3);

    // 1. Only Partload (latest across all 3 modules) gets can_delete = true.
    unifiedDeleteActAs($ctx);
    $this->get(route('branch.invoices.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/invoices/index')
            ->has('invoices.data', 3)
            ->where('invoices.data.0.id', $partloadInvoice->id)
            ->where('invoices.data.0.source', 'partload')
            ->where('invoices.data.0.can_delete', true)
            ->where('invoices.data.0.urls.destroy', route('branch.invoices.destroy', ['source' => 'partload', 'invoice' => $partloadInvoice->id], false))
            ->where('invoices.data.1.id', $ownFleetInvoice->id)
            ->where('invoices.data.1.can_delete', false)
            ->where('invoices.data.1.urls.destroy', null)
            ->where('invoices.data.2.id', $brokerInvoice->id)
            ->where('invoices.data.2.can_delete', false)
            ->where('invoices.data.2.urls.destroy', null));

    // Filtering by an older module does not falsely expose Delete on an older invoice.
    unifiedDeleteActAs($ctx);
    $this->get(route('branch.invoices.index', ['source' => 'broker']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoices.data.0.id', $brokerInvoice->id)
            ->where('invoices.data.0.can_delete', false));

    // Older unpaid invoices cannot be deleted even directly.
    unifiedDeleteActAs($ctx);
    $this->from(route('branch.invoices.index'))
        ->delete(route('branch.invoices.destroy', ['source' => 'own_fleet', 'invoice' => $ownFleetInvoice->id]), [
            'delete_remark' => 'Older OwnFleet attempt',
        ])
        ->assertSessionHasErrors('delete_remark');
    expect(TripInvoice::query()->find($ownFleetInvoice->id))->not->toBeNull();

    unifiedDeleteActAs($ctx);
    $this->from(route('branch.invoices.index'))
        ->delete(route('branch.invoices.destroy', ['source' => 'broker', 'invoice' => $brokerInvoice->id]), [
            'delete_remark' => 'Older Broker attempt',
        ])
        ->assertSessionHasErrors('delete_remark');
    expect(BrokerInvoice::query()->find($brokerInvoice->id))->not->toBeNull();

    // 2. Delete latest Partload invoice -> redirects back, releases LR, refreshes listing with OwnFleet now deletable.
    unifiedDeleteActAs($ctx);
    $this->from(route('branch.invoices.index'))
        ->delete(route('branch.invoices.destroy', ['source' => 'partload', 'invoice' => $partloadInvoice->id]), [
            'delete_remark' => 'Wrong partload items',
        ])
        ->assertRedirect(route('branch.invoices.index'))
        ->assertSessionHas('success', 'Invoice deleted.');

    $this->assertSoftDeleted('partload_invoices', ['id' => $partloadInvoice->id]);
    expect(PartloadInvoiceLine::query()->where('partload_invoice_id', $partloadInvoice->id)->count())->toBe(0)
        ->and(LorryReceipt::query()->findOrFail($partloadLr->id)->status)->toBe(LrStatus::InProgress);

    unifiedDeleteActAs($ctx);
    $this->get(route('branch.invoices.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('invoices.data', 2)
            ->where('invoices.data.0.id', $ownFleetInvoice->id)
            ->where('invoices.data.0.can_delete', true)
            ->where('invoices.data.1.id', $brokerInvoice->id)
            ->where('invoices.data.1.can_delete', false));

    // 3. Delete latest OwnFleet invoice -> refreshes listing with Broker now deletable.
    unifiedDeleteActAs($ctx);
    $this->from(route('branch.invoices.index'))
        ->delete(route('branch.invoices.destroy', ['source' => 'own_fleet', 'invoice' => $ownFleetInvoice->id]), [
            'delete_remark' => 'Wrong trip rate',
        ])
        ->assertRedirect(route('branch.invoices.index'))
        ->assertSessionHas('success', 'Invoice deleted.');

    $this->assertSoftDeleted('trip_invoices', ['id' => $ownFleetInvoice->id]);
    $ofAudit = AuditEntry::query()
        ->where('company_id', $ctx['company']->id)
        ->where('subject_type', TripInvoice::class)
        ->where('subject_id', $ownFleetInvoice->id)
        ->where('action', AuditAction::Deleted->value)
        ->first();
    expect($ofAudit)->not->toBeNull()
        ->and((string) $ofAudit->remark)->toContain('Wrong trip rate');

    unifiedDeleteActAs($ctx);
    $this->get(route('branch.invoices.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('invoices.data', 1)
            ->where('invoices.data.0.id', $brokerInvoice->id)
            ->where('invoices.data.0.can_delete', true));

    // 4. Delete latest Broker invoice -> resets LR back to Delivered and leaves listing empty.
    unifiedDeleteActAs($ctx);
    $this->from(route('branch.invoices.index'))
        ->delete(route('branch.invoices.destroy', ['source' => 'broker', 'invoice' => $brokerInvoice->id]), [
            'delete_remark' => 'Wrong broker customer',
        ])
        ->assertRedirect(route('branch.invoices.index'))
        ->assertSessionHas('success', 'Invoice deleted.');

    $this->assertSoftDeleted('broker_invoices', ['id' => $brokerInvoice->id]);
    expect(LorryReceipt::query()->findOrFail($brokerLr->id)->status)->toBe(LrStatus::Delivered);

    unifiedDeleteActAs($ctx);
    $this->get(route('branch.invoices.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('invoices.data', 0));
});

it('prevents deleting paid invoices across all modules and does not expose delete on older unpaid invoices behind a paid latest invoice', function (): void {
    $ctx = unifiedDeleteWorkspace();
    $day1 = now('Asia/Kolkata')->subDays(2)->toDateString();
    $day2 = now('Asia/Kolkata')->subDays(1)->toDateString();
    $day3 = tripCompanyToday($ctx);

    [$partloadInvoice] = createPartloadUnpaidInvoice($ctx, $day1);
    $ownFleetInvoice = createOwnFleetUnpaidInvoice($ctx, 'OF-PAID-2', $day2);
    [$brokerInvoice] = createBrokerUnpaidInvoice($ctx, 'BRK-PAID-3', $day3);

    $bankAccount = BankCashAccount::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'name' => 'Bank Main',
        'account_kind' => 'bank',
        'is_active' => true,
    ]);

    // Pay the latest Broker invoice; now latest is Paid, so nothing is deletable.
    app(BrokerInvoiceService::class)->recordPayment($brokerInvoice, $ctx['member'], [
        'payment_date' => $day3,
        'payment_mode' => 'bank',
        'bank_cash_account_id' => $bankAccount->id,
        'amount_received' => $brokerInvoice->invoice_total,
    ]);

    unifiedDeleteActAs($ctx);
    $this->get(route('branch.invoices.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoices.data.0.id', $brokerInvoice->id)
            ->where('invoices.data.0.can_delete', false)
            ->where('invoices.data.1.id', $ownFleetInvoice->id)
            ->where('invoices.data.1.can_delete', false)
            ->where('invoices.data.2.id', $partloadInvoice->id)
            ->where('invoices.data.2.can_delete', false));

    unifiedDeleteActAs($ctx);
    $this->from(route('branch.invoices.index'))
        ->delete(route('branch.invoices.destroy', ['source' => 'broker', 'invoice' => $brokerInvoice->id]), [
            'delete_remark' => 'Cannot delete paid',
        ])
        ->assertSessionHasErrors('delete_remark');
    expect(BrokerInvoice::query()->find($brokerInvoice->id))->not->toBeNull();

    // Also verify a paid OwnFleet or Partload invoice is never deletable even when it is the sole invoice in a fresh workspace.
    $ctx2 = unifiedDeleteWorkspace();
    $ofOnly = createOwnFleetUnpaidInvoice($ctx2, 'OF-ONLY-PAID', $day3);
    app(TripInvoicePaymentService::class)->record($ofOnly, $ctx2['member'], [
        'amount_received' => $ofOnly->invoice_total,
        'payment_date' => $day3,
    ]);

    unifiedDeleteActAs($ctx2);
    $this->get(route('branch.invoices.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoices.data.0.id', $ofOnly->id)
            ->where('invoices.data.0.can_delete', false));

    unifiedDeleteActAs($ctx2);
    $this->from(route('branch.invoices.index'))
        ->delete(route('branch.invoices.destroy', ['source' => 'own_fleet', 'invoice' => $ofOnly->id]), [
            'delete_remark' => 'Cannot delete paid ownfleet',
        ])
        ->assertSessionHasErrors('delete_remark');

    $ctx3 = unifiedDeleteWorkspace();
    [$plOnly] = createPartloadUnpaidInvoice($ctx3, $day3);
    $plBank = BankCashAccount::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx3['company']->id,
        'branch_id' => $ctx3['branch']->id,
        'name' => 'Bank PL',
        'account_kind' => 'bank',
        'is_active' => true,
    ]);
    app(PartloadInvoiceService::class)->recordPayment($plOnly, $ctx3['member'], [
        'amount_received' => $plOnly->invoice_total,
        'payment_date' => $day3,
        'payment_mode' => 'bank',
        'bank_cash_account_id' => $plBank->id,
    ]);

    unifiedDeleteActAs($ctx3);
    $this->get(route('branch.invoices.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoices.data.0.id', $plOnly->id)
            ->where('invoices.data.0.can_delete', false));

    unifiedDeleteActAs($ctx3);
    $this->from(route('branch.invoices.index'))
        ->delete(route('branch.invoices.destroy', ['source' => 'partload', 'invoice' => $plOnly->id]), [
            'delete_remark' => 'Cannot delete paid partload',
        ])
        ->assertSessionHasErrors('delete_remark');
});

it('requires delete remark and enforces permissions and tenant boundaries on unified invoice delete', function (): void {
    $ctx = unifiedDeleteWorkspace();
    [$partloadInvoice] = createPartloadUnpaidInvoice($ctx, tripCompanyToday($ctx));

    // Missing remark rejected.
    unifiedDeleteActAs($ctx);
    $this->from(route('branch.invoices.index'))
        ->delete(route('branch.invoices.destroy', ['source' => 'partload', 'invoice' => $partloadInvoice->id]), [
            'delete_remark' => '   ',
        ])
        ->assertSessionHasErrors('delete_remark');

    // Viewer without INVOICE_DELETE cannot see delete option and receives 403.
    tripGrant('customer.viewer', PermissionCodes::INVOICE_VIEW);
    unifiedDeleteActAs($ctx, $ctx['viewer']);
    $this->get(route('branch.invoices.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoices.data.0.id', $partloadInvoice->id)
            ->where('invoices.data.0.can_delete', false));

    unifiedDeleteActAs($ctx, $ctx['viewer']);
    $this->delete(route('branch.invoices.destroy', ['source' => 'partload', 'invoice' => $partloadInvoice->id]), [
        'delete_remark' => 'Unauthorized',
    ])->assertForbidden();

    // Cross-tenant delete fails with 404.
    $otherCtx = unifiedDeleteWorkspace();
    unifiedDeleteActAs($otherCtx);
    $this->delete(route('branch.invoices.destroy', ['source' => 'partload', 'invoice' => $partloadInvoice->id]), [
        'delete_remark' => 'Cross tenant',
    ])->assertNotFound();

    expect(PartloadInvoice::query()->find($partloadInvoice->id))->not->toBeNull();
});

it('exposes delete inside view page only for the single latest unpaid invoice across all three modules', function (): void {
    $ctx = unifiedDeleteWorkspace();
    $day1 = now('Asia/Kolkata')->subDays(3)->toDateString();
    $day2 = now('Asia/Kolkata')->subDays(2)->toDateString();
    $day3 = tripCompanyToday($ctx);

    [$brokerInvoice] = createBrokerUnpaidInvoice($ctx, 'BRK-VIEW-1', $day1);
    $ownFleetInvoice = createOwnFleetUnpaidInvoice($ctx, 'OF-VIEW-2', $day2);
    [$partloadInvoice] = createPartloadUnpaidInvoice($ctx, $day3);

    // Partload is latest -> only Partload view has can_delete = true; older Broker & OwnFleet views can only cancel.
    unifiedDeleteActAs($ctx);
    $this->get(route('branch.broker.invoices.show', [$brokerInvoice]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_cancel', true)
            ->where('permissions.can_delete', false)
            ->where('urls.destroy', null));

    unifiedDeleteActAs($ctx);
    $this->get(route('branch.trip-invoices.show', [$ownFleetInvoice]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_cancel', true)
            ->where('permissions.can_delete', false));

    unifiedDeleteActAs($ctx);
    $this->get(route('branch.partload.invoices.show', [$partloadInvoice]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_cancel', true)
            ->where('permissions.can_delete', true)
            ->where('urls.destroy', route('branch.partload.invoices.destroy', [$partloadInvoice], false)));

    // Direct delete on older Broker/OwnFleet module routes is blocked while Partload is newer.
    unifiedDeleteActAs($ctx);
    $this->from(route('branch.broker.invoices.show', [$brokerInvoice]))
        ->delete(route('branch.broker.invoices.destroy', [$brokerInvoice]), ['delete_remark' => 'Not latest'])
        ->assertSessionHasErrors('delete_remark');

    unifiedDeleteActAs($ctx);
    $this->from(route('branch.trip-invoices.show', [$ownFleetInvoice]))
        ->delete(route('branch.trip-invoices.destroy', [$ownFleetInvoice]), ['delete_remark' => 'Not latest'])
        ->assertSessionHasErrors('delete_remark');

    // Delete Partload via its view route -> OwnFleet becomes latest in view.
    unifiedDeleteActAs($ctx);
    $this->delete(route('branch.partload.invoices.destroy', [$partloadInvoice]), [
        'delete_remark' => 'Deleted from partload view',
    ])->assertRedirect(route('branch.partload.invoices.index'));

    unifiedDeleteActAs($ctx);
    $this->get(route('branch.trip-invoices.show', [$ownFleetInvoice]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('permissions.can_delete', true));

    unifiedDeleteActAs($ctx);
    $this->get(route('branch.broker.invoices.show', [$brokerInvoice]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('permissions.can_delete', false));

    // Delete OwnFleet via its view route -> Broker becomes latest in view.
    unifiedDeleteActAs($ctx);
    $this->delete(route('branch.trip-invoices.destroy', [$ownFleetInvoice]), [
        'delete_remark' => 'Deleted from trip view',
    ])->assertRedirect(route('branch.trip-invoices.index'));

    unifiedDeleteActAs($ctx);
    $this->get(route('branch.broker.invoices.show', [$brokerInvoice]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_cancel', true)
            ->where('permissions.can_delete', true)
            ->where('urls.destroy', route('branch.broker.invoices.destroy', [$brokerInvoice], false)));
});
