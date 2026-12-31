<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Crm\LegacyLeadMigration\LegacyLeadMigrationRunner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('crm:migrate-legacy-leads
    {--dry-run : Preview the migration without writing Nexus leads}
    {--apply : Write mapped leads into Nexus}
    {--force : Skip the apply confirmation prompt}
    {--limit= : Process at most this many source leads}
    {--resume : Continue an interrupted apply from the last checkpoint}
    {--verify : Reconcile migrated leads against the legacy source}')]
#[Description('Migrate TruckBill Admin CRM leads into Nexus. Default is a dry run.')]
final class CrmMigrateLegacyLeadsCommand extends Command
{
    public function handle(LegacyLeadMigrationRunner $runner): int
    {
        $apply = (bool) $this->option('apply');
        $verify = (bool) $this->option('verify');
        $dryRun = (bool) $this->option('dry-run');

        if (($apply && $dryRun) || ($apply && $verify) || ($dryRun && $verify)) {
            $this->error('Pass only one of --dry-run, --apply, or --verify.');

            return self::FAILURE;
        }

        $mode = $verify ? 'verify' : ($apply ? 'apply' : 'dry-run');

        if ($mode === 'apply' && ! (bool) $this->option('force')) {
            if (! $this->confirm('Write mapped legacy leads into Nexus? Existing Nexus leads will not be overwritten.')) {
                $this->warn('Migration cancelled. No Nexus leads were written.');

                return self::FAILURE;
            }
        }

        $limitOption = $this->option('limit');
        $limit = is_numeric($limitOption) ? max(1, (int) $limitOption) : null;

        try {
            $result = $runner->run($mode, (bool) $this->option('resume'), $limit);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $summary = $result['summary'];
        $counts = $summary['counts'];

        $this->info($mode === 'dry-run'
            ? 'Dry-run: no Nexus leads were written.'
            : ($mode === 'verify' ? 'Verification completed.' : 'Legacy lead migration applied.'));

        $this->table(
            ['Metric', 'Count'],
            [
                ['Total legacy leads', (string) $counts['total_legacy_leads']],
                [$mode === 'apply' ? 'Successfully migrated' : 'Would migrate', (string) ($mode === 'apply' ? $counts['successfully_migrated'] : $counts['would_migrate'])],
                ['Already migrated', (string) $counts['already_migrated']],
                ['Potential duplicates requiring review', (string) $counts['duplicates_requiring_review']],
                ['Failed validation', (string) $counts['failed_validation']],
                ['Follow-ups migrated', (string) $counts['follow_ups_migrated']],
                ['Notes migrated', (string) $counts['notes_migrated']],
                ['Activities migrated', (string) $counts['activities_migrated']],
                ['Verified', (string) $counts['verified']],
                ['Verification mismatches', (string) $counts['verification_mismatches']],
                ['Elapsed seconds', (string) $summary['elapsed_seconds']],
            ],
        );

        $this->line('Status counts: '.json_encode($summary['status_counts'], JSON_UNESCAPED_SLASHES));
        $this->line('Executive allocation: '.json_encode($summary['executive_counts'], JSON_UNESCAPED_SLASHES));
        $this->info('Report: '.$result['report']['summary_path']);
        $this->info('Exceptions: '.$result['report']['exceptions_path']);

        return ((int) $counts['failed_validation'] > 0 || (int) $counts['verification_mismatches'] > 0)
            ? self::FAILURE
            : self::SUCCESS;
    }
}
