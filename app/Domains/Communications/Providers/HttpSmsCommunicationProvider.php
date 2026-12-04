<?php

declare(strict_types=1);

namespace App\Domains\Communications\Providers;

use App\Domains\Communications\Contracts\CommunicationProvider;
use App\Domains\Communications\Contracts\CommunicationProviderResult;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Models\CommunicationDeliveryRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Live HTTP SMS gateway adapter (DLT-compatible REST API).
 * Fails closed when credentials are missing and never logs or exposes API keys.
 */
final class HttpSmsCommunicationProvider implements CommunicationProvider
{
    public function __construct(
        private readonly string $endpoint,
        private readonly string $apiKey,
        private readonly string $senderId,
        private readonly string $accountRef = 'http_sms_default',
        private readonly int $timeoutSeconds = 10,
    ) {}

    public function channel(): CommunicationChannel
    {
        return CommunicationChannel::Sms;
    }

    public function isConfigured(): bool
    {
        return trim($this->endpoint) !== ''
            && trim($this->apiKey) !== ''
            && trim($this->senderId) !== '';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function dispatch(CommunicationDeliveryRequest $request, array $payload): CommunicationProviderResult
    {
        if (! $this->isConfigured()) {
            return new CommunicationProviderResult(
                CommunicationDeliveryStatus::Failed,
                response: 'SMS gateway is not fully configured.',
                providerKey: 'http_sms',
                providerAccountRef: $this->accountRef,
                errorCode: 'channel_unavailable',
                transientFailure: false,
            );
        }

        $mobile = preg_replace('/\D+/', '', (string) ($payload['to_mobile'] ?? '')) ?? '';
        if (strlen($mobile) < 10) {
            return new CommunicationProviderResult(
                CommunicationDeliveryStatus::Failed,
                response: 'Invalid recipient mobile number.',
                providerKey: 'http_sms',
                providerAccountRef: $this->accountRef,
                errorCode: 'invalid_recipient',
                transientFailure: false,
            );
        }

        $idempotencyKey = (string) ($payload['_idempotency_key'] ?? $request->id);
        $message = (string) ($payload['body'] ?? '');

        try {
            $response = Http::timeout($this->timeoutSeconds)
                ->withToken($this->apiKey)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'X-Idempotency-Key' => $idempotencyKey,
                ])
                ->post($this->endpoint, [
                    'to' => $mobile,
                    'sender_id' => $this->senderId,
                    'message' => $message,
                    'dlt_template_id' => $payload['provider_template_ref'] ?? null,
                    'client_reference' => $request->id,
                ]);
        } catch (ConnectionException $exception) {
            return new CommunicationProviderResult(
                CommunicationDeliveryStatus::ReconciliationRequired,
                response: 'SMS provider network timeout: '.$exception->getMessage(),
                providerKey: 'http_sms',
                providerAccountRef: $this->accountRef,
                errorCode: 'network_timeout',
                transientFailure: true,
                ambiguousOutcome: true,
            );
        }

        if ($response->successful()) {
            /** @var array<string, mixed>|null $json */
            $json = $response->json();
            $ref = is_array($json)
                ? (string) ($json['message_id'] ?? $json['id'] ?? $json['request_id'] ?? ('http-sms:'.$request->id))
                : 'http-sms:'.$request->id;

            return new CommunicationProviderResult(
                CommunicationDeliveryStatus::Accepted,
                providerReference: $ref,
                response: 'accepted:'.$response->status(),
                providerKey: 'http_sms',
                providerAccountRef: $this->accountRef,
            );
        }

        $status = $response->status();
        if ($status === 429) {
            return new CommunicationProviderResult(
                CommunicationDeliveryStatus::Failed,
                response: 'SMS provider rate limited HTTP 429',
                providerKey: 'http_sms',
                providerAccountRef: $this->accountRef,
                errorCode: 'http_429',
                transientFailure: true,
                ambiguousOutcome: false,
            );
        }

        if ($status >= 500) {
            return new CommunicationProviderResult(
                CommunicationDeliveryStatus::ReconciliationRequired,
                response: 'SMS provider transient HTTP '.$status,
                providerKey: 'http_sms',
                providerAccountRef: $this->accountRef,
                errorCode: 'http_'.$status,
                transientFailure: true,
                ambiguousOutcome: true,
            );
        }

        return new CommunicationProviderResult(
            CommunicationDeliveryStatus::Failed,
            response: 'SMS provider rejected HTTP '.$status,
            providerKey: 'http_sms',
            providerAccountRef: $this->accountRef,
            errorCode: 'provider_rejected_'.$status,
            transientFailure: false,
        );
    }
}
