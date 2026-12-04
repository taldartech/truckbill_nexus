<?php

namespace App\Mail;

use App\Domains\Subscription\Billing\SubscriptionInvoiceService;
use App\Models\SubscriptionInvoice;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Throwable;

class SubscriptionInvoiceMail extends TransactionalMail
{
    public function __construct(
        public readonly string $companyName,
        public readonly string $invoiceNumber,
        public readonly string $htmlBody,
        public readonly ?string $invoiceId = null,
        public readonly bool $productionIssuance = false,
        public readonly ?string $attachmentFilename = null,
        public readonly ?string $attachmentPdfBase64 = null,
    ) {}

    public function envelope(): Envelope
    {
        $prefix = $this->productionIssuance ? '' : '[Pending Approval] ';

        return new Envelope(
            subject: $prefix.'TruckBill subscription invoice '.$this->invoiceNumber,
        );
    }

    public function content(): Content
    {
        $preamble = $this->productionIssuance
            ? '<p>Company: <strong>'.e($this->companyName).'</strong></p>'
            : '<p>Company: <strong>'.e($this->companyName)
                .'</strong></p><p>This email accompanies a <strong>pending or unapproved</strong> subscription invoice. '
                .'It is not a legally operative tax invoice until approved and issued.</p>';

        return new Content(
            htmlString: $preamble.'<hr>'.$this->htmlBody,
        );
    }

    public function resolvedAttachmentPdfBytes(): ?string
    {
        if ($this->attachmentPdfBase64 === null || $this->attachmentPdfBase64 === '') {
            return null;
        }

        $decoded = base64_decode($this->attachmentPdfBase64, true);

        return is_string($decoded) && $decoded !== '' ? $decoded : null;
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        $bytes = $this->resolvedAttachmentPdfBytes();
        if ($this->attachmentFilename === null || $bytes === null) {
            return [];
        }

        return [
            Attachment::fromData(
                fn (): string => $bytes,
                $this->attachmentFilename,
            )->withMime('application/pdf'),
        ];
    }

    /**
     * Exhausted retries mark the invoice email failed so the daily retry picks it up;
     * approval and payment are never touched.
     */
    public function failed(Throwable $exception): void
    {
        $invoice = $this->invoiceId === null
            ? null
            : SubscriptionInvoice::query()->whereKey($this->invoiceId)->first();

        if ($invoice !== null) {
            app(SubscriptionInvoiceService::class)->recordEmailAttempt($invoice, false, $exception->getMessage());
        }
    }
}
