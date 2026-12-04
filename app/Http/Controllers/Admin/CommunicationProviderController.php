<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Communications\CommunicationProviderRegistry;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Controller;
use App\Models\CommunicationProviderConfig;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class CommunicationProviderController extends Controller
{
    public function __construct(
        private readonly InternalAuthorization $internalAuth,
        private readonly CommunicationProviderRegistry $registry = new CommunicationProviderRegistry,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->internalAuth->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_SETTINGS_MANAGE,
            PermissionCodes::INTERNAL_SETTINGS_VIEW,
        ]);

        $canManage = $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_SETTINGS_MANAGE);
        $this->ensureDefaultDefinitions();

        $providers = CommunicationProviderConfig::query()
            ->orderBy('channel')
            ->orderBy('is_sandbox')
            ->orderBy('provider_key')
            ->get()
            ->map(function (CommunicationProviderConfig $row) use ($canManage): array {
                return [
                    ...$row->sanitizedSummary(),
                    'update_url' => $canManage ? route('admin.communication-providers.update', $row->provider_key) : null,
                    'health_url' => $canManage ? route('admin.communication-providers.health', $row->provider_key) : null,
                ];
            })
            ->values();

        $channelStatus = [
            CommunicationChannel::Email->value => $this->registry->channelAvailability(CommunicationChannel::Email),
            CommunicationChannel::Sms->value => $this->registry->channelAvailability(CommunicationChannel::Sms),
            CommunicationChannel::WhatsApp->value => $this->registry->channelAvailability(CommunicationChannel::WhatsApp),
        ];

        return Inertia::render('admin/communication-providers/index', [
            'canManage' => $canManage,
            'environment' => app()->environment(),
            'sandboxAllowed' => $this->registry->sandboxAllowed(),
            'channelStatus' => $channelStatus,
            'providers' => $providers,
        ]);
    }

    public function update(Request $request, string $providerKey): RedirectResponse
    {
        $actor = $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SETTINGS_MANAGE);
        $this->ensureDefaultDefinitions();

        $provider = CommunicationProviderConfig::query()
            ->where('provider_key', $providerKey)
            ->firstOrFail();

        $validated = $request->validate([
            'is_enabled' => ['required', 'boolean'],
            'provider_account_ref' => ['nullable', 'string', 'max:191'],
            'sender_identity' => ['nullable', 'string', 'max:191'],
            'supported_channels' => ['nullable', 'array'],
            'supported_channels.*' => ['string', Rule::in(['email', 'sms', 'whatsapp'])],
            'capabilities' => ['nullable', 'array'],
            'credentials' => ['nullable', 'array'],
            'credentials.*' => ['nullable', 'string', 'max:1024'],
        ]);

        if ($provider->is_sandbox && (bool) $validated['is_enabled'] && ! $this->registry->sandboxAllowed()) {
            throw ValidationException::withMessages([
                'is_enabled' => 'Sandbox communication providers cannot be enabled in the '.app()->environment().' environment.',
            ]);
        }

        $before = $provider->sanitizedSummary();
        $existingCreds = is_array($provider->credentials_encrypted) ? $provider->credentials_encrypted : [];
        $updatedKeys = [];

        $allowedCredentialKeys = match ($provider->provider_key) {
            'http_sms' => ['endpoint', 'api_key', 'sender_id', 'webhook_secret'],
            'meta_whatsapp' => ['graph_base_url', 'phone_number_id', 'access_token', 'app_secret'],
            'laravel_mail' => ['webhook_secret'],
            default => [],
        };

        $incomingCreds = is_array($validated['credentials'] ?? null) ? $validated['credentials'] : [];
        foreach ($allowedCredentialKeys as $key) {
            if (! array_key_exists($key, $incomingCreds)) {
                continue;
            }
            $value = trim((string) ($incomingCreds[$key] ?? ''));
            if ($value !== '') {
                $existingCreds[$key] = $value;
                $updatedKeys[] = $key;
            }
        }

        $provider->update([
            'is_enabled' => (bool) $validated['is_enabled'],
            'provider_account_ref' => ($validated['provider_account_ref'] ?? null) ?: $provider->provider_account_ref,
            'sender_identity' => ($validated['sender_identity'] ?? null) ?: $provider->sender_identity,
            'supported_channels' => $validated['supported_channels'] ?? $provider->supported_channels,
            'capabilities' => $validated['capabilities'] ?? $provider->capabilities,
            'credentials_encrypted' => $existingCreds,
            'health_status' => $this->computeHealthStatus($provider->provider_key, (bool) $validated['is_enabled'], $existingCreds, $validated['sender_identity'] ?? $provider->sender_identity, $validated['provider_account_ref'] ?? $provider->provider_account_ref),
            'updated_by_user_id' => $actor->id,
        ]);

        $after = $provider->fresh()?->sanitizedSummary() ?? [];
        $after['credential_keys_updated'] = $updatedKeys;

        $previousContext = TenantContextHolder::get();
        TenantContextHolder::set(new TenantContext(isInternal: true));

        try {
            $this->audit->write(
                AuditAction::Updated,
                'communication_provider_config',
                $provider->id,
                remark: 'Updated communication provider configuration: '.$provider->provider_key,
                before: $before,
                after: $after,
            );
        } finally {
            if ($previousContext !== null) {
                TenantContextHolder::set($previousContext);
            } else {
                TenantContextHolder::clear();
            }
        }

        return redirect()
            ->route('admin.communication-providers.index')
            ->with('success', 'Communication provider configuration saved.');
    }

    public function checkHealth(Request $request, string $providerKey): RedirectResponse
    {
        $actor = $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SETTINGS_MANAGE);
        $this->ensureDefaultDefinitions();

        $provider = CommunicationProviderConfig::query()
            ->where('provider_key', $providerKey)
            ->firstOrFail();

        $creds = is_array($provider->credentials_encrypted) ? $provider->credentials_encrypted : [];
        $status = $this->computeHealthStatus(
            $provider->provider_key,
            $provider->is_enabled,
            $creds,
            $provider->sender_identity,
            $provider->provider_account_ref,
        );

        $channelAvail = $this->registry->channelAvailability($provider->channel);
        $message = match ($status) {
            'healthy' => 'Configuration complete (active provider: '.$channelAvail['provider_key'].').',
            'disabled' => 'Provider is disabled.',
            'blocked' => 'Blocked in '.app()->environment().' environment.',
            default => $channelAvail['reason'] ?? 'Required provider credentials or sender identity are missing.',
        };

        $provider->update([
            'health_status' => $status,
            'last_health_check_at' => now(),
            'last_health_message' => $message,
            'updated_by_user_id' => $actor->id,
        ]);

        return redirect()
            ->route('admin.communication-providers.index')
            ->with('success', 'Provider configuration health refreshed.');
    }

    /**
     * @param  array<string, string>  $creds
     */
    private function computeHealthStatus(
        string $providerKey,
        bool $isEnabled,
        array $creds,
        ?string $senderIdentity,
        ?string $accountRef,
    ): string {
        if (in_array($providerKey, ['sandbox_sms', 'sandbox_whatsapp'], true)) {
            if (! $this->registry->sandboxAllowed()) {
                return 'blocked';
            }

            return $isEnabled ? 'healthy' : 'disabled';
        }

        if (! $isEnabled) {
            return 'disabled';
        }

        if ($providerKey === 'laravel_mail') {
            $mailer = strtolower((string) config('mail.default', 'log'));
            if (app()->environment('production', 'staging') && in_array($mailer, ['log', 'array', ''], true)) {
                return 'unconfigured';
            }

            return 'healthy';
        }

        if ($providerKey === 'http_sms') {
            $endpoint = trim((string) ($creds['endpoint'] ?? config('communications.providers.http_sms.endpoint', '')));
            $apiKey = trim((string) ($creds['api_key'] ?? config('communications.providers.http_sms.api_key', '')));
            $sender = trim((string) ($senderIdentity ?? $creds['sender_id'] ?? config('communications.providers.http_sms.sender_id', '')));

            return ($endpoint !== '' && $apiKey !== '' && $sender !== '') ? 'healthy' : 'unconfigured';
        }

        if ($providerKey === 'meta_whatsapp') {
            $phoneId = trim((string) ($creds['phone_number_id'] ?? $accountRef ?? config('communications.providers.meta_whatsapp.phone_number_id', '')));
            $token = trim((string) ($creds['access_token'] ?? config('communications.providers.meta_whatsapp.access_token', '')));

            return ($phoneId !== '' && $token !== '') ? 'healthy' : 'unconfigured';
        }

        return 'unconfigured';
    }

    private function ensureDefaultDefinitions(): void
    {
        $defaults = [
            [
                'channel' => CommunicationChannel::Email->value,
                'provider_key' => 'laravel_mail',
                'display_name' => 'Laravel Mail (SMTP / SES / Postmark)',
                'is_enabled' => ! app()->environment('production', 'staging') || ! in_array((string) config('mail.default', 'log'), ['log', 'array', ''], true),
                'is_sandbox' => false,
                'provider_account_ref' => (string) config('communications.providers.laravel_mail.account_ref', 'default_mailer'),
                'sender_identity' => (string) config('mail.from.address', ''),
                'supported_channels' => ['email'],
                'capabilities' => ['attachments' => true, 'html' => true, 'webhooks' => true],
                'health_status' => app()->environment('production', 'staging') && in_array((string) config('mail.default', 'log'), ['log', 'array', ''], true) ? 'unconfigured' : 'healthy',
            ],
            [
                'channel' => CommunicationChannel::Sms->value,
                'provider_key' => 'http_sms',
                'display_name' => 'HTTP SMS Gateway (DLT)',
                'is_enabled' => (bool) config('communications.providers.http_sms.enabled', false),
                'is_sandbox' => false,
                'provider_account_ref' => (string) config('communications.providers.http_sms.account_ref', 'http_sms_default'),
                'sender_identity' => (string) config('communications.providers.http_sms.sender_id', ''),
                'supported_channels' => ['sms'],
                'capabilities' => ['dlt_templates' => true, 'delivery_callbacks' => true],
                'health_status' => 'unconfigured',
            ],
            [
                'channel' => CommunicationChannel::WhatsApp->value,
                'provider_key' => 'meta_whatsapp',
                'display_name' => 'Meta WhatsApp Cloud API',
                'is_enabled' => (bool) config('communications.providers.meta_whatsapp.enabled', false),
                'is_sandbox' => false,
                'provider_account_ref' => (string) config('communications.providers.meta_whatsapp.phone_number_id', ''),
                'sender_identity' => null,
                'supported_channels' => ['whatsapp'],
                'capabilities' => ['templates' => true, 'pdf_attachments' => true, 'delivery_callbacks' => true],
                'health_status' => 'unconfigured',
            ],
            [
                'channel' => CommunicationChannel::Sms->value,
                'provider_key' => 'sandbox_sms',
                'display_name' => 'Sandbox SMS Simulator (Non-Production Only)',
                'is_enabled' => $this->registry->sandboxAllowed(),
                'is_sandbox' => true,
                'provider_account_ref' => 'sandbox_sms',
                'sender_identity' => 'SANDBOX',
                'supported_channels' => ['sms'],
                'capabilities' => ['simulated' => true],
                'health_status' => $this->registry->sandboxAllowed() ? 'healthy' : 'blocked',
            ],
            [
                'channel' => CommunicationChannel::WhatsApp->value,
                'provider_key' => 'sandbox_whatsapp',
                'display_name' => 'Sandbox WhatsApp Simulator (Non-Production Only)',
                'is_enabled' => $this->registry->sandboxAllowed(),
                'is_sandbox' => true,
                'provider_account_ref' => 'sandbox_whatsapp',
                'sender_identity' => 'SANDBOX-WA',
                'supported_channels' => ['whatsapp'],
                'capabilities' => ['simulated' => true, 'pdf_attachments' => true],
                'health_status' => $this->registry->sandboxAllowed() ? 'healthy' : 'blocked',
            ],
        ];

        foreach ($defaults as $row) {
            CommunicationProviderConfig::query()->firstOrCreate(
                ['provider_key' => $row['provider_key']],
                $row,
            );
        }
    }
}
