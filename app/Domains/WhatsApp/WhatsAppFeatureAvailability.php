<?php

declare(strict_types=1);

namespace App\Domains\WhatsApp;

/**
 * Single source of truth for WhatsApp visibility.
 * UI, routes and sending all consult this — do not read WHATSAPP_ENABLED elsewhere.
 */
final class WhatsAppFeatureAvailability
{
    public function moduleEnabled(): bool
    {
        return (bool) config('whatsapp.enabled', false);
    }

    public function customerMessagesEnabled(): bool
    {
        return $this->moduleEnabled() && (bool) config('whatsapp.customer_messages_enabled', false);
    }

    public function ensureModuleEnabled(): void
    {
        if (! $this->moduleEnabled()) {
            abort(404);
        }
    }
}
