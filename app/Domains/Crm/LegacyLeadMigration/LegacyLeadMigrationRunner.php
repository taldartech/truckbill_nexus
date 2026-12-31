<?php

declare(strict_types=1);

namespace App\Domains\Crm\LegacyLeadMigration;

use App\Models\Crm\Lead;
use App\Models\Crm\LegacyLeadMap;
use App\Models\Crm\LegacyLeadMigrationRun;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Orchestrates dry-run, apply, resume, and verification for legacy CRM leads.
 */
final class LegacyLeadMigrationRunner
{
    public function __construct(
        private readonly LegacyLeadSourceReader $reader,
        private readonly LegacyLeadMapper $mapper,
        private readonly LegacyLeadDuplicateFinder $duplicates,
        private readonly LegacyLeadWriter $writer,
    ) {}

    /**
     * @return array{summary: array<string, mixed>, report: array{directory: string, summary_path: string, exceptions_path: string}}
     */
    public function run(string $mode, bool $resume, ?int $limit): array
    {
        $lock = Cache::lock('crm:migrate-legacy-leads', (int) config('crm_legacy_lead_migration.lock_seconds', 7200));
        if (! $lock->get()) {
            throw new RuntimeException('Another legacy lead migration is already running.');
        }

        $started = microtime(true);
        $reporter = new LegacyLeadMigrationReporter;
        $runId = (string) Str::uuid();

        try {
            $this->reader->connection();
            $this->reader->assertReady();
            $reporter->setTotal($this->reader->countLeads());

            if ($mode === 'verify') {
                $this->verify($reporter);
            } else {
                $this->migrate($mode, $resume, $limit, $reporter, $runId);
            }

            $elapsed = microtime(true) - $started;
            $report = $reporter->write($runId, $mode, $elapsed);

            return [
                'summary' => $reporter->summary($mode, $elapsed),
                'report' => $report,
            ];
        } finally {
            $lock->release();
        }
    }

    private function migrate(string $mode, bool $resume, ?int $limit, LegacyLeadMigrationReporter $reporter, string $runId): void
    {
        $apply = $mode === 'apply';
        $actor = $this->resolveActor($apply);
        $fallback = $this->resolveFallback();
        $batchSize = max(1, (int) config('crm_legacy_lead_migration.batch_size', 100));
        $afterId = $resume && $apply ? $this->resumeAfterId() : 0;
        $processed = 0;

        $run = null;
        if ($apply) {
            $run = LegacyLeadMigrationRun::query()->create([
                'mode' => 'apply',
                'status' => 'running',
                'last_legacy_lead_id' => $afterId,
                'started_at' => now('UTC'),
            ]);
        }

        try {
            while (true) {
                $remaining = $limit === null ? $batchSize : min($batchSize, $limit - $processed);
                if ($remaining <= 0) {
                    break;
                }

                $batch = $this->reader->fetchBatch($afterId, $remaining);
                if ($batch === []) {
                    break;
                }

                foreach ($batch as $record) {
                    $this->processRecord($record, $apply, $actor, $fallback, $reporter);
                    $afterId = $record->legacyId();
                    $processed++;

                    if ($run instanceof LegacyLeadMigrationRun) {
                        $run->forceFill([
                            'last_legacy_lead_id' => $afterId,
                            'counts' => $reporter->counts(),
                        ])->save();
                    }
                }
            }

            if ($run instanceof LegacyLeadMigrationRun) {
                $run->forceFill([
                    'status' => 'completed',
                    'finished_at' => now('UTC'),
                    'counts' => $reporter->counts(),
                    'report_path' => $runId,
                ])->save();
            }
        } catch (Throwable $exception) {
            if ($run instanceof LegacyLeadMigrationRun) {
                $run->forceFill([
                    'status' => 'interrupted',
                    'finished_at' => now('UTC'),
                    'counts' => $reporter->counts(),
                ])->save();
            }

            throw $exception;
        }
    }

