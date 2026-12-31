<?php

declare(strict_types=1);

namespace App\Domains\WhatsApp;

/**
 * Chooses the WhatsApp sender. Only the TruckBill account exists today;
 * customer-owned accounts can be resolved here later without changing callers.
 */
final class WhatsAppAccountResolver
{
    public function platform(): ?WhatsAppAccount
    {
        $phoneNumberId = trim((string) config('whatsapp.phone_number_id'));
        $businessAccountId = trim((string) config('whatsapp.business_account_id'));
        $accessToken = trim((string) config('whatsapp.access_token'));

        if ($phoneNumberId === '' || $businessAccountId === '' || $accessToken === '') {
            return null;
        }

        return new WhatsAppAccount($phoneNumberId, $businessAccountId, $accessToken);
    }
}
