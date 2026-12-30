<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Company\Enums\BranchGstMode;
use App\Domains\Company\Enums\DataVisibility;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Tax\CustomerInvoiceGstPrintPolicy;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\BrokerInvoice;
use App\Models\CustomerWebSession;
use App\Models\GstRate;
use App\Models\LorryReceipt;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../Support/RbacPersonaHelpers.php';
require_once __DIR__.'/../Support/PartloadHelpers.php';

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

function unregisteredGstRate(string $percent = '18.000'): GstRate
{
    return GstRate::query()->firstOrCreate(
        ['rate_percent' => $percent, 'version' => 1],
        [
            'effective_from' => now()->toDateString(),
            'effective_to' => null,
            'is_active' => true,
        ],
    );
}

/**
 * @param  array<string, mixed>  $ctx
 */
function configureIssuerGst(array $ctx, GstRegistrationType $type, ?GstRate $rate = null, ?string $gstin = null): void
{
    $ctx['company']->forceFill([
        'gst_registration_type' => $type,
        'tax_liability' => TaxLiability::Fcm,
        'gstin' => $type === GstRegistrationType::Unregistered ? null : ($gstin ?? '27COMPANY0001Z1'),
        'gst_rate_id' => $type === GstRegistrationType::Unregistered ? null : $rate?->id,
        'gst_rate_snapshot' => $type === GstRegistrationType::Unregistered ? null : $rate?->toSnapshot(),
        'state' => 'Maharashtra',
        'pan' => $ctx['company']->pan ?: 'ABCDE1234F',
        'registered_address' => $ctx['company']->registered_address ?: '12 MG Road, Mumbai',
        'city' => $ctx['company']->city ?: 'Mumbai City',
        'pin' => $ctx['company']->pin ?: '400001',
        'mobile' => $ctx['company']->mobile ?: '9876543210',
        'data_visibility' => $ctx['company']->data_visibility ?: DataVisibility::SharedData,
    ])->save();

    $ctx['branch']->forceFill([
        'gst_mode' => BranchGstMode::InheritCompany,
        'state' => 'Maharashtra',
    ])->save();
}

/**
 * @param  array<string, mixed>  $ctx
 */
function createDeliveredBrokerInvoice(array $ctx, string $memo): BrokerInvoice
{
    brokerGrantInvoicePermissions();
    tripGrant('customer.admin', PermissionCodes::PLATFORM_VIEW_FREIGHT);
    tripGrant('customer.admin', PermissionCodes::INVOICE_PRINT);

    $hire = brokerCreateLorryHire($ctx);
    $customer = brokerSetBillingCustomer($hire->lorryReceipt, $ctx);
    $lr = brokerDeliverLr(
        LorryReceipt::query()->whereKey($hire->lorry_receipt_id)->firstOrFail(),
        $ctx,
        $memo,
    );
    $customer->forceFill(['gstin' => '27CUSTOMER001Z5'])->save();

    return app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'remark' => 'GST print invoice',
    ]);
}

/**
 * @param  array<string, mixed>  $ctx
 */
function actAsInvoicePrinter(array $ctx): void
{
    test()->withoutMiddleware([
        PreventRequestForgery::class,
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
    ]);
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['member']->id)->delete();
    test()->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
    tripActivate($ctx['company'], $ctx['branch']);
}

function loginInvoiceGstOwner(User $owner): void
{
    test()->withoutMiddleware([
        PreventRequestForgery::class,
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
    ]);
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $owner->id)->delete();
    test()->actingAs($owner);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
}

function writeInvoicePdfPreview(string $name, string $bytes): void
{
    $previewDir = storage_path('app/print-previews');
    if (! is_dir($previewDir)) {
        mkdir($previewDir, 0775, true);
    }
    file_put_contents($previewDir.'/'.$name, $bytes);
}

