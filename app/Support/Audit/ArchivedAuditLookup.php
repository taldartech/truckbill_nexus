<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Batch-resolves deletion audit metadata (actor name, remark, timestamp) for soft-deleted records.
 */
final class ArchivedAuditLookup
{
    /**
     * @param  array<string, list<string>>  $subjectsByType  Map of subject_type => list of subject IDs.
     * @return array<string, array{deleted_by_name: string|null, remark: string|null, audited_at: Carbon|null}>
     */
    public function forDeletedSubjects(string $companyId, array $subjectsByType): array
    {
        $filtered = collect($subjectsByType)
            ->map(fn (array $ids): array => array_values(array_unique(array_filter(array_map('strval', $ids)))))
            ->filter(fn (array $ids): bool => $ids !== []);

        if ($filtered->isEmpty()) {
            return [];
        }

        /** @var Collection<int, AuditEntry> $entries */
        $entries = AuditEntry::query()
            ->where('company_id', $companyId)
            ->where('action', AuditAction::Deleted->value)
            ->where(function ($query) use ($filtered): void {
                foreach ($filtered as $subjectType => $ids) {
                    $query->orWhere(function ($inner) use ($subjectType, $ids): void {
                        $inner->where('subject_type', $subjectType)
                            ->whereIn('subject_id', $ids);
                    });
                }
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['subject_type', 'subject_id', 'actor_id', 'remark', 'created_at']);

        $actorIds = $entries
            ->pluck('actor_id')
            ->filter(fn (mixed $id): bool => filled($id))
            ->map(fn (mixed $id): string => (string) $id)
            ->unique()
            ->values()
            ->all();

        $actorNames = $actorIds === []
            ? collect()
            : User::withTrashed()
                ->whereIn('id', $actorIds)
                ->pluck('name', 'id');

        $resolved = [];
        foreach ($entries as $entry) {
            $key = $this->key($entry->subject_type, (string) $entry->subject_id);
            if (array_key_exists($key, $resolved)) {
                continue;
            }

            $actorName = $entry->actor_id !== null
                ? ($actorNames->get((string) $entry->actor_id) ?? null)
                : null;

            $resolved[$key] = [
                'deleted_by_name' => $actorName !== null ? (string) $actorName : null,
                'remark' => filled($entry->remark) ? trim((string) $entry->remark) : null,
                'audited_at' => $entry->created_at,
            ];
        }

        return $resolved;
    }

    public function key(string $subjectType, string $subjectId): string
    {
        return $subjectType.':'.$subjectId;
    }
}
