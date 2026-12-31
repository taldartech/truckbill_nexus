<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Communications\CommunicationCreditService;
use App\Domains\Communications\CommunicationDispatchService;
use App\Domains\Communications\CommunicationProviderRegistry;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Communications\Mail\OperationalCommunicationMail;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Delivery\PartloadDeliveryReceiptService;
use App\Domains\Partload\Enums\PartloadDeliveryPaymentMode;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\MainChallan\PartloadMainChallanService;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\DocumentPrintDataProvider;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\PrintTemplateConfigurationService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Jobs\ProcessCommunicationDeliveryJob;
use App\Models\AccountingVoucher;
use App\Models\BankCashAccount;
use App\Models\CommunicationConsent;
use App\Models\CustomerWebSession;
use App\Models\User;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\CommunicationFoundationSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/PartloadHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

/**
 * @param  array<string, mixed>  $ctx
 */
function printAuthBranch(array $ctx, ?User $user = null): void
{
    $actor = $user ?? $ctx['member'];
    test()->withoutMiddleware([
        PreventRequestForgery::class,
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
    ]);
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $actor->id)->delete();
    test()->actingAs($actor);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

test('broker operational documents resolve templates, branch overrides, and render finalized tax invoices without sample banners', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);

    brokerGrantLorryHirePermissions();
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantVoucherPermissions();
    brokerGrantInvoicePermissions();
    tripGrant('customer.admin', PermissionCodes::PLATFORM_VIEW_FREIGHT);
    tripGrant('customer.admin', PermissionCodes::INVOICE_PRINT);

    $hire = brokerCreateLorryHire($ctx);
    $customer = brokerSetBillingCustomer($hire->lorryReceipt, $ctx);
    $deliveredLr = brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-PRINT-101');

    $cashAccount = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'name' => 'Print Test Cash',
        'account_kind' => 'cash',
        'is_active' => true,
    ]);

    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '1200.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'bank_cash_account_id' => $cashAccount->id,
        'voucher_date' => tripCompanyToday($ctx),
    ]);

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$deliveredLr->id],
        'invoice_date' => tripCompanyToday($ctx),
    ]);

    $payment = app(BrokerInvoiceService::class)->recordPayment($invoice, $ctx['member'], [
        'amount_received' => $invoice->invoice_total,
        'payment_mode' => 'cash',
        'bank_cash_account_id' => $cashAccount->id,
        'payment_date' => tripCompanyToday($ctx),
    ]);

    $config = app(PrintTemplateConfigurationService::class);
    $config->save($ctx['owner'], $ctx['company'], null, PrintDocumentType::CustomerInvoice->value, 'legacy_modern');
    $config->save($ctx['owner'], $ctx['company'], $ctx['branch'], PrintDocumentType::Bilty->value, 'legacy_modern_a');
    $config->save($ctx['owner'], $ctx['company'], null, PrintDocumentType::MemoPod->value, 'pod');
    $config->save($ctx['owner'], $ctx['company'], null, PrintDocumentType::LorryHire->value, 'detailed');
    $config->save($ctx['owner'], $ctx['company'], null, PrintDocumentType::VoucherPayment->value, 'with_memo');
    $config->save($ctx['owner'], $ctx['company'], null, PrintDocumentType::PaymentReceipt->value, 'compact');

    printAuthBranch($ctx);
    $this->get(route('branch.lorry-receipts.print', $deliveredLr))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/lorry-receipts/print')
            ->where('printTemplate.template_key', 'legacy_modern_a')
            ->where('printTemplate.layout_variant', 'legacy_modern_a')
            ->where('printTemplate.resolution', 'branch_override'));

    // Reset branch override falls back to system/company default
    $config->reset($ctx['owner'], $ctx['company'], $ctx['branch'], PrintDocumentType::Bilty->value);
    $this->get(route('branch.lorry-receipts.print', $deliveredLr))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/lorry-receipts/print')
            ->where('printTemplate.template_key', 'broker_classic')
            ->where('printTemplate.resolution', 'system_default'));

    // Memo / POD renders broker/deliveries/memo-print cleanly (not lorry-hires/print)
    $this->get(route('branch.broker.lorry-hires.memo-print', $hire))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/deliveries/memo-print')
            ->where('printTemplate.template_key', 'pod')
            ->where('printTemplate.layout_variant', 'pod'));

    // Lorry Hire detailed + Voucher with memo
    $this->get(route('branch.broker.lorry-hires.print', $hire))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/lorry-hires/print')
            ->where('printTemplate.layout_variant', 'detailed')
            ->where('sampleBanner', null));

    $this->get(route('branch.broker.vouchers.print', $voucher))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/vouchers/print')
            ->where('printTemplate.layout_variant', 'memo')
            ->where('sampleBanner', null));

    // Finalized Customer Invoice never carries SAMPLE / non-production banner
    $this->get(route('branch.broker.invoices.print', $invoice))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/invoices/print')
            ->where('printTemplate.template_key', 'legacy_modern')
            ->where('printTemplate.layout_variant', 'legacy_modern')
            ->where('sampleBanner', null));

    // Customer Payment Receipt
    $this->get(route('branch.broker.invoices.payments.print', [$invoice, $payment]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/invoices/payment-receipt-print')
            ->where('printTemplate.template_key', 'compact')
            ->where('printTemplate.layout_variant', 'compact'));
});

