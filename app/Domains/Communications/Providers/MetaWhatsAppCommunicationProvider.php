<?php

declare(strict_types=1);

namespace App\Domains\Communications\Providers;

use App\Domains\Communications\Contracts\CommunicationProvider;
use App\Domains\Communications\Contracts\CommunicationProviderResult;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\Exceptions\DocumentPrintException;
use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use App\Domains\WhatsApp\Exceptions\WhatsAppApiException;
use App\Domains\WhatsApp\WhatsAppAccountResolver;
use App\Domains\WhatsApp\WhatsAppDocumentService;
use App\Domains\WhatsApp\WhatsAppPhoneNumber;
use App\Domains\WhatsApp\WhatsAppService;
use App\Domains\WhatsApp\WhatsAppTemplateService;
use App\Models\CommunicationDeliveryRequest;

/**
 * Sends a queued delivery as an approved Meta template through WhatsAppService.
 */
final class MetaWhatsAppCommunicationProvider implements CommunicationProvider
{
    public const KEY = 'meta_whatsapp';

    public function __construct(
        private readonly WhatsAppService $whatsApp,
        private readonly WhatsAppTemplateService $templates,
        private readonly WhatsAppAccountResolver $accounts,
        private readonly DocumentPrintAttachmentService $attachments,
    ) {}

    public function channel(): CommunicationChannel
    {
        return CommunicationChannel::WhatsApp;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function dispatch(CommunicationDeliveryRequest $request, array $payload): CommunicationProviderResult
    {
        $purpose = WhatsAppMessagePurpose::forEvent($request->event_code);
        $template = $request->whatsAppTemplate;
        $recipient = WhatsAppPhoneNumber::normalize($payload['to_whatsapp'] ?? null);

        if ($purpose === null || $template === null) {
            return $this->failed('template_unavailable', 'No approved WhatsApp template is attached to this message.');
        }
        if ($recipient === null) {
            return $this->failed('invalid_recipient', 'Missing or invalid WhatsApp recipient.');
        }

        try {
            $pdf = $this->attachments->buildPdfForDelivery($request->company_id, $payload);
        } catch (DocumentPrintException $exception) {
            return $this->failed('attachment_'.$exception->reasonCode, $exception->getMessage());
        }

        if ($template->requiresDocument() !== ($pdf !== null)) {
            return $this->failed('attachment_mismatch', 'The document attachment does not match the WhatsApp template.');
        }

        try {
            $document = null;
            if ($pdf !== null) {
                $filename = filled($payload['subject'] ?? null)
                    ? WhatsAppDocumentService::attachmentName((string) $payload['subject'])
                    : $pdf['filename'];
                $document = ['id' => $this->whatsApp->uploadMedia($pdf['bytes'], $filename, 'application/pdf'), 'filename' => $filename];
            }
            $messageId = $this->whatsApp->sendTemplate(
                $recipient,
                $template->name,
                $template->language,
                $this->templates->components($purpose, $template, (array) ($payload['template_variables'] ?? []), $document),
                (string) $payload['_idempotency_key'],
            );
        } catch (WhatsAppApiException $exception) {
            return new CommunicationProviderResult(
                $exception->outcomeUnknown
                    ? CommunicationDeliveryStatus::ReconciliationRequired
                    : CommunicationDeliveryStatus::Failed,
                response: $exception->getMessage(),
                providerKey: self::KEY,
                providerAccountRef: $this->accounts->platform()?->phoneNumberId,
                errorCode: $exception->errorCode,
                transientFailure: $exception->retryable,
                ambiguousOutcome: $exception->outcomeUnknown,
            );
        }

        return new CommunicationProviderResult(
            CommunicationDeliveryStatus::Accepted,
            providerReference: $messageId,
            response: 'accepted',
            providerKey: self::KEY,
            providerAccountRef: $this->accounts->platform()?->phoneNumberId,
        );
    }

    private function failed(string $code, string $message): CommunicationProviderResult
    {
        return new CommunicationProviderResult(
            CommunicationDeliveryStatus::Failed,
            response: $message,
            providerKey: self::KEY,
            providerAccountRef: $this->accounts->platform()?->phoneNumberId,
            errorCode: $code,
        );
    }
}
