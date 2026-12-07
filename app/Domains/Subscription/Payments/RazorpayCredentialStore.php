<?php

declare(strict_types=1);

namespace App\Domains\Subscription\Payments;

use App\Models\PaymentGatewayConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Resolves Razorpay enablement and credentials from Administration config (preferred)
 * with environment fallback for deployment isolation.
 *
 * Secrets never leave this store into logs or Inertia props — callers must sanitize.
 */
final class RazorpayCredentialStore
{
    public const CACHE_KEY = 'payment_gateway.razorpay.settings';

    public const PROVIDER_KEY = 'razorpay';

    /**
     * @return array{
     *     enabled: bool,
     *     key_id: string,
     *     key_secret: string,
     *     webhook_secret: string,
     *     source: 'database'|'environment'
     * }
     */
    public function resolved(): array
    {
        return Cache::remember(self::CACHE_KEY, 60, function (): array {
            $row = $this->databaseRow();

            if ($row !== null) {
                $creds = is_array($row->credentials_encrypted) ? $row->credentials_encrypted : [];

                return [
                    'enabled' => (bool) $row->is_enabled,
                    'key_id' => trim((string) ($creds['key_id'] ?? '')),
                    'key_secret' => trim((string) ($creds['key_secret'] ?? '')),
                    'webhook_secret' => trim((string) ($creds['webhook_secret'] ?? '')),
                    'source' => 'database',
                ];
            }

            return [
                'enabled' => (bool) config('subscription.payments.razorpay.enabled', false),
                'key_id' => trim((string) config('subscription.payments.razorpay.key_id', '')),
                'key_secret' => trim((string) config('subscription.payments.razorpay.key_secret', '')),
                'webhook_secret' => trim((string) config('subscription.payments.razorpay.webhook_secret', '')),
                'source' => 'environment',
            ];
        });
    }

    public function isEnabled(): bool
    {
        return (bool) $this->resolved()['enabled'];
    }

    public function keyId(): string
    {
        return (string) $this->resolved()['key_id'];
    }

    public function keySecret(): string
    {
        return (string) $this->resolved()['key_secret'];
    }

    public function webhookSecret(): string
    {
        return (string) $this->resolved()['webhook_secret'];
    }

    public function hasCompleteCredentials(): bool
    {
        return $this->keyId() !== ''
            && $this->keySecret() !== ''
            && $this->webhookSecret() !== '';
    }

    public function credentialFingerprint(): string
    {
        $keyId = $this->keyId();
        if ($keyId === '') {
            return '';
        }

        return hash('sha256', 'rzp:'.$keyId);
    }

    public function forgetCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function databaseRow(): ?PaymentGatewayConfig
    {
        if (! Schema::hasTable('payment_gateway_configs')) {
            return null;
        }

        return PaymentGatewayConfig::query()
            ->where('provider_key', self::PROVIDER_KEY)
            ->first();
    }
}
