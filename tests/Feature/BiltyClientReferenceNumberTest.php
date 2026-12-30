<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\DocumentPrintDataProvider;
use App\Domains\Print\Pdf\UnifiedPdfRenderer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\CustomerWebSession;
use App\Models\LorryReceipt;
use App\Support\Audit\AuditEntry;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Tests\Support\PdfTextExtractor;

require_once __DIR__.'/../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../Support/PartloadHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    brokerGrantLorryHirePermissions();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

/**
 * @return array<string, mixed>
 */
function biltyClientReferenceUpdatePayload(LorryReceipt $lr, array $overrides = []): array
{
    $lr->loadMissing(['goodsRows', 'ewayBills', 'additionalCharges']);

    return array_merge([
        'workflow_context' => $lr->workflow_context->value,
        'vehicle_id' => $lr->vehicle_id,
        'lr_date' => $lr->lr_date?->toDateString(),
        'from_text' => $lr->from_text,
        'to_text' => $lr->to_text,
        'from_station_id' => $lr->from_station_id,
        'to_station_id' => $lr->to_station_id,
        'consignor_party_id' => $lr->consignor_party_id,
        'consignee_party_id' => $lr->consignee_party_id,
        'billing_customer_party_id' => $lr->billing_customer_party_id,
        'intended_payee_type' => $lr->intended_payee_type,
        'intended_payee_party_id' => $lr->intended_payee_party_id,
        'goods_value' => $lr->goods_value,
        'external_gr_number' => $lr->external_gr_number,
        'client_invoice_number' => $lr->client_invoice_number,
        'client_reference_number' => $lr->client_reference_number,
        'lc_number' => $lr->lc_number,
        'lc_date' => $lr->lc_date?->toDateString(),
        'seal_number' => $lr->seal_number,
        'freight_payment_term' => $lr->freight_payment_term?->value,
        'goods' => $lr->goodsRows->map(fn ($row): array => [
            'goods_type_id' => $row->goods_type_id,
            'package_type_id' => $row->package_type_id,
            'goods_description' => $row->goods_description,
            'package_count' => $row->package_count,
            'actual_weight' => $row->actual_weight,
            'charged_weight' => $row->charged_weight,
            'freight_rate_type' => $row->freight_rate_type->value,
            'rate_semantics' => $row->rate_semantics->value,
            'freight_rate' => $row->freight_rate,
            'goods_value' => $row->goods_value,
        ])->all(),
        'eway_bills' => $lr->ewayBills->map(fn ($ewb): array => [
            'ewb_number' => $ewb->ewb_number,
            'ewb_date' => $ewb->ewb_date?->toDateString(),
            'valid_until' => $ewb->valid_until?->toDateString(),
        ])->all(),
        'additional_charges' => $lr->additionalCharges->map(fn ($charge): array => [
            'description' => $charge->description,
            'amount' => $charge->amount,
        ])->all(),
    ], $overrides);
}

test('broker bilty stores optional client reference number on create edit and view', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $service = app(LorryReceiptService::class);

    $withoutReference = brokerCreateBrokerLr($ctx);
    expect($withoutReference->client_reference_number)->toBeNull();

    $created = $service->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => $withoutReference->workflow_context->value,
        'vehicle_id' => $withoutReference->vehicle_id,
        'number_mode' => 'auto',
        'lr_date' => $withoutReference->lr_date?->toDateString(),
        'from_text' => 'Mumbai',
        'to_text' => 'Pune',
        'consignor_party_id' => $withoutReference->consignor_party_id,
        'consignee_party_id' => $withoutReference->consignee_party_id,
        'billing_customer_party_id' => $withoutReference->billing_customer_party_id,
        'intended_payee_type' => $withoutReference->intended_payee_type,
        'intended_payee_party_id' => $withoutReference->intended_payee_party_id,
        'client_invoice_number' => 'MAT-100',
        'client_reference_number' => 'PO-2026/458',
        'goods' => $withoutReference->goodsRows->map(fn ($row): array => [
            'goods_type_id' => $row->goods_type_id,
            'package_type_id' => $row->package_type_id,
            'goods_description' => $row->goods_description,
            'package_count' => $row->package_count,
            'actual_weight' => $row->actual_weight,
            'charged_weight' => $row->charged_weight,
            'freight_rate_type' => $row->freight_rate_type->value,
            'rate_semantics' => $row->rate_semantics->value,
            'freight_rate' => $row->freight_rate,
        ])->all(),
    ]);

    expect($created->client_reference_number)->toBe('PO-2026/458')
        ->and($created->client_invoice_number)->toBe('MAT-100');

    $updated = $service->update(
        $created,
        $ctx['member'],
        biltyClientReferenceUpdatePayload($created, [
            'client_reference_number' => 'REF-99/A',
        ]),
    );

    expect($updated->client_reference_number)->toBe('REF-99/A')
        ->and($updated->client_invoice_number)->toBe('MAT-100');

    $audit = AuditEntry::query()
        ->where('subject_type', LorryReceipt::class)
        ->where('subject_id', $created->id)
        ->where('action', 'updated')
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull()
        ->and(data_get($audit->after, 'client_reference_number'))->toBe('REF-99/A');

    invoiceTermsStyleAuthBranch($ctx);
    $this->get(route('branch.lorry-receipts.show', [$updated]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/lorry-receipts/show')
            ->where('lorryReceipt.client_reference_number', 'REF-99/A')
            ->where('lorryReceipt.client_invoice_number', 'MAT-100'));
});

