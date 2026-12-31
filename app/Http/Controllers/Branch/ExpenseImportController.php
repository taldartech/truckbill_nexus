<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch;

use App\Domains\Company\CompanyAccessService;
use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseDateFormat;
use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportKind;
use App\Domains\OwnFleet\ExpenseImport\Exceptions\ExpenseImportAuthorizationException;
use App\Domains\OwnFleet\ExpenseImport\Exceptions\ExpenseImportDomainException;
use App\Domains\OwnFleet\ExpenseImport\ExpenseImportAccess;
use App\Domains\OwnFleet\ExpenseImport\ExpenseImportCommitService;
use App\Domains\OwnFleet\ExpenseImport\ExpenseImportPreviewService;
use App\Domains\OwnFleet\ExpenseImport\ExpenseImportTemplateFactory;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\ExpenseImportBatch;
use App\Models\ExpenseImportRow;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Time\CompanyBusinessClock;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class ExpenseImportController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly ExpenseImportAccess $importAccess,
        private readonly ExpenseImportPreviewService $preview,
        private readonly ExpenseImportCommitService $commit,
        private readonly ExpenseImportTemplateFactory $templates,
        private readonly FreightAmountPresentation $freightPresentation,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->viewer($request, $company, $branch);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $canImport = $this->importAccess->canImport($actor, $company, $branch);

        $batches = ExpenseImportBatch::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereIn('kind', array_column(ExpenseImportKind::cases(), 'value'))
            ->latest()
            ->limit(20)
            ->get();
        $currentTotals = $maySeeFreight ? $this->preview->currentTotals($company, $batches) : [];
        $history = $batches
            ->map(fn (ExpenseImportBatch $batch): array => [
                'id' => $batch->id,
                'kind' => $batch->kind->value,
                'status' => $batch->status->value,
                'filename' => $batch->original_filename,
                'total_records' => (int) $batch->total_records,
                'imported_records' => (int) $batch->imported_records,
                'imported_amount' => $maySeeFreight ? (string) $batch->imported_amount : null,
                'current_amount' => $maySeeFreight ? ($currentTotals[$batch->id] ?? (string) $batch->imported_amount) : null,
                'created_at' => $batch->created_at !== null
                    ? CompanyBusinessClock::dateString($company, $batch->created_at)
                    : null,
            ])
            ->all();

        return Inertia::render('branch/expenses/bulk-upload', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'kinds' => array_map(static fn (ExpenseImportKind $kind): array => [
                'value' => $kind->value,
                'label' => $kind->label(),
                'template' => route('branch.expense-imports.template', ['kind' => $kind->value], absolute: false),
            ], ExpenseImportKind::cases()),
            'can_import' => $canImport,
            'history' => $history,
            'vehicles' => $canImport ? array_values(array_map(static fn (Vehicle $vehicle): array => [
                'id' => $vehicle->id,
                'label' => $vehicle->registration_number,
            ], $this->preview->vehicles($company))) : [],
            'accounts' => $canImport ? $this->preview->accounts($company, $branch)
                ->map(static fn (BankCashAccount $account): array => ['id' => $account->id, 'label' => $account->name])
                ->all() : [],
            'vendors' => $canImport ? collect($this->preview->vendors($company, $branch))
                ->map(static fn (string $name, string $id): array => ['id' => $id, 'label' => $name])
                ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
                ->values()
                ->all() : [],
            'base_url' => route('branch.expense-imports.index', absolute: false),
            'today' => CompanyBusinessClock::today($company),
        ]);
    }

    public function template(Request $request, Company $company, Branch $branch): SymfonyResponse
    {
        $this->viewer($request, $company, $branch);
        $validated = $request->validate(['kind' => ['required', Rule::enum(ExpenseImportKind::class)]]);

        return $this->templates->download(ExpenseImportKind::from($validated['kind']));
    }

    public function upload(Request $request, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $validated = $request->validate([
            'kind' => ['required', Rule::enum(ExpenseImportKind::class)],
            'file' => ['required', 'file', 'max:10240'],
        ]);
        $file = $request->file('file');
        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages(['file' => 'Choose a statement file.']);
        }

        return $this->respond($actor, $company, $branch, fn (): array => $this->preview->upload(
            $actor,
            $company,
            $branch,
            ExpenseImportKind::from($validated['kind']),
            $file,
        ));
    }

    public function preview(Request $request, ExpenseImportBatch $expenseImportBatch, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->owner($request, $expenseImportBatch, $company, $branch);
        $applyingMap = $request->input('column_map') !== null;
        $validated = $request->validate([
            'header_row' => ['required', 'integer', 'min:0', 'max:100000'],
            'column_map' => ['nullable', 'array'],
            'column_map.*' => ['nullable', 'integer', 'min:0'],
            'date_format' => ['nullable', Rule::enum(ExpenseDateFormat::class)],
            'vehicle_id' => ['nullable', 'uuid'],
            'statement_date' => [$applyingMap ? 'required' : 'nullable', 'date_format:Y-m-d'],
            'statement_date_to' => [
                $applyingMap && $expenseImportBatch->kind === ExpenseImportKind::Fastag ? 'required' : 'nullable',
                'date_format:Y-m-d',
            ],
        ]);

        return $this->respond($actor, $company, $branch, fn (): array => $this->preview->preview(
            $actor,
            $company,
            $branch,
            $expenseImportBatch,
            (int) $validated['header_row'],
            $validated['column_map'] ?? null,
            ExpenseDateFormat::from($validated['date_format'] ?? ExpenseDateFormat::Auto->value),
            $validated['vehicle_id'] ?? null,
            $validated['statement_date'] ?? null,
            $validated['statement_date_to'] ?? null,
        ));
    }

    public function show(Request $request, ExpenseImportBatch $expenseImportBatch, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->viewer($request, $company, $branch);
        $this->assertOwner($expenseImportBatch, $company, $branch);

        return $this->respond($actor, $company, $branch, fn (): array => $this->preview->present($expenseImportBatch));
    }

    public function update(Request $request, ExpenseImportBatch $expenseImportBatch, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->owner($request, $expenseImportBatch, $company, $branch);
        $validated = $request->validate(['vendor_party_id' => ['present', 'nullable', 'uuid']]);

        return $this->respond($actor, $company, $branch, fn (): array => $this->preview->updateDefaultVendor(
            $actor,
            $company,
            $branch,
            $expenseImportBatch,
            $validated['vendor_party_id'],
        ));
    }

    public function updateRow(
        Request $request,
        ExpenseImportBatch $expenseImportBatch,
        ExpenseImportRow $expenseImportRow,
        Company $company,
        Branch $branch,
    ): JsonResponse {
        $actor = $this->owner($request, $expenseImportBatch, $company, $branch);
        $validated = $request->validate([
            'transaction_date' => ['sometimes', 'nullable', 'string', 'max:40'],
            'litres' => ['sometimes', 'nullable', 'string', 'max:20'],
            'rate' => ['sometimes', 'nullable', 'string', 'max:20'],
            'amount' => ['sometimes', 'nullable', 'string', 'max:20'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:120'],
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'vendor_due' => ['sometimes', 'nullable', 'string', 'max:20'],
            'vendor_party_id' => ['sometimes', 'nullable', 'uuid'],
            'vehicle_id' => ['sometimes', 'nullable', 'uuid'],
            'trip_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        return $this->respond($actor, $company, $branch, fn (): array => $this->preview->updateRow(
            $actor,
            $company,
            $branch,
            $expenseImportBatch,
            $expenseImportRow,
            $validated,
        ));
    }

    public function commit(Request $request, ExpenseImportBatch $expenseImportBatch, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->owner($request, $expenseImportBatch, $company, $branch);
        $validated = $request->validate([
            'row_ids' => ['required', 'array', 'min:1', 'max:'.ExpenseImportPreviewService::MAX_EXPENSE_ROWS],
            'row_ids.*' => ['required', 'uuid'],
            'paid_from_bank_cash_account_id' => ['nullable', 'uuid'],
        ]);

        return $this->respond($actor, $company, $branch, fn (): array => $this->commit->submit(
            $actor,
            $company,
            $branch,
            $expenseImportBatch,
            array_values(array_unique($validated['row_ids'])),
            $validated['paid_from_bank_cash_account_id'] ?? null,
        ));
    }

    private function viewer(Request $request, Company $company, Branch $branch): User
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        try {
            $this->importAccess->assertCanView($actor, $company, $branch);
        } catch (ExpenseImportAuthorizationException $e) {
            abort(403, $e->getMessage());
        }

        return $actor;
    }

    private function owner(Request $request, ExpenseImportBatch $batch, Company $company, Branch $branch): User
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertOwner($batch, $company, $branch);

        return $actor;
    }

    private function assertOwner(ExpenseImportBatch $batch, Company $company, Branch $branch): void
    {
        try {
            $this->preview->assertBatch($company, $branch, $batch);
        } catch (ExpenseImportDomainException $e) {
            abort(404, $e->getMessage());
        }
    }

    /**
     * @param  Closure(): array<string, mixed>  $action
     */
    private function respond(User $actor, Company $company, Branch $branch, Closure $action): JsonResponse
    {
        try {
            $payload = $action();
        } catch (ExpenseImportAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (ExpenseImportDomainException $e) {
            throw ValidationException::withMessages(['batch' => $e->getMessage()]);
        }

        if (! $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch)) {
            $payload['batch']['summary'] = $this->freightPresentation->redactKeys(
                $payload['batch']['summary'],
                ['total_amount', 'imported_amount', 'current_amount'],
                false,
            );
            $payload['rows'] = array_map(function (array $row): array {
                $row = $this->freightPresentation->redactKeys($row, ['amount', 'rate'], false);
                $source = (array) $row['source'];
                unset($source['amount'], $source['rate']);
                $row['source'] = (object) $source;

                return $row;
            }, $payload['rows']);
        }

        return response()->json($payload);
    }
}
