<?php

declare(strict_types=1);

namespace App\Domains\Communications\Webhooks;

use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Models\CommunicationProviderConfig;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use JsonException;

/**
 * Authenticates incoming communication provider callbacks before touching delivery state.
 * Rejects unknown/unconfigured providers, missing/invalid signatures, stale timestamps,
 * mismatched account identities, and malformed or unmapped status payloads.
 */
final class CommunicationCallbackAuthenticator
{
    /**
     * @return array{
     *     ok: true,
     *     provider_key: string,
     *     events: non-empty-list<array{
     *         provider_event_id: string,
     *         provider_reference: string,
     *         provider_account_ref: ?string,
     *         claimed_company_id: ?string,
     *         status: CommunicationDeliveryStatus,
     *         reported_status: string,
     *         event_timestamp: CarbonImmutable,
     *     }>,
     *     payload_hash: string,
     *     raw_payload: array<string, mixed>,
     * }|array{
     *     ok: false,
     *     http_status: int,
     *     signature_status: string,
     *     reason: string,
     * }
     */
    public function authenticateAndParse(Request $request, string $provider): array
    {
        $providerKey = strtolower(trim($provider));
        $config = $this->resolveProviderConfig($providerKey);

        if ($config === null) {
            return [
                'ok' => false,
                'http_status' => 404,
                'signature_status' => 'invalid',
                'reason' => 'Unknown or disabled communication callback provider.',
            ];
        }

        if ($config['secret'] === '') {
            return [
                'ok' => false,
                'http_status' => 403,
                'signature_status' => 'missing',
                'reason' => 'Provider callback signing secret is not configured.',
            ];
        }

        $rawBody = $request->getContent();
        if ($rawBody === '') {
            return [
                'ok' => false,
                'http_status' => 422,
                'signature_status' => 'missing',
                'reason' => 'Empty webhook payload.',
            ];
        }

        $payloadHash = hash('sha256', $rawBody);

        $authCheck = $this->verifyHmacTimestampSignature($request, $rawBody, $config['secret']);

        if (! $authCheck['ok']) {
            return [
                'ok' => false,
                'http_status' => $authCheck['http_status'],
                'signature_status' => $authCheck['signature_status'],
                'reason' => $authCheck['reason'],
            ];
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [
                'ok' => false,
                'http_status' => 422,
                'signature_status' => 'verified',
                'reason' => 'Invalid JSON payload.',
            ];
        }

        if (! is_array($decoded)) {
            return [
                'ok' => false,
                'http_status' => 422,
                'signature_status' => 'verified',
                'reason' => 'Webhook payload must be a JSON object.',
            ];
        }

        $parsed = $this->parseStandardEvents($request, $decoded, $config['account_ref'], $authCheck['timestamp'], $payloadHash);

        if (! $parsed['ok']) {
            return [
                'ok' => false,
                'http_status' => 422,
                'signature_status' => 'verified',
                'reason' => $parsed['reason'],
            ];
        }

        return [
            'ok' => true,
            'provider_key' => $providerKey,
            'events' => $parsed['events'],
            'payload_hash' => $payloadHash,
            'raw_payload' => $decoded,
        ];
    }

    /**
     * @return array{secret: string, account_ref: ?string}|null
     */
    private function resolveProviderConfig(string $providerKey): ?array
    {
        $sandboxAllowed = app()->environment('testing')
            || (app()->environment('local') && (bool) config('communications.allow_sandbox', false));

        if (in_array($providerKey, ['sandbox_sms', 'sandbox_whatsapp'], true)) {
            if (! $sandboxAllowed) {
                return null;
            }

            $secret = trim((string) config('communications.callbacks.sandbox_webhook_secret', ''));

            return [
                'secret' => $secret,
                'account_ref' => $providerKey,
            ];
        }

        if ($providerKey === 'http_sms') {
            $secret = trim((string) config('communications.providers.http_sms.webhook_secret', ''));
            $accountRef = trim((string) config('communications.providers.http_sms.account_ref', ''));

            if (Schema::hasTable('communication_provider_configs')) {
                $dbRow = CommunicationProviderConfig::query()
                    ->where('provider_key', 'http_sms')
                    ->where('is_enabled', true)
                    ->first();
                if ($dbRow !== null) {
                    $creds = is_array($dbRow->credentials_encrypted) ? $dbRow->credentials_encrypted : [];
                    if ($secret === '') {
                        $secret = trim((string) ($creds['webhook_secret'] ?? ''));
                    }
                    if ($accountRef === '') {
                        $accountRef = trim((string) ($dbRow->provider_account_ref ?? ''));
                    }
                }
            }

            return [
                'secret' => $secret,
                'account_ref' => $accountRef !== '' ? $accountRef : null,
            ];
        }

        if ($providerKey === 'email_webhook') {
            $secret = trim((string) config('communications.providers.laravel_mail.webhook_secret', ''));
            $accountRef = trim((string) config('communications.providers.laravel_mail.account_ref', ''));

            return [
                'secret' => $secret,
                'account_ref' => $accountRef !== '' ? $accountRef : null,
            ];
        }

        return null;
    }

