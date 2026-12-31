<?php

declare(strict_types=1);

namespace App\Domains\WhatsApp;

/**
 * Credentials and identifiers for one WhatsApp sender.
 */
final readonly class WhatsAppAccount
{
    public function __construct(
        public string $phoneNumberId,
        public string $businessAccountId,
        #[\SensitiveParameter]
        public string $accessToken,
    ) {}
}
