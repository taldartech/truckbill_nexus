<?php

namespace App\Http\Controllers\Branch\Accounting;

use App\Domains\Accounting\CostCentreService;
use App\Domains\Accounting\Enums\CostCentreKind;
use App\Domains\Accounting\Exceptions\AccountingDomainException;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Branch\Accounting\Concerns\AuthorizesAccountingPanel;
use App\Http\Controllers\Branch\Accounting\Concerns\BuildsAccountingReportExportUrls;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CostCentre;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AccountingCostCentreController extends Controller
{
    use AuthorizesAccountingPanel;
    use AuthorizesBranchPanel;
    use BuildsAccountingReportExportUrls;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly CostCentreService $centres,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeAccounting($actor, $company, $branch, $this->authorizer, PermissionCodes::BRANCH_ACCOUNTING_VIEW);
        $abilities = $this->accountingAbilities($actor, $company, $branch, $this->authorizer);
        $canManage = $abilities['can_mutate'] && (
            (int) $actor->id === (int) $company->owner_user_id
            || $this->authorizer->allowsCustomer($actor, PermissionCodes::BRANCH_ACCOUNTING_MASTER_MANAGE, $company, $branch)
        );

        $rows = $this->centres->listForCompany($company, activeOnly: false)->map(fn (CostCentre $centre): array => [
            'id' => $centre->id,
            'name' => $centre->name,
            'code' => $centre->code,
            'kind' => $centre->kind->value,
            'kind_label' => $centre->kind->label(),
            'parent_name' => $centre->parent?->name,
            'is_active' => (bool) $centre->is_active,
        ])->values()->all();

        $from = $request->string('from_date')->toString() ?: null;
        $to = $request->string('to_date')->toString() ?: null;

        return Inertia::render('accounting/cost-centres/index', [
            'centres' => $rows,
            'summary' => $this->centres->summary($company, $from, $to),
            'filters' => [
                'from_date' => $from,
                'to_date' => $to,
            ],
            'permissions' => [
                'can_create' => $canManage,
            ],
            'kindOptions' => collect(CostCentreKind::cases())->map(fn (CostCentreKind $kind): array => [
                'value' => $kind->value,
                'label' => $kind->label(),
            ])->values()->all(),
            'parentOptions' => collect($rows)->map(fn (array $row): array => [
                'value' => $row['id'],
                'label' => $row['name'],
            ])->values()->all(),
            'urls' => [
                'store' => route('branch.accounting.cost-centres.store', absolute: false),
                'index' => route('branch.accounting.cost-centres.index', absolute: false),
                'workspace' => route('branch.accounting.workspace', absolute: false),
            ],
            'export_urls' => $abilities['can_report']
                ? $this->authorizedAccountingReportExportUrls($actor, $company, $branch, $this->authorizer, 'cost_centre_summary', [
                    'from_date' => $from,
                    'to_date' => $to,
                ], 'cost_centres', $abilities['can_tally_export'])
                : null,
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeAccounting(
            $actor,
            $company,
            $branch,
            $this->authorizer,
            PermissionCodes::BRANCH_ACCOUNTING_MASTER_MANAGE,
            requireMutation: true,
        );

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'code' => ['nullable', 'string', 'max:64'],
            'kind' => ['required', Rule::enum(CostCentreKind::class)],
            'parent_id' => ['nullable', 'uuid'],
        ]);

        try {
            $this->centres->create($company, $actor, $validated);
        } catch (AccountingDomainException $e) {
            throw ValidationException::withMessages(['name' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.accounting.cost-centres.index')
            ->with('success', 'Cost Centre created.');
    }
}
