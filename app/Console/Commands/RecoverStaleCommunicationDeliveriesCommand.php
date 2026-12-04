<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Communications\CommunicationRecoveryService;
use Illuminate\Console\Command;

final class RecoverStaleCommunicationDeliveriesCommand extends Command
{
    protected $signature = 'communications:recover-stale-processing {--minutes= : Override stale threshold minutes}';

    protected $description = 'Recover stale processing communication deliveries safely into reconciliation_required or settled state';

    public function handle(CommunicationRecoveryService $recovery): int
    {
        $minutesOption = $this->option('minutes');
        $minutes = is_string($minutesOption) && ctype_digit($minutesOption) ? (int) $minutesOption : null;
        $count = $recovery->recoverStaleProcessing($minutes);

        $this->info('Recovered '.$count.' stale communication delivery record(s).');

        return self::SUCCESS;
    }
}
