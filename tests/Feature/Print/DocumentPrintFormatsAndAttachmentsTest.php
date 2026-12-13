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
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Delivery\PartloadDeliveryReceiptService;
use App\Domains\Partload\Enums\PartloadDeliveryPaymentMode;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Inward\PartloadInwardService;
use App\Domains\Partload\MainChallan\PartloadMainChallanService;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\PrintTemplateConfigurationService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Jobs\ProcessCommunicationDeliveryJob;
use App\Models\AccountingVoucher;
use App\Models\BankCashAccount;
use App\Models\CommunicationConsent;
use App\Models\CustomerWebSession;
use App\Models\User;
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

    $inward = app(PartloadInwardService::class)->createFromChallan($ctx['company'], $ctx['branch'], $ctx['member'], [
        'partload_challan_id' => $challan->id,
    ]);
    $inwardLine = $inward->lines->firstOrFail();

    $deliveryReceipt = app(PartloadDeliveryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $inwardLine->lorry_receipt_id,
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

    $waReq = app(CommunicationDispatchService::class)->queue(
        $ctx['company'],
        'broker.invoice_issued',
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
