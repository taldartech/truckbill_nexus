<?php

namespace App\Mail;

use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class SubscriptionPreInvoiceMail extends TransactionalMail
{
    public function __construct(
        public readonly string $customerName,
        public readonly string $preInvoiceNumber,
        public readonly string $htmlBody,
        public readonly ?string $attachmentFilename = null,
        public readonly ?string $attachmentPdfBase64 = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'TruckBill proforma invoice '.$this->preInvoiceNumber,
        );
    }

    public function content(): Content
    {
        $preamble = '<p>Company: <strong>'.e($this->customerName).'</strong></p>'
            .'<p>Please find the TruckBill proforma invoice attached. '
            .'Subscription validity begins upon successful payment verification.</p>';

        return new Content(
            htmlString: $preamble.'<hr>'.$this->htmlBody,
        );
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        if ($this->attachmentPdfBase64 === null || $this->attachmentPdfBase64 === '' || $this->attachmentFilename === null) {
            return [];
        }

        $decoded = base64_decode($this->attachmentPdfBase64, true);
        if (! is_string($decoded) || $decoded === '') {
            return [];
        }

        return [
            Attachment::fromData(
                fn (): string => $decoded,
                $this->attachmentFilename,
            )->withMime('application/pdf'),
        ];
    }
}
