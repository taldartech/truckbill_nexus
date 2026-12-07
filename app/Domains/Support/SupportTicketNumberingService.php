<?php

declare(strict_types=1);

namespace App\Domains\Support;

use App\Models\Support\SupportSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Platform-global concurrent-safe ticket numbering (TB-SUP-######).
 */
final class SupportTicketNumberingService
{
    public function allocateNext(): string
    {
        return DB::transaction(function (): string {
            $settings = SupportSetting::query()->lockForUpdate()->first();
            if ($settings === null) {
                $settings = SupportSetting::query()->create([
                    'id' => (string) Str::uuid(),
                    'next_ticket_sequence' => 1,
                    'sla_enabled' => false,
                ]);
                $settings = SupportSetting::query()->whereKey($settings->id)->lockForUpdate()->firstOrFail();
            }

            $sequence = (int) $settings->next_ticket_sequence;
            $settings->forceFill(['next_ticket_sequence' => $sequence + 1])->save();

            return sprintf('TB-SUP-%06d', $sequence);
        });
    }
}