test('ownfleet and partload bilties keep optional client reference numbers', function (): void {
    $ownFleet = tripWorkspace();
    tripActivate($ownFleet['company'], $ownFleet['branch']);
    $ownFleetLr = tripCreateOwnFleetLr($ownFleet);
    $updatedOwnFleet = app(LorryReceiptService::class)->update(
        $ownFleetLr,
        $ownFleet['member'],
        biltyClientReferenceUpdatePayload($ownFleetLr, [
            'client_reference_number' => 'OF-REF/12',
        ]),
    );
    expect($updatedOwnFleet->client_reference_number)->toBe('OF-REF/12');

    invoiceTermsStyleAuthBranch($ownFleet);
    $this->get(route('branch.lorry-receipts.show', [$updatedOwnFleet]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('lorryReceipt.client_reference_number', 'OF-REF/12'));

    $partload = partloadWorkspace();
    $partloadLr = partloadCreateBilty($partload, PartloadFreightPaymentTerm::ToBeBilled);
    $updatedPartload = app(LorryReceiptService::class)->update(
        $partloadLr,
        $partload['member'],
        biltyClientReferenceUpdatePayload($partloadLr, [
            'client_reference_number' => 'PL-REF/77',
        ]),
    );
    expect($updatedPartload->client_reference_number)->toBe('PL-REF/77');

    invoiceTermsStyleAuthBranch($partload);
    $this->get(route('branch.partload.bilties.show', [$updatedPartload]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('partload/bilties/show')
            ->where('bilty.client_reference_number', 'PL-REF/77'));
});

test('client reference number rejects unsupported characters', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $lr = brokerCreateBrokerLr($ctx);

    expect(fn () => app(LorryReceiptService::class)->update(
        $lr,
        $ctx['member'],
        biltyClientReferenceUpdatePayload($lr, [
            'client_reference_number' => 'PO 2026',
        ]),
    ))->toThrow(ValidationException::class);
});

test('issued invoices keep per-bilty reference numbers after the source bilty changes', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    brokerGrantInvoicePermissions();

    $firstHire = brokerCreateLorryHire($ctx);
    $secondHire = brokerCreateLorryHire($ctx);
    $customer = app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Reference Billing Customer',
            'contact_number' => '9800055099',
            'state' => 'MH',
            'city' => 'Mumbai',
            'is_gst_applicable' => false,
        ],
        roles: [['role' => PartyRoleType::Customer->value]],
        remark: 'Reference billing customer',
    );

    $firstLr = $firstHire->lorryReceipt;
    $secondLr = $secondHire->lorryReceipt;
    brokerSetBillingCustomer($firstLr, $ctx, $customer);
    brokerSetBillingCustomer($secondLr, $ctx, $customer);
    $firstLr->forceFill(['client_reference_number' => 'PO-2026/458'])->save();
    $secondLr->forceFill(['client_reference_number' => null])->save();

    $deliveredFirst = brokerDeliverLr($firstLr->fresh(), $ctx, 'MEMO-REF-1');
    $deliveredSecond = brokerDeliverLr($secondLr->fresh(), $ctx, 'MEMO-REF-2');

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$deliveredFirst->id, $deliveredSecond->id],
        'invoice_date' => tripCompanyToday($ctx),
    ]);

    $lines = $invoice->lines()->get()->keyBy('lorry_receipt_id');
    expect($lines)->toHaveCount(2)
        ->and($lines[$deliveredFirst->id]->client_reference_number)->toBe('PO-2026/458')
        ->and($lines[$deliveredSecond->id]->client_reference_number)->toBeNull();

    $firstLr->forceFill(['client_reference_number' => 'CHANGED-AFTER-ISSUE'])->save();

    invoiceTermsStyleAuthBranch($ctx);
    $print = $this->get(route('branch.broker.invoices.print', $invoice));
    $print->assertOk()
        ->assertInertia(function ($page) use ($deliveredFirst, $deliveredSecond): void {
            $page->has('invoice.lines', 2);
            $lines = collect($page->toArray()['props']['invoice']['lines'])->keyBy('lorry_receipt_id');
            expect($lines[$deliveredFirst->id]['client_reference_number'] ?? null)->toBe('PO-2026/458')
                ->and($lines[$deliveredSecond->id]['client_reference_number'])->toBeNull();
        });

    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'broker_invoice',
        subjectId: $invoice->id,
        actor: $ctx['member'],
        previewTemplateKey: 'standard',
    );
    $standardLabels = collect(data_get($document, 'pages.0.standard_party_bill.detail_rows', []))
        ->map(fn ($row): string => (string) ($row[1] ?? ''));
    expect($standardLabels->contains(fn (string $label): bool => str_contains($label, 'Reference Number: PO-2026/458')))->toBeTrue()
        ->and($standardLabels->filter(fn (string $label): bool => str_contains($label, 'Reference Number:'))->count())->toBe(1);

    $attachments = app(DocumentPrintAttachmentService::class);
    $html = (new ReflectionMethod($attachments, 'renderTemplateHtml'))->invoke(
        $attachments,
        $document,
        $ctx['company']->id,
        (string) ($ctx['company']->city ?? ''),
        (string) ($ctx['company']->mobile ?? ''),
        null,
        'broker_invoice',
        $invoice->id,
        $ctx['branch'],
    );
    expect($html)->toContain('Reference Number: PO-2026/458')
        ->and($html)->not->toContain('CHANGED-AFTER-ISSUE');

    $pdfText = PdfTextExtractor::extract((new UnifiedPdfRenderer)->render($document));
    expect($pdfText)->toContain('Reference Number:')
        ->and($pdfText)->toContain('PO-2026/458')
        ->and($pdfText)->not->toContain('CHANGED-AFTER-ISSUE');
});

