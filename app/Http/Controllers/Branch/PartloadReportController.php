<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Reports\PartloadOperationalReportService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Station;
use App\Models\User;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PartloadReportController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly PartloadOperationalReportService $reports,
        private readonly FreightAmountPresentation $freightPresentation,
        private readonly PartyOptionQuery $partyOptions,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanViewReports($actor, $company, $branch);

        $validated = $this->validatedFilters($request);
        $report = (string) ($validated['report'] ?? 'bilty_register');
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $dataset = $this->reports->build($company, $branch, $report, $validated, $maySeeFreight);

        $parties = $this->partyOptions->forRoles(
            $company,
            $branch,
            [
                PartyRoleType::Customer,
            ],
            limit: 300,
        );

        $stations = Station::query()
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->where('owner_user_id', $company->owner_user_id)
            ->orderBy('name')
            ->limit(250)
            ->get(['id', 'name'])
            ->map(fn (Station $s): array => ['id' => $s->id, 'name' => $s->name])
            ->values()
            ->all();

        return Inertia::render('partload/reports/index', [
            'report' => $dataset,
            'filters' => [
                'report' => $dataset['report'],
                'from_date' => $validated['from_date'] ?? CompanyBusinessClock::now($company)->startOfMonth()->toDateString(),
                'to_date' => $validated['to_date'] ?? CompanyBusinessClock::today($company),
                'station_id' => $validated['station_id'] ?? '',
                'party_id' => $validated['party_id'] ?? '',
                'payment_term' => $validated['payment_term'] ?? '',
                'status' => $validated['status'] ?? '',
                'search' => $validated['search'] ?? '',
            ],
            'options' => [
                'stations' => $stations,
                'parties' => array_map(fn (array $party): array => [
                    'id' => $party['id'],
                    'name' => $party['name'],
                ], $parties),
                'paymentTerms' => array_map(fn (PartloadFreightPaymentTerm $t): array => [
                    'value' => $t->value,
                    'label' => $t->label(),
                ], PartloadFreightPaymentTerm::cases()),
            ],
            'permissions' => [
                'can_view_freight' => $maySeeFreight,
                'can_export' => $this->canExportReports($actor, $company, $branch),
            ],
            'urls' => [
                'index' => route('branch.partload.reports.index', absolute: false),
                'export' => route('branch.partload.reports.export', absolute: false),
            ],
        ]);
    }

    public function export(Request $request, Company $company, Branch $branch): StreamedResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanViewReports($actor, $company, $branch);
        $this->assertCanExportReports($actor, $company, $branch);

        $validated = $this->validatedFilters($request);
        $report = (string) ($validated['report'] ?? 'bilty_register');
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        return $this->reports->streamCsv($company, $branch, $report, $validated, $maySeeFreight);
    }

    /**
     * @return array{
     *     report?: string|null,
     *     from_date?: string|null,
     *     to_date?: string|null,
     *     station_id?: string|null,
     *     party_id?: string|null,
     *     payment_term?: string|null,
     *     status?: string|null,
     *     search?: string|null
     * }
     */
    private function validatedFilters(Request $request): array
    {
        /** @var array{
         *     report?: string|null,
         *     from_date?: string|null,
         *     to_date?: string|null,
         *     station_id?: string|null,
         *     party_id?: string|null,
         *     payment_term?: string|null,
         *     status?: string|null,
         *     search?: string|null
         * }
         */
        return $request->validate([
            'report' => ['nullable', Rule::in(PartloadOperationalReportService::REPORTS)],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'station_id' => ['nullable', 'uuid'],
            'party_id' => ['nullable', 'uuid'],
            'payment_term' => ['nullable', Rule::in(array_map(fn (PartloadFreightPaymentTerm $t): string => $t->value, PartloadFreightPaymentTerm::cases()))],
            'status' => ['nullable', 'string', 'max:40'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);
    }

    private function assertCanViewReports(User $actor, Company $company, Branch $branch): void
    {
        if ((int) $actor->id === (int) $company->owner_user_id) {
            return;
        }

        foreach ([
            PermissionCodes::REPORTS_VIEW,
            PermissionCodes::LR_VIEW,
            PermissionCodes::PARTLOAD_CHALLAN_VIEW,
            PermissionCodes::INVOICE_VIEW,
        ] as $permission) {
            if ($this->authorizer->allowsCustomer($actor, $permission, $company, $branch)) {
                return;
            }
        }

        abort(403, 'Not authorized to view Partload reports.');
    }

    private function assertCanExportReports(User $actor, Company $company, Branch $branch): void
    {
        abort_unless(
            $this->canExportReports($actor, $company, $branch),
            403,
            'Not authorized to export Partload reports.',
        );
    }

    private function canExportReports(User $actor, Company $company, Branch $branch): bool
    {
        if ((int) $actor->id === (int) $company->owner_user_id) {
            return true;
        }

        return $this->authorizer->allowsCustomer($actor, PermissionCodes::REPORTS_EXPORT, $company, $branch)
            || $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_EXPORT, $company, $branch);
    }
}
