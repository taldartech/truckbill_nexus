<?php

declare(strict_types=1);

namespace App\Domains\Crm\LegacyLeadMigration;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Read-only extract from the legacy TruckBill Admin database.
 */
final class LegacyLeadSourceReader
{
    private bool $readOnlyEnforced = false;

    public function connectionName(): string
    {
        return (string) config('crm_legacy_lead_migration.connection', 'legacy');
    }

    public function connection(): ConnectionInterface
    {
        $connection = DB::connection($this->connectionName());
        $this->enforceReadOnly($connection);

        return $connection;
    }

    public function assertReady(): void
    {
        $schema = Schema::connection($this->connectionName());

        if (! $schema->hasTable('leads')) {
            throw new RuntimeException('Legacy connection is missing the leads table.');
        }
    }

    public function countLeads(): int
    {
        return (int) $this->connection()->table('leads')->count();
    }

    /**
     * @return list<LegacyLeadRecord>
     */
    public function fetchBatch(int $afterId, int $limit): array
    {
        $leads = $this->connection()
            ->table('leads')
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($leads->isEmpty()) {
            return [];
        }

        $ids = array_values($leads->map(fn (object $row): int => (int) $this->rowToArray($row)['id'])->all());
        $notes = $this->relatedRows('lead_notes', 'lead_id', $ids);
        $activities = $this->activityRows($ids);
        $invitations = $this->relatedRows('onboarding_invitations', 'lead_id', $ids, ['token_hash']);
        $assigneeIds = array_values($leads
            ->map(function (object $row): int {
                $payload = $this->rowToArray($row);

                return (int) ($payload['assigned_to'] ?? 0);
            })
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all());
        $users = $this->usersById($assigneeIds);

        $records = [];
        foreach ($leads as $lead) {
            $payload = $this->rowToArray($lead);
            $leadId = (int) $payload['id'];
            $assigneeId = (int) ($payload['assigned_to'] ?? 0);

            $records[] = new LegacyLeadRecord(
                lead: $payload,
                notes: $notes[$leadId] ?? [],
                activities: $activities[$leadId] ?? [],
                invitations: $invitations[$leadId] ?? [],
                assignee: $assigneeId > 0 ? ($users[$assigneeId] ?? [
                    'id' => $assigneeId,
                    'name' => null,
                    'email' => null,
                ]) : null,
            );
        }

        return $records;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function allLeadIdentities(): array
    {
        $identities = [];
        foreach ($this->connection()->table('leads')->orderBy('id')->get(['id', 'deleted_at']) as $row) {
            $identities[] = $this->rowToArray($row);
        }

        return $identities;
    }

    private function enforceReadOnly(ConnectionInterface $connection): void
    {
        if ($this->readOnlyEnforced) {
            return;
        }

        match (DB::connection($this->connectionName())->getDriverName()) {
            'pgsql' => $connection->statement('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY'),
            'mysql', 'mariadb' => $connection->statement('SET SESSION TRANSACTION READ ONLY'),
            'sqlite' => $connection->statement('PRAGMA query_only = ON'),
            default => null,
        };

        $this->readOnlyEnforced = true;
    }

    /**
     * @param  list<int>  $leadIds
     * @param  list<string>  $except
     * @return array<int, list<array<string, mixed>>>
     */
    private function relatedRows(string $table, string $foreignKey, array $leadIds, array $except = []): array
    {
        if (! Schema::connection($this->connectionName())->hasTable($table)) {
            return [];
        }

        $rows = $this->connection()
            ->table($table)
            ->whereIn($foreignKey, $leadIds)
            ->orderBy('id')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $payload = $this->rowToArray($row);
            foreach ($except as $column) {
                unset($payload[$column]);
            }
            $grouped[(int) $payload[$foreignKey]][] = $payload;
        }

        return $grouped;
    }

    /**
     * @param  list<int>  $leadIds
     * @return array<int, list<array<string, mixed>>>
     */
    private function activityRows(array $leadIds): array
    {
        if (! Schema::connection($this->connectionName())->hasTable('activity_log')) {
            return [];
        }

        $rows = $this->connection()
            ->table('activity_log')
            ->where('subject_type', 'App\\Models\\Lead')
            ->whereIn('subject_id', $leadIds)
            ->orderBy('id')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $payload = $this->rowToArray($row);
            $grouped[(int) $payload['subject_id']][] = $payload;
        }

        return $grouped;
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, array<string, mixed>>
     */
    private function usersById(array $userIds): array
    {
        if ($userIds === [] || ! Schema::connection($this->connectionName())->hasTable('users')) {
            return [];
        }

        $users = [];
        foreach ($this->connection()->table('users')->whereIn('id', $userIds)->get(['id', 'name', 'email']) as $row) {
            $payload = $this->rowToArray($row);
            $users[(int) $payload['id']] = [
                'id' => (int) $payload['id'],
                'name' => $payload['name'] ?? null,
                'email' => $payload['email'] ?? null,
            ];
        }

        return $users;
    }

    /**
     * @return array<string, mixed>
     */
    private function rowToArray(object $row): array
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode(json_encode($row, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        return $payload;
    }
}