test('ownfleet invoices snapshot the bilty client reference number', function (): void {
    $ownFleet = tripWorkspace();
    tripEnsureCompanyGstSnapshot($ownFleet['company']);
    $customer = tripCreateBillingCustomer($ownFleet, 'AAAHP1234A');
    $trip = tripCreatePendingTrip($ownFleet);
    $lr = $trip->lorryReceipt()->firstOrFail();
    $lr->forceFill(['client_reference_number' => 'OF-INV/1'])->save();
    tripAssignBillingCustomer($lr, $customer, $ownFleet);
    tripCompleteTrip($ownFleet, $trip->fresh());
    $status = app(LorryReceiptOperationalStatusService::class);
    $status->changeStatus($lr->fresh(), $ownFleet['member'], [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
    ]);
    $delivered = $status->changeStatus($lr->fresh(), $ownFleet['member'], [
        'status' => LrStatus::Delivered->value,
        'ending_odometer' => '1150',
    ])->fresh();

    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($ownFleet['company']);
    $invoice = $ftl->create($ownFleet['member'], $ownFleet['company'], $ownFleet['branch'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$delivered->id],
        'invoice_date' => tripCompanyToday($ownFleet),
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
    ]);

    expect($invoice->lines()->first()?->client_reference_number)->toBe('OF-INV/1');
});

test('partload invoices snapshot the bilty client reference number', function (): void {
    $partload = partloadWorkspace();
    tripEnsureCompanyGstSnapshot($partload['company']);
    tripGrant('customer.admin', PermissionCodes::INVOICE_VIEW);
    tripGrant('customer.admin', PermissionCodes::INVOICE_CREATE);
    $partloadLr = partloadCreateBilty($partload, PartloadFreightPaymentTerm::ToBeBilled);
    $partloadLr->forceFill([
        'status' => LrStatus::Delivered,
        'delivered_at' => now(),
        'client_reference_number' => 'PL-INV/9',
    ])->save();

    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($partload['company']);
    $invoice = $ftl->create($partload['member'], $partload['company'], $partload['branch'], [
        'billing_customer_party_id' => $partload['customer']->id,
        'lorry_receipt_ids' => [$partloadLr->id],
        'invoice_date' => tripCompanyToday($partload),
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
    ]);

    expect($invoice->lines()->first()?->client_reference_number)->toBe('PL-INV/9');
});

/**
 * @param  array<string, mixed>  $ctx
 */
function invoiceTermsStyleAuthBranch(array $ctx): void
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
}
