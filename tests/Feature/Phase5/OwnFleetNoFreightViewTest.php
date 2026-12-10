<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\BrokerInvoice;
use App\Models\CustomerWebSession;
use App\Models\Role;
use App\Models\Trip;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

function noFreightViewerForBranch(array $ctx): User
{
    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);

    $viewer = User::factory()->customer()->create(['password' => Hash::make('no-freight-secret')]);
    $membership = $workspace->addMembership($ctx['company'], $viewer, 'Join no freight');
    $assignment = $workspace->assignBranch($membership, $ctx['branch'], 'Assign no freight');
    $rbac->assignCustomerBranchRole(
        $ctx['owner'],
        $membership,
        $ctx['branch'],
        $assignment,
        Role::query()->where('slug', 'customer.viewer_no_freight')->where('domain', PermissionDomain::Customer->value)->firstOrFail(),
        'Grant no-freight viewer',
    );

    foreach ([
        'LR_VIEW',
        'TRIP_VIEW',
        'INVOICE_VIEW',
        'INVOICE_PRINT',
        'PAYMENT_VIEW',
        'BROKER_INVOICE_VIEW',
    ] as $suffix) {
        tripGrant('customer.viewer_no_freight', constant('App\\Domains\\Rbac\\PermissionCodes::'.$suffix));
    }

    return $viewer;
}

function branchHttpAs(User $user, array $ctx): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

/**
 * @param  array<string, mixed>  $ctx
 */
function noFreightOwnFleetInvoice(array $ctx): BrokerInvoice
{
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $customer = tripCreateBillingCustomer($ctx);
    $trip = tripCreatePendingTrip(array_merge($ctx, ['billingCustomer' => $customer]));
    $status = app(LorryReceiptOperationalStatusService::class);
    $lr = $status->changeStatus($trip->lorryReceipt()->firstOrFail(), $ctx['member'], [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
    ]);
    $lr = $status->changeStatus($lr->fresh(), $ctx['member'], [
        'status' => LrStatus::Delivered->value,
        'ending_odometer' => '1150',
    ])->fresh();

    $ftl = app(FtlInvoiceService::class);

    return $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => 'NF-INV-'.uniqid(),
        'suggested_invoice_number' => $ftl->suggestedInvoiceNumber($ctx['company']),
    ]);
}

test('no-freight role receives redacted unified invoice and trip profit props', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $invoice = noFreightOwnFleetInvoice($ctx);
    $lr = $invoice->lines()->firstOrFail()->lorryReceipt;

    $viewer = noFreightViewerForBranch($ctx);

    branchHttpAs($viewer, $ctx);
    $this->get(route('branch.broker.invoices.show', [$invoice]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('invoice.invoice_total', null)
            ->where('invoice.taxable_total', null)
            ->where('invoice.lines.0.freight_amount', null));

    branchHttpAs($viewer, $ctx);
    $trip = Trip::query()->where('lorry_receipt_id', $lr->id)->firstOrFail();
    $this->get(route('branch.trips.show', [$trip]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('trip.lr_freight_total', null)
            ->where('profit.trip_profit', null)
            ->where('profit.agreed_freight', null));

    branchHttpAs($viewer, $ctx);
    $this->get(route('branch.lorry-receipts.show', [$lr->fresh()]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('lorryReceipt.freight_total', null));

    branchHttpAs($viewer, $ctx);
    $this->get(route('branch.broker.invoices.print', [$invoice]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.invoice_total', null)
            ->where('invoice.taxable_total', null));

    app(BrokerInvoiceService::class)->recordPayment($invoice, $ctx['member'], [
        'amount_received' => '500',
        'payment_date' => tripCompanyToday($ctx),
    ]);

    branchHttpAs($viewer, $ctx);
    $this->get(route('branch.payments.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('payments', fn ($rows) => collect($rows)->every(
                fn ($row) => ($row['amount_received'] ?? null) === null
                    && ($row['settlement_amount'] ?? null) === null,
            )));
});

test('admin member still receives freight amounts on unified invoice show', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $invoice = noFreightOwnFleetInvoice($ctx);
    $invoice = $invoice->fresh();
    $invoice->forceFill(['invoice_number' => 'NF-INV-ADMIN'])->save();

    branchHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.broker.invoices.show', [$invoice]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', true)
            ->where('invoice.invoice_total', fn ($value) => $value !== null && $value !== ''));
});
