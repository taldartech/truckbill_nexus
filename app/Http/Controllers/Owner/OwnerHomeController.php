<?php

namespace App\Http\Controllers\Owner;

use App\Domains\Company\DashboardPeriod;
use App\Domains\Company\OwnerDashboardService;
use App\Domains\Company\OwnerGlobalPanelService;
use App\Http\Controllers\Controller;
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
        $period = DashboardPeriod::fromRequest($request);

        return Inertia::render('owner/home', [
            ...$payload,
            'insights' => $this->dashboard->forOwner($user, $period),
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
