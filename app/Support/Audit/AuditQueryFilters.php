<?php

namespace App\Support\Audit;

/**
 * Shared filter bag for Owner and Internal audit workspaces.
 */
final class AuditQueryFilters
{
    public function __construct(
        public readonly ?string $dateFrom = null,
        public readonly ?string $dateTo = null,
        public readonly ?string $companyId = null,
        public readonly ?string $branchId = null,
        public readonly ?string $module = null,
        public readonly ?string $submodule = null,
        public readonly ?string $subjectType = null,
        public readonly ?string $action = null,
        public readonly ?string $actor = null,
        public readonly ?string $actorType = null,
        public readonly ?string $recordNumber = null,
        public readonly ?string $changedField = null,
        public readonly ?string $remark = null,
        public readonly ?string $search = null,
        public readonly ?string $lrNumber = null,
        public readonly ?string $ownerId = null,
        public readonly ?bool $isInternal = null,
        public readonly ?string $correlationId = null,
        public readonly ?string $scope = null,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public static function fromRequestArray(array $input): self
    {
        $bool = static function (mixed $value): ?bool {
            if ($value === null || $value === '') {
                return null;
            }
            if (is_bool($value)) {
                return $value;
            }
            $normalized = strtolower(trim((string) $value));

            return match ($normalized) {
                '1', 'true', 'yes' => true,
                '0', 'false', 'no' => false,
                default => null,
            };
        };

        $string = static function (mixed $value): ?string {
            if (! is_string($value) && ! is_numeric($value)) {
                return null;
            }
            $trimmed = trim((string) $value);

            return $trimmed === '' ? null : $trimmed;
        };

        return new self(
            dateFrom: $string($input['date_from'] ?? $input['from'] ?? null),
            dateTo: $string($input['date_to'] ?? $input['to'] ?? null),
            companyId: $string($input['company'] ?? $input['company_id'] ?? null),
            branchId: $string($input['branch'] ?? $input['branch_id'] ?? null),
            module: $string($input['module'] ?? null),
            submodule: $string($input['submodule'] ?? null),
            subjectType: $string($input['subject_type'] ?? $input['record_type'] ?? null),
            action: $string($input['action'] ?? null),
            actor: $string($input['actor'] ?? null),
            actorType: $string($input['actor_type'] ?? null),
            recordNumber: $string($input['record_number'] ?? null),
            changedField: $string($input['changed_field'] ?? $input['field'] ?? null),
            remark: $string($input['remark'] ?? $input['reason'] ?? null),
            search: $string($input['q'] ?? $input['search'] ?? null),
            lrNumber: $string($input['lr_number'] ?? null),
            ownerId: $string($input['owner'] ?? $input['owner_id'] ?? null),
            isInternal: $bool($input['is_internal'] ?? null),
            correlationId: $string($input['correlation_id'] ?? null),
            scope: $string($input['scope'] ?? null),
        );
    }

    /**
     * @return array<string, string|bool>
     */
    public function toArray(): array
    {
        $payload = [
            'date_from' => $this->dateFrom ?? '',
            'date_to' => $this->dateTo ?? '',
            'company' => $this->companyId ?? '',
            'branch' => $this->branchId ?? '',
            'module' => $this->module ?? '',
            'submodule' => $this->submodule ?? '',
            'subject_type' => $this->subjectType ?? '',
            'action' => $this->action ?? '',
            'actor' => $this->actor ?? '',
            'actor_type' => $this->actorType ?? '',
            'record_number' => $this->recordNumber ?? '',
            'changed_field' => $this->changedField ?? '',
            'remark' => $this->remark ?? '',
            'q' => $this->search ?? '',
            'lr_number' => $this->lrNumber ?? '',
            'owner' => $this->ownerId ?? '',
            'correlation_id' => $this->correlationId ?? '',
            'scope' => $this->scope ?? '',
        ];

        if ($this->isInternal !== null) {
            $payload['is_internal'] = $this->isInternal ? '1' : '0';
        } else {
            $payload['is_internal'] = '';
        }

        return $payload;
    }

    /**
     * Query string bag excluding empty values (for export / deep links).
     *
     * @return array<string, string>
     */
    public function toQuery(): array
    {
        $query = [];
        foreach ($this->toArray() as $key => $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            $query[$key] = (string) $value;
        }

        return $query;
    }
}
