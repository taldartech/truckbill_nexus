<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\Accounting;

use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Accounting\Enums\AccountingVoucherType;
use App\Domains\Accounting\Reporting\AccountingReportExportBuilder;
use App\Domains\Accounting\Reporting\AccountingReportExporter;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Branch\Accounting\Concerns\AuthorizesAccountingPanel;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class AccountingReportExportController extends Controller
{
    use AuthorizesAccountingPanel;
    use AuthorizesBranchPanel;

    /**
     * @var list<string>
     */
    private const FINANCIAL_REPORTS = [
        'profit_and_loss',
        'balance_sheet',
        'cash_flow',
        'funds_flow',
    ];

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly AccountingWorkspaceService $workspace,
        private readonly AccountingReportExportBuilder $builder,
        private readonly AccountingReportExporter $exporter,
    ) {}

    public function export(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeAccounting($actor, $company, $branch, $this->authorizer, PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW);
        $this->authorizeAccounting($actor, $company, $branch, $this->authorizer, PermissionCodes::PLATFORM_EXPORT);

        $validated = $request->validate([
            'report' => ['required', Rule::in(AccountingReportExportBuilder::REPORTS)],
            'format' => ['required', Rule::in(['excel', 'csv', 'pdf'])],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'as_of' => ['nullable', 'date'],
            'voucher_type' => ['nullable', Rule::enum(AccountingVoucherType::class)],
            'ledger_id' => ['nullable', 'uuid', Rule::requiredIf(
                fn (): bool => in_array($request->input('report'), ['ledger_statement', 'bank_reconciliation'], true),
            )],
            'financial_year_id' => ['nullable', 'uuid', Rule::exists('accounting_periods', 'id')->where('company_id', $company->id)],
            'book' => ['nullable', Rule::in(['cash', 'bank'])],
            'status' => ['nullable', Rule::in(['all', 'cleared', 'uncleared'])],
            'q' => ['nullable', 'string', 'max:120'],
            'scope' => ['nullable', Rule::in(['branch', 'company'])],
            'report_branch_id' => ['nullable', 'uuid'],
        ]);

        $report = (string) $validated['report'];
        if (in_array($report, self::FINANCIAL_REPORTS, true)) {
            $this->authorizeAccounting($actor, $company, $branch, $this->authorizer, PermissionCodes::BRANCH_ACCOUNTING_VIEW_FINANCIAL);
        }

        $this->workspace->bootstrap($company);

        $targetBranch = $this->reportBranch($actor, $company, $branch, $report, $validated);

        $payload = $this->builder->build($company, $targetBranch, $report, [
            'from_date' => $validated['from_date'] ?? null,
            'to_date' => $validated['to_date'] ?? null,
            'as_of' => $validated['as_of'] ?? null,
            'voucher_type' => $validated['voucher_type'] ?? null,
            'ledger_id' => $validated['ledger_id'] ?? null,
            'financial_year_id' => $validated['financial_year_id'] ?? null,
            'book' => $validated['book'] ?? null,
            'status' => $validated['status'] ?? null,
            'q' => $validated['q'] ?? null,
        ]);

        return $this->exporter->download($payload, (string) $validated['format'], $report);
    }

    /**
     * Profit and Loss may consolidate the company for an owner, or another branch
     * the actor can access. Every other report stays on the active branch.
     *
     * @param  array<string, mixed>  $validated
     */
    private function reportBranch(User $actor, Company $company, Branch $branch, string $report, array $validated): ?Branch
    {
        if ($report !== 'profit_and_loss') {
            return $branch;
        }

        $scope = (string) ($validated['scope'] ?? 'branch');
        if ($scope === 'company') {
            if (! $this->access->isCompanyOwner($actor, $company)) {
                abort(403, 'Company-wide financial consolidation requires Company Owner authorization.');
            }

            return null;
        }

        $reportBranchId = $validated['report_branch_id'] ?? null;
        if (! is_string($reportBranchId) || $reportBranchId === '') {
            return $branch;
        }

        $candidate = Branch::query()
            ->where('company_id', $company->id)
            ->whereKey($reportBranchId)
            ->firstOrFail();

        if (! $this->access->canAccessBranch($actor, $company, $candidate)) {
            abort(403, 'Branch profitability access denied.');
        }

        return $candidate;
    }
}
