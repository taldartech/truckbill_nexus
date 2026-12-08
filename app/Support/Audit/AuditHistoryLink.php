<?php

namespace App\Support\Audit;

/**
 * Deep-link helpers for "View Audit History" from record show pages.
 */
final class AuditHistoryLink
{
    /**
     * @param  array<string, string|null>  $extra
     * @return array<string, string>
     */
    public static function ownerQuery(
        ?string $companyId = null,
        ?string $subjectType = null,
        ?string $subjectId = null,
        ?string $recordNumber = null,
        ?string $module = null,
        array $extra = [],
    ): array {
        $query = array_filter([
            'company' => $companyId,
            'subject_type' => $subjectType,
            'record_number' => $recordNumber,
            'module' => $module,
            'q' => $subjectId,
            ...$extra,
        ], static fn (?string $value): bool => $value !== null && $value !== '');

        /** @var array<string, string> $query */
        return $query;
    }

    /**
     * @param  array<string, string|null>  $extra
     * @return array<string, string>
     */
    public static function internalQuery(
        ?string $companyId = null,
        ?string $subjectType = null,
        ?string $subjectId = null,
        ?string $recordNumber = null,
        ?string $module = null,
        array $extra = [],
    ): array {
        return self::ownerQuery($companyId, $subjectType, $subjectId, $recordNumber, $module, $extra);
    }

    /**
     * @param  array<string, string>  $query
     */
    public static function ownerUrl(array $query = []): string
    {
        return route('owner.audit.all', $query);
    }

    /**
     * @param  array<string, string>  $query
     */
    public static function internalUrl(array $query = []): string
    {
        return route('admin.audit.index', $query);
    }
}
