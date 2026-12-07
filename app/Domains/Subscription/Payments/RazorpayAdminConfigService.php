<?php

declare(strict_types=1);

namespace App\Domains\Subscription\Payments;

use App\Models\PaymentGatewayConfig;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

final class RazorpayAdminConfigService
{
    public function __construct(
        private readonly RazorpayCredentialStore $store = new RazorpayCredentialStore,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    public function ensureRow(): PaymentGatewayConfig
    {
        $existing = PaymentGatewayConfig::query()
            ->where('provider_key', RazorpayCredentialStore::PROVIDER_KEY)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return PaymentGatewayConfig::query()->create([
            'provider_key' => RazorpayCredentialStore::PROVIDER_KEY,
            'display_name' => 'Razorpay',
            'is_enabled' => false,
            'credentials_encrypted' => [],
            'health_status' => 'unconfigured',
        ]);
    }

    /**
     * @param  array{
     *     is_enabled: bool,
     *     key_id?: string|null,
     *     key_secret?: string|null,
     *     webhook_secret?: string|null
     * }  $input
     */
    public function update(User $actor, array $input): PaymentGatewayConfig
    {
        $row = $this->ensureRow();
        $before = $row->sanitizedSummary();
        $existing = is_array($row->credentials_encrypted) ? $row->credentials_encrypted : [];

        $keyId = array_key_exists('key_id', $input) && is_string($input['key_id']) && trim($input['key_id']) !== ''
            ? trim($input['key_id'])
            : trim((string) ($existing['key_id'] ?? ''));

        $keySecret = array_key_exists('key_secret', $input) && is_string($input['key_secret']) && trim($input['key_secret']) !== ''
            ? trim($input['key_secret'])
            : trim((string) ($existing['key_secret'] ?? ''));

        $webhookSecret = array_key_exists('webhook_secret', $input) && is_string($input['webhook_secret']) && trim($input['webhook_secret']) !== ''
            ? trim($input['webhook_secret'])
            : trim((string) ($existing['webhook_secret'] ?? ''));

        $enabled = $input['is_enabled'];

        if ($enabled && ($keyId === '' || $keySecret === '' || $webhookSecret === '')) {
            throw ValidationException::withMessages([
                'is_enabled' => 'Enable Razorpay only when Key ID, Key Secret, and Webhook Secret are all configured.',
            ]);
        }

        if ($enabled) {
            $healthStatus = $row->health_status === 'healthy' ? 'healthy' : 'ready';
        } elseif ($keyId !== '' || $keySecret !== '' || $webhookSecret !== '') {
            $healthStatus = 'partial';
        } else {
            $healthStatus = 'unconfigured';
        }

        $row->forceFill([
            'is_enabled' => $enabled,
            'credentials_encrypted' => [
                'key_id' => $keyId,
                'key_secret' => $keySecret,
                'webhook_secret' => $webhookSecret,
            ],
            'updated_by_user_id' => $actor->id,
            'health_status' => $healthStatus,
        ])->save();

        $this->store->forgetCache();

        $after = $row->fresh()?->sanitizedSummary() ?? $row->sanitizedSummary();
        $this->withPlatformTenant(function () use ($row, $before, $after): void {
            $this->audit->write(
                AuditAction::Updated,
                PaymentGatewayConfig::class,
                $row->id,
                remark: 'Razorpay payment gateway configuration updated',
                before: $before,
                after: $after,
            );
        });

        return $row->refresh();
    }

    /**
     * Lightweight credential probe against Razorpay (orders list with count=1).
     * Does not create chargeable transactions.
     */
    public function checkConnection(User $actor): PaymentGatewayConfig
    {
        $row = $this->ensureRow();
        $creds = is_array($row->credentials_encrypted) ? $row->credentials_encrypted : [];
        $keyId = trim((string) ($creds['key_id'] ?? ''));
        $keySecret = trim((string) ($creds['key_secret'] ?? ''));

        if ($keyId === '' || $keySecret === '') {
            throw ValidationException::withMessages([
                'connection' => 'Key ID and Key Secret are required before testing the connection.',
            ]);
        }

        $response = Http::withBasicAuth($keyId, $keySecret)
            ->acceptJson()
            ->timeout(15)
            ->get('https://api.razorpay.com/v1/orders', ['count' => 1]);

        $ok = $response->successful();
        $row->forceFill([
            'health_status' => $ok ? 'healthy' : 'failed',
            'last_health_check_at' => now(),
            'last_health_message' => $ok
                ? 'Razorpay accepted the configured credentials.'
                : 'Razorpay rejected the configured credentials (HTTP '.$response->status().').',
            'updated_by_user_id' => $actor->id,
        ])->save();

        $this->store->forgetCache();

        $this->withPlatformTenant(function () use ($row): void {
            $this->audit->write(
                AuditAction::Updated,
                PaymentGatewayConfig::class,
                $row->id,
                remark: 'Razorpay connection check',
                before: null,
                after: [
                    'health_status' => $row->health_status,
                    'last_health_message' => $row->last_health_message,
                ],
            );
        });

        return $row->refresh();
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function withPlatformTenant(callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::set(new TenantContext(isInternal: true));

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::set($previous);
            }
        }
    }
}
