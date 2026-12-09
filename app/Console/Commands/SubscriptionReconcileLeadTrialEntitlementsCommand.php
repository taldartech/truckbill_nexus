<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Subscription\Lifecycle\LeadTrialEntitlementSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('subscription:reconcile-lead-trial-entitlements {--dry-run : Preview changes without writing} {--apply : Apply synchronization (mutually exclusive with dry-run default)} {--json= : Optional path to write the JSON report}')]
#[Description('Synchronize active trial trialed_modules with CRM Lead Interested Products')]
final class SubscriptionReconcileLeadTrialEntitlementsCommand extends Command
{
    public function handle(LeadTrialEntitlementSyncService $sync): int
    {
        $apply = (bool) $this->option('apply');
        $dryRun = ! $apply || (bool) $this->option('dry-run');

        if ($apply && (bool) $this->option('dry-run')) {
            $this->error('Pass either --dry-run (default) or --apply, not both.');

            return self::FAILURE;
        }

        // Default behaviour is dry-run unless --apply is explicit.
        if (! $apply) {
            $dryRun = true;
        }

        $result = $sync->reconcileActiveTrials(dryRun: $dryRun);

        $this->info($dryRun
            ? 'Dry-run: no trial records were modified.'
            : 'Applied lead-based trial entitlement reconciliation.');

        $this->table(
            ['Metric', 'Count'],
            [
                ['Reviewed active trials', (string) $result['reviewed']],
                [$dryRun ? 'Would sync' : 'Synced', (string) $result['synced']],
                ['Skipped (paid / inactive)', (string) $result['skipped_paid']],
                ['Flagged for review', (string) count($result['flagged'])],
            ],
        );

        if ($result['flagged'] !== []) {
            $this->warn('Flagged trials (missing Lead, empty products, or ambiguous association):');
            foreach ($result['flagged'] as $row) {
                $encoded = json_encode($row, JSON_UNESCAPED_SLASHES);
                $this->line(is_string($encoded) ? $encoded : '');
            }
        }

        $jsonPath = $this->option('json');
        if (is_string($jsonPath) && $jsonPath !== '') {
            File::put($jsonPath, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
            $this->info("Wrote report to {$jsonPath}");
        }

        return self::SUCCESS;
    }
}