test('gst print policy hides details only from the invoice snapshot', function (): void {
    $policy = new CustomerInvoiceGstPrintPolicy;

    expect($policy->hidesGstDetails(['gst_registration_type' => 'unregistered', 'supplier_gstin' => null, 'gst_amount' => '0.00']))->toBeTrue()
        ->and($policy->hidesGstDetails(['gst_registration_type' => 'regular', 'supplier_gstin' => '27COMPANY0001Z1', 'gst_amount' => '0.00']))->toBeFalse()
        ->and($policy->hidesGstDetails(['gst_registration_type' => 'composition', 'supplier_gstin' => '27COMPANY0001Z1', 'gst_amount' => '0.00']))->toBeFalse()
        ->and($policy->hidesGstDetails(['supplier_gstin' => '27COMPANY0001Z1']))->toBeFalse()
        ->and($policy->hidesGstDetails([]))->toBeTrue()
        ->and($policy->documentHeading(true))->toBe('INVOICE')
        ->and($policy->documentHeading(false))->toBe('TAX INVOICE');
});

test('unregistered company invoice print hides gst details and uses invoice heading', function (): void {
    $ctx = brokerWorkspace();
    configureIssuerGst($ctx, GstRegistrationType::Unregistered);
    $invoice = createDeliveredBrokerInvoice($ctx, 'MEMO-UNREG-1');

    expect(data_get($invoice->gst_rate_snapshot, 'gst_registration_type'))->toBe('unregistered')
        ->and((string) $invoice->gst_amount)->toBe('0.00');

    actAsInvoicePrinter($ctx);
    $this->get(route('branch.broker.invoices.print', $invoice))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/invoices/print')
            ->where('invoice.show_gst_details', false)
            ->where('company.gstin', null)
            ->where('invoice.billing_customer.gstin', '27CUSTOMER001Z5')
            ->where('invoice.tax_footing.rows', fn ($rows) => collect($rows)->every(
                fn ($row) => ! in_array($row['kind'], ['cgst', 'sgst', 'igst', 'gst'], true)
                    && ! str_contains((string) $row['label'], 'GST'),
            )));

    foreach (['standard', 'emerald', 'broker_classic', 'legacy_modern', 'legacy_compact'] as $template) {
        $this->get(route('branch.broker.invoices.print', ['brokerInvoice' => $invoice, 'preview_template' => $template]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('invoice.show_gst_details', false)
                ->where('printTemplate.template_key', $template));

        $pdf = $this->get(route('branch.documents.pdf', [
            'subjectType' => 'broker_invoice',
            'subjectId' => $invoice->id,
            'preview_template' => $template,
        ]));
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
        expect(str_starts_with($pdf->getContent(), '%PDF'))->toBeTrue();
        writeInvoicePdfPreview('unregistered-invoice-'.$template.'.pdf', $pdf->getContent());
    }
});

test('registered company invoice print keeps gst details including a zero percent rate', function (string $ratePercent): void {
    $ctx = brokerWorkspace();
    $rate = unregisteredGstRate($ratePercent);
    configureIssuerGst($ctx, GstRegistrationType::Regular, $rate, '27COMPANY0018Z1');
    $invoice = createDeliveredBrokerInvoice($ctx, 'MEMO-REG-'.$ratePercent);

    expect(data_get($invoice->gst_rate_snapshot, 'gst_registration_type'))->toBe('regular')
        ->and(data_get($invoice->gst_rate_snapshot, 'supplier_gstin'))->toBe('27COMPANY0018Z1');

    actAsInvoicePrinter($ctx);
    $this->get(route('branch.broker.invoices.print', $invoice))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.show_gst_details', true)
            ->where('company.gstin', '27COMPANY0018Z1')
            ->where('invoice.tax_footing.rows', fn ($rows) => collect($rows)->contains(
                fn ($row) => $row['kind'] === 'gst',
            )));

    $pdf = $this->get(route('branch.documents.pdf', ['broker_invoice', $invoice->id]));
    $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(str_starts_with($pdf->getContent(), '%PDF'))->toBeTrue();
    writeInvoicePdfPreview('registered-invoice-'.$ratePercent.'.pdf', $pdf->getContent());
})->with(['18.000', '0.000']);

