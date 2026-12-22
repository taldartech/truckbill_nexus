<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\OwnFleetAssets;

use App\Domains\Accounting\Reporting\AccountingReportExporter;
use App\Domains\Company\CompanyAccessService;
use App\Domains\OwnFleetAssets\Reporting\FleetAssetReportService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class FleetAssetReportController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly FleetAssetReportService $reports,
        private readonly AccountingReportExporter $exporter,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanView($actor, $company, $branch);

        $report = (string) $request->input('report', 'documents');
        $allowed = collect($this->reports->availableReports())->pluck('value')->all();
        if (! in_array($report, $allowed, true)) {
            $report = 'documents';
        }

        $filters = [
            'search' => $request->string('search')->toString(),
            'status' => $request->string('status')->toString(),
            'vehicle_id' => $request->string('vehicle_id')->toString(),
            'view' => $request->string('view')->toString(),
            'from_date' => $request->string('from_date')->toString(),
            'to_date' => $request->string('to_date')->toString(),
        ];

        $built = $this->reports->build(
            $actor,
            $company,
            $branch,
            $report,
            $filters,
            perPage: min(100, max(10, (int) $request->input('per_page', 25))),
        );

        return Inertia::render('branch/fleet/reports/index', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'today' => CompanyBusinessClock::today($company),
            'report' => $report,
            'report_options' => $this->reports->availableReports(),
            'filters' => $filters,
            'columns' => $built['columns'],
            'rows' => $built['rows'],
            'summary' => $built['summary'],
            'can_export' => $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_REPORT_EXPORT, $company, $branch)
                || $this->access->isCompanyOwner($actor, $company),
            'links' => [
                'index' => route('branch.fleet.reports.index', absolute: false),
                'export' => route('branch.fleet.reports.export', absolute: false),
            ],
        ]);
    }

    public function export(Request $request, Company $company, Branch $branch): StreamedResponse|HttpResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanExport($actor, $company, $branch);

        $report = (string) $request->input('report', 'documents');
        $format = strtolower((string) $request->input('format', 'excel'));
        if (! in_array($format, ['excel', 'csv', 'pdf'], true)) {
            $format = 'excel';
        }

        $filters = [
            'search' => $request->string('search')->toString(),
            'status' => $request->string('status')->toString(),
            'vehicle_id' => $request->string('vehicle_id')->toString(),
            'view' => $request->string('view')->toString(),
            'from_date' => $request->string('from_date')->toString(),
            'to_date' => $request->string('to_date')->toString(),
        ];

        $export = $this->reports->exportRows($actor, $company, $branch, $report, $filters);
        $columns = array_map(
            static fn (array $c): array => [
                'key' => $c['key'],
                'label' => $c['label'],
                'numeric' => in_array($c['key'], [
                    'amount', 'quantity', 'avg_cost', 'value', 'purchase_cost', 'lifecycle_cost',
                    'total_cost', 'parts_cost', 'labour_cost', 'trip_expenses', 'maintenance_cost',
                    'tyre_lifecycle_cost', 'total_operating_cost', 'cumulative_km', 'cost_per_km',
                    'taxable_amount', 'gst_amount', 'total_amount', 'paid_amount', 'outstanding_amount',
                    'cgst_amount', 'sgst_amount', 'igst_amount',
                ], true),
            ],
            $export['columns'],
        );

        $rows = [];
        foreach ($export['rows'] as $row) {
            $mapped = [];
            foreach ($export['columns'] as $col) {
                $mapped[$col['key']] = (string) ($row[$col['key']] ?? '');
            }
            $rows[] = $mapped;
        }

        return $this->exporter->download([
            'title' => $export['title'],
            'company' => $company->name.' · '.$branch->name,
            'period' => 'As of '.CompanyBusinessClock::today($company),
            'columns' => $columns,
            'rows' => $rows,
            'totals' => [],
        ], $format, 'fleet_'.$report.'_report');
    }

    private function assertCanView(User $actor, Company $company, Branch $branch): void
    {
        if ($this->access->isCompanyOwner($actor, $company)) {
            return;
        }
        abort_unless(
            $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_REPORT_VIEW, $company, $branch),
            403,
        );
    }

    private function assertCanExport(User $actor, Company $company, Branch $branch): void
    {
        if ($this->access->isCompanyOwner($actor, $company)) {
            return;
        }
        abort_unless(
            $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_REPORT_EXPORT, $company, $branch),
            403,
        );
    }
}
