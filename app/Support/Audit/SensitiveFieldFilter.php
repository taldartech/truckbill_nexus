<?php

namespace App\Support\Audit;

/**
 * Removes or masks sensitive keys from audit before/after payloads.
 * Applied at write time and again on read/export presentation.
 */
final class SensitiveFieldFilter
{
    public const REDACTED = '[redacted]';

    /**
     * @var list<string>
     */
    private const SENSITIVE_KEYS = [
        'password',
        'password_confirmation',
        'current_password',
        'token',
        'api_token',
        'api_key',
        'apikey',
        'api-key',
        'secret',
        'secret_token',
        'secrettoken',
        'client_secret',
        'clientsecret',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'recovery_codes',
        'remember_token',
        'authorization',
        'cookie',
        'credit_card',
        'creditcard',
        'card_number',
        'cardnumber',
        'cvv',
        'cvc',
        'token_hash',
        'plain_token',
        'plaintoken',
        'invitation_token',
        'session_id',
        'sessionid',
        'access_token',
        'accesstoken',
        'refresh_token',
        'refreshtoken',
        'private_key',
        'privatekey',
        'webhook_secret',
        'webhooksecret',
        'otp',
        'pin',
        'passcode',
    ];

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>|null
     */
    public function filter(?array $payload): ?array
    {
        if ($payload === null) {
            return null;
        }

        return $this->filterArray($payload);
    }

    public function isSensitiveKey(string $key): bool
    {
        $normalized = $this->normalizeKey($key);

        if (in_array($normalized, self::SENSITIVE_KEYS, true)) {
            return true;
        }

        if (str_contains($normalized, 'password')
            || str_contains($normalized, 'secret')
            || str_contains($normalized, 'passwd')
            || str_ends_with($normalized, 'token')
            || str_ends_with($normalized, 'apikey')
            || str_contains($normalized, 'privatekey')
            || str_contains($normalized, 'recoverycode')) {
            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function filterArray(array $payload): array
    {
        $filtered = [];

        foreach ($payload as $key => $value) {
            if ($this->isSensitiveKey((string) $key)) {
                $filtered[$key] = self::REDACTED;

                continue;
            }

            if (is_array($value)) {
                /** @var array<string, mixed> $value */
                $filtered[$key] = $this->filterArray($value);

                continue;
            }

            $filtered[$key] = $value;
        }

        return $filtered;
    }

    private function normalizeKey(string $key): string
    {
        $normalized = strtolower(trim($key));
        // Collapse nested path segments and naming variants: apiKey, api-key, api_key
        $normalized = str_replace(['-', ' ', '.'], '_', $normalized);

        return str_replace('__', '_', $normalized);
    }
}
