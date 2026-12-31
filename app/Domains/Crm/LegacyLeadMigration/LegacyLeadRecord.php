<?php

declare(strict_types=1);

namespace App\Domains\Crm\LegacyLeadMigration;

/**
 * One legacy lead plus related source rows already loaded for the batch.
 *
 * @phpstan-type SourceRow array<string, mixed>
 */
final readonly class LegacyLeadRecord
{
    /**
     * @param  SourceRow  $lead
     * @param  list<SourceRow>  $notes
     * @param  list<SourceRow>  $activities
     * @param  list<SourceRow>  $invitations
     * @param  SourceRow|null  $assignee
     */
    public function __construct(
        public array $lead,
        public array $notes,
        public array $activities,
        public array $invitations,
        public ?array $assignee,
    ) {}

    public function legacyId(): int
    {
        return (int) ($this->lead['id'] ?? 0);
    }
}
