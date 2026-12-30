<?php

namespace App\Http\Controllers\Branch\Accounting;

use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Branch\Accounting\Concerns\AuthorizesAccountingPanel;
use App\Http\Controllers\Branch\Accounting\Concerns\BuildsAccountingReportExportUrls;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AccountingReportController extends Controller
{
    use AuthorizesAccountingPanel;
    use AuthorizesBranchPanel;
    use BuildsAccountingReportExportUrls;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly AccountingWorkspaceService $workspace,
    ) {}

    public function trialBalance(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeAccounting($actor, $company, $branch, $this->authorizer, PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW);
        $this->workspace->bootstrap($company);

        $from = $request->string('from_date')->toString() ?: null;
        $to = $request->string('to_date')->toString() ?: null;
        $rows = array_map(fn (array $row): array => [
            ...$row,
            'ledger_url' => route('branch.accounting.ledgers.show', [
                'glLedger' => $row['ledger_id'],
                'from_date' => $from,
                'to_date' => $to,
            ], absolute: false),
        ], $this->workspace->trialBalance($company, $from, $to, $branch));

        $totalClosingDebit = '0.00';
        $totalClosingCredit = '0.00';
        foreach ($rows as $row) {
            $totalClosingDebit = bcadd($totalClosingDebit, $row['closing_debit'], 2);
            $totalClosingCredit = bcadd($totalClosingCredit, $row['closing_credit'], 2);
        }

        return Inertia::render('accounting/reports/trial-balance', [
            'filters' => [
                'from_date' => $from,
                'to_date' => $to,
            ],
            'rows' => $rows,
            'totals' => [
                'closing_debit' => $totalClosingDebit,
                'closing_credit' => $totalClosingCredit,
                'balanced' => bccomp($totalClosingDebit, $totalClosingCredit, 2) === 0,
            ],
            'urls' => [
                'index' => route('branch.accounting.reports.trial-balance', absolute: false),
            ],
            'export_urls' => $this->authorizedAccountingReportExportUrls($actor, $company, $branch, $this->authorizer, 'trial_balance', [
                'from_date' => $from,
                'to_date' => $to,
            ]),
        ]);
    }

    public function profitAndLoss(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeFinancialStatement($actor, $company, $branch, $this->authorizer);
        $this->workspace->bootstrap($company);

        $from = $request->string('from_date')->toString() ?: null;
        $to = $request->string('to_date')->toString() ?: null;
        $scope = $request->string('scope')->toString() ?: 'branch';
        $targetBranch = $branch;

        if ($scope === 'company') {
            if (! $this->access->isCompanyOwner($actor, $company)) {
                abort(403, 'Company-wide financial consolidation requires Company Owner authorization.');
            }
            $targetBranch = null;
        } elseif ($request->filled('report_branch_id')) {
            $candidate = Branch::query()
                ->where('company_id', $company->id)
                ->whereKey((string) $request->input('report_branch_id'))
                ->firstOrFail();
            if (! $this->access->canAccessBranch($actor, $company, $candidate)) {
                abort(403, 'Branch profitability access denied.');
            }
            $targetBranch = $candidate;
        }

        $report = $this->workspace->profitAndLoss($company, $from, $to, $targetBranch);
        $branches = Branch::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'company_id', 'name', 'deactivated_at'])
            ->filter(fn (Branch $b): bool => $this->access->canAccessBranch($actor, $company, $b))
            ->map(fn (Branch $b): array => ['id' => $b->id, 'name' => $b->name])
            ->values()
            ->all();

        return Inertia::render('accounting/reports/profit-and-loss', [
            'filters' => [
                'from_date' => $report['from_date'],
                'to_date' => $report['to_date'],
                'report_branch_id' => $targetBranch->id ?? '',
                'scope' => $scope,
            ],
            'branches' => $branches,
            'report' => $report,
            'urls' => [
                'index' => route('branch.accounting.reports.profit-and-loss', absolute: false),
            ],
            'export_urls' => $this->authorizedAccountingReportExportUrls($actor, $company, $branch, $this->authorizer, 'profit_and_loss', [
                'from_date' => $report['from_date'],
                'to_date' => $report['to_date'],
                'report_branch_id' => $targetBranch->id ?? null,
                'scope' => $scope,
            ]),
        ]);
    }

    public function balanceSheet(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeFinancialStatement($actor, $company, $branch, $this->authorizer);
        $this->workspace->bootstrap($company);

        $asOf = $request->string('as_of')->toString() ?: null;
        $report = $this->workspace->balanceSheet($company, $asOf, $branch);

        return Inertia::render('accounting/reports/balance-sheet', [
            'filters' => [
                'as_of' => $report['as_of'],
            ],
            'report' => $report,
            'urls' => [
                'index' => route('branch.accounting.reports.balance-sheet', absolute: false),
            ],
            'export_urls' => $this->authorizedAccountingReportExportUrls($actor, $company, $branch, $this->authorizer, 'balance_sheet', [
                'as_of' => $report['as_of'],
            ]),
        ]);
    }

    public function cashFlow(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeFinancialStatement($actor, $company, $branch, $this->authorizer);
        $this->workspace->bootstrap($company);

        $from = $request->string('from_date')->toString() ?: null;
        $to = $request->string('to_date')->toString() ?: null;
        $report = $this->workspace->cashFlow($company, $from, $to, $branch);

        $ledgers = array_map(fn (array $row): array => [
            ...$row,
            'ledger_url' => route('branch.accounting.ledgers.show', [
                'glLedger' => $row['ledger_id'],
                'from_date' => $report['from_date'],
                'to_date' => $report['to_date'],
            ], absolute: false),
        ], $report['ledgers']);

        return Inertia::render('accounting/reports/cash-flow', [
            'filters' => [
                'from_date' => $report['from_date'],
                'to_date' => $report['to_date'],
            ],
            'report' => [
                ...$report,
                'ledgers' => $ledgers,
            ],
            'urls' => [
                'index' => route('branch.accounting.reports.cash-flow', absolute: false),
            ],
            'export_urls' => $this->authorizedAccountingReportExportUrls($actor, $company, $branch, $this->authorizer, 'cash_flow', [
                'from_date' => $report['from_date'],
                'to_date' => $report['to_date'],
            ]),
        ]);
    }

    public function fundsFlow(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeFinancialStatement($actor, $company, $branch, $this->authorizer);
        $this->workspace->bootstrap($company);

        $from = $request->string('from_date')->toString() ?: null;
        $to = $request->string('to_date')->toString() ?: null;
        $report = $this->workspace->fundsFlow($company, $from, $to, $branch);

        return Inertia::render('accounting/reports/funds-flow', [
            'filters' => [
                'from_date' => $report['from_date'],
                'to_date' => $report['to_date'],
            ],
            'report' => $report,
            'urls' => [
                'index' => route('branch.accounting.reports.funds-flow', absolute: false),
            ],
            'export_urls' => $this->authorizedAccountingReportExportUrls($actor, $company, $branch, $this->authorizer, 'funds_flow', [
                'from_date' => $report['from_date'],
                'to_date' => $report['to_date'],
            ]),
        ]);
    }
}
