<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Broker\BrokerOperationalOverview;
use App\Domains\Company\BranchDashboardService;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\Exceptions\CompanyAccessException;
use App\Domains\Company\WorkspaceNavigationService;
use App\Domains\OwnFleet\Trip\OwnFleetOperationalOverview;
use App\Domains\Partload\PartloadOperationalOverview;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Support\Workspace\WorkspaceSession;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class BranchDashboardController extends Controller
{
    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly WorkspaceNavigationService $navigation,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly ?CompanyCapabilityResolver $capabilities = null,
        private readonly OwnFleetOperationalOverview $ownFleetOverview = new OwnFleetOperationalOverview,
        private readonly BrokerOperationalOverview $brokerOverview = new BrokerOperationalOverview,
        private readonly PartloadOperationalOverview $partloadOverview = new PartloadOperationalOverview,
        private readonly ?BranchDashboardService $dashboardService = null,
    ) {}

    private function dashboardService(): BranchDashboardService
    {
        return $this->dashboardService ?? app(BranchDashboardService::class);
    }

    private function capabilities(): CompanyCapabilityResolver
    {
        return $this->capabilities ?? app(CompanyCapabilityResolver::class);
    }

    public function __invoke(Request $request, Company $company, Branch $branch): Response
    {
        if ($branch->company_id !== $company->id) {
            abort(404);
        }

        /** @var User $user */
        $user = $request->user();

        try {
            $this->access->activateContext($user, $company, $branch);
        } catch (CompanyAccessException) {
            abort(403, 'Branch Panel access denied.');
        }

        $isOwner = $this->access->isCompanyOwner($user, $company);

        if (! $this->access->canViewBranchOperationsPanel($user, $company, $branch, $this->authorizer)) {
            abort(403, 'Not authorized to view Branch Panel.');
        }

        WorkspaceSession::sync($request, $company->id, $branch->id);
        $siblingBranches = $this->navigation->accessibleBranches($user, $company);

        $ownFleet = $this->ownFleetOverview->forBranch($company, $branch, $user);
        $broker = $this->brokerOverview->forBranch($company, $branch, $user);
        $partload = $this->partloadOverview->forBranch($company, $branch, $user);
        $nav = $this->capabilities()->navigationForUser($user, $company, $branch, $this->authorizer, $this->access);

        $dashboardService = $this->dashboardService();
        $period = $dashboardService->resolvePeriod(
            $company,
            $request->string('period')->toString() ?: null,
            $request->string('from_date')->toString() ?: null,
            $request->string('to_date')->toString() ?: null,
        );
        $dashboard = $dashboardService->buildPrimary(
            $company,
            $branch,
            $user,
            $period,
            $ownFleet,
            $broker,
            $partload,
        );

        $modules = $this->moduleShortcuts($nav, $broker);
        $description = $this->dashboardDescription($nav);
        $capabilities = $this->capabilities();

        $canOwnFleetReports = $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_LR)
            && $this->authorizer->allowsCustomer($user, PermissionCodes::REPORTS_VIEW, $company, $branch);
        $canBrokerReports = $capabilities->allowsRead($company, CompanyCapabilities::BROKER_LR)
            && $this->authorizer->allowsCustomer($user, PermissionCodes::REPORTS_VIEW, $company, $branch);
        $canPartloadReports = $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_LR)
            && $this->authorizer->allowsCustomer($user, PermissionCodes::REPORTS_VIEW, $company, $branch);
        $canInvoices = ($capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_INVOICES)
            || $capabilities->allowsRead($company, CompanyCapabilities::BROKER_INVOICES)
            || $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_INVOICES))
            && ($this->authorizer->allowsCustomer($user, PermissionCodes::INVOICE_VIEW, $company, $branch)
                || $this->authorizer->allowsCustomer($user, PermissionCodes::BROKER_INVOICE_VIEW, $company, $branch));

        return Inertia::render('branch/dashboard', [
            'company' => [
                'id' => $company->id,
                'name' => $company->name,
                'status' => $company->isActive() ? 'Active' : 'Deactivated',
            ],
            'branch' => [
                'id' => $branch->id,
                'name' => $branch->name,
                'status' => $branch->isActive() ? 'Active' : 'Deactivated',
            ],
            'isOwner' => $isOwner,
            'modules' => $modules,
            'dashboardDescription' => $description,
            'ownFleet' => $ownFleet,
            'broker' => $broker,
            'partload' => $partload,
            'dashboard' => $dashboard,
            'analytics' => Inertia::defer(fn (): array => $dashboardService->buildAnalytics($company, $branch, $user, $period)),
            'siblingBranches' => $siblingBranches,
            'links' => [
                'dashboard' => route('branch.dashboard', absolute: false),
                'settings' => route('branch.settings', absolute: false),
                'owner_panel' => $isOwner
                    ? route('owner.home', absolute: false)
                    : null,
                'select_branch' => $siblingBranches->count() > 1
                    ? route('workspace.branches.select', ['company' => $company], absolute: false)
                    : null,
                'bilty_register' => $nav['bilty_register']
                    ? route('branch.lorry-receipts.index', absolute: false)
                    : null,
                'create_bilty' => $nav['create_bilty']
                    ? route('branch.lorry-receipts.create', absolute: false)
                    : null,
                'invoices' => $canInvoices
                    ? route('branch.invoices.index', absolute: false)
                    : null,
                'ownfleet_reports' => $canOwnFleetReports
                    ? route('branch.ownfleet.reports.index', absolute: false)
                    : null,
                'broker_reports' => $canBrokerReports
                    ? route('branch.broker.reports.index', absolute: false)
                    : null,
                'partload_reports' => $canPartloadReports
                    ? route('branch.partload.reports.index', absolute: false)
                    : null,
                'accounting_workspace' => $nav['accounting']
                    ? route('branch.accounting.workspace', absolute: false)
                    : null,
            ],
        ]);
    }

    /**
     * @param  array<string, bool>  $nav
     * @param  array<string, mixed>|null  $broker
     * @return list<array{key: string, label: string, href: string, description: string}>
     */
    private function moduleShortcuts(
        array $nav,
        ?array $broker,
    ): array {

        $modules = [];

        if ($nav['bilty_register']) {
            $modules[] = [
                'key' => 'bilty_register',
                'label' => 'Bilty Register',
                'href' => route('branch.lorry-receipts.index', absolute: false),
                'description' => 'Primary operational entry for subscribed Bilty workflows',
            ];
        }

        if ($nav['create_bilty']) {
            $modules[] = [
                'key' => 'create_bilty',
                'label' => 'Create Bilty',
                'href' => route('branch.lorry-receipts.create', absolute: false),
                'description' => 'Create a Bilty under the company’s subscribed workflows',
            ];
        }

        if ($nav['ownfleet_vehicle_drivers']) {
            $modules[] = [
                'key' => 'vehicle_drivers',
                'label' => 'Vehicle Drivers',
                'href' => route('branch.vehicle-drivers.index', absolute: false),
                'description' => 'OwnFleet primary driver assignments and driver advances',
            ];
        }

        if ($nav['broker_lorry_hires']) {
            $modules[] = [
                'key' => 'broker_hires',
                'label' => 'Lorry Hires',
                'href' => (string) ($broker['links']['lorry_hires'] ?? route('branch.broker.lorry-hires.index', absolute: false)),
                'description' => 'Market vehicle transporter hire and settlement',
            ];
        }

        if ($nav['partload_challans']) {
            $modules[] = [
                'key' => 'partload_challans',
                'label' => 'Partload Challans',
                'href' => route('branch.partload.challans.index', absolute: false),
                'description' => 'Partload consolidation, challan dispatch, inward and delivery',
            ];
        }

        return $modules;
    }

    /**
     * @param  array<string, bool>  $nav
     */
    private function dashboardDescription(array $nav): string
    {
        $labels = [];

        if ($nav['bilty_register'] || $nav['broker_lorry_hires']) {
            $labels[] = 'FTL';
        }
        if ($nav['partload_bilties']) {
            $labels[] = 'Partload';
        }
        if ($nav['accounting']) {
            $labels[] = 'Accounting';
        }

        if ($labels === []) {
            return 'Branch workspace — open a subscribed module from the sidebar.';
        }

        return sprintf(
            '%s — attention metrics reflect your Company subscription.',
            implode(' · ', $labels),
        );
    }
}
