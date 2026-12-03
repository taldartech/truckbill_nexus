<?php

declare(strict_types=1);

namespace App\Domains\Communications\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

final class OperationalCommunicationMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        private readonly string $mailSubject,
        private readonly string $body,
        private readonly ?string $attachmentFilename = null,
        private readonly ?string $attachmentPdfBytes = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->mailSubject);
    }

    public function content(): Content
    {
        return new Content(text: 'mail.operational-communication', with: [
            'body' => $this->body,
        ]);
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        if ($this->attachmentFilename === null || $this->attachmentPdfBytes === null || $this->attachmentPdfBytes === '') {
            return [];
        }

        return [
            Attachment::fromData(fn (): string => $this->attachmentPdfBytes, $this->attachmentFilename)
                ->withMime('application/pdf'),
        ];
    }
}
