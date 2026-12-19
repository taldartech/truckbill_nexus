<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Ulip\UlipApiRequest;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('ulip:archive-audit-logs {--dry-run : Report candidates without mutating rows} {--purge-archived : Hard-delete only rows already archived past retention (never younger)}')]
#[Description('Enforce ULIP transaction-log retention: archive metadata older than the configured minimum (≥365 days); never purge younger rows')]
class UlipArchiveAuditLogsCommand extends Command
{
    public function handle(): int
    {
        $retentionDays = max(365, (int) config('ulip.audit_retention_days', 365));
        $cutoff = now()->subDays($retentionDays);
        $dryRun = (bool) $this->option('dry-run');
        $purgeArchived = (bool) $this->option('purge-archived');

        if (! (bool) config('ulip.audit_archive_enabled', true) && ! $dryRun) {
            $this->warn('ULIP audit archive is disabled by configuration.');

            return self::SUCCESS;
        }

        $archivable = UlipApiRequest::query()
            ->whereNull('archived_at')
            ->where('requested_at', '<', $cutoff)
            ->count();

        $this->info("Retention floor: {$retentionDays} days (cutoff {$cutoff->toIso8601String()}).");
        $this->info("Archivable rows: {$archivable}.");

        if ($dryRun) {
            return self::SUCCESS;
        }

        $archived = 0;
        UlipApiRequest::query()
            ->whereNull('archived_at')
            ->where('requested_at', '<', $cutoff)
            ->orderBy('requested_at')
            ->chunkById(500, function ($rows) use (&$archived): void {
                foreach ($rows as $row) {
                    $row->forceFill(['archived_at' => now()])->save();
                    $archived++;
                }
            });

        $this->info("Archived rows: {$archived}.");

        if ($purgeArchived) {
            // Hard-delete only previously archived rows that remain past retention.
            // Younger / non-archived rows are never deleted.
            $purged = UlipApiRequest::query()
                ->whereNotNull('archived_at')
                ->where('requested_at', '<', $cutoff)
                ->where('archived_at', '<', $cutoff)
                ->delete();

            $this->info("Purged archived rows past retention: {$purged}.");
        }

        $youngerProtected = UlipApiRequest::query()
            ->where('requested_at', '>=', $cutoff)
            ->count();
        $this->info("Rows inside retention window (protected): {$youngerProtected}.");

        $this->recordRetentionTableComment($retentionDays);

        return self::SUCCESS;
    }

    private function recordRetentionTableComment(int $retentionDays): void
    {
        $comment = 'ULIP transaction metadata; retain ≥ '.$retentionDays.' days per ULIP SOP';
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::statement("COMMENT ON TABLE ulip_api_requests IS '{$comment}'");

            return;
        }

        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE ulip_api_requests COMMENT = '{$comment}'");
        }
    }
}
