<?php

declare(strict_types=1);

namespace App\Domains\Communications\Providers;

use App\Domains\Communications\Contracts\CommunicationProvider;
use App\Domains\Communications\Contracts\CommunicationProviderResult;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\Exceptions\DocumentPrintException;
use App\Models\CommunicationDeliveryRequest;
use Illuminate\Support\Str;

/**
 * Sandbox WhatsApp Cloud API stand-in — does not call Meta endpoints.
 */
final class SandboxWhatsAppCommunicationProvider implements CommunicationProvider
{
    public function __construct(
        private readonly DocumentPrintAttachmentService $attachments = new DocumentPrintAttachmentService,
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
        $phone = (string) ($payload['to_whatsapp'] ?? $payload['to_mobile'] ?? '');

        if ($phone === '') {
            return new CommunicationProviderResult(
                CommunicationDeliveryStatus::Failed,
                response: 'Missing WhatsApp destination.',
            );
        }

        try {
            $pdf = $this->attachments->buildPdfForDelivery($request->company_id, $payload);
        } catch (DocumentPrintException $e) {
            return new CommunicationProviderResult(
                CommunicationDeliveryStatus::Failed,
                response: $e->getMessage(),
                providerKey: 'sandbox_whatsapp',
                providerAccountRef: 'sandbox_whatsapp',
                errorCode: 'attachment_'.$e->reasonCode,
                transientFailure: false,
            );
        }

        return new CommunicationProviderResult(
            CommunicationDeliveryStatus::Accepted,
            providerReference: 'sandbox-wa:'.Str::uuid()->toString(),
            response: $pdf !== null ? 'template_accepted|attachment:'.$pdf['filename'] : 'template_accepted',
            providerKey: 'sandbox_whatsapp',
            providerAccountRef: 'sandbox_whatsapp',
        );
    }
}
