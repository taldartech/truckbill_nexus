<?php

namespace App\Http\Controllers\Owner;

use App\Domains\Company\DashboardFilter;
use App\Domains\Company\OwnerDashboardService;
use App\Domains\Company\OwnerGlobalPanelService;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Global Owner Panel dashboard (PO-OWNER-GLOBAL-MANAGEMENT premium shell).
 */
class OwnerHomeController extends Controller
{
    public function __construct(
        private readonly OwnerGlobalPanelService $panel,
        private readonly OwnerDashboardService $dashboard,
    ) {}

    public function __invoke(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        // Designated Owners only — branch members must not open /owner via direct URL.
        $this->panel->assertOwnsAtLeastOneCompany($user);

        // Owner dashboard must not clear an active branch session.
        // Branch Panel access is denied by owner.panel until the user exits.

        $payload = $this->panel->dashboardPayload($user);
        $filter = DashboardFilter::fromRequest($request, ownerPanel: true);
        $companies = Company::query()
            ->where('owner_user_id', $user->id)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name']);
        $branches = Branch::query()
            ->whereIn('company_id', $companies->pluck('id'))
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'company_id', 'name']);

        return Inertia::render('owner/home', [
            ...$payload,
            'insights' => $this->dashboard->forOwner($user, $filter->period, $filter),
            'filterOptions' => [
                'companies' => $companies->map(fn (Company $company): array => [
                    'id' => $company->id,
                    'name' => $company->name,
                ])->values()->all(),
                'branches' => $branches->map(fn (Branch $branch): array => [
                    'id' => $branch->id,
                    'company_id' => $branch->company_id,
                    'name' => $branch->name,
                ])->values()->all(),
            ],
            'links' => [
                'companies' => route('owner.companies.index'),
                'branches' => route('owner.branches.all'),
                'users' => route('owner.users.all'),
                'subscriptions' => route('owner.subscriptions.index'),
                'audit' => route('owner.audit.all'),
                'create_company' => route('owner.companies.create'),
            ],
        ]);
    }
}
