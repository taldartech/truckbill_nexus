<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\ExpenseImport;

use App\Domains\Master\Catalogue\DefaultExpenseCategoryCatalogue;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Catalogue\Enums\ProtectedExpenseCategory;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseDateFormat;
use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportBatchStatus;
use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportKind;
use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportRowStatus;
use App\Domains\OwnFleet\ExpenseImport\Exceptions\ExpenseImportDomainException;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\ExpenseImportBatch;
use App\Models\ExpenseImportRow;
use App\Models\OwnerCatalogueItem;
use App\Models\Trip;
use App\Models\TripExpense;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditWriter;
use App\Support\Import\SpreadsheetGridReader;
use App\Support\Money\DecimalMoney;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ExpenseImportPreviewService
{
    public const int MAX_EXPENSE_ROWS = 2000;

    public const int FASTAG_RANGE_DAYS = 7;

    private const array EDITABLE_FIELDS = ['transaction_date', 'litres', 'rate', 'amount', 'reference', 'location', 'vendor_due', 'vendor_party_id', 'vehicle_id', 'trip_id'];

    public function __construct(
        private readonly ExpenseImportAccess $access = new ExpenseImportAccess,
        private readonly SpreadsheetGridReader $reader = new SpreadsheetGridReader,
        private readonly ExpenseImportFieldCatalog $catalog = new ExpenseImportFieldCatalog,
        private readonly ExpenseColumnMapper $mapper = new ExpenseColumnMapper,
        private readonly ExpenseValueNormalizer $normalizer = new ExpenseValueNormalizer,
        private readonly DefaultExpenseCategoryCatalogue $categories = new DefaultExpenseCategoryCatalogue,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly PartyOptionQuery $parties = new PartyOptionQuery,
    ) {}

    /**
     * Stores the statement with suggested columns for the user to confirm.
     *
     * @return array<string, mixed>
     */
    public function upload(User $actor, Company $company, Branch $branch, ExpenseImportKind $kind, UploadedFile $file): array
    {
        $this->access->assertCanImport($actor, $company, $branch);
        $grid = $this->reader->read($file);

        $this->categoryId($company, $kind);
        $detected = $this->mapper->detect($grid, $kind);
        $map = $this->rememberedMap($company, $branch, $kind, $detected['headers']) ?? $detected['column_map'];
        $vehicleId = isset($map['vehicle']) ? null : $this->statementVehicle($company, array_slice($grid, 0, $detected['header_row']));

        $path = $file->storeAs(
            'expense-imports/'.$company->id,
            (string) Str::uuid().'.'.strtolower($file->getClientOriginalExtension()),
        );
        if (! is_string($path) || $path === '') {
            throw new ExpenseImportDomainException('The uploaded file could not be stored.');
        }

        $batch = ExpenseImportBatch::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'kind' => $kind,
            'status' => ExpenseImportBatchStatus::Uploaded,
            'original_filename' => mb_substr($file->getClientOriginalName(), 0, 255),
            'stored_path' => $path,
            'content_hash' => hash_file('sha256', $file->getRealPath() ?: $path) ?: hash('sha256', $path),
            'header_row' => $detected['header_row'],
            'column_map' => $map,
            'date_format' => ExpenseDateFormat::Auto->value,
            'defaults' => [
                'headers' => $detected['headers'],
                'vehicle_id' => $vehicleId,
                'paid_from_bank_cash_account_id' => $this->suggestedAccount($company, $branch, $kind),
            ],
            'created_by_user_id' => $actor->id,
        ]);

        $this->audit->write(
            AuditAction::Created,
            ExpenseImportBatch::class,
            $batch->id,
            remark: 'Upload bulk expense statement',
            after: ['kind' => $kind->value, 'filename' => $batch->original_filename],
        );

        return $this->present($batch->refresh());
    }

    /**
     * Rebuilds the preview from the stored file with the chosen columns.
     *
     * @param  array<string, mixed>|null  $columnMap
     * @return array<string, mixed>
     */
    public function preview(
        User $actor,
        Company $company,
        Branch $branch,
        ExpenseImportBatch $batch,
        int $headerRow,
        ?array $columnMap,
        ExpenseDateFormat $dateFormat,
        ?string $vehicleId,
        ?string $statementDate = null,
        ?string $statementDateTo = null,
    ): array {
        $this->assertEditable($actor, $company, $branch, $batch);
        if ((int) $batch->imported_records > 0
            || ExpenseImportRow::query()->where('expense_import_batch_id', $batch->id)->whereNotNull('created_expense_id')->exists()) {
            throw new ExpenseImportDomainException('Columns cannot be changed after rows from this file were imported.');
        }

        $grid = $this->readStoredGrid($batch);
        if (! isset($grid[$headerRow])) {
            throw ValidationException::withMessages(['header_row' => 'The header row is outside the uploaded file.']);
        }
        $headers = $grid[$headerRow];
        $map = $columnMap === null
            ? $this->mapper->suggest($headers, $batch->kind)
            : $this->mapper->sanitize($columnMap, $batch->kind, $headers);

        if ($vehicleId !== null && ! isset($this->vehicles($company)[$vehicleId])) {
            throw ValidationException::withMessages(['vehicle_id' => 'The selected vehicle is not available.']);
        }

        $defaults = [...($batch->defaults ?? []), 'headers' => $headers, 'vehicle_id' => $vehicleId];
        if ($statementDate !== null) {
            $defaults['statement_date'] = $statementDate;
            $defaults['statement_date_to'] = $batch->kind === ExpenseImportKind::Fastag
                ? ($statementDateTo ?? $statementDate)
                : $statementDate;
        }

        $batch->forceFill([
            'header_row' => $headerRow,
            'column_map' => $map,
            'defaults' => $defaults,
        ]);

        if ($columnMap === null) {
            DB::transaction(function () use ($batch): void {
                ExpenseImportRow::query()->where('expense_import_batch_id', $batch->id)->delete();
                $batch->forceFill([
                    'status' => ExpenseImportBatchStatus::Uploaded,
                    'date_format' => ExpenseDateFormat::Auto->value,
                    'skipped_records' => 0,
                    'defaults' => [...($batch->defaults ?? []), 'other_dates' => 0],
                ]);
                $this->refreshSummary($batch);
            });

            return $this->present($batch);
        }

        $missing = $this->mapper->missingRequirement($map, $batch->kind, $vehicleId !== null);
        if ($missing !== null) {
            throw ValidationException::withMessages(['column_map' => $missing]);
        }

        $range = $this->statementRange($batch, $statementDate, $statementDateTo);
        $this->buildRows($company, $branch, $batch, $grid, $map, $dateFormat, $range['from'], $range['to']);

        return $this->present($batch->refresh());
    }

    /**
     * Sets the vendor used by Fuel rows without a Fuel Station.
     *
     * @return array<string, mixed>
     */
    public function updateDefaultVendor(User $actor, Company $company, Branch $branch, ExpenseImportBatch $batch, ?string $vendorId): array
    {
        $this->assertEditable($actor, $company, $branch, $batch);
        if ($batch->kind !== ExpenseImportKind::Fuel) {
            throw new ExpenseImportDomainException('A default fuel pump applies only to Fuel uploads.');
        }
        $this->assertVendor($company, $branch, $vendorId);

        DB::transaction(function () use ($company, $branch, $batch, $vendorId): void {
            $locked = ExpenseImportBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === ExpenseImportBatchStatus::Processing) {
                throw new ExpenseImportDomainException('This import is being processed.');
            }
            $locked->defaults = [...($locked->defaults ?? []), 'vendor_party_id' => $vendorId];
            $this->revalidate($company, $branch, $locked);
        });

        return $this->present($batch->refresh());
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public function updateRow(
        User $actor,
        Company $company,
        Branch $branch,
        ExpenseImportBatch $batch,
        ExpenseImportRow $row,
        array $changes,
    ): array {
        $this->assertEditable($actor, $company, $branch, $batch);
        if ($row->expense_import_batch_id !== $batch->id || $this->presentedStatus($row) === ExpenseImportRowStatus::Imported) {
            throw new ExpenseImportDomainException('This import row cannot be edited.');
        }

        if ($batch->kind === ExpenseImportKind::Fuel) {
            if (array_key_exists('location', $changes)) {
                throw ValidationException::withMessages(['vendor_party_id' => 'Choose a fuel pump or vendor from the list.']);
            }
            if (array_key_exists('vendor_party_id', $changes)) {
                $this->assertVendor($company, $branch, filled($changes['vendor_party_id']) ? (string) $changes['vendor_party_id'] : null);
                $changes['location'] = '';
            }
        } else {
            unset($changes['vendor_party_id'], $changes['vendor_due']);
        }

        $source = $this->source($row);
        foreach (self::EDITABLE_FIELDS as $field) {
            if (array_key_exists($field, $changes)) {
                $source[$field] = trim((string) ($changes[$field] ?? ''));
            }
        }
        if (array_key_exists('transaction_date', $changes)) {
            unset($source['transaction_time']);
        }

        $row->source = array_filter($source, static fn (string $value): bool => $value !== '');
        $row->save();

        $this->revalidate($company, $branch, $batch);

        return $this->present($batch->refresh());
    }

    /**
     * Re-checks every row that has not been imported yet.
     */
    public function revalidate(Company $company, Branch $branch, ExpenseImportBatch $batch): void
    {
        $rows = ExpenseImportRow::query()
            ->where('expense_import_batch_id', $batch->id)
            ->where('status', '!=', ExpenseImportRowStatus::Imported->value)
            ->orderBy('row_number')
            ->get();

        $sources = [];
        foreach ($rows as $row) {
            $sources[(int) $row->row_number] = $this->source($row);
        }

        $evaluated = $this->evaluator($company, $branch, $batch)->evaluate($sources);

        DB::transaction(function () use ($rows, $evaluated): void {
            foreach ($rows as $row) {
                $result = $evaluated[(int) $row->row_number];
                $row->forceFill([
                    'status' => $result['status'],
                    'source' => $result['source'],
                    'payload' => $result['payload'],
                    'errors' => $result['errors'],
                    'fingerprint' => $result['fingerprint'],
                    'vehicle_id' => $result['vehicle_id'],
                    'trip_id' => $result['trip_id'],
                ]);
                if ($row->isDirty()) {
                    $row->save();
                }
            }
        });

        $this->refreshSummary($batch);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(ExpenseImportBatch $batch): array
    {
        $defaults = $batch->defaults ?? [];
        if (! isset($defaults['headers']) && (int) $batch->imported_records === 0 && Storage::exists($batch->stored_path)) {
            $detected = $this->mapper->detect($this->readStoredGrid($batch), $batch->kind, $batch->header_row === null ? null : (int) $batch->header_row);
            $defaults['headers'] = $detected['headers'];
            $batch->header_row = max(0, $detected['header_row']);
            $batch->column_map ??= $detected['column_map'];
        }
        $map = $this->storedMap($batch);
        $vehicleId = filled($defaults['vehicle_id'] ?? null) ? (string) $defaults['vehicle_id'] : null;

        $stored = ExpenseImportRow::query()
            ->where('expense_import_batch_id', $batch->id)
            ->orderBy('row_number')
            ->get();
        $expenses = $this->createdExpenses((string) $batch->company_id, $stored);
        $reimported = $this->reimportedRows($batch, $stored, $expenses);
        $current = '0.00';
        $rows = [];
        foreach ($stored as $row) {
            $expense = $row->created_expense_id !== null ? ($expenses[$row->created_expense_id] ?? null) : null;
            if ($row->status === ExpenseImportRowStatus::Imported) {
                $current = bcadd($current, $this->currentAmount($row, $expense), 2);
            }
            $presented = $this->presentRow($row, $expense);
            if (isset($reimported[$row->id])) {
                $presented['later_change'] = null;
                $presented['status'] = ExpenseImportRowStatus::Imported->value;
                $presented['errors'] = [ExpenseDuplicateDetector::ALREADY_IMPORTED];
            }
            $rows[] = $presented;
        }

        return [
            'batch' => [
                'id' => $batch->id,
                'kind' => $batch->kind->value,
                'status' => $batch->status->value,
                'filename' => $batch->original_filename,
                'header_row' => (int) $batch->header_row,
                'headers' => array_values((array) ($defaults['headers'] ?? [])),
                'column_map' => (object) $map,
                'date_format' => $batch->date_format,
                'vehicle_id' => $vehicleId,
                'statement_date' => filled($defaults['statement_date'] ?? null) ? (string) $defaults['statement_date'] : null,
                'statement_date_to' => filled($defaults['statement_date_to'] ?? null) ? (string) $defaults['statement_date_to'] : null,
                'paid_from_bank_cash_account_id' => $defaults['paid_from_bank_cash_account_id'] ?? null,
                'vendor_party_id' => $defaults['vendor_party_id'] ?? null,
                'mapping_error' => $this->mapper->missingRequirement($map, $batch->kind, $vehicleId !== null),
                'fields' => array_map(
                    static fn (array $field): array => ['key' => $field['key'], 'label' => $field['label'], 'required' => $field['required']],
                    $this->catalog->fields($batch->kind),
                ),
                'summary' => [
                    'total' => (int) $batch->total_records,
                    'valid' => (int) $batch->valid_records,
                    'invalid' => (int) $batch->invalid_records,
                    'duplicate' => (int) $batch->duplicate_records,
                    'unmatched' => (int) $batch->unmatched_records,
                    'imported' => (int) $batch->imported_records,
                    'failed' => (int) $batch->failed_records,
                    'skipped' => (int) $batch->skipped_records,
                    'other_dates' => (int) ($defaults['other_dates'] ?? 0),
                    'total_amount' => (string) $batch->total_amount,
                    'imported_amount' => (string) $batch->imported_amount,
                    'current_amount' => $current,
                ],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * Current value of the expenses each batch created.
     *
     * @param  Collection<int, ExpenseImportBatch>  $batches
     * @return array<string, numeric-string>
     */
    public function currentTotals(Company $company, Collection $batches): array
    {
        $imported = $batches->filter(static fn (ExpenseImportBatch $batch): bool => (int) $batch->imported_records > 0);
        if ($imported->isEmpty()) {
            return [];
        }

        $rows = ExpenseImportRow::query()
            ->whereIn('expense_import_batch_id', $imported->pluck('id')->all())
            ->where('status', ExpenseImportRowStatus::Imported->value)
            ->get(['expense_import_batch_id', 'created_expense_id', 'created_expense_type', 'payload']);
        $expenses = $this->createdExpenses((string) $company->id, $rows);

        $totals = [];
        foreach ($rows as $row) {
            $batchId = (string) $row->expense_import_batch_id;
            $expense = $row->created_expense_id !== null ? ($expenses[$row->created_expense_id] ?? null) : null;
            $totals[$batchId] = bcadd($totals[$batchId] ?? '0.00', $this->currentAmount($row, $expense), 2);
        }

        return $totals;
    }

    public function assertBatch(Company $company, Branch $branch, ExpenseImportBatch $batch): void
    {
        if ($batch->company_id !== $company->id || $batch->branch_id !== $branch->id) {
            throw new ExpenseImportDomainException('Import batch not found.');
        }
    }

    public function refreshSummary(ExpenseImportBatch $batch): void
    {
        $counts = array_fill_keys(array_column(ExpenseImportRowStatus::cases(), 'value'), 0);
        $total = '0.00';
        $imported = '0.00';

        $rows = ExpenseImportRow::query()
            ->where('expense_import_batch_id', $batch->id)
            ->get(['status', 'payload']);
        foreach ($rows as $row) {
            $counts[$row->status->value]++;
            $amount = DecimalMoney::normalize($row->payload['amount'] ?? '0');
            $total = bcadd($total, $amount, 2);
            if ($row->status === ExpenseImportRowStatus::Imported) {
                $imported = bcadd($imported, $amount, 2);
            }
        }

        $batch->forceFill([
            'total_records' => $rows->count(),
            'valid_records' => $counts['valid'] + $counts['potential_duplicate'],
            'invalid_records' => $counts['invalid'],
            'duplicate_records' => $counts['duplicate'],
            'unmatched_records' => $counts['unmatched'],
            'imported_records' => $counts['imported'],
            'failed_records' => $counts['failed'],
            'total_amount' => $total,
            'imported_amount' => $imported,
        ])->save();
    }

    public function categoryId(Company $company, ExpenseImportKind $kind): string
    {
        $this->categories->ensureForCompany($company);
        $categories = OwnerCatalogueItem::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('catalogue_type', OwnerCatalogueType::ExpenseCategory->value)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get(['id', 'name', 'system_key']);

        $category = $kind === ExpenseImportKind::Fuel
            ? $categories->first(static fn (OwnerCatalogueItem $item): bool => $item->system_key === ProtectedExpenseCategory::Fuel->value
                || ProtectedExpenseCategory::fromDisplayName((string) $item->name) === ProtectedExpenseCategory::Fuel)
            : ($categories->first(static fn (OwnerCatalogueItem $item): bool => str_contains(mb_strtolower((string) $item->name), 'fastag'))
                ?? $categories->first(static fn (OwnerCatalogueItem $item): bool => str_contains(mb_strtolower((string) $item->name), 'toll')));

        if ($category === null) {
            throw new ExpenseImportDomainException('Add an active '.$kind->label().' expense category before uploading.');
        }

        return (string) $category->id;
    }

    /**
     * @return Collection<int, BankCashAccount>
     */
    public function accounts(Company $company, Branch $branch): Collection
    {
        return BankCashAccount::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->where(function ($query) use ($branch): void {
                $query->whereNull('branch_id')->orWhere('branch_id', $branch->id);
            })
            ->orderBy('name')
            ->get(['id', 'name', 'account_kind']);
    }

    /**
     * @return array<string, Vehicle>
     */
    public function vehicles(Company $company): array
    {
        $vehicles = [];
        foreach (Vehicle::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->orderBy('registration_number')
            ->get(['id', 'registration_number']) as $vehicle) {
            $vehicles[(string) $vehicle->id] = $vehicle;
        }

        return $vehicles;
    }

    /**
     * @return array<string, string> Party id => vendor name, pump vendors first.
     */
    public function vendors(Company $company, Branch $branch): array
    {
        $vendors = [];
        foreach ([PartyRoleType::PumpVendor, PartyRoleType::GeneralVendor, PartyRoleType::Transporter] as $role) {
            foreach ($this->parties->forRoles($company, $branch, $role) as $party) {
                $vendors[(string) $party['id']] ??= (string) $party['name'];
            }
        }

        return $vendors;
    }

    private function assertVendor(Company $company, Branch $branch, ?string $vendorId): void
    {
        if ($vendorId !== null && ! isset($this->vendors($company, $branch)[$vendorId])) {
            throw ValidationException::withMessages(['vendor_party_id' => 'The selected vendor is not available.']);
        }
    }

    /**
     * @param  Collection<int, ExpenseImportRow>  $rows
     * @return array<string, TripExpense>
     */
    private function createdExpenses(string $companyId, Collection $rows): array
    {
        $ids = $rows
            ->filter(static fn (ExpenseImportRow $row): bool => $row->created_expense_id !== null && $row->created_expense_type === TripExpense::class)
            ->pluck('created_expense_id')
            ->values()
            ->all();
        if ($ids === []) {
            return [];
        }

        return TripExpense::withTrashed()
            ->where('company_id', $companyId)
            ->whereIn('id', $ids)
            ->get(['id', 'amount', 'expense_date', 'vendor_party_id', 'is_credit_payable', 'deleted_at'])
            ->keyBy('id')
            ->all();
    }

    /**
     * Imported rows whose trip expense was deleted and that can be imported again.
     *
     * @param  list<string>  $rowIds
     * @return list<string>
     */
    public function reimportableRowIds(ExpenseImportBatch $batch, array $rowIds): array
    {
        $wanted = array_flip($rowIds);
        $rows = ExpenseImportRow::query()
            ->where('expense_import_batch_id', $batch->id)
            ->where('status', ExpenseImportRowStatus::Imported->value)
            ->where('created_expense_type', TripExpense::class)
            ->whereNotNull('created_expense_id')
            ->get()
            ->filter(static fn (ExpenseImportRow $row): bool => isset($wanted[$row->id]))
            ->values();
        if ($rows->isEmpty()) {
            return [];
        }

        $expenses = $this->createdExpenses((string) $batch->company_id, $rows);
        $reimported = $this->reimportedRows($batch, $rows, $expenses);
        $ids = [];
        foreach ($rows as $row) {
            if ($this->laterChange($row, $row->payload ?? [], $expenses[$row->created_expense_id] ?? null) === 'deleted'
                && ! isset($reimported[$row->id])) {
                $ids[] = (string) $row->id;
            }
        }

        return $ids;
    }

    /**
     * Deleted rows whose transaction has since been imported again.
     *
     * @param  Collection<int, ExpenseImportRow>  $rows
     * @param  array<string, TripExpense>  $expenses
     * @return array<string, true>
     */
    private function reimportedRows(ExpenseImportBatch $batch, Collection $rows, array $expenses): array
    {
        $detector = new ExpenseDuplicateDetector($batch->kind);
        $candidates = [];
        $keys = [];
        foreach ($rows as $row) {
            if ($row->created_expense_type !== TripExpense::class || $row->created_expense_id === null) {
                continue;
            }
            $expense = $expenses[$row->created_expense_id] ?? null;
            if ($expense !== null && ! $expense->trashed()) {
                continue;
            }
            $payload = $row->payload ?? [];
            if ($row->status !== ExpenseImportRowStatus::Imported) {
                if ($this->presentedStatus($row) === ExpenseImportRowStatus::Imported) {
                    $candidates[(string) $row->id] = null;
                }

                continue;
            }
            $at = $payload['transacted_at'] ?? $payload['expense_date'] ?? null;
            if ($at === null || $row->vehicle_id === null || ! isset($payload['amount'])) {
                continue;
            }
            $identity = [
                'reference' => $payload['reference'] ?? '',
                'transacted_at' => $at,
                'amount' => DecimalMoney::normalize($payload['amount']),
                'vehicle_id' => $row->vehicle_id,
            ];
            $candidates[(string) $row->id] = $identity;
            array_push($keys, ...$detector->keys($identity));
        }

        $detector->load((string) $batch->company_id, '', $keys, [], []);

        $found = [];
        foreach ($candidates as $id => $identity) {
            if ($identity === null || $detector->isImported($identity)) {
                $found[$id] = true;
            }
        }

        return $found;
    }

    /**
     * @return numeric-string
     */
    private function currentAmount(ExpenseImportRow $row, ?TripExpense $expense): string
    {
        if ($row->created_expense_type !== TripExpense::class || $row->created_expense_id === null) {
            return DecimalMoney::normalize($row->payload['amount'] ?? '0');
        }

        return $expense === null || $expense->trashed() ? '0.00' : DecimalMoney::normalize($expense->amount);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function laterChange(ExpenseImportRow $row, array $payload, ?TripExpense $expense): ?string
    {
        if ($row->created_expense_type !== TripExpense::class || $row->created_expense_id === null) {
            return null;
        }
        if ($expense === null || $expense->trashed()) {
            return 'deleted';
        }
        if ($row->status !== ExpenseImportRowStatus::Imported) {
            return null;
        }

        $vendorChanged = array_key_exists('vendor_party_id', $payload)
            && ($payload['vendor_party_id'] ?: null) !== $expense->vendor_party_id;
        $dueChanged = array_key_exists('vendor_due', $payload)
            && (bool) $payload['vendor_due'] !== (bool) $expense->is_credit_payable;
        $amountChanged = bccomp(DecimalMoney::normalize($payload['amount'] ?? '0'), DecimalMoney::normalize($expense->amount), 2) !== 0;
        $dateChanged = ($payload['expense_date'] ?? null) !== $expense->expense_date->toDateString();

        return $vendorChanged || $dueChanged || $amountChanged || $dateChanged ? 'edited' : null;
    }

    private function assertEditable(User $actor, Company $company, Branch $branch, ExpenseImportBatch $batch): void
    {
        $this->assertBatch($company, $branch, $batch);
        $this->access->assertCanImport($actor, $company, $branch);
        if ($batch->status === ExpenseImportBatchStatus::Processing) {
            throw new ExpenseImportDomainException('This import is being processed.');
        }
    }

    /**
     * @param  list<list<string>>  $grid
     * @param  array<string, int>  $map
     */
    private function buildRows(
        Company $company,
        Branch $branch,
        ExpenseImportBatch $batch,
        array $grid,
        array $map,
        ExpenseDateFormat $dateFormat,
        string $fromDate,
        string $toDate,
    ): void {
        $headerRow = (int) $batch->header_row;
        $filters = $this->mapper->filters($grid[$headerRow] ?? [], $map);
        $sources = [];
        $skipped = 0;

        foreach (array_slice($grid, $headerRow + 1, preserve_keys: true) as $index => $cells) {
            $source = [];
            foreach ($map as $field => $column) {
                $value = trim($cells[$column] ?? '');
                if ($value !== '') {
                    $source[$field] = mb_substr($value, 0, 255);
                }
            }
            if ($source === []) {
                continue;
            }
            if ($this->isNonExpense($source, $cells, $filters)) {
                $skipped++;

                continue;
            }
            $sources[$index + 1] = $source;
        }

        if ($dateFormat === ExpenseDateFormat::Auto) {
            $dateFormat = $this->normalizer->inferDateFormat(array_column($sources, 'transaction_date'));
        }

        $timezone = CompanyBusinessClock::timezone($company);
        $otherDates = 0;
        foreach ($sources as $rowNumber => $source) {
            $parsed = $this->normalizer->parseDateTime(
                $source['transaction_date'] ?? '',
                $source['transaction_time'] ?? '',
                $dateFormat,
                $timezone,
            );
            if ($parsed === null) {
                continue;
            }
            $rowDate = $parsed['at']->toDateString();
            if ($rowDate < $fromDate || $rowDate > $toDate) {
                unset($sources[$rowNumber]);
                $otherDates++;
            }
        }

        if ($sources === []) {
            throw ValidationException::withMessages([
                'file' => $this->emptyRangeMessage($batch->kind, $fromDate, $toDate),
            ]);
        }
        if (count($sources) > self::MAX_EXPENSE_ROWS) {
            throw ValidationException::withMessages([
                'file' => 'The statement has more than '.self::MAX_EXPENSE_ROWS.' expense rows. Split it into smaller files.',
            ]);
        }

        $batch->forceFill([
            'date_format' => $dateFormat->value,
            'skipped_records' => $skipped,
            'defaults' => [...($batch->defaults ?? []), 'other_dates' => $otherDates],
        ]);

        $evaluated = $this->evaluator($company, $branch, $batch)->evaluate($sources);
        $now = now();
        $inserts = [];
        foreach ($evaluated as $row) {
            $inserts[] = [
                'id' => (string) Str::uuid(),
                'company_id' => $batch->company_id,
                'expense_import_batch_id' => $batch->id,
                'row_number' => $row['row_number'],
                'status' => $row['status']->value,
                'selected' => false,
                'source' => json_encode($row['source'], JSON_THROW_ON_ERROR),
                'payload' => json_encode($row['payload'], JSON_THROW_ON_ERROR),
                'errors' => json_encode($row['errors'], JSON_THROW_ON_ERROR),
                'fingerprint' => $row['fingerprint'],
                'vehicle_id' => $row['vehicle_id'],
                'trip_id' => $row['trip_id'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::transaction(function () use ($batch, $inserts): void {
            ExpenseImportRow::query()->where('expense_import_batch_id', $batch->id)->delete();
            foreach (array_chunk($inserts, 500) as $chunk) {
                ExpenseImportRow::query()->insert($chunk);
            }
            $batch->status = ExpenseImportBatchStatus::Previewed;
            $this->refreshSummary($batch);
        });
    }

    /**
     * Totals, recharges, refunds and failed transactions on provider statements.
     *
     * @param  array<string, string>  $source
     * @param  list<string>  $cells
     * @param  array<string, int>  $filters
     */
    private function isNonExpense(array $source, array $cells, array $filters): bool
    {
        $date = $source['transaction_date'] ?? '';
        if (preg_match('/^(?:grand\s+|sub\s*)?totals?\b|^(?:opening|closing)\s+balance/i', $date) === 1) {
            return true;
        }
        if ($date === '') {
            foreach ($cells as $cell) {
                if (preg_match('/^(?:grand\s+|sub\s*)?totals?\b/i', trim($cell)) === 1) {
                    return true;
                }
            }
            if (! isset($source['vehicle']) && ! isset($source['amount']) && ! isset($source['litres'])) {
                return true;
            }
        }

        $amount = $source['amount'] ?? '';
        if (preg_match('/\bcr\.?$/i', $amount) === 1) {
            return true;
        }

        $credit = isset($filters['credit']) ? $this->normalizer->parseDecimal($cells[$filters['credit']] ?? '') : null;
        $debit = $this->normalizer->parseDecimal($amount);
        if ($debit !== null && bccomp($debit, '0', 2) <= 0) {
            return true;
        }
        if ($credit !== null && bccomp($credit, '0', 2) === 1 && ($debit === null || bccomp($debit, '0', 2) === 0)) {
            return true;
        }

        $direction = isset($filters['direction']) ? strtolower(trim($cells[$filters['direction']] ?? '')) : '';
        if ($direction !== '' && preg_match('/^(?:cr|credit)$|recharge|top[\s-]?up|refund|reversal|cashback|reload|payment received/', $direction) === 1) {
            return true;
        }

        $status = isset($filters['status']) ? strtolower(trim($cells[$filters['status']] ?? '')) : '';
        if ($status !== '' && preg_match('/fail|declin|reject|cancel|revers|void/', $status) === 1) {
            return true;
        }

        $location = strtolower($source['location'] ?? '');

        return $debit === null
            && preg_match('/\b(?:recharge|top[\s-]?up|refund|cashback)\b/', $location) === 1;
    }

    /**
     * @return array{from: string, to: string}
     */
    private function statementRange(ExpenseImportBatch $batch, ?string $statementDate, ?string $statementDateTo): array
    {
        $defaults = $batch->defaults ?? [];
        $from = $statementDate ?? (filled($defaults['statement_date'] ?? null) ? (string) $defaults['statement_date'] : null);
        if ($from === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1) {
            throw ValidationException::withMessages([
                'statement_date' => $batch->kind === ExpenseImportKind::Fuel
                    ? 'Choose the fuel date.'
                    : 'Choose the start date.',
            ]);
        }

        $to = $from;
        if ($batch->kind === ExpenseImportKind::Fastag) {
            $to = $statementDateTo ?? (filled($defaults['statement_date_to'] ?? null) ? (string) $defaults['statement_date_to'] : $from);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) !== 1) {
                throw ValidationException::withMessages(['statement_date_to' => 'Choose the end date.']);
            }
            if ($to < $from) {
                throw ValidationException::withMessages(['statement_date_to' => 'The end date must be on or after the start date.']);
            }
            $latest = (new \DateTimeImmutable($from))->modify('+'.self::FASTAG_RANGE_DAYS.' days')->format('Y-m-d');
            if ($to > $latest) {
                throw ValidationException::withMessages([
                    'statement_date_to' => 'The end date cannot be more than '.self::FASTAG_RANGE_DAYS.' days after the start date.',
                ]);
            }
        }

        return ['from' => $from, 'to' => $to];
    }

    private function emptyRangeMessage(ExpenseImportKind $kind, string $fromDate, string $toDate): string
    {
        $from = (new \DateTimeImmutable($fromDate))->format('d/m/Y');
        if ($kind === ExpenseImportKind::Fuel || $fromDate === $toDate) {
            return $kind === ExpenseImportKind::Fuel
                ? 'No fuel transactions were found for '.$from.' in this statement.'
                : 'No toll transactions were found for '.$from.' in this statement.';
        }

        return 'No toll transactions were found for '.$from.' to '.(new \DateTimeImmutable($toDate))->format('d/m/Y').' in this statement.';
    }

    private function evaluator(Company $company, Branch $branch, ExpenseImportBatch $batch): ExpenseImportRowEvaluator
    {
        $timezone = CompanyBusinessClock::timezone($company);
        $trips = Trip::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('status', '!=', TripStatus::Cancelled->value)
            ->whereNotNull('vehicle_id')
            ->with('lorryReceipt:id,lr_number,lr_date')
            ->orderByDesc('created_at')
            ->get(['id', 'vehicle_id', 'lorry_receipt_id', 'status', 'departure_at', 'start_at', 'actual_arrival_at', 'expected_end_at']);

        $defaults = $batch->defaults ?? [];

        return new ExpenseImportRowEvaluator(
            companyId: (string) $company->id,
            kind: $batch->kind,
            categoryId: $this->categoryId($company, $batch->kind),
            dateFormat: ExpenseDateFormat::tryFrom((string) $batch->date_format) ?? ExpenseDateFormat::Dmy,
            timezone: $timezone,
            vehicles: $this->vehicles($company),
            trips: new ExpenseTripMatcher($trips, $timezone),
            vendors: $batch->kind === ExpenseImportKind::Fuel ? $this->vendors($company, $branch) : [],
            defaultVehicleId: filled($defaults['vehicle_id'] ?? null) ? (string) $defaults['vehicle_id'] : null,
            defaultVendorId: filled($defaults['vendor_party_id'] ?? null) ? (string) $defaults['vendor_party_id'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function presentRow(ExpenseImportRow $row, ?TripExpense $expense): array
    {
        $payload = $row->payload ?? [];
        $source = $this->source($row);

        return [
            'id' => $row->id,
            'row_number' => (int) $row->row_number,
            'status' => $this->presentedStatus($row)->value,
            'errors' => array_values($row->errors ?? []),
            'vehicle_id' => $row->vehicle_id,
            'trip_id' => $row->trip_id,
            'transacted_at' => $payload['transacted_at'] ?? $payload['expense_date'] ?? null,
            'vehicle_number' => $payload['vehicle_number'] ?? ($source['vehicle'] ?? ''),
            'amount' => $payload['amount'] ?? null,
            'litres' => $payload['litres'] ?? null,
            'rate' => $payload['rate'] ?? null,
            'reference' => $payload['reference'] ?? '',
            'location' => $payload['location'] ?? '',
            'vendor_party_id' => $payload['vendor_party_id'] ?? null,
            'vendor_name' => $payload['vendor_name'] ?? null,
            'vendor_due' => (bool) ($payload['vendor_due'] ?? false),
            'later_change' => $this->laterChange($row, $payload, $expense),
            'trip_label' => $payload['trip_label'] ?? null,
            'trip_options' => $payload['trip_options'] ?? [],
            'source' => (object) $source,
        ];
    }

    /**
     * A transaction imported by an earlier upload is shown as imported, while the stored
     * duplicate status keeps it out of this batch's imported totals and open to revalidation.
     */
    private function presentedStatus(ExpenseImportRow $row): ExpenseImportRowStatus
    {
        if ($row->status === ExpenseImportRowStatus::Duplicate
            && in_array(ExpenseDuplicateDetector::ALREADY_IMPORTED, $row->errors ?? [], true)) {
            return ExpenseImportRowStatus::Imported;
        }

        return $row->status;
    }

    /**
     * @return array<string, string>
     */
    private function source(ExpenseImportRow $row): array
    {
        $source = [];
        foreach (['vehicle', 'transaction_time', ...self::EDITABLE_FIELDS] as $field) {
            $value = ($row->source ?? [])[$field] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                $source[$field] = (string) $value;
            }
        }

        return $source;
    }

    /**
     * @return array<string, int>
     */
    private function storedMap(ExpenseImportBatch $batch): array
    {
        $stored = $batch->column_map ?? [];
        $map = [];
        foreach ($this->catalog->fields($batch->kind) as $field) {
            $index = $stored[$field['key']] ?? null;
            if (is_numeric($index) && ! in_array((int) $index, $map, true)) {
                $map[$field['key']] = (int) $index;
            }
        }

        return $map;
    }

    /**
     * Reuses the column mapping from the last upload with identical headers.
     *
     * @param  list<string>  $headers
     * @return array<string, int>|null
     */
    private function rememberedMap(Company $company, Branch $branch, ExpenseImportKind $kind, array $headers): ?array
    {
        $recent = ExpenseImportBatch::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('kind', $kind->value)
            ->where('status', ExpenseImportBatchStatus::Completed->value)
            ->latest()
            ->limit(10)
            ->get(['id', 'kind', 'column_map', 'defaults']);

        foreach ($recent as $batch) {
            if (($batch->defaults['headers'] ?? null) === $headers) {
                $map = $this->storedMap($batch);

                return $map === [] ? null : $map;
            }
        }

        return null;
    }

    /**
     * Single-vehicle statements often name the vehicle only above the table.
     *
     * @param  list<list<string>>  $preamble
     */
    private function statementVehicle(Company $company, array $preamble): ?string
    {
        if ($preamble === []) {
            return null;
        }
        $matcher = new ExpenseVehicleMatcher($this->vehicles($company));
        $found = [];
        foreach ($preamble as $cells) {
            foreach ($cells as $cell) {
                foreach ($matcher->embedded($cell) as $vehicle) {
                    $found[(string) $vehicle->id] = true;
                }
            }
        }

        return count($found) === 1 ? (string) array_key_first($found) : null;
    }

    private function suggestedAccount(Company $company, Branch $branch, ExpenseImportKind $kind): ?string
    {
        $accounts = $this->accounts($company, $branch);
        if ($accounts->isEmpty()) {
            return null;
        }

        $previous = ExpenseImportBatch::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('kind', $kind->value)
            ->where('status', ExpenseImportBatchStatus::Completed->value)
            ->latest()
            ->first(['id', 'defaults']);
        $previousId = $previous?->defaults['paid_from_bank_cash_account_id'] ?? null;
        if (is_string($previousId) && $accounts->contains('id', $previousId)) {
            return $previousId;
        }

        $keywords = $kind === ExpenseImportKind::Fuel ? ['fuel', 'diesel', 'petro', 'iocl', 'bpcl', 'hpcl'] : ['fastag', 'toll'];
        $named = $accounts->filter(static function (BankCashAccount $account) use ($keywords): bool {
            $name = mb_strtolower((string) $account->name);
            foreach ($keywords as $keyword) {
                if (str_contains($name, $keyword)) {
                    return true;
                }
            }

            return false;
        });

        return $named->count() === 1 ? (string) $named->first()?->id : null;
    }

    /**
     * @return list<list<string>>
     */
    private function readStoredGrid(ExpenseImportBatch $batch): array
    {
        if (! Storage::exists($batch->stored_path)) {
            throw new ExpenseImportDomainException('The uploaded file is no longer available. Upload it again.');
        }

        return $this->reader->read(new UploadedFile(Storage::path($batch->stored_path), $batch->original_filename, null, null, true));
    }
}
