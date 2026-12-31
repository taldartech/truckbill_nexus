<?php

declare(strict_types=1);

namespace App\Domains\WhatsApp;

use App\Domains\WhatsApp\Exceptions\WhatsAppApiException;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The only class that calls Meta's WhatsApp Business Cloud API.
 *
 * Callers decide who may send what; this class only talks to Meta and reports
 * failures as WhatsAppApiException.
 */
final class WhatsAppService
{
    private const MAX_TEMPLATE_PAGES = 50;

    public function __construct(
        private readonly WhatsAppAccountResolver $accounts = new WhatsAppAccountResolver,
        private readonly WhatsAppFeatureAvailability $availability = new WhatsAppFeatureAvailability,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $components
     * @param  string  $callbackReference  Returned by Meta in delivery webhooks.
     * @return string Meta message identifier
     */
    public function sendTemplate(
        string $recipient,
        string $templateName,
        string $language,
        array $components,
        string $callbackReference,
        ?WhatsAppAccount $account = null,
    ): string {
        $account = $this->requireAccount($account);
        $response = $this->call(
            $account,
            fn (PendingRequest $http): Response => $http->post($account->phoneNumberId.'/messages', [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $recipient,
                'type' => 'template',
                'template' => [
                    'name' => $templateName,
                    'language' => ['code' => $language],
                    'components' => $components,
                ],
                'biz_opaque_callback_data' => $callbackReference,
            ]),
            mayHaveSent: true,
        );

        $messageId = $response->json('messages.0.id');
        if (! is_string($messageId) || $messageId === '') {
            throw new WhatsAppApiException(
                'Meta accepted the request but returned no message identifier.',
                'missing_message_id',
                outcomeUnknown: true,
            );
        }

        return $messageId;
    }

    /**
     * @return string Meta media identifier
     */
    public function uploadMedia(string $contents, string $filename, string $mimeType, ?WhatsAppAccount $account = null): string
    {
        $account = $this->requireAccount($account);
        $response = $this->call(
            $account,
            fn (PendingRequest $http): Response => $http
                ->timeout((int) config('whatsapp.media_timeout'))
                ->attach('file', $contents, $filename, ['Content-Type' => $mimeType])
                ->post($account->phoneNumberId.'/media', [
                    'messaging_product' => 'whatsapp',
                    'type' => $mimeType,
                ]),
        );

        $mediaId = $response->json('id');
        if (! is_string($mediaId) || $mediaId === '') {
            throw new WhatsAppApiException('Meta returned no media identifier.', 'missing_media_id', retryable: true);
        }

        return $mediaId;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function messageTemplates(?WhatsAppAccount $account = null): array
    {
        $account = $this->requireAccount($account);
        $templates = [];
        $after = null;

        for ($page = 0; $page < self::MAX_TEMPLATE_PAGES; $page++) {
            $response = $this->call(
                $account,
                fn (PendingRequest $http): Response => $http->get($account->businessAccountId.'/message_templates', array_filter([
                    'fields' => 'id,name,language,status,category,parameter_format,components,rejected_reason',
                    'limit' => 100,
                    'after' => $after,
                ])),
            );

            foreach ((array) $response->json('data', []) as $template) {
                if (is_array($template)) {
                    $templates[] = $template;
                }
            }

            $after = $response->json('paging.cursors.after');
            if ($response->json('paging.next') === null || ! is_string($after) || $after === '') {
                return $templates;
            }
        }

        throw new WhatsAppApiException('Meta returned more templates than can be synchronized.', 'too_many_templates');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function phoneNumbers(?WhatsAppAccount $account = null): array
    {
        $account = $this->requireAccount($account);
        $response = $this->call(
            $account,
            fn (PendingRequest $http): Response => $http->get($account->businessAccountId.'/phone_numbers', [
                'fields' => 'id,display_phone_number,verified_name,quality_rating,code_verification_status',
            ]),
        );

        return array_values(array_filter((array) $response->json('data', []), 'is_array'));
    }

    /**
     * Confirms the token, business account and configured number. Sends nothing.
     *
     * @return array{display_phone_number: string, verified_name: string, quality_rating: string}
     */
    public function testConnection(?WhatsAppAccount $account = null): array
    {
        $account = $this->requireAccount($account);

        foreach ($this->phoneNumbers($account) as $number) {
            if ((string) ($number['id'] ?? '') === $account->phoneNumberId) {
                return [
                    'display_phone_number' => (string) ($number['display_phone_number'] ?? ''),
                    'verified_name' => (string) ($number['verified_name'] ?? ''),
                    'quality_rating' => (string) ($number['quality_rating'] ?? 'UNKNOWN'),
                ];
            }
        }

        throw new WhatsAppApiException(
            'The configured phone number ID does not belong to this WhatsApp Business Account.',
            'phone_number_not_found',
        );
    }

    private function requireAccount(?WhatsAppAccount $account): WhatsAppAccount
    {
        if (! $this->availability->moduleEnabled()) {
            throw WhatsAppApiException::unavailable('WhatsApp is switched off.');
        }

        return $account
            ?? $this->accounts->platform()
            ?? throw WhatsAppApiException::unavailable('WhatsApp credentials are not configured.');
    }

    /**
     * @param  Closure(PendingRequest): Response  $request
     */
    private function call(WhatsAppAccount $account, Closure $request, bool $mayHaveSent = false): Response
    {
        $http = Http::baseUrl(config('whatsapp.graph_host').'/'.config('whatsapp.graph_version'))
            ->withToken($account->accessToken)
            ->acceptJson()
            ->connectTimeout((int) config('whatsapp.connect_timeout'))
            ->timeout((int) config('whatsapp.request_timeout'));

        try {
            $response = $request($http);
        } catch (ConnectionException $exception) {
            throw WhatsAppApiException::fromConnectionFailure($exception, $mayHaveSent);
        }

        if (! $response->successful()) {
            throw WhatsAppApiException::fromResponse($response, $mayHaveSent);
        }

        return $response;
    }
}