test('historical unregistered invoice stays without gst after company registration', function (): void {
    $ctx = brokerWorkspace();
    configureIssuerGst($ctx, GstRegistrationType::Unregistered);
    $historical = createDeliveredBrokerInvoice($ctx, 'MEMO-HIST-1');
    $originalSnapshot = $historical->gst_rate_snapshot;
    $originalTotal = (string) $historical->invoice_total;
    $originalGst = (string) $historical->gst_amount;

    $rate = unregisteredGstRate();
    $geo = geographyIdsFor('Maharashtra', 'Mumbai City');
    $ctx['company']->forceFill([
        'pan' => 'ABCDE1234F',
        'registered_address' => '12 MG Road, Mumbai',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
        'state' => $geo['state'],
        'city' => $geo['city'],
        'pin' => '400001',
        'mobile' => '9876543210',
        'data_visibility' => DataVisibility::SharedData,
        'gst_registration_type' => GstRegistrationType::Unregistered,
        'tax_liability' => TaxLiability::Fcm,
    ])->save();

    loginInvoiceGstOwner($ctx['owner']);
    enterManagementCompany($ctx['company'])->assertRedirect();
    $this->get(route('owner.companies.settings', $ctx['company']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('gstSchemeLocked', false)
            ->where('gstRegistrationUpgradeAllowed', true));

    $this->post(route('owner.companies.settings.update', $ctx['company']), [
        'name' => $ctx['company']->name,
        'remark' => 'Register for GST after unregistered invoices',
        'pan' => 'ABCDE1234F',
        'registered_address' => '12 MG Road, Mumbai',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
        'pin' => '400001',
        'mobile' => '9876543210',
        'gst_registration_type' => GstRegistrationType::Regular->value,
        'tax_liability' => TaxLiability::Fcm->value,
        'gstin' => '27ABCDE1234F1Z5',
        'gst_rate_id' => $rate->id,
        'data_visibility' => DataVisibility::SharedData->value,
        'timezone' => 'Asia/Kolkata',
    ])->assertRedirect(route('owner.companies.settings', $ctx['company']));

    $ctx['company'] = $ctx['company']->fresh();
    $ctx['branch'] = $ctx['branch']->fresh();
    expect($ctx['company']->gst_registration_type)->toBe(GstRegistrationType::Regular)
        ->and($ctx['company']->gstin)->toBe('27ABCDE1234F1Z5');

    $historical->refresh();
    expect($historical->gst_rate_snapshot)->toEqual($originalSnapshot)
        ->and((string) $historical->invoice_total)->toBe($originalTotal)
        ->and((string) $historical->gst_amount)->toBe($originalGst);

    $fresh = createDeliveredBrokerInvoice($ctx, 'MEMO-HIST-2');
    expect(data_get($fresh->gst_rate_snapshot, 'gst_registration_type'))->toBe('regular')
        ->and(data_get($fresh->gst_rate_snapshot, 'supplier_gstin'))->toBe('27ABCDE1234F1Z5');

    actAsInvoicePrinter($ctx);
    $this->get(route('branch.broker.invoices.print', $historical))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.show_gst_details', false)
            ->where('company.gstin', null));
    $this->get(route('branch.broker.invoices.print', $fresh))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.show_gst_details', true)
            ->where('company.gstin', '27ABCDE1234F1Z5'));

    $historicalPdf = $this->get(route('branch.documents.pdf', ['broker_invoice', $historical->id]));
    $freshPdf = $this->get(route('branch.documents.pdf', ['broker_invoice', $fresh->id]));
    $historicalPdf->assertOk();
    $freshPdf->assertOk();
    expect(str_starts_with($historicalPdf->getContent(), '%PDF'))->toBeTrue()
        ->and(str_starts_with($freshPdf->getContent(), '%PDF'))->toBeTrue();
    writeInvoicePdfPreview('historical-unregistered-invoice.pdf', $historicalPdf->getContent());
    writeInvoicePdfPreview('new-registered-invoice.pdf', $freshPdf->getContent());
});

