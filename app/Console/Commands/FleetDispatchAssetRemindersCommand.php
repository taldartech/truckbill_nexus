<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\OwnFleetAssets\Reminders\FleetAssetReminderDispatcher;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Company;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fleet:dispatch-asset-reminders')]
#[Description('Dispatch idempotent vehicle document, service and low-stock fleet reminders')]
class FleetDispatchAssetRemindersCommand extends Command
{
    public function handle(FleetAssetReminderDispatcher $dispatcher, CompanyCapabilityResolver $capabilities): int
    {
        $totals = ['documents' => 0, 'services' => 0, 'low_stock' => 0, 'companies' => 0];

        Company::query()
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->chunkById(50, function ($companies) use ($dispatcher, $capabilities, &$totals): void {
                foreach ($companies as $company) {
                    if (! $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_LR)) {
                        continue;
                    }

                    $result = $dispatcher->dispatchForCompany($company);
                    $totals['documents'] += $result['documents'];
                    $totals['services'] += $result['services'];
                    $totals['low_stock'] += $result['low_stock'];
                    $totals['companies']++;
                }
            });

        $this->info(sprintf(
            'Fleet reminders — companies:%d documents:%d services:%d low_stock:%d',
            $totals['companies'],
            $totals['documents'],
            $totals['services'],
            $totals['low_stock'],
        ));

        return self::SUCCESS;
    }
}
