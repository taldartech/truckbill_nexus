<?php

namespace App\Domains\Numbering;

use App\Domains\Numbering\Enums\DocumentNumberAllocationMode;
use App\Domains\Numbering\Enums\DocumentNumberResetFrequency;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\Numbering\Exceptions\DocumentNumberConflictException;
use App\Domains\Numbering\Exceptions\DocumentNumberValidationException;
use App\Models\AccountingVoucher;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DocumentNumberAdjustment;
use App\Models\DocumentNumberAllocation;
use App\Models\DocumentNumberSequence;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Concurrency-safe document number allocation primitives (Batch A / Batch E workflows).
 */
final class DocumentNumberAllocator
{
    private const MAX_SKIP_ATTEMPTS = 1000;

    public function __construct(
        private readonly DocumentNumberConfigurationService $configurations = new DocumentNumberConfigurationService,
        private readonly DocumentNumberFormatter $formatter = new DocumentNumberFormatter,
    ) {}

    /**
     * Allocate the next auto number for the given scope.
     *
     * @return array{number: string, allocation: DocumentNumberAllocation, sequence: DocumentNumberSequence}
     */
    public function allocateNext(
        string $companyId,
        DocumentNumberType $documentType,
        DocumentNumberScopeType $scopeType,
        ?string $branchId = null,
        ?string $allocatedToId = null,
        ?string $allocatedToType = null,
        ?string $documentDate = null,
    ): array {
        $company = Company::query()->findOrFail($companyId);
        $issuingBranchId = $branchId;
        $format = $this->configurations->resolvedFormat($companyId, $documentType, $issuingBranchId);
        $effectiveScope = $format['configured'] ? $format['numbering_scope'] : $scopeType;
        $sequenceBranchId = $this->normalizeBranchId($effectiveScope, $effectiveScope === DocumentNumberScopeType::Branch ? ($issuingBranchId ?? $branchId) : null);
        $periodKey = $this->formatter->sequencePeriodKey($format['reset_frequency'], $company, $documentDate);
        $branch = $this->resolveBranch($companyId, $issuingBranchId);

        return DB::transaction(function () use (
            $company,
            $companyId,
            $documentType,
            $effectiveScope,
            $sequenceBranchId,
            $allocatedToId,
            $allocatedToType,
            $documentDate,
            $format,
            $periodKey,
            $branch,
        ): array {
            $sequence = $this->lockSequence(
                $companyId,
                $documentType,
                $effectiveScope,
                $sequenceBranchId,
                $periodKey,
                $format['starting_number'],
                $format['reset_frequency'],
            );
            $this->bumpLegacyAccountingSequence($company, $documentType, $format, $sequence);

            $attempts = 0;
            while ($attempts < self::MAX_SKIP_ATTEMPTS) {
                $candidate = $this->formatCandidate($company, $documentType, $format, $sequence->next_value, $branch, $documentDate);
                if (! $this->numberIsTaken($companyId, $documentType, $effectiveScope, $sequenceBranchId, $candidate)) {
                    $sequence->forceFill(['next_value' => $sequence->next_value + 1])->save();
                    $allocation = $this->persistAllocation(
                        companyId: $companyId,
                        documentType: $documentType,
                        scopeType: $effectiveScope,
                        branchId: $sequenceBranchId,
                        number: $candidate,
                        mode: DocumentNumberAllocationMode::Auto,
                        allocatedToId: $allocatedToId,
                        allocatedToType: $allocatedToType,
                    );

                    return [
                        'number' => $candidate,
                        'allocation' => $allocation,
                        'sequence' => $sequence->fresh(),
                    ];
                }

                $sequence->forceFill(['next_value' => $sequence->next_value + 1])->save();
                $attempts++;
            }

            throw new DocumentNumberConflictException('Unable to allocate a unique document number.');
        });
    }

