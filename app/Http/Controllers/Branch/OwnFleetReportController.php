<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch;

use App\Domains\Accounting\Reporting\AccountingReportExporter;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleet\Reporting\OwnFleetTripReportService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Http\Requests\Branch\OwnFleetReportFilterRequest;
use App\Models\Branch;
use App\Models\Company;
use App\Models\OwnerCatalogueItem;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class OwnFleetReportController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly OwnFleetTripReportService $reports,
        private readonly AccountingReportExporter $exporter,
        private readonly FreightAmountPresentation $freightPresentation,
        private readonly PartyOptionQuery $partyOptions,
    ) {}

    public function index(OwnFleetReportFilterRequest $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanViewReports($actor, $company, $branch);

        $validated = $request->validated();
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $report = (string) ($validated['report'] ?? ($maySeeFreight ? 'trip_profitability' : 'truck_wise_trips'));
        $this->assertReportFreightAccess($report, $maySeeFreight);

        [$defaultFrom, $defaultTo] = $this->reports->resolveDateRange($company, $validated);
        $perPage = min(100, max(10, (int) ($validated['per_page'] ?? 25)));
        $page = max(1, (int) $request->input('page', 1));

        $built = $this->reports->build($company, $branch, $report, $validated, $maySeeFreight, $perPage, $page);

        $vehicles = Vehicle::query()
            ->where('company_id', $company->id)
            ->where('ownership', VehicleOwnership::Own->value)
            ->whereNull('deleted_at')
            ->where(function ($q) use ($branch): void {
                $q->whereNull('branch_id')->orWhere('branch_id', $branch->id);
            })
            ->orderBy('registration_number')
            ->get(['id', 'registration_number'])
            ->map(fn (Vehicle $v): array => ['id' => $v->id, 'name' => $v->registration_number])
            ->values()
            ->all();

        $drivers = $this->partyOptions->forRoles($company, $branch, [PartyRoleType::Driver], limit: 300);
        $categories = OwnerCatalogueItem::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('catalogue_type', OwnerCatalogueType::ExpenseCategory->value)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (OwnerCatalogueItem $c): array => ['id' => $c->id, 'name' => $c->name])
            ->values()
            ->all();

        return Inertia::render('branch/ownfleet/reports/index', [
            'report' => $built,
            'report_options' => $this->reports->availableReports($maySeeFreight),
            'filters' => [
                'report' => $report,
                'from_date' => $validated['from_date'] ?? $defaultFrom,
                'to_date' => $validated['to_date'] ?? $defaultTo,
                'month' => $validated['month'] ?? CarbonImmutable::now(CompanyBusinessClock::timezone($company))->format('Y-m'),
                'vehicle_id' => $validated['vehicle_id'] ?? '',
                'driver_id' => $validated['driver_id'] ?? '',
                'expense_category_id' => $validated['expense_category_id'] ?? '',
                'status' => $validated['status'] ?? 'all',
                'dimension' => $validated['dimension'] ?? 'vehicle',
                'search' => $validated['search'] ?? '',
                'per_page' => $perPage,
            ],
            'options' => [
                'vehicles' => $vehicles,
                'drivers' => array_map(fn (array $d): array => ['id' => $d['id'], 'name' => $d['name']], $drivers),
                'expense_categories' => $categories,
            ],
            'permissions' => [
                'can_view_freight' => $maySeeFreight,
                'can_export' => $this->canExportReports($actor, $company, $branch),
            ],
            'links' => [
                'index' => route('branch.ownfleet.reports.index', absolute: false),
                'export' => route('branch.ownfleet.reports.export', absolute: false),
            ],
        ]);
    }

    public function export(OwnFleetReportFilterRequest $request, Company $company, Branch $branch): StreamedResponse|HttpResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanViewReports($actor, $company, $branch);
        $this->assertCanExportReports($actor, $company, $branch);

        $validated = $request->validated();
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $report = (string) ($validated['report'] ?? ($maySeeFreight ? 'trip_profitability' : 'truck_wise_trips'));
        $this->assertReportFreightAccess($report, $maySeeFreight);

        $format = strtolower((string) ($validated['format'] ?? 'excel'));
        $payload = $this->reports->exportPayload($company, $branch, $report, $validated, $maySeeFreight);

        return $this->exporter->download($payload, $format, 'ownfleet_'.$report);
    }

    private function assertCanViewReports(User $actor, Company $company, Branch $branch): void
    {
        if ($this->access->isCompanyOwner($actor, $company)) {
            return;
        }

        abort_unless(
            $this->authorizer->allowsCustomer($actor, PermissionCodes::REPORTS_VIEW, $company, $branch),
            403,
            'Report access denied.',
        );
    }

    private function assertCanExportReports(User $actor, Company $company, Branch $branch): void
    {
        abort_unless(
            $this->canExportReports($actor, $company, $branch),
            403,
            'Report export denied.',
        );
    }

    private function canExportReports(User $actor, Company $company, Branch $branch): bool
    {
        if ($this->access->isCompanyOwner($actor, $company)) {
            return true;
        }

        return $this->authorizer->allowsCustomer($actor, PermissionCodes::REPORTS_EXPORT, $company, $branch);
    }

    private function assertReportFreightAccess(string $report, bool $maySeeFreight): void
    {
        if (! $maySeeFreight && in_array($report, ['trip_profitability', 'route_profitability'], true)) {
            abort(403, 'Freight visibility permission is required for profitability reports.');
        }
    }
}
