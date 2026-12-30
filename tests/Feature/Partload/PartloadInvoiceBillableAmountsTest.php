<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\CustomerInvoice\Ftl\Exceptions\FtlInvoiceAuthorizationException;
use App\Domains\CustomerInvoice\Ftl\Exceptions\FtlInvoiceConflictException;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceCalculator;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';
require_once __DIR__.'/../../Support/PartloadHelpers.php';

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

/**
 * @return array<string, mixed>
 */
function partloadInvoiceReviewContext(): array
{
    $ctx = partloadWorkspace();
    foreach ([PermissionCodes::INVOICE_VIEW, PermissionCodes::INVOICE_CREATE, PermissionCodes::PLATFORM_VIEW_FREIGHT] as $code) {
        tripGrant('customer.admin', $code);
    }

    return $ctx;
}

function partloadDeliveredBilty(array $ctx, PartloadFreightPaymentTerm $term = PartloadFreightPaymentTerm::ToBeBilled): mixed
{
    $lr = partloadCreateBilty($ctx, $term);
    $lr->forceFill([
        'status' => LrStatus::Delivered,
        'delivered_at' => now(),
    ])->save();

    return $lr->fresh();
}

it('bills a TBB booking at freight plus additional charges, matching the issued invoice', function (): void {
    $ctx = partloadInvoiceReviewContext();
    $lr = partloadDeliveredBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $lr->forceFill(['additional_charges_total' => '250.00'])->save();

    $amounts = app(FtlInvoiceCalculator::class)->lineAmounts(collect([$lr->fresh()]));
    expect($amounts[$lr->id]['freight_amount'])->toBe('1500.00')
        ->and($amounts[$lr->id]['charges_amount'])->toBe('250.00')
        ->and($amounts[$lr->id]['line_total'])->toBe('1750.00');

    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($ctx['company']);
    $invoice = $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
    ]);

    expect((string) $invoice->taxable_total)->toBe('1750.00');
});

it('exposes billable amounts on the unified FTL create page for the billing customer', function (): void {
    $ctx = partloadInvoiceReviewContext();
    $lr = partloadDeliveredBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $lr->forceFill(['additional_charges_total' => '250.00'])->save();

    $this->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->get(route('branch.ftl-invoices.create', ['customer_id' => $ctx['customer']->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/invoices/ftl/form')
            ->where('groups.0.bilties.0.id', $lr->id)
            ->where('groups.0.bilties.0.bilty_amount', '1500.00')
            ->where('groups.0.bilties.0.additional_charges', '250.00')
            ->where('groups.0.bilties.0.net_amount', '1750.00'));
});

it('redacts billable amounts on the invoice create page for No-Freight viewers', function (): void {
    $ctx = partloadInvoiceReviewContext();
    partloadDeliveredBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $viewer = rbacBranchPersona($ctx, 'customer.viewer_no_freight', [
        PermissionCodes::INVOICE_VIEW,
        PermissionCodes::INVOICE_CREATE,
    ]);

    rbacHttpAs($viewer, $ctx);

    $this->get(route('branch.ftl-invoices.create', ['customer_id' => $ctx['customer']->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/invoices/ftl/form')
            ->where('permissions.can_view_freight', false)
            ->where('groups.0.bilties.0.bilty_amount', null)
            ->where('groups.0.bilties.0.net_amount', null));
});

it('surfaces duplicate bilty invoicing as a conflict on create', function (): void {
    $ctx = partloadInvoiceReviewContext();
    $lr = partloadDeliveredBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($ctx['company']);

    $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
    ]);

    expect(fn () => $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => 'PL-DUP-2',
        'suggested_invoice_number' => $ftl->suggestedInvoiceNumber($ctx['company']),
    ]))->toThrow(FtlInvoiceConflictException::class);

    tripGrant('customer.admin', PermissionCodes::INVOICE_CREATE);
    $this->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->from(route('branch.ftl-invoices.create', ['customer_id' => $ctx['customer']->id]))
        ->post(route('branch.ftl-invoices.store'), [
            'billing_customer_party_id' => $ctx['customer']->id,
            'lorry_receipt_ids' => [$lr->id],
            'invoice_date' => now()->toDateString(),
            'invoice_number' => 'PL-DUP-HTTP',
            'suggested_invoice_number' => $ftl->suggestedInvoiceNumber($ctx['company']),
        ])
        ->assertSessionHasErrors('lorry_receipt_ids');
});

it('does not expose Partload invoice navigation or routes without invoice.view permission', function (): void {
    $ctx = partloadWorkspace();

    $drOnlyViewer = rbacBranchPersona($ctx, 'customer.viewer_no_freight', [
        PermissionCodes::PARTLOAD_DR_VIEW,
    ]);
    rbacRevokeRolePermission('customer.viewer_no_freight', PermissionCodes::INVOICE_VIEW);
    rbacRevokeRolePermission('customer.viewer_no_freight', PermissionCodes::BROKER_INVOICE_VIEW);

    rbacHttpAs($drOnlyViewer, $ctx);

    $navigation = app(CompanyCapabilityResolver::class)->navigationForUser(
        $drOnlyViewer,
        $ctx['company'],
        $ctx['branch'],
    );

    expect($navigation['partload_invoices'])->toBeFalse();

    $lr = partloadDeliveredBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $ftl = app(FtlInvoiceService::class);

    expect(fn () => $ftl->create($drOnlyViewer, $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => 'PL-NOAUTH',
        'suggested_invoice_number' => $ftl->suggestedInvoiceNumber($ctx['company']),
    ]))->toThrow(FtlInvoiceAuthorizationException::class);
});

it('denies Partload invoice capability on broker-only subscriptions', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value]);
    tripActivate($ctx['company'], $ctx['branch']);

    expect(app(CompanyCapabilityResolver::class)->allowsRead($ctx['company'], CompanyCapabilities::PARTLOAD_INVOICES))
        ->toBeFalse()
        ->and(app(CompanyCapabilityResolver::class)->allowsMutate($ctx['company'], CompanyCapabilities::PARTLOAD_INVOICES))
        ->toBeFalse();
});
