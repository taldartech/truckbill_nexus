<?php

declare(strict_types=1);

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Exceptions\BrokerAuthorizationException;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoiceLine;
use App\Models\LorryReceipt;
use App\Models\Role;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    brokerGrantLorryHirePermissions();
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantInvoicePermissions();
    $this->withoutMiddleware(PreventRequestForgery::class);
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

/**
 * @param  list<string>  $addonCodes
 * @return array<string, mixed>
 */
function settlementWorkspace(array $modules, array $addonCodes = []): array
{
    $ctx = tripWorkspace($modules, $addonCodes);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $ctx['customer'] = tripCreateBillingCustomer($ctx);

    return $ctx;
}

/**
 * @param  array<string, mixed>  $ctx
 */
function settlementDeliveredBrokerLr(array $ctx, ?string $memoNumber = null): LorryReceipt
{
    $lr = brokerCreateBrokerLr($ctx);
    brokerSetBillingCustomer($lr, $ctx, $ctx['customer']);
    app(LorryHireService::class)->createFromLorryReceipt($lr->fresh(), $ctx['member'], brokerHirePayloadFromLr($lr->fresh()));

    return brokerDeliverLr($lr->fresh(), $ctx, $memoNumber);
}

/**
 * @param  array<string, mixed>  $ctx
 */
function settlementDeliveredOwnFleetLr(array $ctx): LorryReceipt
{
    $trip = tripCreatePendingTrip(array_merge($ctx, ['billingCustomer' => $ctx['customer']]));
    $status = app(LorryReceiptOperationalStatusService::class);
    $lr = $status->changeStatus($trip->lorryReceipt()->firstOrFail(), $ctx['member'], [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
    ]);

    return $status->changeStatus($lr->fresh(), $ctx['member'], [
        'status' => LrStatus::Delivered->value,
        'ending_odometer' => '1150',
    ])->fresh();
}

/**
 * @param  array<string, mixed>  $ctx
 * @param  list<string>  $lorryReceiptIds
 */
function settlementCreateFtlInvoice(array $ctx, array $lorryReceiptIds): BrokerInvoice
{
    $service = app(FtlInvoiceService::class);
    $suggested = $service->suggestedInvoiceNumber($ctx['company']);

    return $service->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => $lorryReceiptIds,
        'invoice_date' => tripCompanyToday($ctx),
        'due_date' => null,
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
        'remark' => null,
    ]);
}

/**
 * @param  array<string, mixed>  $ctx
 */
function settlementStubInvoiceForLr(array $ctx, LorryReceipt $lr, string $total = '1180.00'): BrokerInvoice
{
    $invoice = BrokerInvoice::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'billing_customer_party_id' => $ctx['customer']->id,
        'invoice_number' => 'SETTLE-'.Str::upper(Str::random(6)),
        'status' => BrokerInvoiceStatus::Issued,
        'payment_status' => BrokerInvoicePaymentStatus::Unpaid,
        'invoice_date' => tripCompanyToday($ctx),
        'taxable_total' => $total,
        'gst_amount' => '0.00',
        'invoice_total' => $total,
        'amount_received' => '0.00',
        'customer_tds_amount' => '0.00',
        'balance_due' => $total,
        'created_by_user_id' => $ctx['member']->id,
    ]);

    BrokerInvoiceLine::query()->create([
        'company_id' => $ctx['company']->id,
        'broker_invoice_id' => $invoice->id,
        'lorry_receipt_id' => $lr->id,
        'description' => 'Settlement fixture line',
        'line_total' => $total,
        'amount' => $total,
        'position' => 1,
    ]);

    return $invoice->fresh();
}

/**
 * @param  array<string, mixed>  $ctx
 * @return array{amount_received: string, payment_date: string, payment_mode: string}
 */
function settlementPaymentPayload(array $ctx, BrokerInvoice $invoice): array
{
    return [
        'amount_received' => (string) $invoice->balance_due,
        'payment_date' => tripCompanyToday($ctx),
        'payment_mode' => 'Cash',
    ];
}