test('registered company gst scheme remains locked after invoicing', function (): void {
    Carbon::setTestNow('2026-06-15 12:00:00');
    try {
        $ctx = brokerWorkspace();
        $rate = unregisteredGstRate();
        configureIssuerGst($ctx, GstRegistrationType::Regular, $rate, '27ABCDE1234F1Z5');
        createDeliveredBrokerInvoice($ctx, 'MEMO-LOCK-1');

        loginInvoiceGstOwner($ctx['owner']);
        enterManagementCompany($ctx['company'])->assertRedirect();
        $this->get(route('owner.companies.settings', $ctx['company']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('gstSchemeLocked', true)
                ->where('gstRegistrationUpgradeAllowed', false));

        $geo = geographyIdsFor('Maharashtra', 'Mumbai City');
        $this->from(route('owner.companies.settings', $ctx['company']))
            ->post(route('owner.companies.settings.update', $ctx['company']), [
                'name' => $ctx['company']->name,
                'remark' => 'Attempt registered scheme change',
                'pan' => 'ABCDE1234F',
                'registered_address' => '12 MG Road, Mumbai',
                'state_id' => $geo['state_id'],
                'city_id' => $geo['city_id'],
                'pin' => '400001',
                'mobile' => '9876543210',
                'gst_registration_type' => GstRegistrationType::Composition->value,
                'tax_liability' => TaxLiability::Rcm->value,
                'gstin' => '27ABCDE1234F1Z5',
                'gst_rate_id' => $rate->id,
                'data_visibility' => DataVisibility::SharedData->value,
                'timezone' => 'Asia/Kolkata',
            ])
            ->assertRedirect(route('owner.companies.settings', $ctx['company']))
            ->assertSessionHasErrors('gst_registration_type');

        expect($ctx['company']->fresh()->gst_registration_type)->toBe(GstRegistrationType::Regular);
    } finally {
        Carbon::setTestNow();
    }
});

test('inheriting branch follows company gst while independent branch gst stays unchanged', function (): void {
    $ctx = brokerWorkspace();
    $rate = unregisteredGstRate();
    configureIssuerGst($ctx, GstRegistrationType::Unregistered);

    $ctx['branch']->forceFill([
        'gst_mode' => BranchGstMode::Independent,
        'gst_registration_type' => GstRegistrationType::Unregistered,
        'tax_liability' => TaxLiability::Fcm,
        'gstin' => null,
        'gst_rate_id' => null,
        'gst_rate_snapshot' => null,
        'state' => 'Maharashtra',
    ])->save();

    $independentInvoice = createDeliveredBrokerInvoice($ctx, 'MEMO-IND-1');
    expect(data_get($independentInvoice->gst_rate_snapshot, 'gst_registration_type'))->toBe('unregistered');

    $ctx['company']->forceFill([
        'gst_registration_type' => GstRegistrationType::Regular,
        'tax_liability' => TaxLiability::Fcm,
        'gstin' => '27COMPANY0077Z7',
        'gst_rate_id' => $rate->id,
        'gst_rate_snapshot' => $rate->toSnapshot(),
    ])->save();

    $independentInvoice->refresh();
    expect(data_get($independentInvoice->gst_rate_snapshot, 'gst_registration_type'))->toBe('unregistered')
        ->and($ctx['branch']->fresh()->gst_registration_type)->toBe(GstRegistrationType::Unregistered)
        ->and($ctx['branch']->fresh()->gstin)->toBeNull();

    $stillIndependent = createDeliveredBrokerInvoice($ctx, 'MEMO-IND-2');
    expect(data_get($stillIndependent->gst_rate_snapshot, 'gst_registration_type'))->toBe('unregistered');

    $ctx['branch']->forceFill([
        'gst_mode' => BranchGstMode::InheritCompany,
        'gst_registration_type' => null,
        'tax_liability' => null,
        'gstin' => null,
        'gst_rate_id' => null,
        'gst_rate_snapshot' => null,
    ])->save();

    $inherited = createDeliveredBrokerInvoice($ctx, 'MEMO-INH-1');
    expect(data_get($inherited->gst_rate_snapshot, 'gst_registration_type'))->toBe('regular')
        ->and(data_get($inherited->gst_rate_snapshot, 'supplier_gstin'))->toBe('27COMPANY0077Z7');

    actAsInvoicePrinter($ctx);
    $this->get(route('branch.broker.invoices.print', $independentInvoice))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('invoice.show_gst_details', false));
    $this->get(route('branch.broker.invoices.print', $inherited))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.show_gst_details', true)
            ->where('company.gstin', '27COMPANY0077Z7'));
});

