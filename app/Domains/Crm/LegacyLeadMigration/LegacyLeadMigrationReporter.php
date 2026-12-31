<?php

declare(strict_types=1);

namespace App\Domains\Crm\LegacyLeadMigration;

use Illuminate\Support\Facades\Storage;

/**
 * Collects migration metrics and writes private reports.
 */
final class LegacyLeadMigrationReporter
{
    /** @var array<string, int> */
    private array $counts = [
        'total_legacy_leads' => 0,
        'successfully_migrated' => 0,
        'would_migrate' => 0,
        'already_migrated' => 0,
        'duplicates_requiring_review' => 0,
        'failed_validation' => 0,
        'follow_ups_migrated' => 0,
        'notes_migrated' => 0,
        'activities_migrated' => 0,
        'invitations_preserved' => 0,
        'verified' => 0,
        'verification_mismatches' => 0,
    ];

    /** @var array<string, int> */
    private array $statusCounts = [];

    /** @var array<string, int> */
    private array $executiveCounts = [];

    /** @var list<array{legacy_lead_id: int, reason_code: string, reason: string, nexus_lead_id: string|null}> */
    private array $exceptions = [];

    /** @var list<string> */
    private array $unmappedStatuses = [];

    /** @var list<string> */
    private array $unmappedUsers = [];

    /** @var list<string> */
    private array $missingMasters = [];

    public function setTotal(int $total): void
    {
        $this->counts['total_legacy_leads'] = $total;
    }

    public function increment(string $key, int $by = 1): void
    {
        $this->counts[$key] = ($this->counts[$key] ?? 0) + $by;
    }

    public function addStatus(string $status): void
    {
        $this->statusCounts[$status] = ($this->statusCounts[$status] ?? 0) + 1;
    }

    public function addExecutive(?int $userId): void
    {
        $key = $userId === null ? 'unassigned' : 'user:'.$userId;
        $this->executiveCounts[$key] = ($this->executiveCounts[$key] ?? 0) + 1;
    }

    public function addException(int $legacyLeadId, string $code, string $reason, ?string $nexusLeadId = null): void
    {
        $this->exceptions[] = [
            'legacy_lead_id' => $legacyLeadId,
            'reason_code' => $code,
            'reason' => $reason,
            'nexus_lead_id' => $nexusLeadId,
        ];

        if ($code === 'unmapped_status' && ! in_array($reason, $this->unmappedStatuses, true)) {
            $this->unmappedStatuses[] = $reason;
        }

        if ($code === 'unmapped_executive' && ! in_array((string) $legacyLeadId, $this->unmappedUsers, true)) {
            $this->unmappedUsers[] = (string) $legacyLeadId;
        }
    }

    public function addMissingMaster(string $reference): void
    {
        if (! in_array($reference, $this->missingMasters, true)) {
            $this->missingMasters[] = $reference;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(string $mode, float $elapsedSeconds): array
    {
        return [
            'mode' => $mode,
            'counts' => $this->counts,
            'status_counts' => $this->statusCounts,
            'executive_counts' => $this->executiveCounts,
            'unmapped_statuses' => $this->unmappedStatuses,
            'unmapped_users' => $this->unmappedUsers,
            'missing_master_references' => $this->missingMasters,
            'exception_count' => count($this->exceptions),
            'elapsed_seconds' => round($elapsedSeconds, 3),
        ];
    }

    /**
     * @return array{directory: string, summary_path: string, exceptions_path: string}
     */
    public function write(string $runId, string $mode, float $elapsedSeconds): array
    {
        $directory = trim((string) config('crm_legacy_lead_migration.report_directory'), '/').'/'.$runId;
        $disk = Storage::disk('local');
        $disk->makeDirectory($directory);

        $summaryPath = $directory.'/summary.json';
        $exceptionsPath = $directory.'/exceptions.csv';

        $disk->put($summaryPath, json_encode($this->summary($mode, $elapsedSeconds), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        $disk->put($exceptionsPath, $this->exceptionsCsv());

        return [
            'directory' => $disk->path($directory),
            'summary_path' => $disk->path($summaryPath),
            'exceptions_path' => $disk->path($exceptionsPath),
        ];
    }

    /**
     * @return array<string, int>
     */
    public function counts(): array
    {
        return $this->counts;
    }

    private function exceptionsCsv(): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return "legacy_lead_id,reason_code,reason,nexus_lead_id\n";
        }

        fputcsv($handle, ['legacy_lead_id', 'reason_code', 'reason', 'nexus_lead_id']);
        foreach ($this->exceptions as $row) {
            fputcsv($handle, [
                $row['legacy_lead_id'],
                $row['reason_code'],
                $row['reason'],
                $row['nexus_lead_id'] ?? '',
            ]);
        }
        rewind($handle);
        $csv = stream_get_contents($handle) ?: '';
        fclose($handle);

        return $csv;
    }
}
