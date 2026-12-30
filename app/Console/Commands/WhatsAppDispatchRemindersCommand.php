<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\WhatsApp\WhatsAppFeatureAvailability;
use App\Domains\WhatsApp\WhatsAppReminderDispatcher;
use App\Models\Company;
use App\Models\WhatsAppCompanySetting;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('whatsapp:dispatch-reminders')]
#[Description('Queue due WhatsApp reminders for companies that switched them on')]
class WhatsAppDispatchRemindersCommand extends Command
{
    public function handle(WhatsAppFeatureAvailability $availability, WhatsAppReminderDispatcher $reminders): int
    {
        if (! $availability->moduleEnabled()) {
            $this->info('WhatsApp is switched off.');

            return self::SUCCESS;
        }

        $count = 0;
        Company::query()
            ->whereNull('deactivated_at')
            ->whereIn('id', WhatsAppCompanySetting::query()
                ->where('alerts_enabled', true)
                ->orWhere('customer_messages_enabled', true)
                ->select('company_id'))
            ->chunkById(50, function ($companies) use ($reminders, &$count): void {
                foreach ($companies as $company) {
                    $reminders->dispatchForCompany($company);
                    $count++;
                }
            });

        $this->info('Checked WhatsApp reminders for '.$count.' companies.');

        return self::SUCCESS;
    }
}
