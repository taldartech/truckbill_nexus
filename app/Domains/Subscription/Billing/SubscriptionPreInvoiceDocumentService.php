<?php

declare(strict_types=1);

namespace App\Domains\Subscription\Billing;

use App\Domains\Print\Exceptions\DocumentPrintException;
use App\Domains\Print\Pdf\HeadlessChromePdfRenderer;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Mail\SubscriptionPreInvoiceMail;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPreInvoice;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditWriter;
use App\Support\Files\PrivateFileService;
use App\Support\Files\StoredFile;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/**
 * Renders proforma invoices from frozen pre-invoice snapshots using the approved tax-invoice layout.
 */
final class SubscriptionPreInvoiceDocumentService
{
    public const VALIDITY_NOTE = 'Subscription validity begins upon successful payment verification.';

    public function __construct(
        private readonly SubscriptionInvoiceLayout $layout = new SubscriptionInvoiceLayout,
        private readonly PrivateFileService $files = new PrivateFileService,
        private readonly HeadlessChromePdfRenderer $chrome = new HeadlessChromePdfRenderer,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function presentation(SubscriptionPreInvoice $preInvoice): array
    {
        $supplier = is_array($preInvoice->supplier_snapshot) ? $preInvoice->supplier_snapshot : [];
        $customer = is_array($preInvoice->customer_snapshot) ? $preInvoice->customer_snapshot : [];
        $pricing = is_array($preInvoice->pricing_snapshot) ? $preInvoice->pricing_snapshot : [];
        $lineItems = is_array($pricing['line_items'] ?? null) ? $pricing['line_items'] : [];
        if (filled($preInvoice->terms)) {
            $supplier['print_invoice_terms'] = true;
            $supplier['notes_terms'] = $preInvoice->terms;
        }

        $gst = is_array($pricing['gst'] ?? null) ? $pricing['gst'] : [];
        $invoice = new SubscriptionInvoice;
        $invoice->forceFill([
            'id' => $preInvoice->id,
            'document_type' => 'tax_invoice',
            'status' => SubscriptionInvoice::STATUS_PENDING_APPROVAL,
            'sac_code' => $gst['sac_code'] ?? config('subscription.billing.default_sac_code', '998315'),
            'purchase_type' => $pricing['purchase_type'] ?? $pricing['mode'] ?? 'initial',
        ]);

        $payload = [
            'configured' => filled($supplier['legal_name'] ?? null),
            'is_approved' => true,
            'document_title' => 'PROFORMA INVOICE',
            'banner' => null,
            'supplier' => $supplier,
            'supplier_logo_data_uri' => $this->resolveLogoDataUri($supplier),
            'customer' => $customer,
            'company' => [
                'id' => $preInvoice->company_id,
                'name' => $customer['legal_name'] ?? $preInvoice->customer_name,
            ],
            'invoice' => [
                'id' => $preInvoice->id,
                'document_type' => 'tax_invoice',
                'invoice_number' => $preInvoice->pre_invoice_number,
                'invoice_date' => $preInvoice->pre_invoice_date->toDateString(),
                'purchase_type' => $pricing['purchase_type'] ?? $pricing['tenure'] ?? null,
                'sac_code' => $gst['sac_code'] ?? config('subscription.billing.default_sac_code', '998315'),
                'service_period_start' => null,
                'service_period_end' => null,
                'is_inter_state' => (bool) ($gst['is_inter_state'] ?? false),
                'valid_until' => $preInvoice->valid_until?->toDateString(),
            ],
            'line_items' => array_values($lineItems),
            'pricing_snapshot' => $pricing,
            'payment_reference' => $preInvoice->pre_invoice_number,
            'totals' => [
                'subtotal_amount' => (string) $preInvoice->subtotal_amount,
                'discount_amount' => (string) $preInvoice->discount_amount,
                'taxable_amount' => (string) $preInvoice->taxable_amount,
                'gst_rate_percent' => (string) $preInvoice->gst_rate_percent,
                'cgst_amount' => (string) $preInvoice->cgst_amount,
                'sgst_amount' => (string) $preInvoice->sgst_amount,
                'igst_amount' => (string) $preInvoice->igst_amount,
                'total_tax_amount' => (string) $preInvoice->total_tax_amount,
                'amount' => (string) $preInvoice->total_amount,
                'currency' => 'INR',
            ],
            'validity_note' => self::VALIDITY_NOTE,
            'valid_until' => $preInvoice->valid_until?->toDateString(),
        ];

        $layout = $this->layout->fromPresentation($invoice, $payload);
        $layout['validity'] = self::VALIDITY_NOTE;
        if ($preInvoice->valid_until !== null) {
            $layout['validity'] .= ' Valid until '.$preInvoice->valid_until->format('d M Y').'.';
        }
        $payload['layout'] = $layout;

        return $payload;
    }

    public function renderHtml(SubscriptionPreInvoice $preInvoice, bool $autoPrint = false): string
    {
        $data = $this->presentation($preInvoice);

        return view('print.subscription-invoice', [
            'layout' => $data['layout'],
            'logoDataUri' => $data['supplier_logo_data_uri'],
            'autoPrint' => $autoPrint,
        ])->render();
    }

    /**
     * @return array{filename: string, bytes: string}
     */
    public function renderPdf(SubscriptionPreInvoice $preInvoice): array
    {
        $html = $this->renderHtml($preInvoice);
        $bytes = $this->chrome->renderHtml($html);
        if (! is_string($bytes) || ! str_starts_with($bytes, '%PDF')) {
            $reason = $this->chrome->lastFailureReason() ?? 'Headless Chrome returned no PDF.';
            Log::error('Subscription pre-invoice PDF rendering failed.', [
                'pre_invoice_id' => $preInvoice->id,
                'reason' => $reason,
            ]);

            throw new DocumentPrintException(
                'pdf_renderer_unavailable',
                'The proforma invoice PDF could not be generated. Please try again later or contact support.',
            );
        }

        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', $preInvoice->pre_invoice_number) ?: $preInvoice->id;

        return [
            'filename' => 'proforma-'.$safe.'.pdf',
            'bytes' => $bytes,
        ];
    }

    public function dispatchEmail(User $actor, SubscriptionPreInvoice $preInvoice): SubscriptionPreInvoice
    {
        if ($preInvoice->isDraft()) {
            throw new SubscriptionDomainException('Finalize the pre-invoice before sending email.');
        }
        if ($preInvoice->isCancelled()) {
            throw new SubscriptionDomainException('Cancelled pre-invoices cannot be emailed.');
        }
        $to = trim((string) $preInvoice->email);
        if ($to === '') {
            return $this->recordEmailAttempt($preInvoice, false, 'Customer email unavailable');
        }

        try {
            $html = $this->renderHtml($preInvoice);
            $pdf = $this->renderPdf($preInvoice);
            Mail::to($to)->send(new SubscriptionPreInvoiceMail(
                customerName: $preInvoice->customer_name,
                preInvoiceNumber: $preInvoice->pre_invoice_number,
                htmlBody: $html,
                attachmentFilename: $pdf['filename'],
                attachmentPdfBase64: base64_encode($pdf['bytes']),
            ));

            $updated = $this->recordEmailAttempt($preInvoice, true);
            $previous = TenantContextHolder::get();
            TenantContextHolder::set(new TenantContext(
                companyId: null,
                branchId: null,
                ownerId: null,
                isInternal: true,
                isOwnerScope: false,
            ));
            try {
                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: 'subscription_pre_invoice',
                    subjectId: $preInvoice->id,
                    remark: 'Pre-invoice emailed to '.$to,
                    before: null,
                    after: $updated->toArray(),
                );
            } finally {
                if ($previous === null) {
                    TenantContextHolder::clear();
                } else {
                    TenantContextHolder::set($previous);
                }
            }

            return $updated;
        } catch (\Throwable $e) {
            return $this->recordEmailAttempt($preInvoice, false, $e->getMessage());
        }
    }

    public function recordEmailAttempt(SubscriptionPreInvoice $preInvoice, bool $sent, ?string $failure = null): SubscriptionPreInvoice
    {
        $preInvoice->forceFill([
            'email_status' => $sent ? SubscriptionPreInvoice::EMAIL_SENT : SubscriptionPreInvoice::EMAIL_FAILED,
            'emailed_at' => $sent ? now() : $preInvoice->emailed_at,
            'email_failure_reason' => $sent ? null : $failure,
        ])->save();

        return $preInvoice->fresh() ?? $preInvoice;
    }

    /**
     * @param  array<string, mixed>|null  $supplier
     */
    private function resolveLogoDataUri(?array $supplier): ?string
    {
        if ($supplier === null) {
            return null;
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
