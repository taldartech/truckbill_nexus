<?php

namespace App\Http\Controllers\Owner;

use App\Domains\Company\OwnerGlobalPanelService;
use App\Domains\Company\UnifiedDashboardService;
use App\Http\Controllers\Controller;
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
        private readonly ?UnifiedDashboardService $unified = null,
    ) {}

    private function unified(): UnifiedDashboardService
    {
        return $this->unified ?? app(UnifiedDashboardService::class);
    }

    public function __invoke(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        // Designated Owners only — branch members must not open /owner via direct URL.
        $this->panel->assertOwnsAtLeastOneCompany($user);

        // Do not WorkspaceSession::clear() here — Inertia prefetch of /management
        // must not destroy an active Branch Panel. Explicit leave-branch clears it.

        $periodInput = [
            'key' => $request->string('period')->toString() ?: 'this_month',
            'from' => $request->string('from_date')->toString() ?: null,
            'to' => $request->string('to_date')->toString() ?: null,
        ];

        $payload = $this->panel->dashboardPayload($user, $periodInput);

        $selectedCompanyId = $request->string('company_id')->toString() ?: null;
        $selectedCompanyDashboard = null;
        if ($selectedCompanyId !== null) {
            $selectedCompany = Company::query()
                ->where('id', $selectedCompanyId)
                ->where('owner_user_id', $user->id)
                ->whereNull('deleted_at')
                ->first();
            if ($selectedCompany !== null) {
                $companyPeriod = $this->unified()->resolvePeriod(
                    $selectedCompany,
                    $periodInput['key'],
                    $periodInput['from'],
                    $periodInput['to'],
                );
                $selectedCompanyDashboard = $this->unified()->forCompany($selectedCompany, $user, $companyPeriod);
            }
        }

        return Inertia::render('owner/home', [
            ...$payload,
            'selectedCompanyDashboard' => $selectedCompanyDashboard,
            'links' => [
                'home' => route('owner.home'),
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
