<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch;

use App\Domains\Accounting\Reporting\AccountingReportExporter;
use App\Domains\Company\CompanyAccessService;
use App\Domains\OwnFleet\GeneralExpense\Exceptions\GeneralExpenseAuthorizationException;
use App\Domains\OwnFleet\GeneralExpense\Exceptions\GeneralExpenseDomainException;
use App\Domains\OwnFleet\GeneralExpense\GeneralExpenseService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\GeneralExpense;
use App\Models\PaymentMode;
use App\Models\User;
use App\Support\Money\DecimalMoney;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class GeneralExpenseController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly GeneralExpenseService $expenses,
        private readonly AccountingReportExporter $exporter,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response|JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $filters = $this->filtersFromRequest($request, $company, includeReportFilters: false);

        try {
            $page = $this->expenses->search(
                $actor,
                $company,
                $branch,
                $filters,
                perPage: min(100, max(1, (int) $request->input('per_page', 25))),
            );
        } catch (GeneralExpenseAuthorizationException $e) {
            abort(403, $e->getMessage());
        }

        $rows = collect($page->items())->map(fn (GeneralExpense $row): array => $this->expenses->present($row))->values();
        $pageTotal = DecimalMoney::sum($rows->pluck('amount'));
        $permissions = $this->expensePermissions($actor, $company, $branch);

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $rows->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                ],
                'page_count' => $rows->count(),
                'page_total_amount' => $pageTotal,
            ]);
        }

        return Inertia::render('branch/general-expenses/index', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'permissions' => $permissions,
            'filters' => $filters,
            'page_count' => $rows->count(),
            'page_total_amount' => $pageTotal,
            'expenses' => [
                'data' => $rows->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                ],
            ],
            'form_options' => $this->formOptions($company, $branch),
            'links' => [
                'index' => route('branch.general-expenses.index', absolute: false),
                'create' => route('branch.general-expenses.create', absolute: false),
                'report' => route('branch.general-expenses.report', absolute: false),
            ],
        ]);
    }

    public function report(Request $request, Company $company, Branch $branch): Response|JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $filters = $this->filtersFromRequest($request, $company, includeReportFilters: true);

        try {
            $page = $this->expenses->search(
                $actor,
                $company,
                $branch,
                $filters,
                perPage: min(100, max(1, (int) $request->input('per_page', 25))),
            );
            $summary = $this->expenses->summarize($company, $branch, $filters);
        } catch (GeneralExpenseAuthorizationException $e) {
            abort(403, $e->getMessage());
        }

        $rows = collect($page->items())->map(fn (GeneralExpense $row): array => $this->expenses->present($row))->values();

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $rows->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                ],
                'summary' => $summary,
            ]);
        }

        return Inertia::render('branch/general-expenses/report', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'filters' => $filters,
            'summary' => $summary,
            'expenses' => [
                'data' => $rows->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                ],
            ],
            'form_options' => $this->formOptions($company, $branch),
            'links' => [
                'report' => route('branch.general-expenses.report', absolute: false),
                'export' => route('branch.general-expenses.report.export', absolute: false),
            ],
            'permissions' => [
                'can_export' => (int) $actor->id === (int) $company->owner_user_id
                    || $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_EXPORT, $company, $branch)
                    || $this->authorizer->allowsCustomer($actor, PermissionCodes::REPORTS_EXPORT, $company, $branch),
            ],
        ]);
    }

    public function exportReport(Request $request, Company $company, Branch $branch): StreamedResponse|HttpResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ((int) $actor->id !== (int) $company->owner_user_id
            && ! $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_EXPORT, $company, $branch)
            && ! $this->authorizer->allowsCustomer($actor, PermissionCodes::REPORTS_EXPORT, $company, $branch)) {
            abort(403, 'Not authorized to export general expenses.');
        }
        $filters = $this->filtersFromRequest($request, $company, includeReportFilters: true);

        try {
            $rows = $this->expenses->listForExport($actor, $company, $branch, $filters);
            $summary = $this->expenses->summarize($company, $branch, $filters);
        } catch (GeneralExpenseAuthorizationException $e) {
            abort(403, $e->getMessage());
        }

        $format = strtolower((string) $request->input('format', 'excel'));
        $periodFrom = $filters['date_from'] !== '' ? $filters['date_from'] : 'start';
        $periodTo = $filters['date_to'] !== '' ? $filters['date_to'] : 'today';

        return $this->exporter->download([
            'title' => 'General Expense Report',
            'company' => $company->name.' · '.$branch->name,
            'period' => $periodFrom.' to '.$periodTo,
            'columns' => [
                ['key' => 'expense_date', 'label' => 'Date', 'numeric' => false],
                ['key' => 'payment_mode', 'label' => 'Mode', 'numeric' => false],
                ['key' => 'bank', 'label' => 'Bank', 'numeric' => false],
                ['key' => 'paid_to', 'label' => 'Paid to', 'numeric' => false],
                ['key' => 'amount', 'label' => 'Amount', 'numeric' => true],
                ['key' => 'remarks', 'label' => 'Remark', 'numeric' => false],
            ],
            'rows' => array_map(static function (GeneralExpense $expense): array {
                return [
                    'expense_date' => $expense->expense_date->format('d-m-Y'),
                    'payment_mode' => (string) ($expense->paymentMode !== null ? $expense->paymentMode->name : ''),
                    'bank' => (string) ($expense->paidFromAccount !== null ? $expense->paidFromAccount->name : ''),
                    'paid_to' => (string) ($expense->paid_to ?? ''),
                    'amount' => (string) $expense->amount,
                    'remarks' => (string) ($expense->remarks ?? ''),
                ];
            }, $rows),
            'totals' => [[
                'label' => 'Total',
                'values' => [
                    'amount' => $summary['total_amount'],
                ],
            ]],
        ], $format, 'general_expense_report');
    }

    public function create(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $permissions = $this->expensePermissions($actor, $company, $branch);

        if (! $permissions['can_create']) {
            abort(403);
        }

        return Inertia::render('branch/general-expenses/form', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'permissions' => $permissions,
            'mode' => 'create',
            'expense' => null,
            'default_expense_date' => CompanyBusinessClock::today($company),
            'form_options' => $this->formOptions($company, $branch),
            'links' => [
                'index' => route('branch.general-expenses.index', absolute: false),
                'store' => route('branch.general-expenses.store', absolute: false),
            ],
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse|JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $validated = $this->validatedExpensePayload($request);

        try {
            $expense = $this->expenses->add($actor, $company, $branch, $validated);
        } catch (GeneralExpenseAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (GeneralExpenseDomainException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => $this->expenses->present($expense)], 201);
        }

        return redirect()
            ->route('branch.general-expenses.index')
            ->with('success', 'General expense recorded.');
    }

    public function edit(Request $request, GeneralExpense $generalExpense, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertExpense($company, $branch, $generalExpense);
        $permissions = $this->expensePermissions($actor, $company, $branch);

        if (! $permissions['can_edit']) {
            abort(403);
        }

        $generalExpense->load(['paymentMode', 'paidFromAccount']);

        return Inertia::render('branch/general-expenses/form', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'permissions' => $permissions,
            'mode' => 'edit',
            'expense' => $this->expenses->present($generalExpense),
            'default_expense_date' => $generalExpense->expense_date->toDateString(),
            'form_options' => $this->formOptions($company, $branch),
            'links' => [
                'index' => route('branch.general-expenses.index', absolute: false),
                'update' => route('branch.general-expenses.update', [$generalExpense], absolute: false),
            ],
        ]);
    }

    public function update(Request $request, GeneralExpense $generalExpense, Company $company, Branch $branch): RedirectResponse|JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertExpense($company, $branch, $generalExpense);
        $validated = $this->validatedExpensePayload($request);

        try {
            $expense = $this->expenses->update($actor, $company, $branch, $generalExpense, $validated);
        } catch (GeneralExpenseAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (GeneralExpenseDomainException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => $this->expenses->present($expense)]);
        }

        return redirect()
            ->route('branch.general-expenses.index')
            ->with('success', 'General expense updated.');
    }

    public function destroy(Request $request, GeneralExpense $generalExpense, Company $company, Branch $branch): RedirectResponse|JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertExpense($company, $branch, $generalExpense);

        try {
            $this->expenses->softDelete($actor, $company, $branch, $generalExpense);
        } catch (GeneralExpenseAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (GeneralExpenseDomainException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return redirect()
            ->route('branch.general-expenses.index')
            ->with('success', 'General expense deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedExpensePayload(Request $request): array
    {
        return $request->validate([
            'expense_date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_mode_id' => ['required', 'uuid'],
            'paid_from_bank_cash_account_id' => ['required', 'uuid'],
            'paid_to' => ['nullable', 'string', 'max:20'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);
    }

    /**
     * @return array{
     *     date_from: string,
     *     date_to: string,
     *     payment_mode_id: string,
     *     paid_from_bank_cash_account_id?: string,
     *     paid_to?: string
     * }
     */
    private function filtersFromRequest(Request $request, Company $company, bool $includeReportFilters): array
    {
        $today = CompanyBusinessClock::today($company);
        $defaultFrom = CompanyBusinessClock::now($company)->subDays(6)->toDateString();

        $filters = [
            'date_from' => $request->exists('date_from') ? $request->string('date_from')->toString() : $defaultFrom,
            'date_to' => $request->exists('date_to') ? $request->string('date_to')->toString() : $today,
            'payment_mode_id' => $request->string('payment_mode_id')->toString(),
        ];

        if ($includeReportFilters) {
            $filters['paid_from_bank_cash_account_id'] = $request->string('paid_from_bank_cash_account_id')->toString();
            $filters['paid_to'] = $request->string('paid_to')->toString();
        }

        return $filters;
    }

    /**
     * @return array{can_view: bool, can_create: bool, can_edit: bool, can_delete: bool}
     */
    private function expensePermissions(User $actor, Company $company, Branch $branch): array
    {
        $allows = fn (string $code): bool => (int) $actor->id === (int) $company->owner_user_id
            || $this->authorizer->allowsCustomer($actor, $code, $company, $branch);

        return [
            'can_view' => $allows(PermissionCodes::GENERAL_EXPENSE_VIEW),
            'can_create' => $allows(PermissionCodes::GENERAL_EXPENSE_CREATE),
            'can_edit' => $allows(PermissionCodes::GENERAL_EXPENSE_EDIT),
            'can_delete' => $allows(PermissionCodes::GENERAL_EXPENSE_DELETE),
        ];
    }

    /**
     * @return array{
     *     payment_modes: list<array{id: string, name: string}>,
     *     bank_cash_accounts: list<array{id: string, name: string, account_kind: string}>
     * }
     */
    private function formOptions(Company $company, Branch $branch): array
    {
        $paymentModes = PaymentMode::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get(['id', 'name'])
            ->map(fn (PaymentMode $mode): array => ['id' => $mode->id, 'name' => $mode->name])
            ->all();

        $accounts = BankCashAccount::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->where(function ($query) use ($branch): void {
                $query->whereNull('branch_id')->orWhere('branch_id', $branch->id);
            })
            ->orderBy('name')
            ->get(['id', 'name', 'account_kind'])
            ->map(fn (BankCashAccount $account): array => [
                'id' => $account->id,
                'name' => $account->name,
                'account_kind' => $account->account_kind,
            ])
            ->all();

        return [
            'payment_modes' => array_values($paymentModes),
            'bank_cash_accounts' => array_values($accounts),
        ];
    }

    private function assertExpense(Company $company, Branch $branch, GeneralExpense $expense): void
    {
        if ($expense->company_id !== $company->id || $expense->branch_id !== $branch->id) {
            abort(404);
        }
    }
}
