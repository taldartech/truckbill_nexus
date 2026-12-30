<?php

namespace App\Domains\Numbering;

use App\Domains\Numbering\Enums\DocumentNumberResetFrequency;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\Numbering\Exceptions\DocumentNumberValidationException;
use App\Models\AccountingVoucher;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DocumentNumberConfiguration;
use App\Models\DocumentNumberConfigurationChange;
use App\Models\DocumentNumberSequence;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DocumentNumberConfigurationService
{
    public function __construct(
        private readonly DocumentNumberFormatter $formatter = new DocumentNumberFormatter,
        private readonly DocumentNumberPattern $pattern = new DocumentNumberPattern,
    ) {}

    /**
     * @return array{
     *     configured: bool,
     *     numbering_scope: DocumentNumberScopeType,
     *     numbering_pattern: string,
     *     prefix: string|null,
     *     suffix: string|null,
     *     starting_number: int,
     *     number_of_digits: int,
     *     reset_frequency: DocumentNumberResetFrequency,
     *     include_financial_year: bool,
     *     include_branch_code: bool,
     *     default_prefix: string|null,
     *     default_digits: int,
     *     supports_branch_scope: bool
     * }
     */
    public function resolvedFormat(
        string $companyId,
        DocumentNumberType $type,
        ?string $branchId,
    ): array {
        $definition = DocumentNumberCatalog::definition($type);
        $configuration = $this->findConfiguration($companyId, $type, $branchId);

        if ($configuration === null) {
            $company = Company::query()->find($companyId);

            return [
                'configured' => false,
                'numbering_scope' => $company !== null
                    ? DocumentNumberCatalog::legacyScope($company, $type)
                    : $definition['default_scope'],
                'numbering_pattern' => DocumentNumberPattern::defaultUnconfigured($definition['default_prefix']),
                'prefix' => $definition['default_prefix'],
                'suffix' => null,
                'starting_number' => 1,
                'number_of_digits' => $definition['default_digits'],
                'reset_frequency' => DocumentNumberResetFrequency::Never,
                'include_financial_year' => false,
                'include_branch_code' => false,
                'default_prefix' => $definition['default_prefix'],
                'default_digits' => $definition['default_digits'],
                'supports_branch_scope' => $definition['supports_branch_scope'],
            ];
        }

        return [
            'configured' => true,
            'numbering_scope' => $configuration->numbering_scope,
            'numbering_pattern' => $this->patternFor($configuration),
            'prefix' => $configuration->prefix,
            'suffix' => $configuration->suffix,
            'starting_number' => (int) $configuration->starting_number,
            'number_of_digits' => (int) $configuration->number_of_digits,
            'reset_frequency' => $configuration->reset_frequency,
            'include_financial_year' => (bool) $configuration->include_financial_year,
            'include_branch_code' => (bool) $configuration->include_branch_code,
            'default_prefix' => $definition['default_prefix'],
            'default_digits' => $definition['default_digits'],
            'supports_branch_scope' => $definition['supports_branch_scope'],
        ];
    }

    public function findConfiguration(
        string $companyId,
        DocumentNumberType $type,
        ?string $branchId,
    ): ?DocumentNumberConfiguration {
        if ($branchId !== null) {
            $override = DocumentNumberConfiguration::query()
                ->where('company_id', $companyId)
                ->where('document_type', $type->value)
                ->where('branch_id', $branchId)
                ->first();
            if ($override !== null) {
                return $override;
            }
        }

        return DocumentNumberConfiguration::query()
            ->where('company_id', $companyId)
            ->where('document_type', $type->value)
            ->whereNull('branch_id')
            ->first();
    }

    /**
     * @param  array{
     *     numbering_scope: string,
     *     numbering_pattern: string,
     *     starting_number: int,
     *     number_of_digits: int,
     *     next_number: int,
     *     reset_frequency: string,
     *     remark: string,
     *     branch_id?: string|null
     * }  $payload
     */
    public function save(Company $company, User $actor, DocumentNumberType $type, array $payload): DocumentNumberConfiguration
    {
        if (! DocumentNumberCatalog::isConfigurable($type)) {
            throw new DocumentNumberValidationException('This document type cannot be configured.');
        }

        $remark = trim($payload['remark']);
        if ($remark === '') {
            throw new DocumentNumberValidationException('A remark is required to change numbering configuration.');
        }

        $definition = DocumentNumberCatalog::definition($type);
        $scope = DocumentNumberScopeType::from($payload['numbering_scope']);
        if ($scope === DocumentNumberScopeType::Branch && ! $definition['supports_branch_scope']) {
            throw new DocumentNumberValidationException('This document type uses company-wise numbering.');
        }

        $branchId = filled($payload['branch_id'] ?? null) ? (string) $payload['branch_id'] : null;
        if ($branchId !== null) {
            $branch = Branch::query()
                ->where('company_id', $company->id)
                ->whereKey($branchId)
                ->whereNull('deleted_at')
                ->first();
            if ($branch === null) {
                throw new DocumentNumberValidationException('Branch override must belong to this company.');
            }
        }

        $startingNumber = (int) $payload['starting_number'];
        $nextNumber = (int) $payload['next_number'];
        $digits = (int) $payload['number_of_digits'];
        $numberingPattern = trim($payload['numbering_pattern']);
        if ($startingNumber < 1 || $nextNumber < 1) {
            throw new DocumentNumberValidationException('Starting number and next number must be at least 1.');
        }
        if ($digits < 0 || $digits > 12) {
            throw new DocumentNumberValidationException('Number of digits must be between 0 and 12.');
        }

        $this->pattern->assertValid($numberingPattern);
        $previewBranch = $branchId !== null
            ? Branch::query()->where('company_id', $company->id)->whereKey($branchId)->first()
            : Branch::query()->where('company_id', $company->id)->whereNull('deleted_at')->orderByDesc('is_head_office')->first();
        $this->formatter->format(
            $nextNumber,
            [
                'configured' => true,
                'numbering_pattern' => $numberingPattern,
                'number_of_digits' => $digits,
                'default_prefix' => $definition['default_prefix'],
                'default_digits' => $definition['default_digits'],
            ],
            $company,
            null,
            $this->formatter->branchCode($previewBranch),
        );

        $allocator = new DocumentNumberAllocator;

        return DB::transaction(function () use (
            $company,
            $actor,
            $type,
            $payload,
            $remark,
            $scope,
            $branchId,
            $startingNumber,
            $nextNumber,
            $digits,
            $numberingPattern,
            $allocator,
        ): DocumentNumberConfiguration {
            $configuration = DocumentNumberConfiguration::query()
                ->where('company_id', $company->id)
                ->where('document_type', $type->value)
                ->when(
                    $branchId === null,
                    fn ($query) => $query->whereNull('branch_id'),
                    fn ($query) => $query->where('branch_id', $branchId),
                )
                ->lockForUpdate()
                ->first();

            $previous = $configuration === null ? null : $this->snapshot($configuration);
            $values = [
                'numbering_scope' => $scope,
                'numbering_pattern' => $numberingPattern,
                'prefix' => null,
                'suffix' => null,
                'starting_number' => $startingNumber,
                'number_of_digits' => $digits,
                'reset_frequency' => DocumentNumberResetFrequency::from($payload['reset_frequency']),
                'include_financial_year' => false,
                'include_branch_code' => false,
            ];

            if ($configuration === null) {
                $configuration = new DocumentNumberConfiguration;
                $configuration->forceFill([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $branchId,
                    'document_type' => $type,
                    ...$values,
                ]);
                $configuration->save();
            } else {
                $configuration->forceFill($values)->save();
            }

            $sequenceBranchId = $scope === DocumentNumberScopeType::Branch ? $branchId : null;
            $previousNext = $this->currentNextValue($company, $type, $scope, $sequenceBranchId, $values['reset_frequency']);
            if ($scope === DocumentNumberScopeType::Company || $sequenceBranchId !== null) {
                $periodKey = $this->formatter->sequencePeriodKey(
                    $values['reset_frequency'],
                    $company,
                    null,
                );
                $sequence = $allocator->lockOrCreateSequence(
                    $company->id,
                    $type,
                    $scope,
                    $sequenceBranchId,
                    $periodKey,
                    $startingNumber,
                    $values['reset_frequency'],
                );
                $previousNext = (int) $sequence->next_value;
                if ($nextNumber !== $previousNext) {
                    $allocator->adjustSequence($sequence, $nextNumber, $actor, $remark);
                }
            }

            $change = new DocumentNumberConfigurationChange;
            $change->forceFill([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'configuration_id' => $configuration->id,
                'branch_id' => $branchId,
                'document_type' => $type,
                'previous_values' => $previous,
                'new_values' => $this->snapshot($configuration->fresh()),
                'previous_next_value' => $previousNext,
                'new_next_value' => $nextNumber,
                'actor_user_id' => $actor->id,
                'remark' => $remark,
                'changed_at' => now(),
            ]);
            $change->save();

            return $configuration->fresh();
        });
    }

    public function currentNextValue(
        Company $company,
        DocumentNumberType $type,
        DocumentNumberScopeType $scope,
        ?string $branchId,
        DocumentNumberResetFrequency $resetFrequency,
    ): int {
        $periodKey = $this->formatter->sequencePeriodKey($resetFrequency, $company, null);
        $query = DocumentNumberSequence::query()
            ->where('company_id', $company->id)
            ->where('document_type', $type->value)
            ->where('scope_type', $scope->value)
            ->where('financial_year', $periodKey);

        if ($scope === DocumentNumberScopeType::Branch && $branchId !== null) {
            $query->where('branch_id', $branchId);
        } else {
            $query->whereNull('branch_id');
        }

        $next = $query->value('next_value');
        if ($next !== null) {
            return (int) $next;
        }

        return $this->inferredNextValue($company, $type, $scope, $branchId);
    }

    /**
     * @param  array<string, mixed>|null  $draft
     */
    public function preview(
        Company $company,
        DocumentNumberType $type,
        ?string $branchId,
        ?array $draft = null,
        ?string $documentDate = null,
    ): string {
        $format = $draft ?? $this->resolvedFormat($company->id, $type, $branchId);
        $scope = $format['numbering_scope'] instanceof DocumentNumberScopeType
            ? $format['numbering_scope']
            : DocumentNumberScopeType::from((string) $format['numbering_scope']);
        $reset = $format['reset_frequency'] instanceof DocumentNumberResetFrequency
            ? $format['reset_frequency']
            : DocumentNumberResetFrequency::from((string) $format['reset_frequency']);
        $sequenceBranchId = $scope === DocumentNumberScopeType::Branch ? $branchId : null;
        $next = isset($format['next_number'])
            ? (int) $format['next_number']
            : $this->currentNextValue($company, $type, $scope, $sequenceBranchId, $reset);

        $branch = $branchId !== null
            ? Branch::query()->where('company_id', $company->id)->whereKey($branchId)->first()
            : Branch::query()->where('company_id', $company->id)->whereNull('deleted_at')->orderByDesc('is_head_office')->first();

        return (new DocumentNumberAllocator)->peekFormattedNumber(
            $company,
            $type,
            $scope,
            $sequenceBranchId,
            $branch,
            $documentDate,
            $format,
            $next,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(DocumentNumberConfiguration $configuration): array
    {
        return [
            'numbering_scope' => $configuration->numbering_scope->value,
            'numbering_pattern' => $this->patternFor($configuration),
            'starting_number' => (int) $configuration->starting_number,
            'number_of_digits' => (int) $configuration->number_of_digits,
            'reset_frequency' => $configuration->reset_frequency->value,
        ];
    }

    private function patternFor(DocumentNumberConfiguration $configuration): string
    {
        if (filled($configuration->numbering_pattern)) {
            return (string) $configuration->numbering_pattern;
        }

        return DocumentNumberPattern::fromLegacy(
            $configuration->prefix,
            $configuration->suffix,
            (bool) $configuration->include_financial_year,
            (bool) $configuration->include_branch_code,
        );
    }

    private function inferredNextValue(
        Company $company,
        DocumentNumberType $type,
        DocumentNumberScopeType $scope,
        ?string $branchId,
    ): int {
        $legacyQuery = DocumentNumberSequence::query()
            ->where('company_id', $company->id)
            ->where('document_type', $type->value)
            ->where('scope_type', $scope->value)
            ->where('financial_year', '');

        if ($scope === DocumentNumberScopeType::Branch && $branchId !== null) {
            $legacyQuery->where('branch_id', $branchId);
        } else {
            $legacyQuery->whereNull('branch_id');
        }

        $legacy = $legacyQuery->value('next_value');

        if ($legacy !== null) {
            return (int) $legacy;
        }

        $accountingType = DocumentNumberCatalog::accountingVoucherType($type);
        if ($accountingType !== null) {
            return $this->nextAccountingSequence($company, $accountingType->value);
        }

        return 1;
    }

    private function nextAccountingSequence(Company $company, string $voucherType): int
    {
        $prefix = strtoupper(substr($voucherType, 0, 3));
        $pattern = '/^'.preg_quote($prefix, '/').'-(\d+)$/';
        $max = 0;
        AccountingVoucher::query()
            ->where('company_id', $company->id)
            ->where('voucher_type', $voucherType)
            ->whereNull('deleted_at')
            ->pluck('voucher_number')
            ->each(function ($voucherNumber) use ($pattern, &$max): void {
                if (preg_match($pattern, (string) $voucherNumber, $matches) === 1) {
                    $max = max($max, (int) $matches[1]);
                }
            });

        return $max + 1;
    }
}
