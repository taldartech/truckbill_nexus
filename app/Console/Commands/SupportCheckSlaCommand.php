<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Support\SupportSlaBreachService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('support:check-sla')]
#[Description('Detect approaching and overdue Support SLA deadlines and enqueue escalation notifications')]
class SupportCheckSlaCommand extends Command
{
    public function handle(SupportSlaBreachService $breaches): int
    {
        $result = $breaches->run();

        if ($result['skipped']) {
            $this->warn('Support SLA check skipped — another run holds the overlap lock.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Support SLA check — approaching:%d first_response_overdue:%d resolution_overdue:%d escalated:%d',
            $result['approaching'],
            $result['first_response_overdue'],
            $result['resolution_overdue'],
            $result['escalated'],
        ));

        return self::SUCCESS;
    }
}
