<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\OwnFleet\Toll\TripTollAutoSync;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ulip:sync-trip-tolls')]
#[Description('Queue FASTAG_01 toll crossing fetches for active OwnFleet trips when automatic sync is approved')]
class UlipSyncTripTollsCommand extends Command
{
    public function handle(TripTollAutoSync $autoSync): int
    {
        if (! $autoSync->enabled()) {
            $this->info('Automatic toll transaction sync is disabled.');

            return self::SUCCESS;
        }

        $this->info('Queued vehicles: '.$autoSync->dispatchDue());

        return self::SUCCESS;
    }
}
