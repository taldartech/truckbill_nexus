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
use App\Models\GlLedger;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AccountingLedgerController extends Controller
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
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeAccounting($actor, $company, $branch, $this->authorizer, PermissionCodes::BRANCH_ACCOUNTING_VIEW);
        $this->workspace->bootstrap($company);

        $abilities = $this->accountingAbilities($actor, $company, $branch, $this->authorizer);

        return Inertia::render('accounting/ledgers/index', [
            'export_urls' => $abilities['can_tally_export']
                ? $this->accountingMasterExportUrls('ledgers')
                : null,
            'ledgers' => $this->workspace->activeLedgers($company)->map(fn (GlLedger $ledger): array => [
                'id' => $ledger->id,
                'name' => $ledger->name,
                'group_name' => $ledger->accountGroup?->name,
                'urls' => [
                    'show' => route('branch.accounting.ledgers.show', $ledger, absolute: false),
                ],
            ])->values()->all(),
        ]);
    }

    public function show(Request $request, GlLedger $glLedger, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeAccounting($actor, $company, $branch, $this->authorizer, PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW);

        if ($glLedger->company_id !== $company->id) {
            abort(404);
        }

        $from = $request->string('from_date')->toString() ?: null;
        $to = $request->string('to_date')->toString() ?: null;
        $search = $request->string('q')->toString() ?: null;
        $billStatus = $request->string('status')->toString() ?: null;

        $statement = $this->workspace->ledgerStatement($company, $glLedger, $from, $to, $branch, $search);
        $billToBill = $this->workspace->billToBillOutstandings($company, $glLedger, $billStatus, $branch);

        $rows = array_map(fn (array $row): array => [
            ...$row,
            'voucher_url' => route('branch.accounting.vouchers.show', $row['voucher_id'], absolute: false),
        ], $statement['rows']);

        $abilities = $this->accountingAbilities($actor, $company, $branch, $this->authorizer);

        return Inertia::render('accounting/ledgers/show', [
            'filters' => [
                'from_date' => $from,
                'to_date' => $to,
                'q' => $search,
                'status' => $billStatus,
            ],
            'ledger' => [
                'id' => $glLedger->id,
                'name' => $glLedger->name,
            ],
            'opening_debit' => $statement['opening_debit'],
            'opening_credit' => $statement['opening_credit'],
            'closing_debit' => $statement['closing_debit'],
            'closing_credit' => $statement['closing_credit'],
            'unfiltered_count' => $statement['unfiltered_count'],
            'is_filtered' => $statement['is_filtered'],
            'is_negative_cash' => $statement['is_negative_cash'],
            'bill_to_bill' => $billToBill,
            'rows' => $rows,
            'urls' => [
                'index' => route('branch.accounting.ledgers.index', absolute: false),
                'show' => route('branch.accounting.ledgers.show', $glLedger, absolute: false),
            ],
            'export_urls' => $this->authorizedAccountingReportExportUrls($actor, $company, $branch, $this->authorizer, 'ledger_statement', [
                'ledger_id' => $glLedger->id,
                'from_date' => $from,
                'to_date' => $to,
                'q' => $search,
            ], null, $abilities['can_tally_export']),
        ]);
    }
}
