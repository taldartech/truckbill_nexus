<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $provider_key
 * @property string $display_name
 * @property bool $is_enabled
 * @property array<string, string>|null $credentials_encrypted
 * @property string $health_status
 * @property Carbon|null $last_health_check_at
 * @property string|null $last_health_message
 * @property int|null $updated_by_user_id
 */
class PaymentGatewayConfig extends Model
{
    use HasUuids;

    protected $table = 'payment_gateway_configs';

    protected $hidden = [
        'credentials_encrypted',
    ];

    protected $fillable = [
        'provider_key',
        'display_name',
        'is_enabled',
        'credentials_encrypted',
        'health_status',
        'last_health_check_at',
        'last_health_message',
        'updated_by_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'credentials_encrypted' => 'encrypted:array',
            'last_health_check_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    /**
     * @return list<string>
     */
    public function configuredCredentialKeys(): array
    {
        $creds = $this->credentials_encrypted;
        if (! is_array($creds)) {
            return [];
        }

        $keys = [];
        foreach ($creds as $key => $value) {
            if (is_string($value) && trim($value) !== '') {
                $keys[] = (string) $key;
            }
        }

        return $keys;
    }

    public function hasCompleteSecrets(): bool
    {
        $creds = is_array($this->credentials_encrypted) ? $this->credentials_encrypted : [];
        $keyId = trim((string) ($creds['key_id'] ?? ''));
        $keySecret = trim((string) ($creds['key_secret'] ?? ''));
        $webhookSecret = trim((string) ($creds['webhook_secret'] ?? ''));

        return $keyId !== '' && $keySecret !== '' && $webhookSecret !== '';
    }

    /**
     * Non-secret projection safe for Inertia props and audit metadata.
     *
     * @return array{
     *     id: string,
     *     provider_key: string,
     *     display_name: string,
     *     is_enabled: bool,
     *     key_id_masked: string|null,
     *     key_secret_configured: bool,
     *     webhook_secret_configured: bool,
     *     credentials_complete: bool,
     *     configuration_status: string,
     *     health_status: string,
     *     last_health_check_at: string|null,
     *     last_health_message: string|null
     * }
     */
    public function sanitizedSummary(): array
    {
        $creds = is_array($this->credentials_encrypted) ? $this->credentials_encrypted : [];
        $keyId = trim((string) ($creds['key_id'] ?? ''));
        $keySecretConfigured = trim((string) ($creds['key_secret'] ?? '')) !== '';
        $webhookConfigured = trim((string) ($creds['webhook_secret'] ?? '')) !== '';
        $complete = $this->hasCompleteSecrets();

        $status = 'unconfigured';
        if ($this->is_enabled && $complete) {
            $status = 'ready';
        } elseif ($this->is_enabled && ! $complete) {
            $status = 'incomplete_credentials';
        } elseif (! $this->is_enabled && $complete) {
            $status = 'configured_disabled';
        } elseif ($keyId !== '' || $keySecretConfigured || $webhookConfigured) {
            $status = 'partial';
        }

        return [
            'id' => $this->id,
            'provider_key' => $this->provider_key,
            'display_name' => $this->display_name,
            'is_enabled' => $this->is_enabled,
            'key_id_masked' => $keyId !== '' ? $this->maskKeyId($keyId) : null,
            'key_secret_configured' => $keySecretConfigured,
            'webhook_secret_configured' => $webhookConfigured,
            'credentials_complete' => $complete,
            'configuration_status' => $status,
            'health_status' => $this->health_status,
            'last_health_check_at' => $this->last_health_check_at?->toIso8601String(),
            'last_health_message' => $this->last_health_message,
        ];
    }

    private function maskKeyId(string $keyId): string
    {
        $length = strlen($keyId);
        if ($length <= 8) {
            return str_repeat('*', $length);
        }

        return substr($keyId, 0, 8).str_repeat('*', max(4, $length - 12)).substr($keyId, -4);
    }
}