    /**
     * @return array{ok: true, timestamp: CarbonImmutable}|array{ok: false, http_status: int, signature_status: string, reason: string}
     */
    private function verifyHmacTimestampSignature(Request $request, string $rawBody, string $secret): array
    {
        $signatureHeader = trim((string) $request->header('X-Communication-Signature', ''));
        $timestampHeader = trim((string) $request->header('X-Communication-Timestamp', ''));

        if ($signatureHeader === '' || $timestampHeader === '') {
            return [
                'ok' => false,
                'http_status' => 401,
                'signature_status' => 'missing',
                'reason' => 'Missing X-Communication-Signature or X-Communication-Timestamp header.',
            ];
        }

        if (! ctype_digit($timestampHeader)) {
            return [
                'ok' => false,
                'http_status' => 401,
                'signature_status' => 'invalid',
                'reason' => 'Invalid callback timestamp format.',
            ];
        }

        $epoch = (int) $timestampHeader;
        $maxSkew = max(30, (int) config('communications.callbacks.max_skew_seconds', 300));
        if (abs(now()->getTimestamp() - $epoch) > $maxSkew) {
            return [
                'ok' => false,
                'http_status' => 401,
                'signature_status' => 'invalid',
                'reason' => 'Callback timestamp is outside the allowed replay window.',
            ];
        }

        $providedHex = str_starts_with($signatureHeader, 'sha256=')
            ? substr($signatureHeader, 7)
            : $signatureHeader;

        $expectedHex = hash_hmac('sha256', $timestampHeader.'.'.$rawBody, $secret);
        if (! hash_equals($expectedHex, $providedHex)) {
            return [
                'ok' => false,
                'http_status' => 401,
                'signature_status' => 'invalid',
                'reason' => 'Invalid communication callback signature.',
            ];
        }

        return [
            'ok' => true,
            'timestamp' => CarbonImmutable::createFromTimestampUTC($epoch),
        ];
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @return array{
     *     ok: true,
     *     events: non-empty-list<array{
     *         provider_event_id: string,
     *         provider_reference: string,
     *         provider_account_ref: ?string,
     *         claimed_company_id: ?string,
     *         status: CommunicationDeliveryStatus,
     *         reported_status: string,
     *         event_timestamp: CarbonImmutable,
     *     }>,
     * }|array{ok: false, reason: string}
     */
    private function parseStandardEvents(
        Request $request,
        array $decoded,
        ?string $configuredAccountRef,
        CarbonImmutable $headerTimestamp,
        string $payloadHash,
    ): array {
        $reference = trim((string) ($decoded['provider_reference'] ?? ''));
        $rawStatus = $decoded['status'] ?? null;

        if ($reference === '') {
            return ['ok' => false, 'reason' => 'provider_reference is required.'];
        }

        if (! is_string($rawStatus) || trim($rawStatus) === '') {
            return ['ok' => false, 'reason' => 'Explicit provider delivery status is required.'];
        }

        $mappedStatus = $this->mapProviderStatus($rawStatus);
        if ($mappedStatus === null) {
            return ['ok' => false, 'reason' => 'Unsupported provider status: '.trim($rawStatus)];
        }

        $payloadAccountRef = isset($decoded['provider_account_ref']) && trim((string) $decoded['provider_account_ref']) !== ''
            ? trim((string) $decoded['provider_account_ref'])
            : null;

        if ($configuredAccountRef !== null && $payloadAccountRef !== null && $payloadAccountRef !== $configuredAccountRef) {
            return ['ok' => false, 'reason' => 'Provider account reference mismatch.'];
        }

        $accountRef = $payloadAccountRef ?? $configuredAccountRef;
        $eventId = trim((string) ($request->header('X-Communication-Event-Id') ?: ($decoded['event_id'] ?? '')));
        if ($eventId === '') {
            $eventId = 'sig:'.$payloadHash.':'.$reference.':'.$mappedStatus->value;
        }

        $claimedCompanyId = isset($decoded['company_id']) && trim((string) $decoded['company_id']) !== ''
            ? trim((string) $decoded['company_id'])
            : null;

        return [
            'ok' => true,
            'events' => [[
                'provider_event_id' => $eventId,
                'provider_reference' => $reference,
                'provider_account_ref' => $accountRef,
                'claimed_company_id' => $claimedCompanyId,
                'status' => $mappedStatus,
                'reported_status' => strtolower(trim($rawStatus)),
                'event_timestamp' => $headerTimestamp,
            ]],
        ];
    }

    private function mapProviderStatus(string $rawStatus): ?CommunicationDeliveryStatus
    {
        return match (strtolower(trim($rawStatus))) {
            'accepted', 'submitted' => CommunicationDeliveryStatus::Accepted,
            'sent' => CommunicationDeliveryStatus::Sent,
            'delivered' => CommunicationDeliveryStatus::Delivered,
            'read' => CommunicationDeliveryStatus::Read,
            'failed', 'undelivered', 'rejected', 'error' => CommunicationDeliveryStatus::Failed,
            'cancelled', 'canceled' => CommunicationDeliveryStatus::Cancelled,
            'reconciliation_required' => CommunicationDeliveryStatus::ReconciliationRequired,
            default => null,
        };
    }
}