    /**
     * Suggest the next number without reserving it.
     */
    public function peekNext(
        string $companyId,
        DocumentNumberType $documentType,
        DocumentNumberScopeType $scopeType,
        ?string $branchId = null,
        ?string $documentDate = null,
    ): string {
        $company = Company::query()->findOrFail($companyId);
        $format = $this->configurations->resolvedFormat($companyId, $documentType, $branchId);
        $effectiveScope = $format['configured'] ? $format['numbering_scope'] : $scopeType;
        $sequenceBranchId = $effectiveScope === DocumentNumberScopeType::Branch ? $branchId : null;
        $next = $this->configurations->currentNextValue(
            $company,
            $documentType,
            $effectiveScope,
            $sequenceBranchId,
            $format['reset_frequency'],
        );
        if (! $format['configured'] && DocumentNumberCatalog::accountingVoucherType($documentType) !== null) {
            $next = max($next, $this->nextAccountingSequence(
                $company,
                DocumentNumberCatalog::accountingVoucherType($documentType)->value,
            ));
        }
        $branch = $this->resolveBranch($companyId, $branchId);

        return $this->peekFormattedNumber(
            $company,
            $documentType,
            $effectiveScope,
            $sequenceBranchId,
            $branch,
            $documentDate,
            $format,
            $next,
        );
    }

    /**
     * @param  array<string, mixed>  $format
     */
    public function peekFormattedNumber(
        Company $company,
        DocumentNumberType $documentType,
        DocumentNumberScopeType $scopeType,
        ?string $sequenceBranchId,
        ?Branch $branch,
        ?string $documentDate,
        array $format,
        int $nextValue,
    ): string {
        $attempts = 0;
        $value = $nextValue;
        while ($attempts < self::MAX_SKIP_ATTEMPTS) {
            $candidate = $this->formatCandidate($company, $documentType, $format, $value, $branch, $documentDate);
            if (! $this->numberIsTaken($company->id, $documentType, $scopeType, $sequenceBranchId, $candidate)) {
                return $candidate;
            }
            $value++;
            $attempts++;
        }

        return $this->formatCandidate($company, $documentType, $format, $nextValue, $branch, $documentDate);
    }

    /**
     * Reserve a manual alphanumeric number under active uniqueness rules.
     */
    public function allocateManual(
        string $companyId,
        DocumentNumberType $documentType,
        DocumentNumberScopeType $scopeType,
        string $number,
        ?string $branchId = null,
        ?string $allocatedToId = null,
        ?string $allocatedToType = null,
    ): DocumentNumberAllocation {
        $number = trim($number);
        if ($number === '') {
            throw new DocumentNumberValidationException('Manual number is required.');
        }

        $format = $this->configurations->resolvedFormat($companyId, $documentType, $branchId);
        $effectiveScope = $format['configured'] ? $format['numbering_scope'] : $scopeType;
        $sequenceBranchId = $this->normalizeBranchId(
            $effectiveScope,
            $effectiveScope === DocumentNumberScopeType::Branch ? $branchId : null,
        );

        return DB::transaction(function () use ($companyId, $documentType, $effectiveScope, $sequenceBranchId, $number, $allocatedToId, $allocatedToType): DocumentNumberAllocation {
            if ($this->numberIsTaken($companyId, $documentType, $effectiveScope, $sequenceBranchId, $number)) {
                throw new DocumentNumberConflictException('Document number is already allocated in this scope.');
            }

            return $this->persistAllocation(
                companyId: $companyId,
                documentType: $documentType,
                scopeType: $effectiveScope,
                branchId: $sequenceBranchId,
                number: $number,
                mode: DocumentNumberAllocationMode::Manual,
                allocatedToId: $allocatedToId,
                allocatedToType: $allocatedToType,
            );
        });
    }

    /**
     * Soft-delete active allocations for a document so its number may be reused.
     *
     * Soft-deleted allocations remain for audit; the active unique indexes ignore them.
     *
     * @return int Number of allocations released
     */
    public function releaseForAllocatedDocument(string $allocatedToType, string $allocatedToId): int
    {
        $released = 0;

        DocumentNumberAllocation::query()
            ->where('allocated_to_type', $allocatedToType)
            ->where('allocated_to_id', $allocatedToId)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->each(function (DocumentNumberAllocation $allocation) use (&$released): void {
                if (DocumentNumberCatalog::retainsStatutoryNumbers($allocation->document_type)) {
                    return;
                }
                $allocation->delete();
                $released++;
            });

        return $released;
    }

