<?php

declare(strict_types=1);

namespace App\Domains\Communications;

use App\Domains\Communications\Contracts\CommunicationProvider;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Providers\EmailCommunicationProvider;
use App\Domains\Communications\Providers\HttpSmsCommunicationProvider;
use App\Domains\Communications\Providers\MetaWhatsAppCommunicationProvider;
use App\Domains\Communications\Providers\SandboxSmsCommunicationProvider;
use App\Domains\Communications\Providers\SandboxWhatsAppCommunicationProvider;
use App\Domains\Communications\Providers\UnavailableCommunicationProvider;
use App\Models\CommunicationProviderConfig;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Testing\Fakes\MailFake;
use InvalidArgumentException;

/**
 * Environment-safe communication provider registry.
 * Never selects sandbox SMS or WhatsApp providers in production or staging.
 */
final class CommunicationProviderRegistry
{
    public function forChannel(CommunicationChannel|string $channel): CommunicationProvider
    {
        $resolved = $this->normalizeChannel($channel);

        return match ($resolved) {
            CommunicationChannel::Email => $this->resolveEmailProvider(),
            CommunicationChannel::Sms => $this->resolveSmsProvider(),
            CommunicationChannel::WhatsApp => $this->resolveWhatsAppProvider(),
            CommunicationChannel::InApp => throw new InvalidArgumentException('In-app notifications do not use an external provider.'),
        };
    }

    /**
     * @return array{available: bool, provider_key: string, is_sandbox: bool, reason: ?string}
     */
    public function channelAvailability(CommunicationChannel|string $channel): array
    {
        $resolved = $this->normalizeChannel($channel);
        if ($resolved === CommunicationChannel::InApp) {
            return [
                'available' => true,
                'provider_key' => 'in_app',
                'is_sandbox' => false,
                'reason' => null,
            ];
        }

        $provider = $this->forChannel($resolved);
        if ($provider instanceof UnavailableCommunicationProvider) {
            return [
                'available' => false,
                'provider_key' => 'unavailable',
                'is_sandbox' => false,
                'reason' => $provider->reason(),
            ];
        }

        return match (true) {
            $provider instanceof EmailCommunicationProvider => [
                'available' => true,
                'provider_key' => 'laravel_mail',
                'is_sandbox' => false,
                'reason' => null,
            ],
            $provider instanceof HttpSmsCommunicationProvider => [
                'available' => true,
                'provider_key' => 'http_sms',
                'is_sandbox' => false,
                'reason' => null,
            ],
            $provider instanceof MetaWhatsAppCommunicationProvider => [
                'available' => true,
                'provider_key' => 'meta_whatsapp',
                'is_sandbox' => false,
                'reason' => null,
            ],
            $provider instanceof SandboxSmsCommunicationProvider => [
                'available' => true,
                'provider_key' => 'sandbox_sms',
                'is_sandbox' => true,
                'reason' => null,
            ],
            $provider instanceof SandboxWhatsAppCommunicationProvider => [
                'available' => true,
                'provider_key' => 'sandbox_whatsapp',
                'is_sandbox' => true,
                'reason' => null,
            ],
            default => [
                'available' => false,
                'provider_key' => 'unavailable',
                'is_sandbox' => false,
                'reason' => 'Unsupported provider state.',
            ],
        };
    }

    public function sandboxAllowed(): bool
    {
        if (app()->environment('production', 'staging')) {
            return false;
        }

        if (app()->environment('testing')) {
            return true;
        }

        return app()->environment('local') && (bool) config('communications.allow_sandbox', false);
    }

    private function normalizeChannel(CommunicationChannel|string $channel): CommunicationChannel
    {
        if ($channel instanceof CommunicationChannel) {
            return $channel;
        }

        $parsed = CommunicationChannel::tryFrom($channel);
        if ($parsed === null) {
            throw new InvalidArgumentException('Unknown communication channel: '.$channel);
        }

        return $parsed;
    }

