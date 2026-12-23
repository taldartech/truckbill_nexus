<?php

namespace App\Http\Controllers\Branch\Accounting;

use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Accounting\BankStatementImportService;
use App\Domains\Accounting\SystemLedgerResolver;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Branch\Accounting\Concerns\AuthorizesAccountingPanel;
use App\Http\Controllers\Branch\Accounting\Concerns\BuildsAccountingReportExportUrls;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\AccountingVoucherLine;
use App\Models\Branch;
use App\Models\Company;
use App\Models\GlLedger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AccountingCashBankBookController extends Controller
{
    use AuthorizesAccountingPanel;
    use AuthorizesBranchPanel;
    use BuildsAccountingReportExportUrls;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly AccountingWorkspaceService $workspace,
        private readonly BankStatementImportService $statements,
        private readonly SystemLedgerResolver $ledgers = new SystemLedgerResolver,
    ) {}

    public function cash(Request $request, Company $company, Branch $branch): Response
    {
        return $this->book($request, $company, $branch, 'Cash', 'Cash Book');
    }

    public function bank(Request $request, Company $company, Branch $branch): Response
    {
        return $this->book($request, $company, $branch, 'Bank', 'Bank Book');
    }

    public function bankReconciliation(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeAccounting($actor, $company, $branch, $this->authorizer, PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW);
        $this->workspace->bootstrap($company);

        $bankLedgers = $this->workspace->activeBankLedgers($company);
        $requestedId = $request->string('ledger_id')->toString();
        $selectedLedger = $requestedId !== ''
            ? $bankLedgers->firstWhere('id', $requestedId)
            : $bankLedgers->first();
        if ($selectedLedger === null) {
            $selectedLedger = $this->ledgers->requireByName($company, 'Bank');
        }

        $from = $request->string('from_date')->toString() ?: null;
        $to = $request->string('to_date')->toString() ?: null;
        $statusFilter = $request->string('status')->toString() ?: 'all';

        $reconciliation = $this->workspace->bankReconciliation(
            $company,
            $selectedLedger,
            $from,
            $to,
            $branch,
            $statusFilter,
        );

        return Inertia::render('accounting/reports/bank-reconciliation', [
            'filters' => [
                'ledger_id' => $selectedLedger->id,
                'from_date' => $reconciliation['from_date'],
                'to_date' => $reconciliation['to_date'],
                'status' => $statusFilter,
            ],
            'bankLedgers' => $bankLedgers->map(fn (GlLedger $l): array => [
                'id' => $l->id,
                'name' => $l->name,
            ])->values()->all(),
            'reconciliation' => [
                'ledger_id' => $selectedLedger->id,
                'ledger_name' => $selectedLedger->name,
                'book_balance' => $reconciliation['book_balance'],
                'uncleared_debits' => $reconciliation['uncleared_debits'],
                'uncleared_credits' => $reconciliation['uncleared_credits'],
                'bank_balance' => $reconciliation['bank_balance'],
                'rows' => $reconciliation['rows'],
            ],
            'statementLines' => $this->statements->recentLines($company, $selectedLedger),
            'permissions' => [
                'can_import' => $this->accountingAbilities($actor, $company, $branch, $this->authorizer)['can_create'],
            ],
            'urls' => [
                'index' => route('branch.accounting.reports.bank-reconciliation', absolute: false),
                'clear' => route('branch.accounting.reports.bank-reconciliation.clear', absolute: false),
                'import' => route('branch.accounting.reports.bank-reconciliation.import', absolute: false),
            ],
            'export_urls' => $this->accountingReportExportUrls('bank_reconciliation', [
                'ledger_id' => $selectedLedger->id,
                'from_date' => $reconciliation['from_date'],
                'to_date' => $reconciliation['to_date'],
                'status' => $statusFilter,
            ]),
        ]);
    }

    public function importBankStatement(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeAccounting(
            $actor,
            $company,
            $branch,
            $this->authorizer,
            PermissionCodes::BRANCH_ACCOUNTING_VOUCHER_CREATE,
            requireMutation: true,
        );

        $validated = $request->validate([
            'ledger_id' => ['required', 'uuid'],
            'statement' => ['required', 'file', 'mimes:csv,txt', 'max:4096'],
        ]);

        $ledger = GlLedger::query()
            ->where('company_id', $company->id)
            ->whereKey($validated['ledger_id'])
            ->whereNull('deleted_at')
            ->firstOrFail();

        $result = $this->statements->importCsv(
            $company,
            $ledger,
            $validated['statement'],
            $actor,
            $branch,
        );

        return redirect()
            ->route('branch.accounting.reports.bank-reconciliation', [
                'ledger_id' => $ledger->id,
            ])
            ->with(
                'success',
                sprintf(
                    'Imported %d statement rows (%d matched, %d unmatched).',
                    $result['import']->row_count,
                    $result['matched'],
                    $result['unmatched'],
                ),
            );
    }

    public function clearBankReconciliation(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeAccounting($actor, $company, $branch, $this->authorizer, PermissionCodes::BRANCH_ACCOUNTING_VOUCHER_CREATE, requireMutation: true);

        $validated = $request->validate([
            'line_id' => ['required', 'uuid'],
            'reconciliation_date' => ['nullable', 'date'],
        ]);

        $line = AccountingVoucherLine::query()
            ->where('company_id', $company->id)
            ->whereKey($validated['line_id'])
            ->with('voucher')
            ->firstOrFail();

        $this->workspace->clearReconciliationLine(
            $company,
            $line,
            $validated['reconciliation_date'] ?? null,
            $actor,
        );

        return redirect()
            ->route('branch.accounting.reports.bank-reconciliation', [
                'ledger_id' => $line->gl_ledger_id,
            ])
            ->with('success', 'Bank reconciliation updated.');
    }

    private function book(
        Request $request,
        Company $company,
        Branch $branch,
        string $ledgerName,
        string $title,
    ): Response {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeAccounting($actor, $company, $branch, $this->authorizer, PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW);
        $this->workspace->bootstrap($company);

        $from = $request->string('from_date')->toString() ?: null;
        $to = $request->string('to_date')->toString() ?: null;
        $ledgerId = $request->string('ledger_id')->toString() ?: null;
        $book = $ledgerName === 'Bank' ? 'bank' : 'cash';
        $statement = $this->workspace->cashBankBookStatement($company, $book, $ledgerId, $from, $to, $branch);
        $ledgers = $this->workspace->cashOrBankBookLedgers($company, $book);

        return Inertia::render('accounting/reports/cash-bank-book', [
            'title' => $title,
            'ledgerName' => $statement['ledger_name'],
            'ledgers' => $ledgers->map(fn (GlLedger $ledger): array => [
                'id' => $ledger->id,
                'name' => $ledger->name,
            ])->values()->all(),
            'filters' => [
                'from_date' => $from,
                'to_date' => $to,
                'ledger_id' => $ledgerId,
            ],
            'opening_debit' => $statement['opening_debit'],
            'opening_credit' => $statement['opening_credit'],
            'closing_debit' => $statement['closing_debit'],
            'closing_credit' => $statement['closing_credit'],
            'rows' => $statement['rows'],
            'urls' => [
                'index' => $ledgerName === 'Cash'
                    ? route('branch.accounting.reports.cash-book', absolute: false)
                    : route('branch.accounting.reports.bank-book', absolute: false),
            ],
            'export_urls' => $this->accountingReportExportUrls('cash_bank_book', [
                'book' => $book,
                'ledger_id' => $ledgerId,
                'from_date' => $from,
                'to_date' => $to,
            ]),
        ]);
    }
}