    public function adjustSequence(
        DocumentNumberSequence $sequence,
        int $newNextValue,
        User $actor,
        string $remark,
    ): DocumentNumberAdjustment {
        if ($newNextValue < 1) {
            throw new DocumentNumberValidationException('Sequence next value must be >= 1.');
        }

        $remark = trim($remark);
        if ($remark === '') {
            throw new DocumentNumberValidationException('Sequence adjustment requires a remark.');
        }

        return DB::transaction(function () use ($sequence, $newNextValue, $actor, $remark): DocumentNumberAdjustment {
            /** @var DocumentNumberSequence $locked */
            $locked = DocumentNumberSequence::query()
                ->whereKey($sequence->id)
                ->lockForUpdate()
                ->firstOrFail();

            $previous = (int) $locked->next_value;
            $locked->forceFill(['next_value' => $newNextValue])->save();

            $adjustment = new DocumentNumberAdjustment;
            $adjustment->forceFill([
                'id' => (string) Str::uuid(),
                'company_id' => $locked->company_id,
                'sequence_id' => $locked->id,
                'previous_next_value' => $previous,
                'new_next_value' => $newNextValue,
                'actor_user_id' => $actor->id,
                'remark' => $remark,
                'adjusted_at' => now(),
            ]);
            $adjustment->save();

            return $adjustment;
        });
    }

    public function lockOrCreateSequence(
        string $companyId,
        DocumentNumberType $documentType,
        DocumentNumberScopeType $scopeType,
        ?string $branchId,
        string $financialYear,
        int $startingNumber,
        ?DocumentNumberResetFrequency $resetFrequency = null,
    ): DocumentNumberSequence {
        return $this->lockSequence($companyId, $documentType, $scopeType, $branchId, $financialYear, $startingNumber, $resetFrequency);
    }

    private function normalizeBranchId(DocumentNumberScopeType $scopeType, ?string $branchId): ?string
    {
        if ($scopeType === DocumentNumberScopeType::Branch && $branchId === null) {
            throw new DocumentNumberValidationException('Branch scope requires branch_id.');
        }

        if ($scopeType === DocumentNumberScopeType::Company) {
            return null;
        }

        return $branchId;
    }

    private function lockSequence(
        string $companyId,
        DocumentNumberType $documentType,
        DocumentNumberScopeType $scopeType,
        ?string $branchId,
        string $financialYear = '',
        int $startingNumber = 1,
        ?DocumentNumberResetFrequency $resetFrequency = null,
    ): DocumentNumberSequence {
        $query = DocumentNumberSequence::query()
            ->where('company_id', $companyId)
            ->where('document_type', $documentType->value)
            ->where('scope_type', $scopeType->value)
            ->where('financial_year', $financialYear);

        if ($branchId === null) {
            $query->whereNull('branch_id');
        } else {
            $query->where('branch_id', $branchId);
        }

        /** @var DocumentNumberSequence|null $existing */
        $existing = $query->lockForUpdate()->first();
        if ($existing !== null) {
            return $existing;
        }

        $sequence = new DocumentNumberSequence;
        $sequence->forceFill([
            'id' => (string) Str::uuid(),
            'company_id' => $companyId,
            'document_type' => $documentType,
            'scope_type' => $scopeType,
            'branch_id' => $branchId,
            'financial_year' => $financialYear,
            'next_value' => $this->initialNextValue($companyId, $documentType, $scopeType, $branchId, $financialYear, $startingNumber, $resetFrequency),
        ]);

        try {
            $sequence->save();
        } catch (UniqueConstraintViolationException) {
            /** @var DocumentNumberSequence $raced */
            $raced = $query->lockForUpdate()->firstOrFail();

            return $raced;
        }

        /** @var DocumentNumberSequence $locked */
        $locked = DocumentNumberSequence::query()
            ->whereKey($sequence->id)
            ->lockForUpdate()
            ->firstOrFail();

        return $locked;
    }

    private function persistAllocation(
        string $companyId,
        DocumentNumberType $documentType,
        DocumentNumberScopeType $scopeType,
        ?string $branchId,
        string $number,
        DocumentNumberAllocationMode $mode,
        ?string $allocatedToId,
        ?string $allocatedToType,
    ): DocumentNumberAllocation {
        $allocation = new DocumentNumberAllocation;
        $allocation->forceFill([
            'id' => (string) Str::uuid(),
            'company_id' => $companyId,
            'document_type' => $documentType,
            'scope_type' => $scopeType,
            'branch_id' => $branchId,
            'number' => $number,
            'allocation_mode' => $mode,
            'allocated_to_id' => $allocatedToId,
            'allocated_to_type' => $allocatedToType,
        ]);

        try {
            $allocation->save();
        } catch (UniqueConstraintViolationException $e) {
            throw new DocumentNumberConflictException(
                'Document number is already allocated in this scope.',
                previous: $e,
            );
        }

        return $allocation;
    }

