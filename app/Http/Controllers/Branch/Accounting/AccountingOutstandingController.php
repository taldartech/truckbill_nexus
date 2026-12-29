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

class AccountingOutstandingController extends Controller
{
    use AuthorizesAccountingPanel;
    use AuthorizesBranchPanel;
    use BuildsAccountingReportExportUrls;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly AccountingWorkspaceService $workspace,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $asOf = $request->string('as_of')->toString() ?: null;

        return $this->renderSnapshot(
            $request,
            $company,
            $branch,
            'Outstanding Control Accounts',
            'outstanding',
            fn (): array => $this->workspace->outstandingControlAccounts($company, $asOf, $branch),
            [
                'debtors_aging' => $this->workspace->debtorsAging($company, $asOf, $branch),
            ],
        );
    }

    public function tax(Request $request, Company $company, Branch $branch): Response
    {
        $asOf = $request->string('as_of')->toString() ?: null;
        $fromDate = $request->string('from_date')->toString() ?: null;
        $toDate = $request->string('to_date')->toString() ?: $asOf;

        return $this->renderSnapshot(
            $request,
            $company,
            $branch,
            'GST / TDS Accounting Summary',
            'tax',
            fn (): array => $this->workspace->taxControlAccounts($company, $asOf, $branch),
            [
                'gstr1' => $this->workspace->gstr1Summary($company, $fromDate, $toDate, $branch),
            ],
        );
    }

    /**
     * @param  callable(): list<array{ledger_id: string, ledger_name: string, debit: string, credit: string, net: string, side: string}>  $rows
     * @param  array<string, mixed>  $extraProps
     */
    private function renderSnapshot(
        Request $request,
        Company $company,
        Branch $branch,
        string $title,
        string $kind,
        callable $rows,
        array $extraProps = [],
    ): Response {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeAccounting($actor, $company, $branch, $this->authorizer, PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW);
        $this->workspace->bootstrap($company);

        $asOf = $request->string('as_of')->toString() ?: null;

        return Inertia::render('accounting/reports/outstanding', array_merge([
            'title' => $title,
            'kind' => $kind,
            'filters' => [
                'as_of' => $asOf,
                'from_date' => $request->string('from_date')->toString() ?: null,
                'to_date' => $request->string('to_date')->toString() ?: null,
            ],
            'rows' => $rows(),
            'urls' => [
                'index' => $kind === 'tax'
                    ? route('branch.accounting.reports.tax-summary', absolute: false)
                    : route('branch.accounting.reports.outstanding', absolute: false),
                'tds_periods' => route('branch.accounting.tds-periods.index', absolute: false),
            ],
            'export_urls' => $this->authorizedAccountingReportExportUrls($actor, $company, $branch, $this->authorizer, $kind === 'tax' ? 'tax_summary' : 'outstanding', [
                'as_of' => $asOf,
                'from_date' => $request->string('from_date')->toString() ?: null,
                'to_date' => $request->string('to_date')->toString() ?: null,
            ]),
        ], $extraProps));
    }
}