test('ownfleet trip invoice, payment receipt, and driver settlement prints render accurately without sample wording', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::TRIP_VIEW,
        PermissionCodes::TRIP_CREATE,
        PermissionCodes::TRIP_COMPLETE,
        PermissionCodes::INVOICE_VIEW,
        PermissionCodes::INVOICE_CREATE,
        PermissionCodes::INVOICE_PRINT,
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
    $cash = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'name' => 'OwnFleet Print Cash',
        'account_kind' => 'cash',
        'is_active' => true,
    ]);
    $payment = app(BrokerInvoiceService::class)->recordPayment($invoice, $ctx['member'], [
        'amount_received' => $invoice->invoice_total,
        'payment_mode' => 'cash',
        'bank_cash_account_id' => $cash->id,
        'payment_date' => tripCompanyToday($ctx),
    ]);

    app(PrintTemplateConfigurationService::class)->save(
        $ctx['owner'],
        $ctx['company'],
        null,
        PrintDocumentType::CustomerInvoice->value,
        'legacy_modern',
    );
    app(PrintTemplateConfigurationService::class)->save(
        $ctx['owner'],
        $ctx['company'],
        null,
        PrintDocumentType::DriverSettlement->value,
        'detailed',
    );

    printAuthBranch($ctx);

    $this->get(route('branch.lorry-receipts.print', $lr))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('branch/lorry-receipts/print'));

    $this->get(route('branch.trips.driver-settlement.print', $trip))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/trips/driver-settlement-print')
            ->where('printTemplate.layout_variant', 'detailed'));

    $this->get(route('branch.broker.invoices.print', [$invoice]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/invoices/print')
            ->where('printTemplate.template_key', 'legacy_modern')
            ->where('printTemplate.layout_variant', 'legacy_modern')
            ->where('sampleBanner', null));

    $this->get(route('branch.broker.invoices.payments.print', [$invoice, $payment]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/invoices/payment-receipt-print')
            ->where('invoice.invoice_number', $invoice->invoice_number));
});

