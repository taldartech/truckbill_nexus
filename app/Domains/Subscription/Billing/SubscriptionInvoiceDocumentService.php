<?php

namespace App\Domains\Subscription\Billing;

use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Mail\SubscriptionInvoiceMail;
use App\Models\Company;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use App\Support\Files\PrivateFileService;
use App\Support\Files\StoredFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/**
 * Renders immutable Subscription Tax Invoices and Credit Notes from stored approval snapshots.
 * Never exposes unapproved documents or reads mutable Billing Profile records.
 */
final class SubscriptionInvoiceDocumentService
{
    public function __construct(
        private readonly SubscriptionInvoiceService $invoices = new SubscriptionInvoiceService,
        private readonly PlatformBillingProfileService $billingProfiles = new PlatformBillingProfileService,
        private readonly PrivateFileService $files = new PrivateFileService,
        private readonly SubscriptionInvoiceLayout $layout = new SubscriptionInvoiceLayout,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function presentation(SubscriptionInvoice $invoice): array
    {
        $company = $invoice->company_id !== null
            ? Company::query()->whereKey($invoice->company_id)->first()
            : null;

        $supplier = is_array($invoice->supplier_snapshot) ? $invoice->supplier_snapshot : null;
        $customer = is_array($invoice->customer_snapshot)
            ? $invoice->customer_snapshot
            : ($company !== null ? $this->billingProfiles->customerSnapshot($company) : []);

        $lineItems = is_array($invoice->line_items) ? $invoice->line_items : [];
        if ($lineItems === []) {
            $lineItems = [[
                'description' => 'TruckBill Subscription Charges',
                'quantity' => 1,
                'amount' => (string) ($invoice->taxable_amount ?: $invoice->amount),
                'currency' => $invoice->currency,
            ]];
        }

        $isApproved = $invoice->isApprovedForCustomer();
        $number = $isApproved
            ? (string) ($invoice->invoice_number ?? $invoice->approved_number ?? $invoice->id)
            : null;
        $hasSupplierProfile = $supplier !== null && filled($supplier['legal_name'] ?? null);

        $logoDataUri = $this->resolveLogoDataUri($supplier);
        $pricing = is_array($invoice->pricing_snapshot) ? $invoice->pricing_snapshot : [];
        $approverName = (string) ($pricing['approval_actor_name'] ?? (
            $invoice->approved_by !== null
                ? User::query()->whereKey($invoice->approved_by)->value('name')
                : ''
        ));

        $payload = [
            'configured' => $hasSupplierProfile,
            'is_approved' => $isApproved,
            'document_title' => $invoice->document_type === 'credit_note'
                ? 'Tax Credit Note'
                : ($hasSupplierProfile && filled($supplier['gstin'] ?? null) ? 'Tax Invoice' : 'Subscription Invoice'),
            'banner' => ! $isApproved
                ? 'Invoice Pending Approval — review details, select a Billing Profile, and assign an Invoice Number to issue.'
                : (! $hasSupplierProfile ? 'Supplier billing snapshot unavailable.' : null),
            'supplier' => $supplier,
            'supplier_logo_data_uri' => $logoDataUri,
            'customer' => $customer,
            'company' => [
                'id' => $company?->id,
                'name' => $customer['legal_name'] ?? $company?->name,
            ],
            'invoice' => [
                'id' => $invoice->id,
                'document_type' => $invoice->document_type,
                'invoice_number' => $number,
                'original_invoice_id' => $invoice->original_invoice_id,
                'billing_profile_id' => $invoice->billing_profile_id,
                'status' => $invoice->status,
                'proposed_number' => $invoice->proposed_number,
                'approved_number' => $invoice->approved_number,
                'financial_year' => $invoice->financial_year,
                'invoice_date' => $invoice->invoice_date?->toDateString()
                    ?? ($pricing['invoice_date'] ?? null)
                    ?? ($isApproved ? ($invoice->issued_at ?? $invoice->approved_at)?->setTimezone('Asia/Kolkata')->toDateString() : null),
                'purchase_type' => $invoice->purchase_type,
                'sac_code' => $invoice->sac_code ?? config('subscription.billing.default_sac_code', '998315'),
                'service_period_start' => $invoice->service_period_start?->toDateString(),
                'service_period_end' => $invoice->service_period_end?->toDateString(),
                'place_of_supply_state' => $invoice->place_of_supply_state,
                'place_of_supply_code' => $invoice->place_of_supply_code,
                'is_inter_state' => (bool) $invoice->is_inter_state,
                'credit_note_reason' => $invoice->credit_note_reason,
                'issued_at' => $isApproved
                    ? ($invoice->invoice_date?->toDateString() ?? ($invoice->issued_at ?? $invoice->approved_at)?->setTimezone('Asia/Kolkata')->toDateString())
                    : null,
                'approved_at' => $invoice->approved_at?->toIso8601String(),
                'approved_by_name' => $approverName !== '' ? $approverName : null,
                'payment_date' => $this->invoices->paymentTimestamp($invoice)->toDateString(),
                'statutory_deadline' => $this->invoices->statutoryDeadlineFromPayment($this->invoices->paymentTimestamp($invoice))->toDateString(),
                'email_status' => $invoice->email_status,
                'emailed_at' => $invoice->emailed_at?->toIso8601String(),
                'created_at' => $invoice->created_at?->toIso8601String(),
            ],
            'line_items' => array_values($lineItems),
            'pricing_snapshot' => $invoice->pricing_snapshot,
            'payment_reference' => $invoice->payment_reference ?? $invoice->payment_intent_id,
            'totals' => [
                'subtotal_amount' => (string) ($invoice->subtotal_amount ?: $invoice->amount),
                'discount_amount' => (string) ($invoice->discount_amount ?? '0.00'),
                'taxable_amount' => (string) ($invoice->taxable_amount ?: $invoice->amount),
                'gst_rate_percent' => (string) ($invoice->gst_rate_percent ?? '0.00'),
                'cgst_amount' => (string) ($invoice->cgst_amount ?? '0.00'),
                'sgst_amount' => (string) ($invoice->sgst_amount ?? '0.00'),
                'igst_amount' => (string) ($invoice->igst_amount ?? '0.00'),
                'total_tax_amount' => (string) ($invoice->total_tax_amount ?? '0.00'),
                'amount' => (string) $invoice->amount,
                'currency' => $invoice->currency,
            ],
        ];

        $payload['layout'] = $this->layout->fromPresentation($invoice, $payload);

        return $payload;
    }

    public function renderHtml(SubscriptionInvoice $invoice, bool $autoPrint = false): string
    {
        if (! $invoice->isApprovedForCustomer()) {
            throw new SubscriptionDomainException('Unapproved invoices cannot be rendered or downloaded.');
        }

        $data = $this->presentation($invoice);

        return view('print.subscription-invoice', [
            'layout' => $data['layout'],
            'logoDataUri' => $data['supplier_logo_data_uri'],
            'autoPrint' => $autoPrint,
        ])->render();
    }

    public function dispatchEmail(SubscriptionInvoice $invoice, ?User $recipient = null): SubscriptionInvoice
    {
        if (! $invoice->isApprovedForCustomer()) {
            throw new SubscriptionDomainException('Invoice must be approved before email dispatch.');
        }

        $company = $invoice->company_id !== null
            ? Company::query()->whereKey($invoice->company_id)->first()
            : null;
        if ($company !== null) {
            app(OperationalNotificationBridge::class)->subscriptionInvoiceIssued($company, $invoice);
        }
        $customer = is_array($invoice->customer_snapshot) ? $invoice->customer_snapshot : [];
        $owner = $recipient ?? ($company !== null ? User::query()->whereKey($company->owner_user_id)->first() : null);
        $recipientEmail = $owner?->email ?: (is_string($customer['email'] ?? null) ? $customer['email'] : null);
        if (! filled($recipientEmail)) {
            return $this->invoices->recordEmailAttempt($invoice, false, 'Customer email unavailable');
        }

        try {
            $html = $this->renderHtml($invoice);
            $presentation = $this->presentation($invoice);
            $productionIssuance = (bool) ($presentation['is_approved'] ?? false)
                && (bool) ($presentation['configured'] ?? false);
            $pdf = $company !== null
                ? app(DocumentPrintAttachmentService::class)->buildPdfForDelivery($company->id, [
                    'attachment_subject_type' => 'subscription_invoice',
                    'attachment_subject_id' => $invoice->id,
                    'subject' => (string) ($invoice->invoice_number ?? $invoice->approved_number ?? $invoice->id),
                ])
                : ['filename' => null, 'bytes' => ''];

            $fallbackCompanyName = $company instanceof Company ? $company->name : 'Customer';

            Mail::to($recipientEmail)->send(new SubscriptionInvoiceMail(
                companyName: (string) ($customer['legal_name'] ?? $fallbackCompanyName),
                invoiceNumber: (string) ($invoice->invoice_number ?? $invoice->approved_number ?? $invoice->id),
                htmlBody: $html,
                invoiceId: $invoice->id,
                productionIssuance: $productionIssuance,
                attachmentFilename: $pdf['filename'] ?? null,
                attachmentPdfBase64: isset($pdf['bytes']) && $pdf['bytes'] !== '' ? base64_encode($pdf['bytes']) : null,
            ));

            return $this->invoices->recordEmailAttempt($invoice, true);
        } catch (\Throwable $e) {
            return $this->invoices->recordEmailAttempt($invoice, false, $e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>|null  $supplier
     */
    private function resolveLogoDataUri(?array $supplier): ?string
    {
        if ($supplier === null) {
            return null;
        }

        $snapDisk = $supplier['logo_snapshot_disk'] ?? null;
        $snapPath = $supplier['logo_snapshot_path'] ?? null;
        if (is_string($snapDisk) && is_string($snapPath) && $snapPath !== '' && Storage::disk($snapDisk)->exists($snapPath)) {
            $raw = Storage::disk($snapDisk)->get($snapPath);
            if ($raw !== null) {
                $mime = (string) ($supplier['logo_snapshot_mime'] ?? 'image/png');

                return 'data:'.$mime.';base64,'.base64_encode($raw);
            }
        }

        if (filled($supplier['logo_stored_file_id'] ?? null)) {
            $file = StoredFile::query()->whereKey((string) $supplier['logo_stored_file_id'])->first();
            if ($file !== null) {
                $bytes = $this->files->readPlatformFileBytes($file);
                if ($bytes !== null) {
                    return 'data:'.$bytes['mime'].';base64,'.base64_encode($bytes['contents']);
                }
            }
        }

        if (filled($supplier['logo_path'] ?? null)) {
            $logoPath = (string) $supplier['logo_path'];
            if (Storage::disk('local')->exists($logoPath)) {
                $mime = Storage::disk('local')->mimeType($logoPath) ?: 'image/png';
                $raw = Storage::disk('local')->get($logoPath);
                if ($raw !== null) {
                    return 'data:'.$mime.';base64,'.base64_encode($raw);
                }
            }
        }

        return null;
    }
}