/**
 * @param  array<string, mixed>  $ctx
 */
function settlementNoFreightActor(array $ctx): User
{
    $user = User::factory()->customer()->create(['password' => Hash::make('no-freight-secret')]);
    $workspace = app(CompanyWorkspaceService::class);
    $membership = $workspace->addMembership($ctx['company'], $user, 'Join no freight');
    $assignment = $workspace->assignBranch($membership, $ctx['branch'], 'Assign no freight');
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $ctx['owner'],
        $membership,
        $ctx['branch'],
        $assignment,
        Role::query()->where('slug', 'customer.viewer_no_freight')->where('domain', PermissionDomain::Customer->value)->firstOrFail(),
        'Grant no-freight viewer',
    );
    tripGrant('customer.viewer_no_freight', PermissionCodes::BROKER_INVOICE_VIEW);
    tripGrant('customer.viewer_no_freight', PermissionCodes::INVOICE_VIEW);

    return $user;
}

test('ci212 part b source-workflow ftl invoice settlement authorization matrix', function (): void {
    $resolver = app(CompanyCapabilityResolver::class);
    $invoices = app(BrokerInvoiceService::class);
    $today = null;

    // 1 — OwnFleet-only: pay + print without Broker Invoice add-on.
    $ownFleetOnly = settlementWorkspace([SubscriptionModule::OwnFleet->value]);
    $today ??= tripCompanyToday($ownFleetOnly);
    expect($resolver->allowsMutate($ownFleetOnly['company'], CompanyCapabilities::BROKER_INVOICES))->toBeFalse()
        ->and($resolver->allowsMutate($ownFleetOnly['company'], CompanyCapabilities::OWNFLEET_INVOICES))->toBeTrue();

    $ownFleetLr = settlementDeliveredOwnFleetLr($ownFleetOnly);
    $ownFleetInvoice = settlementCreateFtlInvoice($ownFleetOnly, [$ownFleetLr->id]);

    rbacHttpAs($ownFleetOnly['owner'], $ownFleetOnly);
    $this->post(route('branch.broker.invoices.payments.store', [$ownFleetInvoice]), settlementPaymentPayload($ownFleetOnly, $ownFleetInvoice))
        ->assertRedirect(route('branch.broker.invoices.show', [$ownFleetInvoice]));

    $ownFleetPayment = $ownFleetInvoice->fresh()->payments()->latest('created_at')->firstOrFail();

    rbacHttpAs($ownFleetOnly['owner'], $ownFleetOnly);
    $this->get(route('branch.broker.invoices.payments.print', [$ownFleetInvoice, $ownFleetPayment]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/invoices/payment-receipt-print')
            ->where('invoice.source_label', 'Own Fleet'));

    // 2 — Broker-only without Invoice add-on cannot pay broker-sourced invoices.
    $brokerNoInvoice = settlementWorkspace(
        [SubscriptionModule::Broker->value],
        ['lorry_hire_voucher'],
    );
    expect($resolver->allowsMutate($brokerNoInvoice['company'], CompanyCapabilities::BROKER_INVOICES))->toBeFalse();

    $brokerLrDenied = settlementDeliveredBrokerLr($brokerNoInvoice, 'MEMO-NO-INV-PAY');
    $brokerInvoiceDenied = settlementStubInvoiceForLr($brokerNoInvoice, $brokerLrDenied);

    expect(fn () => $invoices->recordPayment($brokerInvoiceDenied, $brokerNoInvoice['member'], settlementPaymentPayload($brokerNoInvoice, $brokerInvoiceDenied)))
        ->toThrow(BrokerAuthorizationException::class);

    // 3 — Broker-only with Invoice add-on can pay.
    $brokerWithInvoice = settlementWorkspace(
        [SubscriptionModule::Broker->value],
        ['lorry_hire_voucher', 'invoice'],
    );
    expect($resolver->allowsMutate($brokerWithInvoice['company'], CompanyCapabilities::BROKER_INVOICES))->toBeTrue();

    $brokerLrAllowed = settlementDeliveredBrokerLr($brokerWithInvoice, 'MEMO-INV-PAY');
    $brokerInvoiceAllowed = settlementStubInvoiceForLr($brokerWithInvoice, $brokerLrAllowed);
    $brokerPayment = $invoices->recordPayment($brokerInvoiceAllowed, $brokerWithInvoice['member'], settlementPaymentPayload($brokerWithInvoice, $brokerInvoiceAllowed));

    expect($brokerPayment->broker_invoice_id)->toBe($brokerInvoiceAllowed->id);

    // 4 — Combined modules, only OwnFleet invoicing: OwnFleet pay ok, Broker pay denied.
    $comboOwnFleetOnly = settlementWorkspace(
        [SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value],
        ['lorry_hire_voucher'],
    );
    expect($resolver->allowsMutate($comboOwnFleetOnly['company'], CompanyCapabilities::BROKER_INVOICES))->toBeFalse()
        ->and($resolver->allowsMutate($comboOwnFleetOnly['company'], CompanyCapabilities::OWNFLEET_INVOICES))->toBeTrue();

    $comboOwnLr = settlementDeliveredOwnFleetLr($comboOwnFleetOnly);
    $comboBrokerLr = settlementDeliveredBrokerLr($comboOwnFleetOnly, 'MEMO-COMBO-BROKER');
    $comboOwnInvoice = settlementCreateFtlInvoice($comboOwnFleetOnly, [$comboOwnLr->id]);
    $comboBrokerInvoice = settlementStubInvoiceForLr($comboOwnFleetOnly, $comboBrokerLr);

    $invoices->recordPayment($comboOwnInvoice, $comboOwnFleetOnly['member'], settlementPaymentPayload($comboOwnFleetOnly, $comboOwnInvoice));

    expect(fn () => $invoices->recordPayment($comboBrokerInvoice, $comboOwnFleetOnly['member'], settlementPaymentPayload($comboOwnFleetOnly, $comboBrokerInvoice)))
        ->toThrow(BrokerAuthorizationException::class);

    // 5 — Combined with both invoicing entitlements can pay both workflows.
    $comboBoth = settlementWorkspace(
        [SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value],
        ['lorry_hire_voucher', 'invoice'],
    );
    $bothOwnLr = settlementDeliveredOwnFleetLr($comboBoth);
    $bothBrokerLr = settlementDeliveredBrokerLr($comboBoth, 'MEMO-COMBO-BOTH');
    $bothOwnInvoice = settlementCreateFtlInvoice($comboBoth, [$bothOwnLr->id]);
    $bothBrokerInvoice = settlementStubInvoiceForLr($comboBoth, $bothBrokerLr);

    $invoices->recordPayment($bothOwnInvoice, $comboBoth['member'], settlementPaymentPayload($comboBoth, $bothOwnInvoice));
    $invoices->recordPayment($bothBrokerInvoice, $comboBoth['member'], settlementPaymentPayload($comboBoth, $bothBrokerInvoice));

    // 6 — Cross-company invoice payment denied.
    $home = settlementWorkspace(
        [SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value],
        ['lorry_hire_voucher', 'invoice'],
    );
    $foreign = settlementWorkspace(
        [SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value],
        ['lorry_hire_voucher', 'invoice'],
    );
    $foreignTarget = settlementStubInvoiceForLr($home, settlementDeliveredBrokerLr($home, 'MEMO-XCO'));

    TenantContextHolder::clear();
    tripActivate($foreign['company'], $foreign['branch']);
    rbacHttpAs($foreign['member'], $foreign);
    expect($this->post(route('branch.broker.invoices.payments.store', [$foreignTarget]), settlementPaymentPayload($home, $foreignTarget))->status())
        ->toBeIn([403, 404]);

    // 7 — Cross-branch payment access denied for the invoice branch.
    $branchScoped = settlementWorkspace(
        [SubscriptionModule::OwnFleet->value],
    );
    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);
    $otherBranch = $workspace->createBranch($branchScoped['company'], 'SETTLE-NORTH', 'Settlement North Branch');
    $northOnly = User::factory()->customer()->create(['password' => Hash::make('north-only-secret')]);
    $northMembership = $workspace->addMembership($branchScoped['company'], $northOnly, 'North-only member');
    $northAssignment = $workspace->assignBranch($northMembership, $otherBranch, 'North only');
    $rbac->assignCustomerBranchRole(
        $branchScoped['owner'],
        $northMembership,
        $otherBranch,
        $northAssignment,
        Role::query()->where('slug', 'customer.admin')->where('domain', PermissionDomain::Customer->value)->firstOrFail(),
        'Grant north admin',
    );
    $branchInvoice = settlementCreateFtlInvoice($branchScoped, [settlementDeliveredOwnFleetLr($branchScoped)->id]);

    rbacHttpAs($northOnly, ['company' => $branchScoped['company'], 'branch' => $otherBranch]);
    expect($this->post(route('branch.broker.invoices.payments.store', [$branchInvoice]), settlementPaymentPayload($branchScoped, $branchInvoice))->status())
        ->toBeIn([403, 404]);

    // 8 — No-Freight View: may open invoice screen but cannot record OwnFleet payment without PAYMENT_CREATE.
    $noFreightCtx = settlementWorkspace(
        [SubscriptionModule::OwnFleet->value],
    );
    $noFreightInvoice = settlementCreateFtlInvoice($noFreightCtx, [settlementDeliveredOwnFleetLr($noFreightCtx)->id]);
    $noFreightUser = settlementNoFreightActor($noFreightCtx);

    rbacHttpAs($noFreightUser, $noFreightCtx);
    $this->get(route('branch.broker.invoices.show', [$noFreightInvoice]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('permissions.can_record_payment', false));

    expect(fn () => $invoices->recordPayment($noFreightInvoice, $noFreightUser, settlementPaymentPayload($noFreightCtx, $noFreightInvoice)))
        ->toThrow(BrokerAuthorizationException::class);

    // 9 — Expired / restricted subscription blocks payment while reads remain allowed.
    $lifecycleCtx = settlementWorkspace([SubscriptionModule::OwnFleet->value]);
    $lifecycleInvoice = settlementCreateFtlInvoice($lifecycleCtx, [settlementDeliveredOwnFleetLr($lifecycleCtx)->id]);
    $clock = app(SubscriptionClock::class);
    $clock->freeze(CarbonImmutable::parse('2028-01-15 10:00:00', 'UTC'));
    CompanyCapabilityResolver::invalidate($lifecycleCtx['company']);

    expect($resolver->allowsRead($lifecycleCtx['company'], CompanyCapabilities::OWNFLEET_INVOICES))->toBeTrue()
        ->and($resolver->allowsMutate($lifecycleCtx['company'], CompanyCapabilities::OWNFLEET_INVOICES))->toBeFalse();

    $invoices->assertAuthorizedForInvoice(
        $lifecycleCtx['member'],
        $lifecycleCtx['company'],
        $lifecycleCtx['branch'],
        $lifecycleInvoice,
        'view',
    );

    expect(fn () => $invoices->recordPayment($lifecycleInvoice, $lifecycleCtx['member'], settlementPaymentPayload($lifecycleCtx, $lifecycleInvoice)))
        ->toThrow(HttpException::class);

    rbacHttpAs($lifecycleCtx['member'], $lifecycleCtx);
    $this->get(route('branch.broker.invoices.print', [$lifecycleInvoice]))->assertOk();

    // 10 — Print authorization follows read capability (not mutate) under restricted lifecycle.
    $invoices->assertAuthorizedForInvoice(
        $lifecycleCtx['member'],
        $lifecycleCtx['company'],
        $lifecycleCtx['branch'],
        $lifecycleInvoice,
        'print',
    );
});