    private function resolveEmailProvider(): CommunicationProvider
    {
        $dbConfig = $this->findConfig('laravel_mail');
        if ($dbConfig !== null && ! $dbConfig->is_enabled) {
            return new UnavailableCommunicationProvider(
                CommunicationChannel::Email,
                'Email provider is disabled in platform communication configuration.',
            );
        }

        if (Mail::getFacadeRoot() instanceof MailFake || app()->environment('testing')) {
            return new EmailCommunicationProvider;
        }

        $mailer = strtolower((string) config('mail.default', 'log'));
        if (app()->environment('production', 'staging') && in_array($mailer, ['log', 'array', ''], true)) {
            return new UnavailableCommunicationProvider(
                CommunicationChannel::Email,
                'Production email mailer is not configured (current mailer: '.$mailer.').',
            );
        }

        return new EmailCommunicationProvider;
    }

    private function resolveSmsProvider(): CommunicationProvider
    {
        $dbHttp = $this->findConfig('http_sms');
        $creds = is_array($dbHttp?->credentials_encrypted) ? $dbHttp->credentials_encrypted : [];

        $httpEnabled = $dbHttp !== null
            ? $dbHttp->is_enabled
            : (bool) config('communications.providers.http_sms.enabled', false);

        $endpoint = trim((string) ($creds['endpoint'] ?? config('communications.providers.http_sms.endpoint', '')));
        $apiKey = trim((string) ($creds['api_key'] ?? config('communications.providers.http_sms.api_key', '')));
        $senderId = trim((string) (($dbHttp !== null ? $dbHttp->sender_identity : null) ?? $creds['sender_id'] ?? config('communications.providers.http_sms.sender_id', '')));
        $accountRef = trim((string) (($dbHttp !== null ? $dbHttp->provider_account_ref : null) ?? config('communications.providers.http_sms.account_ref', 'http_sms_default')));

        if ($httpEnabled && $endpoint !== '' && $apiKey !== '' && $senderId !== '') {
            return new HttpSmsCommunicationProvider(
                endpoint: $endpoint,
                apiKey: $apiKey,
                senderId: $senderId,
                accountRef: $accountRef !== '' ? $accountRef : 'http_sms_default',
            );
        }

        if ($this->sandboxAllowed()) {
            $dbSandbox = $this->findConfig('sandbox_sms');
            if ($dbSandbox === null || $dbSandbox->is_enabled) {
                return new SandboxSmsCommunicationProvider;
            }
        }

        return new UnavailableCommunicationProvider(
            CommunicationChannel::Sms,
            'Live SMS provider is not configured for this environment.',
        );
    }

    private function resolveWhatsAppProvider(): CommunicationProvider
    {
        $dbMeta = $this->findConfig('meta_whatsapp');
        $creds = is_array($dbMeta?->credentials_encrypted) ? $dbMeta->credentials_encrypted : [];

        $metaEnabled = $dbMeta !== null
            ? $dbMeta->is_enabled
            : (bool) config('communications.providers.meta_whatsapp.enabled', false);

        $baseUrl = trim((string) ($creds['graph_base_url'] ?? config('communications.providers.meta_whatsapp.graph_base_url', 'https://graph.facebook.com/v21.0')));
        $phoneNumberId = trim((string) ($creds['phone_number_id'] ?? ($dbMeta !== null ? $dbMeta->provider_account_ref : null) ?? config('communications.providers.meta_whatsapp.phone_number_id', '')));
        $accessToken = trim((string) ($creds['access_token'] ?? config('communications.providers.meta_whatsapp.access_token', '')));

        if ($metaEnabled && $baseUrl !== '' && $phoneNumberId !== '' && $accessToken !== '') {
            return new MetaWhatsAppCommunicationProvider(
                graphBaseUrl: $baseUrl,
                phoneNumberId: $phoneNumberId,
                accessToken: $accessToken,
            );
        }

        if ($this->sandboxAllowed()) {
            $dbSandbox = $this->findConfig('sandbox_whatsapp');
            if ($dbSandbox === null || $dbSandbox->is_enabled) {
                return new SandboxWhatsAppCommunicationProvider;
            }
        }

        return new UnavailableCommunicationProvider(
            CommunicationChannel::WhatsApp,
            'Live WhatsApp Cloud API provider is not configured for this environment.',
        );
    }

    private function findConfig(string $providerKey): ?CommunicationProviderConfig
    {
        if (! Schema::hasTable('communication_provider_configs')) {
            return null;
        }

        return CommunicationProviderConfig::query()
            ->where('provider_key', $providerKey)
            ->first();
    }
}
