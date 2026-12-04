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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Meta WhatsApp Cloud API adapter.
 * Fails closed when phone_number_id or access_token are missing.
 */
final class MetaWhatsAppCommunicationProvider implements CommunicationProvider
{
    public function __construct(
        private readonly string $graphBaseUrl,
        private readonly string $phoneNumberId,
        private readonly string $accessToken,
        private readonly int $timeoutSeconds = 10,
        private readonly DocumentPrintAttachmentService $attachments = new DocumentPrintAttachmentService,
    ) {}

    public function channel(): CommunicationChannel
    {
        return CommunicationChannel::WhatsApp;
    }

    public function isConfigured(): bool
    {
        return trim($this->graphBaseUrl) !== ''
            && trim($this->phoneNumberId) !== ''
            && trim($this->accessToken) !== '';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function dispatch(CommunicationDeliveryRequest $request, array $payload): CommunicationProviderResult
    {
        if (! $this->isConfigured()) {
            return new CommunicationProviderResult(
                CommunicationDeliveryStatus::Failed,
                response: 'Meta WhatsApp Cloud API credentials are not configured.',
                providerKey: 'meta_whatsapp',
                providerAccountRef: $this->phoneNumberId !== '' ? $this->phoneNumberId : null,
                errorCode: 'channel_unavailable',
                transientFailure: false,
            );
        }

        $phone = preg_replace('/\D+/', '', (string) ($payload['to_whatsapp'] ?? $payload['to_mobile'] ?? '')) ?? '';
        if (strlen($phone) < 10) {
            return new CommunicationProviderResult(
                CommunicationDeliveryStatus::Failed,
                response: 'Missing or invalid WhatsApp recipient phone.',
                providerKey: 'meta_whatsapp',
                providerAccountRef: $this->phoneNumberId,
                errorCode: 'invalid_recipient',
                transientFailure: false,
            );
        }

        try {
            $pdf = $this->attachments->buildPdfForDelivery($request->company_id, $payload);
        } catch (DocumentPrintException $e) {
            return new CommunicationProviderResult(
                CommunicationDeliveryStatus::Failed,
                response: $e->getMessage(),
                providerKey: 'meta_whatsapp',
                providerAccountRef: $this->phoneNumberId,
                errorCode: 'attachment_'.$e->reasonCode,
                transientFailure: false,
            );
        }

        $baseUrl = rtrim($this->graphBaseUrl, '/');
        $idempotencyKey = (string) ($payload['_idempotency_key'] ?? $request->id);

        try {
            $mediaId = null;
            if ($pdf !== null) {
                $mediaResp = Http::timeout($this->timeoutSeconds)
                    ->withToken($this->accessToken)
                    ->attach('file', $pdf['bytes'], $pdf['filename'], ['Content-Type' => 'application/pdf'])
                    ->post($baseUrl.'/'.$this->phoneNumberId.'/media', [
                        'messaging_product' => 'whatsapp',
                        'type' => 'application/pdf',
                    ]);

                if (! $mediaResp->successful()) {
                    $status = $mediaResp->status();

                    return new CommunicationProviderResult(
                        $status >= 500 ? CommunicationDeliveryStatus::ReconciliationRequired : CommunicationDeliveryStatus::Failed,
                        response: 'WhatsApp media upload error HTTP '.$status,
                        providerKey: 'meta_whatsapp',
                        providerAccountRef: $this->phoneNumberId,
                        errorCode: 'media_upload_'.$status,
                        transientFailure: $status >= 500 || $status === 429,
                        ambiguousOutcome: $status >= 500,
                    );
                }

                /** @var array<string, mixed>|null $mediaJson */
                $mediaJson = $mediaResp->json();
                $mediaId = is_array($mediaJson) ? (string) ($mediaJson['id'] ?? '') : '';
            }

            $templateRef = trim((string) ($payload['provider_template_ref'] ?? ''));
            $messageBody = [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $phone,
            ];

            if ($mediaId !== null && $mediaId !== '') {
                $messageBody['type'] = 'document';
                $messageBody['document'] = [
                    'id' => $mediaId,
                    'filename' => $pdf['filename'],
                    'caption' => mb_substr((string) ($payload['body'] ?? $payload['subject'] ?? 'Document'), 0, 1024),
                ];
            } elseif ($templateRef !== '') {
                $messageBody['type'] = 'template';
                $messageBody['template'] = [
                    'name' => $templateRef,
                    'language' => ['code' => (string) ($payload['language'] ?? 'en')],
                ];
            } else {
                $messageBody['type'] = 'text';
                $messageBody['text'] = [
                    'preview_url' => false,
                    'body' => mb_substr((string) ($payload['body'] ?? ''), 0, 4096),
                ];
            }

            $response = Http::timeout($this->timeoutSeconds)
                ->withToken($this->accessToken)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'X-Idempotency-Key' => $idempotencyKey,
                ])
                ->post($baseUrl.'/'.$this->phoneNumberId.'/messages', $messageBody);
        } catch (ConnectionException $exception) {
            return new CommunicationProviderResult(
                CommunicationDeliveryStatus::ReconciliationRequired,
                response: 'Meta WhatsApp network timeout: '.$exception->getMessage(),
                providerKey: 'meta_whatsapp',
                providerAccountRef: $this->phoneNumberId,
                errorCode: 'network_timeout',
                transientFailure: true,
                ambiguousOutcome: true,
            );
        }

        if ($response->successful()) {
            /** @var array<string, mixed>|null $json */
            $json = $response->json();
            $wamid = null;
            if (is_array($json) && is_array($json['messages'] ?? null) && is_array($json['messages'][0] ?? null)) {
                $wamid = (string) ($json['messages'][0]['id'] ?? '');
            }

            return new CommunicationProviderResult(
                CommunicationDeliveryStatus::Accepted,
                providerReference: $wamid !== null && $wamid !== '' ? $wamid : 'meta-wa:'.$request->id,
                response: $pdf !== null ? 'accepted|attachment:'.$pdf['filename'] : 'accepted',
                providerKey: 'meta_whatsapp',
                providerAccountRef: $this->phoneNumberId,
            );
        }

        $status = $response->status();
        if ($status === 429) {
            return new CommunicationProviderResult(
                CommunicationDeliveryStatus::Failed,
                response: 'Meta WhatsApp rate limited HTTP 429',
                providerKey: 'meta_whatsapp',
                providerAccountRef: $this->phoneNumberId,
                errorCode: 'http_429',
                transientFailure: true,
                ambiguousOutcome: false,
            );
        }

        if ($status >= 500) {
            return new CommunicationProviderResult(
                CommunicationDeliveryStatus::ReconciliationRequired,
                response: 'Meta WhatsApp transient HTTP '.$status,
                providerKey: 'meta_whatsapp',
                providerAccountRef: $this->phoneNumberId,
                errorCode: 'http_'.$status,
                transientFailure: true,
                ambiguousOutcome: true,
            );
        }

        return new CommunicationProviderResult(
            CommunicationDeliveryStatus::Failed,
            response: 'Meta WhatsApp rejected HTTP '.$status,
            providerKey: 'meta_whatsapp',
            providerAccountRef: $this->phoneNumberId,
            errorCode: 'provider_rejected_'.$status,
            transientFailure: false,
        );
    }
}
