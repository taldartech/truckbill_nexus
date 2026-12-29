<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\User;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Internal Super Admin aggregate operational summary dashboard (read-only counts/totals;
 * respects PO-P2-FILE-INTERNAL by never exposing customer files/documents).
 */
class SummaryDashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        app(InternalAuthorization::class)->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_ONBOARDING_VIEW,
            PermissionCodes::INTERNAL_ONBOARDING_MANAGE,
        ]);

        $validated = $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'owner_user_id' => ['nullable', 'string', 'max:64'],
            'super_admin_user_id' => ['nullable', 'string', 'max:64'],
            'customer_company' => ['nullable', 'uuid'],
        ]);

        $fromDate = isset($validated['from_date']) && $validated['from_date'] !== ''
            ? Carbon::parse((string) $validated['from_date'])->toDateString()
            : CompanyBusinessClock::now(null)->startOfMonth()->toDateString();

        $toDate = isset($validated['to_date']) && $validated['to_date'] !== ''
            ? Carbon::parse((string) $validated['to_date'])->toDateString()
            : CompanyBusinessClock::now(null)->endOfMonth()->toDateString();

        if ($fromDate > $toDate) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }

        $ownerUserId = trim((string) ($validated['owner_user_id'] ?? $validated['super_admin_user_id'] ?? ''));
        $customerCompanyId = trim((string) ($validated['customer_company'] ?? ''));

        $companiesQuery = Company::query()
            ->with('owner:id,name,email')
            ->whereNull('deleted_at')
            ->orderBy('name');

        if ($ownerUserId !== '') {
            $companiesQuery->where('owner_user_id', $ownerUserId);
        }

        if ($customerCompanyId !== '') {
            $companiesQuery->whereKey($customerCompanyId);
        }

        $selectedCompanies = $companiesQuery->get(['id', 'name', 'owner_user_id', 'deactivated_at']);
        $companyIds = $selectedCompanies->pluck('id')->all();

        $lrStats = collect();
        $hireStats = collect();

        if ($companyIds !== []) {
            $lrStats = LorryReceipt::query()
                ->select([
                    'company_id',
                    DB::raw('COUNT(*) as lrs_count'),
                    DB::raw('COALESCE(SUM(freight_total), 0) as lr_freight_total'),
                ])
                ->whereIn('company_id', $companyIds)
                ->whereNull('deleted_at')
                ->where('status', '!=', LrStatus::Cancelled->value)
                ->whereBetween('lr_date', [$fromDate, $toDate])
                ->groupBy('company_id')
                ->get()
                ->keyBy('company_id');

            $hireStats = LorryHire::query()
                ->select([
                    'company_id',
                    DB::raw('COUNT(*) as hires_count'),
                    DB::raw('COALESCE(SUM(freight_total), 0) as hire_freight_total'),
                ])
                ->whereIn('company_id', $companyIds)
                ->whereNull('deleted_at')
                ->where('status', '!=', LorryHireStatus::Cancelled->value)
                ->whereHas('lorryReceipt', fn ($lr) => $lr->whereBetween('lr_date', [$fromDate, $toDate]))
                ->groupBy('company_id')
                ->get()
                ->keyBy('company_id');
        }

        $totalLrs = 0;
        $totalHires = 0;
        $totalLrFreight = '0.00';
        $totalHireFreight = '0.00';

        $companyBreakdown = $selectedCompanies->map(function (Company $company) use (
            $lrStats,
            $hireStats,
            &$totalLrs,
            &$totalHires,
            &$totalLrFreight,
            &$totalHireFreight,
        ): array {
            $lrRow = $lrStats->get($company->id);
            $hireRow = $hireStats->get($company->id);

            $lrsCount = (int) ($lrRow?->getAttribute('lrs_count') ?? 0);
            $hiresCount = (int) ($hireRow?->getAttribute('hires_count') ?? 0);
            $lrFreight = number_format((float) ($lrRow?->getAttribute('lr_freight_total') ?? 0), 2, '.', '');
            $hireFreight = number_format((float) ($hireRow?->getAttribute('hire_freight_total') ?? 0), 2, '.', '');

            $totalLrs += $lrsCount;
            $totalHires += $hiresCount;
            $totalLrFreight = bcadd($totalLrFreight, $lrFreight, 2);
            $totalHireFreight = bcadd($totalHireFreight, $hireFreight, 2);

            return [
                'id' => $company->id,
                'name' => $company->name,
                'owner_name' => $company->owner?->name,
                'is_active' => $company->deactivated_at === null,
                'lrs_count' => $lrsCount,
                'hires_count' => $hiresCount,
                'lr_freight_total' => $lrFreight,
                'hire_freight_total' => $hireFreight,
            ];
        })->values()->all();

        $owners = User::query()
            ->whereIn('id', Company::query()->whereNotNull('owner_user_id')->whereNull('deleted_at')->select('owner_user_id'))
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->map(fn (User $owner): array => [
                'id' => (string) $owner->id,
                'name' => $owner->name,
                'email' => $owner->email,
            ])
            ->values()
            ->all();

        $companyOptionsQuery = Company::query()
            ->whereNull('deleted_at')
            ->orderBy('name');
        if ($ownerUserId !== '') {
            $companyOptionsQuery->where('owner_user_id', $ownerUserId);
        }

        $companyOptions = $companyOptionsQuery
            ->get(['id', 'name', 'owner_user_id'])
            ->map(fn (Company $company): array => [
                'id' => $company->id,
                'name' => $company->name,
                'owner_user_id' => (string) $company->owner_user_id,
            ])
            ->values()
            ->all();

        return Inertia::render('admin/summary-dashboard', [
            'filters' => [
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'owner_user_id' => $ownerUserId !== '' ? $ownerUserId : null,
                'customer_company' => $customerCompanyId !== '' ? $customerCompanyId : null,
            ],
            'kpis' => [
                'total_companies' => count($companyBreakdown),
                'total_lrs' => $totalLrs,
                'total_hires' => $totalHires,
                'total_lr_freight' => $totalLrFreight,
                'total_hire_freight' => $totalHireFreight,
            ],
            'companyBreakdown' => $companyBreakdown,
            'owners' => $owners,
            'companyOptions' => $companyOptions,
            'dashboard_url' => route('admin.summary-dashboard', absolute: false),
        ]);
    }
}
