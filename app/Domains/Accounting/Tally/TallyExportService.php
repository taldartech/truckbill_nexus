<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Tally;

use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Accounting\Enums\AccountingVoucherType;
use App\Domains\Accounting\Tally\Presenters\TallyAccountGroupExportPresenter;
use App\Domains\Accounting\Tally\Presenters\TallyCostCentreExportPresenter;
use App\Domains\Accounting\Tally\Presenters\TallyLedgerExportPresenter;
use App\Domains\Accounting\Tally\Presenters\TallyReconciliationExportPresenter;
use App\Domains\Accounting\Tally\Presenters\TallyVoucherExportPresenter;
use App\Models\AccountGroup;
use App\Models\AccountingPeriod;
use App\Models\AccountingVoucher;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyTallyExportSetting;
use App\Models\CostCentre;
use App\Models\GlLedger;
use App\Models\TallyExportBatch;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use ZipArchive;

final class TallyExportService
{
    public const TARGETS = [
        'account_groups',
        'ledgers',
        'cost_centres',
        'day_book',
        'sales',
        'purchase',
        'payment',
        'receipt',
        'journal',
        'contra',
        'credit_note',
        'debit_note',
        'ledger_statement',
        'package',
    ];

    public const MODES = [
        'masters_only',
        'transactions_only',
        'masters_and_transactions',
    ];

    public const TRANSACTION_SCOPES = [
        'all',
        'new_only',
        'modified_only',
    ];

    public function __construct(
        private readonly TallyAccountGroupExportPresenter $groups,
        private readonly TallyLedgerExportPresenter $ledgers,
        private readonly TallyCostCentreExportPresenter $costCentres,
        private readonly TallyVoucherExportPresenter $vouchers,
        private readonly TallyReconciliationExportPresenter $reconciliation,
        private readonly TallyVoucherQuery $voucherQuery,
        private readonly AccountingWorkspaceService $workspace,
    ) {}

    public function settingsFor(Company $company): CompanyTallyExportSetting
    {
        return CompanyTallyExportSetting::query()->firstOrCreate(
            ['company_id' => $company->id],
            [
                'target_tally_version' => TallyPrimeTemplates::MINIMUM_TALLYPRIME_VERSION,
                'include_opening_balances' => true,
            ],
        );
    }

