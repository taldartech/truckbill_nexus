<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $channel
 * @property string $provider_key
 * @property string $display_name
 * @property bool $is_enabled
 * @property bool $is_sandbox
 * @property string|null $provider_account_ref
 * @property string|null $sender_identity
 * @property list<string>|null $supported_channels
 * @property array<string, mixed>|null $capabilities
 * @property array<string, string>|null $credentials_encrypted
 * @property string $health_status
 * @property Carbon|null $last_health_check_at
 * @property string|null $last_health_message
 * @property int|null $updated_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CommunicationProviderConfig extends Model
{
    use HasUuids;

    protected $table = 'communication_provider_configs';

    protected $hidden = [
        'credentials_encrypted',
    ];

    protected $fillable = [
        'channel',
        'provider_key',
        'display_name',
        'is_enabled',
        'is_sandbox',
        'provider_account_ref',
        'sender_identity',
        'supported_channels',
        'capabilities',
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
            'is_sandbox' => 'boolean',
            'supported_channels' => 'array',
            'capabilities' => 'array',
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
            if (trim($value) !== '') {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    public function hasCredentialsConfigured(): bool
    {
        return $this->configuredCredentialKeys() !== [];
    }

    /**
     * Returns a non-secret configuration projection safe for Inertia props and audit metadata.
     *
     * @return array{
     *     id: string,
     *     channel: string,
     *     provider_key: string,
     *     display_name: string,
     *     is_enabled: bool,
     *     is_sandbox: bool,
     *     provider_account_ref: ?string,
     *     sender_identity: ?string,
     *     supported_channels: list<string>,
     *     capabilities: array<string, mixed>,
     *     credentials_configured: bool,
     *     configured_credential_keys: list<string>,
     *     health_status: string,
     *     last_health_check_at: ?string,
     *     last_health_message: ?string,
     * }
     */
    public function sanitizedSummary(): array
    {
        return [
            'id' => $this->id,
            'channel' => $this->channel,
            'provider_key' => $this->provider_key,
            'display_name' => $this->display_name,
            'is_enabled' => $this->is_enabled,
            'is_sandbox' => $this->is_sandbox,
            'provider_account_ref' => $this->provider_account_ref,
            'sender_identity' => $this->sender_identity,
            'supported_channels' => array_values(array_filter(
                is_array($this->supported_channels) ? $this->supported_channels : [$this->channel],
                static fn (string $v): bool => $v !== '',
            )),
            'capabilities' => is_array($this->capabilities) ? $this->capabilities : [],
            'credentials_configured' => $this->hasCredentialsConfigured(),
            'configured_credential_keys' => $this->configuredCredentialKeys(),
            'health_status' => $this->health_status,
            'last_health_check_at' => $this->last_health_check_at?->toIso8601String(),
            'last_health_message' => $this->last_health_message,
        ];
    }
}