test('partload unregistered invoice print hides gst details', function (): void {
    $ctx = partloadWorkspace();
    configureIssuerGst($ctx, GstRegistrationType::Unregistered);
    tripGrant('customer.admin', PermissionCodes::INVOICE_VIEW);
    tripGrant('customer.admin', PermissionCodes::INVOICE_CREATE);
    tripGrant('customer.admin', PermissionCodes::INVOICE_PRINT);
    tripGrant('customer.admin', PermissionCodes::PLATFORM_VIEW_FREIGHT);
    tripGrant('customer.admin', PermissionCodes::BROKER_INVOICE_VIEW);
    tripGrant('customer.admin', PermissionCodes::BROKER_INVOICE_PRINT);

    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $lr->forceFill([
        'status' => LrStatus::Delivered,
        'delivered_at' => now(),
    ])->save();

    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($ctx['company']);
    $invoice = $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
    ]);

    expect(data_get($invoice->gst_rate_snapshot, 'gst_registration_type'))->toBe('unregistered');

    actAsInvoicePrinter($ctx);
    $this->get(route('branch.broker.invoices.print', $invoice))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.show_gst_details', false)
            ->where('company.gstin', null));

    $pdf = $this->get(route('branch.documents.pdf', [
        'subjectType' => 'broker_invoice',
        'subjectId' => $invoice->id,
        'preview_template' => 'partload',
    ]));
    $pdf->assertOk();
    expect(str_starts_with($pdf->getContent(), '%PDF'))->toBeTrue();
    writeInvoicePdfPreview('partload-unregistered-invoice.pdf', $pdf->getContent());
});

test('ownfleet unregistered invoice print hides gst details', function (): void {
    $ctx = tripWorkspace();
    configureIssuerGst($ctx, GstRegistrationType::Unregistered);
    tripGrantMany('customer.admin', [
        PermissionCodes::INVOICE_VIEW,
        PermissionCodes::INVOICE_CREATE,
        PermissionCodes::INVOICE_PRINT,
        PermissionCodes::BROKER_INVOICE_VIEW,
        PermissionCodes::BROKER_INVOICE_PRINT,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);

    $customer = tripCreateBillingCustomer($ctx, 'AAAHP1234A');
    $trip = tripCreatePendingTrip($ctx);
    $lr = $trip->lorryReceipt()->firstOrFail();
    tripAssignBillingCustomer($lr, $customer, $ctx);
    tripCompleteTrip($ctx, $trip->fresh());
    $status = app(LorryReceiptOperationalStatusService::class);
    $status->changeStatus($lr->fresh(), $ctx['member'], [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
    ]);
    $delivered = $status->changeStatus($lr->fresh(), $ctx['member'], [
        'status' => LrStatus::Delivered->value,
        'ending_odometer' => '1150',
    ])->fresh();

    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($ctx['company']);
    $invoice = $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$delivered->id],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
    ]);

    expect(data_get($invoice->gst_rate_snapshot, 'gst_registration_type'))->toBe('unregistered');

    actAsInvoicePrinter($ctx);
    $this->get(route('branch.broker.invoices.print', $invoice))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('invoice.show_gst_details', false));

    $pdf = $this->get(route('branch.documents.pdf', ['broker_invoice', $invoice->id]));
    $pdf->assertOk();
    writeInvoicePdfPreview('ownfleet-unregistered-invoice.pdf', $pdf->getContent());
});