    /**
     * @param  array{
     *     from_date?: string|null,
     *     to_date?: string|null,
     *     financial_year_id?: string|null,
     *     scope?: string,
     *     branch_scope?: string,
     *     export_mode?: string,
     *     transaction_scope?: string,
     *     voucher_types?: list<string>|null,
     *     ledger_id?: string|null,
     *     target?: string|null,
     *     include_opening_balances?: bool|null,
     * }  $input
     * @return array<string, mixed>
     */
    public function buildPreview(Company $company, ?Branch $branch, array $input): array
    {
        $this->workspace->bootstrap($company);
        $settings = $this->settingsFor($company);
        [$fromDate, $toDate] = $this->resolvePeriod($company, $input);

        $scope = (string) ($input['branch_scope'] ?? 'branch');
        $transactionScope = (string) ($input['transaction_scope'] ?? 'all');
        $types = $this->resolveVoucherTypes($input);
        $ledger = $this->resolveLedger($company, $input);

        $vouchers = $this->voucherQuery->postedVouchers(
            $company,
            $branch,
            $fromDate,
            $toDate,
            $types,
            $ledger,
            $scope,
        );

        $history = $this->exportHistoryIndex($company);
        $vouchers = $this->filterByTransactionScope($vouchers, $history, $transactionScope);

        $masterCounts = [
            'account_groups' => AccountGroup::query()->where('company_id', $company->id)->whereNull('deleted_at')->count(),
            'ledgers' => GlLedger::query()->where('company_id', $company->id)->whereNull('deleted_at')->where('is_active', true)->count(),
            'cost_centres' => CostCentre::query()->where('company_id', $company->id)->whereNull('deleted_at')->where('is_active', true)->count(),
        ];

        $voucherCounts = [];
        $totalDebit = '0.00';
        $totalCredit = '0.00';
        foreach ($vouchers as $voucher) {
            $type = $voucher->voucher_type->value;
            $voucherCounts[$type] = ($voucherCounts[$type] ?? 0) + 1;
            $totalDebit = bcadd($totalDebit, $voucher->total_debit, 2);
            $totalCredit = bcadd($totalCredit, $voucher->total_credit, 2);
        }

        [$previouslyExported, $newCount, $modifiedCount] = $this->classifyVouchers($vouchers, $history);

        $warnings = [];
        if ($previouslyExported > 0) {
            $warnings[] = "{$previouslyExported} voucher(s) were exported before. Re-importing into Tally may duplicate entries.";
        }
        if (bccomp($totalDebit, $totalCredit, 2) !== 0) {
            $warnings[] = 'Selected vouchers are not balanced in aggregate.';
        }

        return [
            'company_name' => $company->name,
            'branch_scope' => $scope,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'master_counts' => $masterCounts,
            'voucher_count' => $vouchers->count(),
            'voucher_counts' => $voucherCounts,
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'previously_exported_count' => $previouslyExported,
            'new_voucher_count' => $newCount,
            'modified_voucher_count' => $modifiedCount,
            'warnings' => $warnings,
            'target_tally_version' => $settings->target_tally_version,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{binary: string, filename: string, mime: string, batch: TallyExportBatch|null}
     */
    public function generateDownload(
        Company $company,
        ?Branch $branch,
        User $actor,
        array $input,
        bool $recordBatch = true,
    ): array {
        $settings = $this->settingsFor($company);
        [$fromDate, $toDate] = $this->resolvePeriod($company, $input);
        $target = (string) ($input['target'] ?? 'package');
        $scope = (string) ($input['branch_scope'] ?? 'branch');
        $mode = (string) ($input['export_mode'] ?? 'masters_and_transactions');
        $transactionScope = (string) ($input['transaction_scope'] ?? 'all');
        $includeOpening = (bool) ($input['include_opening_balances'] ?? $settings->include_opening_balances);
        $types = $this->resolveVoucherTypes($input);
        $ledger = $this->resolveLedger($company, $input);

        if ($target === 'package') {
            return $this->generatePackage(
                $company,
                $branch,
                $actor,
                $settings,
                $fromDate,
                $toDate,
                $scope,
                $mode,
                $transactionScope,
                $includeOpening,
                $types,
                $ledger,
                $recordBatch,
            );
        }

        return $this->generateSingleTarget(
            $company,
            $branch,
            $actor,
            $settings,
            $target,
            $fromDate,
            $toDate,
            $scope,
            $transactionScope,
            $includeOpening,
            $types,
            $ledger,
            $recordBatch,
        );
    }

    /**
     * @param  list<AccountingVoucherType>|null  $types
     * @return array{binary: string, filename: string, mime: string, batch: TallyExportBatch|null}
     */
    private function generateSingleTarget(
        Company $company,
        ?Branch $branch,
        User $actor,
        CompanyTallyExportSetting $settings,
        string $target,
        ?string $fromDate,
        ?string $toDate,
        string $scope,
        string $transactionScope,
        bool $includeOpening,
        ?array $types,
        ?GlLedger $ledger,
        bool $recordBatch,
    ): array {
        $filename = match ($target) {
            'account_groups' => 'Account_Groups.xlsx',
            'ledgers' => 'Ledger_Masters.xlsx',
            'cost_centres' => 'Cost_Centre_Masters.xlsx',
            'day_book' => 'Day_Book_Vouchers.xlsx',
            'sales' => 'Sales_Vouchers.xlsx',
            'purchase' => 'Purchase_Vouchers.xlsx',
            'payment' => 'Payment_Vouchers.xlsx',
            'receipt' => 'Receipt_Vouchers.xlsx',
            'journal' => 'Journal_Vouchers.xlsx',
            'contra' => 'Contra_Vouchers.xlsx',
            'credit_note' => 'Credit_Notes.xlsx',
            'debit_note' => 'Debit_Notes.xlsx',
            'ledger_statement' => 'Ledger_Vouchers.xlsx',
            default => throw ValidationException::withMessages(['target' => 'Unsupported Tally export target.']),
        };

        $vouchers = collect();
        if (in_array($target, ['account_groups', 'ledgers', 'cost_centres'], true)) {
            $binary = match ($target) {
                'account_groups' => $this->groups->build($company, $settings)['binary'],
                'ledgers' => $this->ledgers->build($company, $branch, $settings, $fromDate, $includeOpening)['binary'],
                'cost_centres' => $this->costCentres->build($company, $settings)['binary'],
            };
        } else {
            $resolvedTypes = $types ?? $this->typesForRegisterTarget($target);
            $export = $this->exportFilteredVouchers(
                $company,
                $branch,
                $settings,
                $fromDate,
                $toDate,
                $resolvedTypes,
                $ledger,
                $scope,
                $transactionScope,
            );
            $binary = $export['binary'];
            $vouchers = $export['vouchers'];
        }

        $batch = $recordBatch
            ? $this->recordBatch($company, $branch, $actor, $fromDate, $toDate, 'single', $scope, $vouchers, $binary, [
                'target' => $target,
                'transaction_scope' => $transactionScope,
            ])
            : null;

        return [
            'binary' => $binary,
            'filename' => $filename,
            'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'batch' => $batch,
        ];
    }

    /**
     * @param  list<AccountingVoucherType>|null  $types
     * @return array{binary: string, filename: string, mime: string, batch: TallyExportBatch|null}
     */
    private function generatePackage(
        Company $company,
        ?Branch $branch,
        User $actor,
        CompanyTallyExportSetting $settings,
        ?string $fromDate,
        ?string $toDate,
        string $scope,
        string $mode,
        string $transactionScope,
        bool $includeOpening,
        ?array $types,
        ?GlLedger $ledger,
        bool $recordBatch,
    ): array {
        $zipPath = tempnam(sys_get_temp_dir(), 'tallyzip');
        if ($zipPath === false) {
            throw new RuntimeException('Unable to allocate temporary ZIP for Tally export.');
        }

        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create Tally export ZIP.');
        }

        $allVouchers = collect();
        $masterCounts = ['account_groups' => 0, 'ledgers' => 0, 'cost_centres' => 0];
        $voucherCounts = [];

        if (in_array($mode, ['masters_only', 'masters_and_transactions'], true)) {
            $groups = $this->groups->build($company, $settings);
            $zip->addFromString('01_Account_Groups.xlsx', $groups['binary']);
            $masterCounts['account_groups'] = $groups['count'];

            $ledgerFile = $this->ledgers->build($company, $branch, $settings, $fromDate, $includeOpening);
            $zip->addFromString('02_Ledger_Masters.xlsx', $ledgerFile['binary']);
            $masterCounts['ledgers'] = $ledgerFile['count'];

            $costCentreFile = $this->costCentres->build($company, $settings);
            $zip->addFromString('03_Cost_Centre_Masters.xlsx', $costCentreFile['binary']);
            $masterCounts['cost_centres'] = $costCentreFile['count'];
        }

        if (in_array($mode, ['transactions_only', 'masters_and_transactions'], true)) {
            $registerMap = [
                '04_Sales_Vouchers.xlsx' => [AccountingVoucherType::Sales],
                '05_Purchase_Vouchers.xlsx' => [AccountingVoucherType::Purchase],
                '06_Payment_Vouchers.xlsx' => [AccountingVoucherType::Payment],
                '07_Receipt_Vouchers.xlsx' => [AccountingVoucherType::Receipt],
                '08_Journal_Vouchers.xlsx' => [AccountingVoucherType::Journal],
                '09_Contra_Vouchers.xlsx' => [AccountingVoucherType::Contra],
                '10_Credit_Notes.xlsx' => [AccountingVoucherType::CreditNote],
                '11_Debit_Notes.xlsx' => [AccountingVoucherType::DebitNote],
            ];

            foreach ($registerMap as $filename => $registerTypes) {
                if ($types !== null && $types !== []) {
                    $registerTypes = array_filter(
                        $registerTypes,
                        static fn (AccountingVoucherType $type): bool => in_array($type, $types, true),
                    );
                    if ($registerTypes === []) {
                        continue;
                    }
                }

                $export = $this->exportFilteredVouchers(
                    $company,
                    $branch,
                    $settings,
                    $fromDate,
                    $toDate,
                    $registerTypes,
                    $ledger,
                    $scope,
                    $transactionScope,
                );

                if ($export['count'] > 0) {
                    $zip->addFromString($filename, $export['binary']);
                    $allVouchers = $allVouchers->merge($export['vouchers']);
                    foreach ($registerTypes as $type) {
                        $voucherCounts[$type->value] = ($voucherCounts[$type->value] ?? 0) + $export['count'];
                    }
                }
            }
        }

        $history = TallyReconciliationExportPresenter::historyIndex(
            TallyExportBatch::query()->where('company_id', $company->id)->orderByDesc('created_at')->limit(50)->get()->values()->all(),
        );
        $reconciliation = $this->reconciliation->build($allVouchers->unique('id')->values(), $history);
        $zip->addFromString('12_Export_Reconciliation.xlsx', $reconciliation['binary']);

        $readme = $this->readmeText($settings);
        $zip->addFromString('README.txt', $readme);
        $zip->close();

        $binary = (string) file_get_contents($zipPath);
        @unlink($zipPath);

        $batch = $recordBatch
            ? $this->recordBatch($company, $branch, $actor, $fromDate, $toDate, $mode, $scope, $allVouchers->unique('id')->values(), $binary, [
                'export_mode' => $mode,
                'transaction_scope' => $transactionScope,
                'master_counts' => $masterCounts,
                'voucher_counts' => $voucherCounts,
            ])
            : null;

        return [
            'binary' => $binary,
            'filename' => 'TruckBill_Tally_Export_'.now()->format('Ymd_His').'.zip',
            'mime' => 'application/zip',
            'batch' => $batch,
        ];
    }

    /**
     * @param  list<AccountingVoucherType>|null  $types
     * @return array{binary: string, count: int, vouchers: Collection<int, AccountingVoucher>}
     */
    private function exportFilteredVouchers(
        Company $company,
        ?Branch $branch,
        CompanyTallyExportSetting $settings,
        ?string $fromDate,
        ?string $toDate,
        ?array $types,
        ?GlLedger $ledger,
        string $scope,
        string $transactionScope,
    ): array {
        $vouchers = $this->voucherQuery->postedVouchers($company, $branch, $fromDate, $toDate, $types, $ledger, $scope);
        $history = $this->exportHistoryIndex($company);
        $vouchers = $this->filterByTransactionScope($vouchers, $history, $transactionScope);

        if ($vouchers->isEmpty()) {
            $writer = new OfficeOpenXmlSpreadsheetWriter;
            $writer->addSheet(TallyPrimeTemplates::WORKSHEET_VOUCHERS, TallyPrimeTemplates::voucherColumns(), []);

            return ['binary' => $writer->toBinary(), 'count' => 0, 'vouchers' => $vouchers];
        }

        $export = $this->vouchers->buildFromCollection($vouchers, $settings);

        return [
            'binary' => $export['binary'],
            'count' => $export['count'],
            'vouchers' => $export['vouchers'],
        ];
    }

    /**
     * @param  Collection<int, AccountingVoucher>  $vouchers
     * @param  array<string, mixed>  $configuration
     */
    private function recordBatch(
        Company $company,
        ?Branch $branch,
        User $actor,
        ?string $fromDate,
        ?string $toDate,
        string $mode,
        string $scope,
        Collection $vouchers,
        string $binary,
        array $configuration,
    ): TallyExportBatch {
        $checksum = hash('sha256', $binary);
        $reference = $this->nextReference($company);

        $identities = $vouchers->map(static fn (AccountingVoucher $voucher): array => [
            'id' => $voucher->id,
            'fingerprint' => TallyVoucherQuery::voucherFingerprint($voucher),
            'voucher_number' => (string) $voucher->voucher_number,
            'imported_at' => null,
        ])->values()->all();

        $path = "tally-exports/{$company->id}/{$reference}.dat";
        Storage::disk('local')->put($path, $binary);

        return DB::transaction(function () use (
            $company,
            $branch,
            $actor,
            $fromDate,
            $toDate,
            $mode,
            $scope,
            $identities,
            $checksum,
            $reference,
            $path,
            $configuration,
            $vouchers,
        ): TallyExportBatch {
            return TallyExportBatch::query()->create([
                'company_id' => $company->id,
                'branch_id' => $branch?->id,
                'export_reference' => $reference,
                'exported_by_user_id' => $actor->id,
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'export_mode' => $mode,
                'branch_scope' => $scope,
                'master_counts' => $configuration['master_counts'] ?? [],
                'voucher_counts' => $configuration['voucher_counts'] ?? $this->countByType($vouchers),
                'voucher_identities' => $identities,
                'configuration' => $configuration,
                'file_checksum' => $checksum,
                'storage_path' => $path,
            ]);
        });
    }

    /**
     * @param  Collection<int, AccountingVoucher>  $vouchers
     * @return array<string, int>
     */
    private function countByType(Collection $vouchers): array
    {
        $counts = [];
        foreach ($vouchers as $voucher) {
            $key = $voucher->voucher_type->value;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return $counts;
    }

    private function nextReference(Company $company): string
    {
        $count = TallyExportBatch::query()->where('company_id', $company->id)->count() + 1;

        return sprintf('TEXP-%06d', $count);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: ?string, 1: ?string}
     */
    private function resolvePeriod(Company $company, array $input): array
    {
        $from = $input['from_date'] ?? null;
        $to = $input['to_date'] ?? null;

        if (isset($input['financial_year_id']) && is_string($input['financial_year_id']) && $input['financial_year_id'] !== '') {
            $period = AccountingPeriod::query()
                ->where('company_id', $company->id)
                ->where('id', $input['financial_year_id'])
                ->first();
            if ($period !== null) {
                $from = $from ?? $period->starts_on->toDateString();
                $to = $to ?? $period->ends_on->toDateString();
            }
        }

        return [$from, $to];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<AccountingVoucherType>|null
     */
    private function resolveVoucherTypes(array $input): ?array
    {
        if (! isset($input['voucher_type']) || ! is_string($input['voucher_type']) || $input['voucher_type'] === '') {
            if (! isset($input['voucher_types']) || ! is_array($input['voucher_types']) || $input['voucher_types'] === []) {
                return null;
            }

            return array_values(array_filter(array_map(
                static fn (string $value): ?AccountingVoucherType => AccountingVoucherType::tryFrom($value),
                $input['voucher_types'],
            ), static fn ($value): bool => $value instanceof AccountingVoucherType));
        }

        $single = AccountingVoucherType::tryFrom($input['voucher_type']);

        return $single !== null ? [$single] : null;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function resolveLedger(Company $company, array $input): ?GlLedger
    {
        if (! isset($input['ledger_id']) || ! is_string($input['ledger_id']) || $input['ledger_id'] === '') {
            return null;
        }

        return GlLedger::query()
            ->where('company_id', $company->id)
            ->where('id', $input['ledger_id'])
            ->first();
    }

    /**
     * @return list<AccountingVoucherType>|null
     */
    private function typesForRegisterTarget(string $target): ?array
    {
        $type = match ($target) {
            'sales' => AccountingVoucherType::Sales,
            'purchase' => AccountingVoucherType::Purchase,
            'payment' => AccountingVoucherType::Payment,
            'receipt' => AccountingVoucherType::Receipt,
            'journal' => AccountingVoucherType::Journal,
            'contra' => AccountingVoucherType::Contra,
            'credit_note' => AccountingVoucherType::CreditNote,
            'debit_note' => AccountingVoucherType::DebitNote,
            'day_book', 'ledger_statement' => null,
            default => null,
        };

        return $type !== null ? [$type] : null;
    }

    /**
     * @param  Collection<int, AccountingVoucher>  $vouchers
     * @param  array<string, array{fingerprint: string, exported: bool, imported: bool}>  $history
     * @return Collection<int, AccountingVoucher>
     */
    private function filterByTransactionScope(Collection $vouchers, array $history, string $scope): Collection
    {
        return $vouchers->filter(function (AccountingVoucher $voucher) use ($history, $scope): bool {
            $identity = $history[$voucher->id] ?? null;
            $fingerprint = TallyVoucherQuery::voucherFingerprint($voucher);

            return match ($scope) {
                'new_only' => $identity === null,
                'modified_only' => $identity !== null && $identity['fingerprint'] !== $fingerprint,
                default => true,
            };
        })->values();
    }

    /**
     * @return array<string, array{fingerprint: string, exported: bool, imported: bool}>
     */
    private function exportHistoryIndex(Company $company): array
    {
        return TallyReconciliationExportPresenter::historyIndex(
            TallyExportBatch::query()->where('company_id', $company->id)->orderByDesc('created_at')->get()->values()->all(),
        );
    }

    /**
     * @param  Collection<int, AccountingVoucher>  $vouchers
     * @param  array<string, array{fingerprint: string, exported: bool, imported: bool}>  $history
     * @return array{0: int, 1: int, 2: int}
     */
    private function classifyVouchers(Collection $vouchers, array $history): array
    {
        $exported = 0;
        $new = 0;
        $modified = 0;

        foreach ($vouchers as $voucher) {
            $identity = $history[$voucher->id] ?? null;
            if ($identity === null) {
                $new++;

                continue;
            }

            $exported++;
            $fingerprint = TallyVoucherQuery::voucherFingerprint($voucher);
            if ($identity['fingerprint'] !== $fingerprint) {
                $modified++;
            }
        }

        return [$exported, $new, $modified];
    }

    private function readmeText(CompanyTallyExportSetting $settings): string
    {
        return implode("\n", [
            'TruckBill Nexus — TallyPrime Export Package',
            'Minimum TallyPrime version: '.$settings->target_tally_version,
            '',
            'Import order:',
            '1. Open your intended Company in TallyPrime and back up data.',
            '2. Import 01_Account_Groups.xlsx (Default Template / Group).',
            '3. Import 02_Ledger_Masters.xlsx (Default Template / Ledger).',
            '4. Import 03_Cost_Centre_Masters.xlsx if applicable.',
            '5. Import register voucher files (04–11) using the All Vouchers multi-row template.',
            '6. Review Tally import summary and verify counts against 12_Export_Reconciliation.xlsx.',
            '',
            'Note: 12_Export_Reconciliation.xlsx is for verification only — do not import into Tally.',
            'Real TallyPrime import certification: see docs/engineering/TALLY_EXPORT.md.',
        ]);
    }

    public function batchBinary(TallyExportBatch $batch): ?string
    {
        if ($batch->storage_path === null || ! Storage::disk('local')->exists($batch->storage_path)) {
            return null;
        }

        return Storage::disk('local')->get($batch->storage_path);
    }
}