    private function processRecord(
        LegacyLeadRecord $record,
        bool $apply,
        ?User $actor,
        ?User $fallback,
        LegacyLeadMigrationReporter $reporter,
    ): void {
        $legacyId = $record->legacyId();
        $existing = $this->duplicates->existingMap($legacyId);
        if ($existing instanceof LegacyLeadMap) {
            $reporter->increment('already_migrated');

            return;
        }

        $mapped = $this->mapper->map($record, $fallback);
        if ($mapped['ok'] === false) {
            $reporter->increment('failed_validation');
            $reporter->addException($legacyId, $mapped['code'], $mapped['reason']);
            Log::warning('Legacy lead migration skipped a record.', [
                'legacy_lead_id' => $legacyId,
                'reason_code' => $mapped['code'],
            ]);

            return;
        }

        foreach ($mapped['warnings'] as $warning) {
            $reporter->addException($legacyId, $warning['code'], $warning['reason']);
        }

        $duplicate = $this->duplicates->inspect($mapped['payload']);
        foreach ($duplicate['weak'] as $weak) {
            $reporter->addException($legacyId, $weak['code'], 'A weak Nexus match was found and the lead was not merged.', $weak['nexus_lead_id']);
        }

        if ($duplicate['action'] === 'review') {
            $reporter->increment('duplicates_requiring_review');
            $reporter->addException(
                $legacyId,
                (string) $duplicate['code'],
                (string) $duplicate['reason'],
                $duplicate['nexus_lead_id'],
            );

            return;
        }

        if ($mapped['mapped_status'] === 'converted') {
            $reporter->addException(
                $legacyId,
                'converted_without_company_link',
                'Converted status was preserved. No Nexus company, trial, subscription, or invoice was created.',
            );
        }

        if ($mapped['mapped_status'] === 'trial') {
            $reporter->addException(
                $legacyId,
                'trial_without_entitlement',
                'Trial status was preserved. No Nexus trial, subscription, or invoice was created.',
            );
        }

        if (! $apply) {
            $reporter->increment('would_migrate');
            $reporter->addStatus($mapped['mapped_status']);
            $reporter->addExecutive($mapped['executive']['nexus_user_id']);

            return;
        }

        if (! $actor instanceof User) {
            throw new RuntimeException('LEGACY_CRM_MIGRATION_ACTOR_EMAIL must identify an active internal Nexus user.');
        }

        try {
            $lead = $this->writer->write($record, $mapped, $actor);
        } catch (Throwable $exception) {
            $reporter->increment('failed_validation');
            $reporter->addException($legacyId, 'write_failed', 'The lead could not be written. See application logs for the failure class.');
            Log::error('Legacy lead migration write failed.', [
                'legacy_lead_id' => $legacyId,
                'exception' => $exception::class,
            ]);

            return;
        }

        $reporter->increment('successfully_migrated');
        $reporter->addStatus($mapped['mapped_status']);
        $reporter->addExecutive($lead->assigned_to_user_id);
        $reporter->increment('notes_migrated', count($record->notes));
        $reporter->increment('activities_migrated', count($record->activities));
        $reporter->increment('invitations_preserved', count($record->invitations));
        if (($mapped['payload']['next_follow_up_at'] ?? null) !== null) {
            $reporter->increment('follow_ups_migrated');
        }
    }

    private function verify(LegacyLeadMigrationReporter $reporter): void
    {
        foreach ($this->reader->allLeadIdentities() as $identity) {
            $legacyId = (int) ($identity['id'] ?? 0);
            $map = $this->duplicates->existingMap($legacyId);
            if (! $map instanceof LegacyLeadMap) {
                $reporter->increment('verification_mismatches');
                $reporter->addException($legacyId, 'not_migrated', 'Legacy lead has no Nexus source reference.');

                continue;
            }

            $lead = Lead::withTrashed()->find($map->nexus_lead_id);
            if (! $lead instanceof Lead) {
                $reporter->increment('verification_mismatches');
                $reporter->addException($legacyId, 'missing_nexus_lead', 'Mapped Nexus lead is missing.', $map->nexus_lead_id);

                continue;
            }

            $sourceDeleted = ($identity['deleted_at'] ?? null) !== null && $identity['deleted_at'] !== '';
            if ($sourceDeleted !== $lead->trashed()) {
                $reporter->increment('verification_mismatches');
                $reporter->addException($legacyId, 'deleted_state_mismatch', 'Soft-delete state does not match the legacy lead.', $lead->id);

                continue;
            }

            $reporter->increment('verified');
        }
    }

    private function resumeAfterId(): int
    {
        $run = LegacyLeadMigrationRun::query()
            ->where('mode', 'apply')
            ->orderByDesc('started_at')
            ->first();

        return $run instanceof LegacyLeadMigrationRun ? $run->last_legacy_lead_id : 0;
    }

    private function resolveActor(bool $required): ?User
    {
        $email = trim((string) config('crm_legacy_lead_migration.actor_email', ''));
        if ($email === '') {
            if ($required) {
                throw new RuntimeException('LEGACY_CRM_MIGRATION_ACTOR_EMAIL must identify an active internal Nexus user.');
            }

            return null;
        }

        $user = User::query()
            ->internal()
            ->whereNull('deactivated_at')
            ->whereRaw('lower(email) = ?', [Str::lower($email)])
            ->first();

        if (! $user instanceof User && $required) {
            throw new RuntimeException('LEGACY_CRM_MIGRATION_ACTOR_EMAIL must identify an active internal Nexus user.');
        }

        return $user instanceof User ? $user : null;
    }

    private function resolveFallback(): ?User
    {
        $email = trim((string) config('crm_legacy_lead_migration.fallback_assignee_email', ''));
        if ($email === '') {
            return null;
        }

        $user = User::query()
            ->internal()
            ->whereNull('deactivated_at')
            ->whereRaw('lower(email) = ?', [Str::lower($email)])
            ->first();

        return $user instanceof User ? $user : null;
    }
}