test('partload operational documents, invoice, payment receipt, and accounting voucher prints render finalized totals accurately', function (): void {
    $ctx = partloadWorkspace(['accounting']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    foreach ([
        PermissionCodes::INVOICE_VIEW,
        PermissionCodes::INVOICE_CREATE,
        PermissionCodes::INVOICE_PRINT,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
        PermissionCodes::BRANCH_ACCOUNTING_VIEW,
    ] as $code) {
        tripGrant('customer.admin', $code);
    }

    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $lr->forceFill(['status' => LrStatus::Delivered, 'delivered_at' => now()])->save();
    $loadingLr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $challanLr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);

    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$challanLr->id],
    ]);

    $mainChallan = app(PartloadMainChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$challan->id],
        'truck_freight' => 800,
        'dispatch' => true,
    ]);

    $inwardLine = partloadDeliveryInwardLine($ctx, $challanLr);

    $deliveryReceipt = app(PartloadDeliveryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $challanLr->id,
        'partload_inward_line_id' => $inwardLine->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $ctx['customer']->id,
    ]);

    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($ctx['company']);
    $invoice = $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lr->fresh()->id],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
    ]);

    $cash = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'name' => 'Partload Print Cash',
        'account_kind' => 'cash',
        'is_active' => true,
    ]);
    $payment = app(BrokerInvoiceService::class)->recordPayment($invoice, $ctx['member'], [
        'amount_received' => $invoice->invoice_total,
        'payment_mode' => 'cash',
        'bank_cash_account_id' => $cash->id,
        'payment_date' => tripCompanyToday($ctx),
    ]);

    $config = app(PrintTemplateConfigurationService::class);
    $config->save($ctx['owner'], $ctx['company'], null, PrintDocumentType::Challan->value, 'summary');
    $config->save($ctx['owner'], $ctx['company'], null, PrintDocumentType::MainChallan->value, 'manifest');
    $config->save($ctx['owner'], $ctx['company'], null, PrintDocumentType::DeliveryReceipt->value, 'signature');
    $config->save($ctx['owner'], $ctx['company'], null, PrintDocumentType::LoadingReport->value, 'truck');
    $config->save($ctx['owner'], $ctx['company'], null, PrintDocumentType::AccountingVoucher->value, 'compact');

    printAuthBranch($ctx);

    $this->get(route('branch.partload.bilties.print', $lr))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('partload/bilties/print'));

    $this->get(route('branch.partload.challans.print', $challan))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('partload/challans/print')
            ->where('printTemplate.layout_variant', 'summary'));

    $this->get(route('branch.partload.main-challans.print', $mainChallan))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('partload/main-challans/print')
            ->where('printTemplate.layout_variant', 'manifest'));

    $this->get(route('branch.partload.delivery-receipts.print', $deliveryReceipt))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('partload/delivery-receipts/print')
            ->where('printTemplate.layout_variant', 'signature'));

    $this->post(route('branch.partload.loading-reports.print'), [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'date' => tripCompanyToday($ctx),
        'details' => [
            ['lorry_receipt_id' => $loadingLr->id],
        ],
    ])
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('partload/loading-reports/print')
            ->where('printTemplate.layout_variant', 'truck'));

    $this->get(route('branch.broker.invoices.print', [$invoice]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/invoices/print')
            ->where('sampleBanner', null));

    $this->get(route('branch.broker.invoices.payments.print', [$invoice, $payment]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/invoices/payment-receipt-print')
            ->where('invoice.invoice_number', $invoice->invoice_number));

    $accountingVoucher = AccountingVoucher::query()->where('company_id', $ctx['company']->id)->latest('created_at')->first();
    expect($accountingVoucher)->not->toBeNull();
    $this->get(route('branch.accounting.vouchers.show', $accountingVoucher))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('accounting/vouchers/show')
            ->where('printTemplate.template_key', 'compact')
            ->where('printTemplate.layout_variant', 'print_compact'));
});