    /**
     * @param  array<string, mixed>  $format
     */
    private function formatCandidate(
        Company $company,
        DocumentNumberType $documentType,
        array $format,
        int $value,
        ?Branch $branch,
        ?string $documentDate,
    ): string {
        return $this->formatter->format(
            $value,
            [
                'numbering_pattern' => $format['numbering_pattern'] ?? null,
                'number_of_digits' => (int) ($format['number_of_digits'] ?? 0),
                'configured' => (bool) ($format['configured'] ?? false),
                'default_prefix' => $format['default_prefix'] ?? DocumentNumberCatalog::definition($documentType)['default_prefix'],
                'default_digits' => (int) ($format['default_digits'] ?? DocumentNumberCatalog::definition($documentType)['default_digits']),
            ],
            $company,
            $documentDate,
            $this->formatter->branchCode($branch),
        );
    }

    private function numberIsTaken(
        string $companyId,
        DocumentNumberType $documentType,
        DocumentNumberScopeType $scopeType,
        ?string $branchId,
        string $number,
    ): bool {
        $query = DocumentNumberAllocation::query()
            ->where('company_id', $companyId)
            ->where('document_type', $documentType->value)
            ->where('number', $number);

        if (! DocumentNumberCatalog::retainsStatutoryNumbers($documentType)) {
            $query->whereNull('deleted_at');
        }

        if ($scopeType === DocumentNumberScopeType::Branch && $branchId !== null) {
            $query->where('scope_type', DocumentNumberScopeType::Branch->value)
                ->where('branch_id', $branchId);
        } else {
            $query->where('scope_type', DocumentNumberScopeType::Company->value);
        }

        if ($query->exists()) {
            return true;
        }

        $accountingType = DocumentNumberCatalog::accountingVoucherType($documentType);
        if ($accountingType === null) {
            return false;
        }

        return AccountingVoucher::query()
            ->where('company_id', $companyId)
            ->where('voucher_number', $number)
            ->whereNull('deleted_at')
            ->exists();
    }

    private function initialNextValue(
        string $companyId,
        DocumentNumberType $documentType,
        DocumentNumberScopeType $scopeType,
        ?string $branchId,
        string $financialYear,
        int $startingNumber,
        ?DocumentNumberResetFrequency $resetFrequency = null,
    ): int {
        if ($financialYear !== '') {
            $legacy = DocumentNumberSequence::query()
                ->where('company_id', $companyId)
                ->where('document_type', $documentType->value)
                ->where('scope_type', $scopeType->value)
                ->where('financial_year', '')
                ->when(
                    $branchId === null,
                    fn ($query) => $query->whereNull('branch_id'),
                    fn ($query) => $query->where('branch_id', $branchId),
                )
                ->value('next_value');

            $company = Company::query()->find($companyId);
            $reset = $resetFrequency ?? DocumentNumberResetFrequency::FinancialYear;
            $currentPeriod = $company !== null
                ? $this->formatter->sequencePeriodKey($reset, $company, null)
                : '';
            if ($legacy !== null && $financialYear === $currentPeriod) {
                return max($startingNumber, (int) $legacy);
            }

            return max(1, $startingNumber);
        }

        $accountingType = DocumentNumberCatalog::accountingVoucherType($documentType);
        if ($accountingType !== null) {
            $company = Company::query()->find($companyId);
            if ($company !== null) {
                return max($startingNumber, $this->nextAccountingSequence($company, $accountingType->value));
            }
        }

        return max(1, $startingNumber);
    }

    /**
     * @param  array<string, mixed>  $format
     */
    private function bumpLegacyAccountingSequence(
        Company $company,
        DocumentNumberType $documentType,
        array $format,
        DocumentNumberSequence $sequence,
    ): void {
        $accountingType = DocumentNumberCatalog::accountingVoucherType($documentType);
        if ($format['configured'] || $accountingType === null) {
            return;
        }

        $floor = $this->nextAccountingSequence($company, $accountingType->value);
        if ((int) $sequence->next_value < $floor) {
            $sequence->forceFill(['next_value' => $floor])->save();
        }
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

    private function resolveBranch(string $companyId, ?string $branchId): ?Branch
    {
        if ($branchId === null) {
            return null;
        }

        return Branch::query()
            ->where('company_id', $companyId)
            ->whereKey($branchId)
            ->first();
    }
}
