<?php

declare(strict_types=1);

namespace App\Domains\Communications\Providers;

use App\Domains\Communications\Contracts\CommunicationProvider;
use App\Domains\Communications\Contracts\CommunicationProviderResult;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Communications\Mail\OperationalCommunicationMail;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\Exceptions\DocumentPrintException;
use App\Models\CommunicationDeliveryRequest;
use Illuminate\Support\Facades\Mail;

final class EmailCommunicationProvider implements CommunicationProvider
{
    public function __construct(
        private readonly DocumentPrintAttachmentService $attachments = new DocumentPrintAttachmentService,
    ) {}

    public function channel(): CommunicationChannel
    {
        return CommunicationChannel::Email;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function dispatch(CommunicationDeliveryRequest $request, array $payload): CommunicationProviderResult
    {
        $to = (string) ($payload['to_email'] ?? '');
        if ($to === '') {
            return new CommunicationProviderResult(
                CommunicationDeliveryStatus::Failed,
                response: 'Missing recipient email.',
            );
        }

        $subject = (string) ($payload['subject'] ?? 'TruckBill notification');
        $body = (string) ($payload['body'] ?? '');

        try {
            $pdf = $this->attachments->buildPdfForDelivery($request->company_id, $payload);
        } catch (DocumentPrintException $e) {
            return new CommunicationProviderResult(
                CommunicationDeliveryStatus::Failed,
                response: $e->getMessage(),
                providerKey: 'email_webhook',
                providerAccountRef: (string) config('communications.providers.laravel_mail.account_ref', 'default_mailer'),
                errorCode: 'attachment_'.$e->reasonCode,
                transientFailure: false,
            );
        }

        Mail::to($to)->send(new OperationalCommunicationMail(
            $subject,
            $body,
            attachmentFilename: $pdf['filename'] ?? null,
            attachmentPdfBytes: $pdf['bytes'] ?? null,
        ));

        return new CommunicationProviderResult(
            CommunicationDeliveryStatus::Sent,
            providerReference: 'mail:'.sha1($request->id.$to.$subject),
            response: $pdf !== null ? 'accepted|attachment:'.$pdf['filename'] : 'accepted',
            providerKey: 'email_webhook',
            providerAccountRef: (string) config('communications.providers.laravel_mail.account_ref', 'default_mailer'),
        );
    }
}