test('deterministic email and whatsapp PDF attachments use the resolved branch or company template without live sends', function (): void {
    $this->seed(CommunicationFoundationSeeder::class);
    Mail::fake();
    Queue::fake();

    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    brokerGrantLorryHirePermissions();
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantInvoicePermissions();

    $hire = brokerCreateLorryHire($ctx);
    $customer = brokerSetBillingCustomer($hire->lorryReceipt, $ctx);
    $lr = brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-COMM-1');
    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => tripCompanyToday($ctx),
    ]);

    $config = app(PrintTemplateConfigurationService::class);
    $config->save($ctx['owner'], $ctx['company'], null, PrintDocumentType::CustomerInvoice->value, 'legacy_modern');
    $config->save($ctx['owner'], $ctx['company'], $ctx['branch'], PrintDocumentType::CustomerInvoice->value, 'legacy_compact');

    $attachments = app(DocumentPrintAttachmentService::class);
    $meta = $attachments->resolveMetadata($ctx['company'], $ctx['branch'], 'broker_invoice', $invoice->id, $invoice->invoice_number);

    expect($meta)->not->toBeNull()
        ->and($meta['template_key'])->toBe('legacy_compact')
        ->and($meta['resolution'])->toBe('branch_override');

    $pdf = $attachments->buildPdfForDelivery($ctx['company']->id, [
        'attachment_branch_id' => $meta['branch_id'],
        'attachment_subject_type' => $meta['subject_type'],
        'attachment_subject_id' => $meta['subject_id'],
        'attachment_filename' => $meta['filename'],
        'subject' => $invoice->invoice_number,
    ]);

    expect($pdf)->not->toBeNull()
        ->and(str_starts_with($pdf['bytes'], '%PDF-1.4'))->toBeTrue()
        ->and($pdf['template_key'])->toBe('legacy_compact');

    foreach (['email', 'whatsapp'] as $ch) {
        CommunicationConsent::query()->create([
            'company_id' => $ctx['company']->id,
            'subject_type' => 'broker_invoice',
            'subject_id' => $invoice->id,
            'channel' => $ch,
            'status' => 'granted',
            'consented_at' => now(),
        ]);
    }

    $emailReq = app(CommunicationDispatchService::class)->queue(
        $ctx['company'],
        'broker.invoice_issued',
        CommunicationChannel::Email,
        [
            'to_email' => 'billing@example.test',
            'subject' => 'Invoice '.$invoice->invoice_number,
            'body' => 'Attached please find your freight invoice.',
            'attachment_branch_id' => $meta['branch_id'],
            'attachment_subject_type' => $meta['subject_type'],
            'attachment_subject_id' => $meta['subject_id'],
            'attachment_filename' => $meta['filename'],
        ],
        ['subject_type' => 'broker_invoice', 'subject_id' => $invoice->id],
        dedupeKey: 'em-'.substr($invoice->id, 0, 32),
        creditMicros: 0,
    );

    (new ProcessCommunicationDeliveryJob($emailReq->id))->handle(
        app(CommunicationProviderRegistry::class),
        app(CommunicationCreditService::class),
    );

    Mail::assertSent(OperationalCommunicationMail::class, function (OperationalCommunicationMail $mail) use ($meta): bool {
        $attachmentsList = $mail->attachments();

        return count($attachmentsList) === 1
            && $mail->hasTo('billing@example.test')
            && str_contains((string) $meta['filename'], '.pdf');
    });

    expect($emailReq->fresh()->status)->toBe(CommunicationDeliveryStatus::Sent->value)
        ->and($emailReq->attempts()->latest('attempt_number')->firstOrFail()->provider_response)->toBe('accepted|attachment:'.$meta['filename']);

    configureWhatsApp(withCredentials: false);
    enableWhatsAppForCompany($ctx['company']);
    mapWhatsAppTemplate(WhatsAppMessagePurpose::TransportInvoice);

    $waReq = app(CommunicationDispatchService::class)->queue(
        $ctx['company'],
        'broker.invoice.issued',
        CommunicationChannel::WhatsApp,
        [
            'to_whatsapp' => '+919876543210',
            'subject' => 'Invoice '.$invoice->invoice_number,
            'body' => 'WhatsApp document attached.',
            'attachment_branch_id' => $meta['branch_id'],
            'attachment_subject_type' => $meta['subject_type'],
            'attachment_subject_id' => $meta['subject_id'],
            'attachment_filename' => $meta['filename'],
        ],
        ['subject_type' => 'broker_invoice', 'subject_id' => $invoice->id],
        dedupeKey: 'wa-'.substr($invoice->id, 0, 32),
        creditMicros: 0,
        actor: $ctx['owner'],
        branch: $ctx['branch'],
    );

    (new ProcessCommunicationDeliveryJob($waReq->id))->handle(
        app(CommunicationProviderRegistry::class),
        app(CommunicationCreditService::class),
    );

    expect($waReq->fresh()->status)->toBe(CommunicationDeliveryStatus::Accepted->value)
        ->and($waReq->attempts()->latest('attempt_number')->firstOrFail()->provider_response)->toBe('template_accepted|attachment:'.$meta['filename']);

    // Reset branch override reverts to company default (legacy_modern)
    $config->reset($ctx['owner'], $ctx['company'], $ctx['branch'], PrintDocumentType::CustomerInvoice->value);
    $revertedMeta = $attachments->resolveMetadata($ctx['company'], $ctx['branch'], 'broker_invoice', $invoice->id, $invoice->invoice_number);
    expect($revertedMeta['template_key'])->toBe('legacy_modern')
        ->and($revertedMeta['resolution'])->toBe('company_default');
});

