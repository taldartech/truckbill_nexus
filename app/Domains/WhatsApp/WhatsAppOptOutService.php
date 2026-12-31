<?php

declare(strict_types=1);

namespace App\Domains\WhatsApp;

use App\Models\WhatsAppOptOut;

/**
 * Honours STOP requests. An opt-out covers every message from the shared TruckBill
 * number, whichever company asked for it to be sent.
 */
final class WhatsAppOptOutService
{
    private const STOP_WORDS = ['stop', 'stop all', 'stopall', 'unsubscribe', 'opt out', 'opt-out', 'optout'];

    private const START_WORDS = ['start', 'unstop', 'opt in', 'opt-in', 'optin'];

    public function isOptedOut(string $normalizedPhone): bool
    {
        return WhatsAppOptOut::query()
            ->where('phone_hash', WhatsAppPhoneNumber::hash($normalizedPhone))
            ->whereNotNull('opted_out_at')
            ->exists();
    }

    /**
     * @return 'opt_out'|'opt_in'|null
     */
    public function actionFor(?string $text): ?string
    {
        $word = trim(mb_strtolower((string) $text), " \t\n\r.!\"'");

        return match (true) {
            in_array($word, self::STOP_WORDS, true) => 'opt_out',
            in_array($word, self::START_WORDS, true) => 'opt_in',
            default => null,
        };
    }

    /**
     * @param  'opt_out'|'opt_in'  $action
     */
    public function record(string $phoneHash, string $maskedPhone, string $action, string $source): void
    {
        if ($action === 'opt_in') {
            WhatsAppOptOut::query()
                ->where('phone_hash', $phoneHash)
                ->update(['opted_out_at' => null, 'opted_in_at' => now(), 'source' => $source, 'updated_at' => now()]);

            return;
        }

        WhatsAppOptOut::query()->updateOrCreate(
            ['phone_hash' => $phoneHash],
            ['masked_phone' => $maskedPhone, 'source' => $source, 'opted_out_at' => now()],
        );
    }
}
