<?php

declare(strict_types=1);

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
 * Selected Company Dashboard (Owner Panel — explicit company route, no session dependency).
 */
class OwnerCompanyDashboardController extends Controller
{
    public function __construct(
        private readonly OwnerGlobalPanelService $panel,
        private readonly ?UnifiedDashboardService $unified = null,
    ) {}

    private function unified(): UnifiedDashboardService
    {
        return $this->unified ?? app(UnifiedDashboardService::class);
    }

    public function __invoke(Request $request, Company $company): Response
    {
        /** @var User $user */
        $user = $request->user();
        $this->panel->assertCustomerOwnerActor($user);

        if ((string) $company->owner_user_id !== (string) $user->id || $company->deleted_at !== null) {
            abort(403, 'Company dashboard access requires company ownership.');
        }

        $unified = $this->unified();
        $period = $unified->resolvePeriod(
            $company,
            $request->string('period')->toString() ?: null,
            $request->string('from_date')->toString() ?: null,
            $request->string('to_date')->toString() ?: null,
        );

        $companyOptions = Company::query()
            ->where('owner_user_id', $user->id)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Company $c): array => [
                'id' => (string) $c->id,
                'name' => (string) $c->name,
                'dashboard_url' => route('owner.companies.dashboard', ['company' => $c->id], absolute: false),
            ])
            ->values()
            ->all();

        return Inertia::render('owner/company-dashboard', [
            ...$unified->forCompany($company, $user, $period),
            'company_options' => $companyOptions,
        ]);
    }
}