test('ownfleet bilty print and pdf download expose consignor/consignee addresses on the selected ownfleet_bilty layout', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);

    TenantContextHolder::inject(new TenantContext(
        companyId: $ctx['company']->id,
        branchId: $ctx['branch']->id,
        ownerId: (string) $ctx['company']->owner_user_id,
    ));

    $parties = app(PartyService::class);
    $consignor = $parties->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'OwnFleet Consignor Works',
            'address' => 'Plot 12, MIDC Chakan',
            'contact_number' => '9811100001',
            'state' => 'MH',
            'city' => 'Pune',
            'gstin' => '27AAACN1234A1Z5',
            'is_gst_applicable' => true,
        ],
        roles: [['role' => PartyRoleType::Customer->value, 'attributes' => []]],
        remark: 'OwnFleet print consignor',
    );
    $consignee = $parties->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'OwnFleet Consignee Depot',
            'address' => 'Warehouse 4, Bhiwandi, Thane',
            'contact_number' => '9811100002',
            'state' => 'MH',
            'city' => 'Thane',
            'gstin' => '27AAACE5678B1Z9',
            'is_gst_applicable' => true,
        ],
        roles: [['role' => PartyRoleType::Customer->value, 'attributes' => []]],
        remark: 'OwnFleet print consignee',
    );
    $customer = tripCreateBillingCustomer($ctx);
    $customer->forceFill(['gstin' => '27AABCB9999C1Z1'])->save();

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::OwnFleet->value,
        'vehicle_id' => $ctx['vehicle']->id,
        'number_mode' => 'auto',
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $customer->id,
        'consignor_party_id' => $consignor->id,
        'consignee_party_id' => $consignee->id,
        'client_invoice_number' => 'INV-OF-PRINT-001',
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Industrial Machinery Parts',
            'package_count' => 20,
            'actual_weight' => 10000,
            'charged_weight' => 10000,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 18500,
            'goods_value' => 250000,
        ]],
    ]);

    app(PrintTemplateConfigurationService::class)->save(
        $ctx['owner'],
        $ctx['company'],
        null,
        PrintDocumentType::OwnfleetBilty->value,
        'ownfleet_bilty',
    );

    printAuthBranch($ctx);

    $this->get(route('branch.lorry-receipts.print', [$lr]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/lorry-receipts/print')
            ->where('printTemplate.template_key', 'ownfleet_bilty')
            ->where('printTemplate.layout_variant', 'ownfleet_bilty')
            ->where('lorryReceipt.consignor_name', 'OwnFleet Consignor Works')
            ->where('lorryReceipt.consignor_address', 'Plot 12, MIDC Chakan')
            ->where('lorryReceipt.consignor_city', 'Pune')
            ->where('lorryReceipt.consignor_state', 'Maharashtra')
            ->where('lorryReceipt.consignee_name', 'OwnFleet Consignee Depot')
            ->where('lorryReceipt.consignee_address', 'Warehouse 4, Bhiwandi, Thane')
            ->where('lorryReceipt.consignee_city', 'Thane')
            ->where('lorryReceipt.consignee_state', 'Maharashtra')
            ->where('lorryReceipt.client_invoice_number', 'INV-OF-PRINT-001')
            ->where('lorryReceipt.billing_customer_gstin', '27AABCB9999C1Z1')
            ->where('lorryReceipt.consignor_gstin', '27AAACN1234A1Z5'));

    $this->get(route('branch.documents.pdf', ['lorry_receipt', $lr->id]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Print-Template-Key', 'ownfleet_bilty');

    $service = app(DocumentPrintAttachmentService::class);
    $rendered = $service->renderForDownload(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
    );
    expect($rendered['template_key'])->toBe('ownfleet_bilty')
        ->and(str_starts_with($rendered['bytes'], '%PDF'))->toBeTrue();

    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
    );
    $reflect = new ReflectionClass($service);
    $method = $reflect->getMethod('renderTemplateHtml');
    $method->setAccessible(true);
    $templateHtml = $method->invoke(
        $service,
        $document,
        $ctx['company']->id,
        (string) ($ctx['company']->city ?? ''),
        (string) ($ctx['company']->mobile ?? ''),
        true,
        'lorry_receipt',
        $lr->id,
        $ctx['branch'],
    );
    expect($templateHtml)->toBeString()
        ->and($templateHtml)->toContain('OwnFleet Consignor Works')
        ->and($templateHtml)->toContain('Plot 12, MIDC Chakan, Pune, Maharashtra')
        ->and($templateHtml)->toContain('OwnFleet Consignee Depot')
        ->and($templateHtml)->toContain('Warehouse 4, Bhiwandi, Thane, Maharashtra')
        ->and($templateHtml)->not->toContain('Plot 12, MIDC Chakan, Pune, Pune')
        ->and($templateHtml)->toContain('CONSIGNOR (FROM)')
        ->and($templateHtml)->toContain('CONSIGNEE (TO)')
        ->and($templateHtml)->toContain('of-outer')
        ->and($templateHtml)->toContain((string) $lr->lr_number)
        ->and($templateHtml)->toContain('Invoice Number')
        ->and($templateHtml)->toContain('INV-OF-PRINT-001')
        ->and($templateHtml)->toContain('27AABCB9999C1Z1')
        ->and($templateHtml)->toContain('GST Number')
        ->and($templateHtml)->not->toContain('Apex Manufacturing Pvt Ltd');

    $ownFleetDataMethod = $reflect->getMethod('buildOwnFleetBiltyData');
    $ownFleetDataMethod->setAccessible(true);
    $ownFleetData = $ownFleetDataMethod->invoke($service, $ctx['company']->id, $lr->id);
    expect($ownFleetData)->toBeArray()
        ->and($ownFleetData['client_invoice_number'])->toBe('INV-OF-PRINT-001')
        ->and($ownFleetData['gst_number'])->toBe('27AABCB9999C1Z1')
        ->and($ownFleetData['consignor_gstin'])->toBe('27AAACN1234A1Z5')
        ->and($ownFleetData['consignor_address'])->toBe('Plot 12, MIDC Chakan, Pune, Maharashtra')
        ->and($ownFleetData['consignee_address'])->toBe('Warehouse 4, Bhiwandi, Thane, Maharashtra');
});
