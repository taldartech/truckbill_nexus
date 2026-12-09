<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Exceptions\PartloadAuthorizationException;
use App\Domains\Partload\Exceptions\PartloadConflictException;
use App\Domains\Partload\Invoice\PartloadInvoiceService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

require_once __DIR__.'/../../Support/PartloadHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

/**
 * @return array<string, mixed>
 */
function partloadInvoiceReviewContext(): array
{
    $ctx = partloadWorkspace(['accounting']);
    foreach ([PermissionCodes::INVOICE_VIEW, PermissionCodes::INVOICE_CREATE, PermissionCodes::PLATFORM_VIEW_FREIGHT] as $code) {
        tripGrant('customer.admin', $code);
    }

    return $ctx;
}

it('bills a TBB booking at freight plus additional charges, matching the issued invoice', function (): void {
    $ctx = partloadInvoiceReviewContext();
    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $lr->forceFill(['additional_charges_total' => '250.00'])->save();

    $invoices = app(PartloadInvoiceService::class);
    $amounts = $invoices->billableAmounts($lr->fresh());

    expect($amounts)->toBe([
        'freight' => '1500.00',
        'charges' => '250.00',
        'line_total' => '1750.00',
        'from_delivery_receipt' => false,
    ]);

    $invoice = $invoices->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_ids' => [$lr->id],
    ]);

    expect((string) $invoice->taxable_total)->toBe($amounts['line_total']);
});

it('exposes the billable amounts and term label for invoice review on the create page', function (): void {
    $ctx = partloadInvoiceReviewContext();
    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $lr->forceFill(['additional_charges_total' => '250.00'])->save();

    $this->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->get(route('branch.partload.invoices.create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/partload/invoices/create')
            ->where('eligibleReceipts.0.id', $lr->id)
            ->where('eligibleReceipts.0.freight_amount', '1500.00')
            ->where('eligibleReceipts.0.charges_amount', '250.00')
            ->where('eligibleReceipts.0.freight_total', '1750.00')
            ->where('eligibleReceipts.0.freight_payment_term_label', PartloadFreightPaymentTerm::ToBeBilled->label())
            ->where('eligibleReceipts.0.billing_source_label', 'Booking (TBB)'));
});

it('redacts billable amounts on the invoice create page for No-Freight viewers', function (): void {
    $ctx = partloadInvoiceReviewContext();
    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $viewer = rbacBranchPersona($ctx, 'customer.viewer_no_freight', [
        PermissionCodes::INVOICE_VIEW,
        PermissionCodes::INVOICE_CREATE,
    ]);

    rbacHttpAs($viewer, $ctx);

    $this->get(route('branch.partload.invoices.create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/partload/invoices/create')
            ->where('eligibleReceipts.0.id', $lr->id)
            ->where('eligibleReceipts.0.freight_amount', null)
            ->where('eligibleReceipts.0.charges_amount', null)
            ->where('eligibleReceipts.0.freight_total', null)
            ->where('permissions.can_view_freight', false));
});

it('surfaces duplicate bilty invoicing as a validation error on store', function (): void {
    $ctx = partloadInvoiceReviewContext();
    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);

    app(PartloadInvoiceService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_ids' => [$lr->id],
    ]);

    expect(fn () => app(PartloadInvoiceService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_ids' => [$lr->id],
    ]))->toThrow(
        PartloadConflictException::class,
        'One or more selected Partload Bilties are already on an active Partload invoice.',
    );

    tripGrant('customer.admin', PermissionCodes::INVOICE_CREATE);
    $this->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->from(route('branch.partload.invoices.create'))
        ->post(route('branch.partload.invoices.store'), [
            'lorry_receipt_ids' => [$lr->id],
            'invoice_date' => now()->toDateString(),
        ])
        ->assertSessionHasErrors([
            'lorry_receipt_ids' => 'One or more selected Partload Bilties are already on an active Partload invoice.',
        ]);
});

it('does not expose Partload invoice navigation or routes without invoice.view permission', function (): void {
    $ctx = partloadWorkspace();

    $drOnlyViewer = rbacBranchPersona($ctx, 'customer.viewer_no_freight', [
        PermissionCodes::PARTLOAD_DR_VIEW,
    ]);

    rbacHttpAs($drOnlyViewer, $ctx);

    $navigation = app(CompanyCapabilityResolver::class)->navigationForUser(
        $drOnlyViewer,
        $ctx['company'],
        $ctx['branch'],
    );

    expect($navigation['partload_invoices'])->toBeFalse();

    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);

    expect(fn () => app(PartloadInvoiceService::class)->create($ctx['company'], $ctx['branch'], $drOnlyViewer, [
        'lorry_receipt_ids' => [$lr->id],
    ]))->toThrow(PartloadAuthorizationException::class);
});

it('denies Partload invoice capability on broker-only subscriptions', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value]);
    tripActivate($ctx['company'], $ctx['branch']);

    expect(app(CompanyCapabilityResolver::class)->allowsRead($ctx['company'], CompanyCapabilities::PARTLOAD_INVOICES))
        ->toBeFalse()
        ->and(app(CompanyCapabilityResolver::class)->allowsMutate($ctx['company'], CompanyCapabilities::PARTLOAD_INVOICES))
        ->toBeFalse();
});
