<?php

namespace App\Domains\Company;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Company\Enums\DataVisibility;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Subscription\Capacity\CompanyCapacityService;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Enums\SubscriptionLifecycleStatus;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Lifecycle\SubscriptionStatusEvaluator;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\CompanySubscription;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\Party;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Audit\AuditEntry;
use App\Support\Audit\AuditQueryFilters;
use App\Support\Audit\AuditQueryService;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Time\CompanyBusinessClock;
use App\Support\Workspace\SafeInternalRedirect;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Cross-company Owner Panel listings scoped strictly to owned companies
 * (PO-OWNER-GLOBAL-MANAGEMENT).
 */
final class OwnerGlobalPanelService
{
    public function __construct(
        private readonly CompanyAccessService $access = new CompanyAccessService,
        private readonly SubscriptionStatusEvaluator $subscriptions = new SubscriptionStatusEvaluator,
        private readonly ?CompanyCapacityService $capacity = null,
        private readonly ?CoreModuleEntitlementResolver $entitlements = null,
    ) {}

    private function capacity(): CompanyCapacityService
    {
        return $this->capacity ?? app(CompanyCapacityService::class);
    }

    private function entitlements(): CoreModuleEntitlementResolver
    {
        return $this->entitlements ?? app(CoreModuleEntitlementResolver::class);
    }

    public function assertCustomerOwnerActor(User $user): void
    {
        if (! $user->isCustomer() || ! $user->isActive()) {
            abort(403, 'Only active Customer identities may use the Owner Panel.');
        }
    }

    public function assertOwnsAtLeastOneCompany(User $user): void
    {
        $this->assertCustomerOwnerActor($user);

        if (! Company::query()->where('owner_user_id', $user->id)->whereNull('deleted_at')->exists()) {
            abort(403, 'Owner Panel management requires company ownership.');
        }
    }

    /**
     * @return LengthAwarePaginator<int, Company>
     */
    public function paginateOwnedCompanies(
        User $user,
        string $search = '',
        string $status = 'all',
        string $sort = 'name',
        string $direction = 'asc',
        int $perPage = 20,
        ?string $companyId = null,
    ): LengthAwarePaginator {
        $this->assertCustomerOwnerActor($user);

        $query = Company::query()
            ->where('owner_user_id', $user->id)
            ->whereNull('deleted_at')
            ->withCount([
                'branches as branch_count' => fn (Builder $builder) => $builder
                    ->whereNull('deactivated_at')
                    ->whereNull('deleted_at'),
            ]);

        if ($status === 'active') {
            $query->whereNull('deactivated_at');
        } elseif ($status === 'inactive') {
            $query->whereNotNull('deactivated_at');
        }

        if ($search !== '') {
            CaseInsensitiveLike::whereAnyContains($query, ['name', 'pan', 'gstin'], $search);
        }

        if ($companyId !== null && $companyId !== '') {
            $query->whereKey($companyId);
        }

        $direction = strtolower($direction) === 'desc' ? 'desc' : 'asc';
        $sortColumn = match ($sort) {
            'created_at' => 'created_at',
            'status' => 'deactivated_at',
            default => 'name',
        };
        $query->orderBy($sortColumn, $direction)->orderBy('name');

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * @param  Collection<int, Company>  $companies
     * @return list<array<string, mixed>>
     */
    public function presentCompanyRows(Collection $companies, User $user): array
    {
        if ($companies->isEmpty()) {
            return [];
        }

        $batch = $this->subscriptions->evaluateBatch($companies);

        return array_values($companies->map(
            fn (Company $company): array => $this->formatCompanyRow(
                $company,
                $user,
                $batch[$company->id]['lifecycle'] ?? $this->subscriptions->evaluate($company),
            ),
        )->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function presentCompanyRow(Company $company, User $user): array
    {
        return $this->formatCompanyRow(
            $company,
            $user,
            $this->subscriptions->evaluate($company),
        );
    }

    /**
     * @param  array{status: SubscriptionLifecycleStatus, trial_ends_at: ?string}  $lifecycle
     * @return array<string, mixed>
     */
    private function formatCompanyRow(Company $company, User $user, array $lifecycle): array
    {
        $canAccess = $this->access->canAccessOwnerPanel($user, $company);

        return [
            'id' => $company->id,
            'name' => $company->name,
            'pan' => $company->pan,
            'gstin' => $company->gstin,
            'gst_registration_type' => $company->gst_registration_type?->value,
            'registered_address' => $company->registered_address,
            'contact_person' => $company->contact_person,
            'mobile' => $company->mobile,
            'data_visibility' => $company->data_visibility?->value,
            'branch_count' => (int) ($company->branch_count ?? $company->branches()->whereNull('deactivated_at')->whereNull('deleted_at')->count()),
            'status' => $company->isActive() ? 'Active' : 'Deactivated',
            'subscription_status' => $lifecycle['status']->value,
            'subscription_trial_ends_at' => $lifecycle['trial_ends_at'],
            'created_at' => $company->created_at?->toIso8601String(),
            'can_manage' => $canAccess && $company->isActive(),
            'urls' => [
                'context' => route('workspace.context.company', ['company' => $company]),
                'settings' => SafeInternalRedirect::route('owner.companies.settings', ['company' => $company]),
                'print_templates' => SafeInternalRedirect::route('owner.companies.print-templates', ['company' => $company]),
                'branches' => SafeInternalRedirect::route('owner.branches.all', ['company' => $company->id]),
                'subscription' => SafeInternalRedirect::route('owner.companies.subscription', ['company' => $company]),
                'audit' => SafeInternalRedirect::route('owner.audit.all', ['company' => $company->id]),
                'users' => SafeInternalRedirect::route('owner.users.all', ['company' => $company->id]),
                'create_branch' => $company->isActive()
                    ? SafeInternalRedirect::route('owner.companies.branches.create', ['company' => $company])
                    : null,
            ],
        ];
    }

    /**
     * @return array{
     *     owner_name: string,
     *     totals: array{
     *         companies: int,
     *         active_companies: int,
     *         branches: int,
     *         active_subscriptions: int,
     *         trial_or_attention: int
     *     },
     *     companies: list<array<string, mixed>>,
     *     attention: list<array{tone: string, title: string, detail: string, href: string|null}>
     * }
     */
    public function dashboardPayload(User $user): array
    {
        $this->assertCustomerOwnerActor($user);

        $companies = Company::query()
            ->where('owner_user_id', $user->id)
            ->whereNull('deleted_at')
            ->withCount([
                'branches as branch_count' => fn (Builder $builder) => $builder
                    ->whereNull('deactivated_at')
                    ->whereNull('deleted_at'),
            ])
            ->orderBy('name')
            ->get();

        $activeCompanies = $companies->filter(fn (Company $company): bool => $company->isActive())->count();
        $branchTotal = (int) $companies->sum('branch_count');
        $activeSubscriptions = 0;
        $trialOrAttention = 0;
        $attention = [];
        $companyRows = $this->presentCompanyRows($companies, $user);
        $companiesById = $companies->keyBy('id');

        $companyIds = $companies->pluck('id')->all();
        $capacityBatch = $this->capacity()->evaluateBatch($companies);

        $now = CompanyBusinessClock::now($companies->first());
        $monthStart = $now->startOfMonth()->toDateString();
        $today = $now->toDateString();

        $lrByCompany = [];
        $lrByBranch = [];
        $tripsByCompany = [];
        $hiresByCompany = [];
        $challansByCompany = [];
        $outstandingByCompany = [];
        $overdueByCompany = [];
        $outstandingByBranch = [];
        $branchesByCompany = [];

        if ($companyIds !== []) {
            foreach (
                LorryReceipt::query()
                    ->whereIn('company_id', $companyIds)
                    ->where('status', '!=', LrStatus::Cancelled->value)
                    ->whereNull('deleted_at')
                    ->whereDate('lr_date', '>=', $monthStart)
                    ->whereDate('lr_date', '<=', $today)
                    ->selectRaw('company_id, branch_id, COUNT(*) as cnt')
                    ->groupBy('company_id', 'branch_id')
                    ->get() as $row
            ) {
                $cid = (string) $row->getAttribute('company_id');
                $bid = (string) $row->getAttribute('branch_id');
                $cnt = (int) $row->getAttribute('cnt');
                $lrByCompany[$cid] = ($lrByCompany[$cid] ?? 0) + $cnt;
                $lrByBranch[$bid] = ($lrByBranch[$bid] ?? 0) + $cnt;
            }

            foreach (
                Trip::query()
                    ->whereIn('company_id', $companyIds)
                    ->where('status', '!=', TripStatus::Cancelled->value)
                    ->whereNull('deleted_at')
                    ->whereDate('start_at', '>=', $monthStart)
                    ->whereDate('start_at', '<=', $today)
                    ->selectRaw('company_id, COUNT(*) as cnt')
                    ->groupBy('company_id')
                    ->get() as $row
            ) {
                $tripsByCompany[(string) $row->getAttribute('company_id')] = (int) $row->getAttribute('cnt');
            }

            foreach (
                LorryHire::query()
                    ->whereIn('company_id', $companyIds)
                    ->where('status', '!=', LorryHireStatus::Cancelled->value)
                    ->whereNull('deleted_at')
                    ->whereDate('created_at', '>=', $monthStart)
                    ->whereDate('created_at', '<=', $today)
                    ->selectRaw('company_id, COUNT(*) as cnt')
                    ->groupBy('company_id')
                    ->get() as $row
            ) {
                $hiresByCompany[(string) $row->getAttribute('company_id')] = (int) $row->getAttribute('cnt');
            }

            foreach (
                PartloadChallan::query()
                    ->whereIn('company_id', $companyIds)
                    ->where('status', '!=', PartloadChallanStatus::Cancelled->value)
                    ->whereNull('deleted_at')
                    ->whereDate('challan_date', '>=', $monthStart)
                    ->whereDate('challan_date', '<=', $today)
                    ->selectRaw('company_id, COUNT(*) as cnt')
                    ->groupBy('company_id')
                    ->get() as $row
            ) {
                $challansByCompany[(string) $row->getAttribute('company_id')] = (int) $row->getAttribute('cnt');
            }

            foreach (
                BrokerInvoice::query()
                    ->whereIn('company_id', $companyIds)
                    ->whereNull('deleted_at')
                    ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value)
                    ->where('payment_status', '!=', BrokerInvoicePaymentStatus::Paid->value)
                    ->where('balance_due', '>', 0)
                    ->selectRaw(
                        'company_id, branch_id, COALESCE(SUM(balance_due), 0) as total_due, '
                        .'COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND due_date < ? THEN 1 ELSE 0 END), 0) as overdue_cnt',
                        [$today],
                    )
                    ->groupBy('company_id', 'branch_id')
                    ->get() as $row
            ) {
                $cid = (string) $row->getAttribute('company_id');
                $bid = (string) $row->getAttribute('branch_id');
                $due = (float) $row->getAttribute('total_due');
                $outstandingByCompany[$cid] = ($outstandingByCompany[$cid] ?? 0.0) + $due;
                $overdueByCompany[$cid] = ($overdueByCompany[$cid] ?? 0) + (int) $row->getAttribute('overdue_cnt');
                $outstandingByBranch[$bid] = ($outstandingByBranch[$bid] ?? 0.0) + $due;
            }

            foreach (
                Branch::query()
                    ->whereIn('company_id', $companyIds)
                    ->whereNull('deleted_at')
                    ->orderBy('name')
                    ->get(['id', 'company_id', 'name', 'deactivated_at']) as $br
            ) {
                $cid = (string) $br->company_id;
                $bid = (string) $br->id;
                $branchesByCompany[$cid][] = [
                    'id' => $bid,
                    'name' => $br->name,
                    'is_active' => $br->deactivated_at === null,
                    'lrs_in_period' => $lrByBranch[$bid] ?? 0,
                    'customer_outstanding' => number_format($outstandingByBranch[$bid] ?? 0.0, 2, '.', ''),
                    'enter_url' => $br->deactivated_at === null
                        ? route('workspace.context.branch', ['company' => $cid, 'branch' => $bid], absolute: false)
                        : null,
                ];
            }
        }

        $portfolio = [];
        foreach ($companyRows as $row) {
            $company = $companiesById->get((string) $row['id']);
            if ($company === null) {
                continue;
            }
            $cid = (string) $company->id;
            $status = $row['subscription_status'];
            if (in_array($status, ['active', 'trial'], true)) {
                $activeSubscriptions++;
            }
            if (in_array($status, ['trial', 'paid_grace', 'restricted', 'none'], true) || ! $company->isActive()) {
                $trialOrAttention++;
                $attention[] = [
                    'tone' => $company->isActive() ? 'warning' : 'info',
                    'title' => $company->name,
                    'detail' => $company->isActive()
                        ? 'Subscription status: '.str_replace('_', ' ', $status)
                        : 'Company is deactivated — Owner admin/billing access only.',
                    'href' => $row['urls']['subscription'],
                ];
            }

            $overdueCnt = $overdueByCompany[$cid] ?? 0;
            if ($overdueCnt > 0) {
                $attention[] = [
                    'tone' => 'warning',
                    'title' => $company->name,
                    'detail' => "{$overdueCnt} overdue customer invoice(s).",
                    'href' => $row['urls']['branches'],
                ];
            }

            $modules = array_map(
                static fn (SubscriptionModule $m): string => $m->value,
                $this->entitlements()->historicalModules($company),
            );
            $cap = $capacityBatch[$cid] ?? null;
            $portfolio[] = [
                'id' => $cid,
                'name' => $company->name,
                'status' => $row['status'],
                'subscription_status' => $status,
                'modules' => $modules,
                'capacity' => $cap !== null ? [
                    'branches_used' => (int) $cap['used_branches'],
                    'branches_limit' => $cap['branches_unlimited'] ? null : $cap['branch_limit'],
                    'seats_used' => (int) $cap['used_billable_seats'],
                    'seats_limit' => $cap['seats_unlimited'] ? null : $cap['seat_limit'],
                ] : null,
                'metrics' => [
                    'lrs_in_period' => $lrByCompany[$cid] ?? 0,
                    'ownfleet_trips' => in_array('ownfleet', $modules, true) ? ($tripsByCompany[$cid] ?? 0) : null,
                    'broker_hires' => in_array('broker', $modules, true) ? ($hiresByCompany[$cid] ?? 0) : null,
                    'partload_challans' => in_array('partload', $modules, true) ? ($challansByCompany[$cid] ?? 0) : null,
                    'customer_outstanding' => number_format($outstandingByCompany[$cid] ?? 0.0, 2, '.', ''),
                ],
                'branches' => $branchesByCompany[$cid] ?? [],
            ];
        }

        return [
            'owner_name' => $user->name,
            'period_label' => 'This Month',
            'totals' => [
                'companies' => $companies->count(),
                'active_companies' => $activeCompanies,
                'branches' => $branchTotal,
                'active_subscriptions' => $activeSubscriptions,
                'trial_or_attention' => $trialOrAttention,
            ],
            'companies' => $companyRows,
            'portfolio' => $portfolio,
            'attention' => array_slice($attention, 0, 8),
        ];
    }

    /**
     * @return LengthAwarePaginator<int, CompanyMembership>
     */
    public function paginateOwnedMemberships(
        User $user,
        ?string $companyId = null,
        string $search = '',
        string $status = 'active',
        int $perPage = 20,
    ): LengthAwarePaginator {
        $this->assertOwnsAtLeastOneCompany($user);

        $ownedCompanyIds = Company::query()
            ->where('owner_user_id', $user->id)
            ->whereNull('deleted_at')
            ->pluck('id');

        $query = CompanyMembership::query()
            ->with([
                'user:id,name,email',
                'company:id,name,owner_user_id,deactivated_at',
                'branchAssignments' => fn ($builder) => $builder
                    ->whereNull('deactivated_at')
                    ->with('branch:id,name'),
                'roleAssignments' => fn ($builder) => $builder
                    ->whereNull('deactivated_at')
                    ->with('role:id,name'),
            ])
            ->whereIn('company_id', $ownedCompanyIds);

        if ($companyId !== null && $companyId !== '') {
            if (! $ownedCompanyIds->contains($companyId)) {
                abort(403, 'Company filter is outside Owner designation.');
            }
            $query->where('company_id', $companyId);
        }

        if ($status === 'active') {
            $query->whereNull('deactivated_at')->whereNull('deleted_at');
        } elseif ($status === 'inactive') {
            $query->where(function (Builder $builder): void {
                $builder->whereNotNull('deactivated_at')->orWhereNotNull('deleted_at');
            });
        }

        if ($search !== '') {
            $query->whereHas('user', function (Builder $builder) use ($search): void {
                CaseInsensitiveLike::whereAnyContains($builder, ['name', 'email'], $search);
            });
        }

        return $query->orderByDesc('created_at')->paginate($perPage)->withQueryString();
    }

    /**
     * @return array<string, mixed>
     */
    public function presentMembershipRow(CompanyMembership $membership): array
    {
        $company = $membership->company;
        $branchNames = $membership->branchAssignments
            ->map(fn (BranchAssignment $assignment): ?string => $assignment->branch?->name)
            ->filter()
            ->values()
            ->all();

        $roleAssignments = $membership->relationLoaded('roleAssignments')
            ? $membership->roleAssignments
            : BranchRoleAssignment::query()
                ->where('company_membership_id', $membership->id)
                ->whereNull('deactivated_at')
                ->with('role:id,name')
                ->get();

        $roleNames = $roleAssignments
            ->map(fn (BranchRoleAssignment $assignment): ?string => $assignment->role?->name)
            ->filter()
            ->unique()
            ->values()
            ->all();

        return [
            'id' => $membership->id,
            'status' => $membership->isActive() ? 'Active' : 'Inactive',
            'is_owner' => $company !== null && (int) $membership->user_id === (int) $company->owner_user_id,
            'user' => [
                'id' => $membership->user?->id,
                'name' => $membership->user?->name,
                'email' => $membership->user?->email,
            ],
            'company' => [
                'id' => $company?->id,
                'name' => $company?->name,
            ],
            'branches' => $branchNames,
            'roles' => $roleNames,
            'urls' => [
                'manage' => $membership->user === null
                    ? null
                    : route('owner.users.manage', ['user' => $membership->user]),
                'show' => $company === null
                    ? null
                    : SafeInternalRedirect::route('owner.companies.users.show', [
                        'company' => $company,
                        'membership' => $membership,
                    ]),
            ],
        ];
    }

    /**
     * @return LengthAwarePaginator<int, AuditEntry>
     */
    public function paginateOwnedAuditEntries(
        User $user,
        ?string $companyId = null,
        int $perPage = 25,
        string $search = '',
        string $lrNumber = '',
        ?AuditQueryFilters $filters = null,
    ): LengthAwarePaginator {
        $this->assertOwnsAtLeastOneCompany($user);

        $resolved = $filters ?? AuditQueryFilters::fromRequestArray([
            'company' => $companyId,
            'q' => $search,
            'lr_number' => $lrNumber,
        ]);

        return app(AuditQueryService::class)
            ->paginateForOwner($user, $resolved, $perPage);
    }

    /**
     * @param  Collection<int, Company>  $companies
     * @return array<string, string>
     */
    public function companyNameMap(Collection $companies): array
    {
        return $companies->mapWithKeys(
            fn (Company $company): array => [$company->id => $company->name],
        )->all();
    }

    /**
     * @return LengthAwarePaginator<int, Branch>
     */
    public function paginateOwnedBranches(
        User $user,
        ?string $companyId = null,
        string $search = '',
        string $status = 'active',
        string $sort = 'name',
        string $direction = 'asc',
        int $perPage = 20,
    ): LengthAwarePaginator {
        $this->assertOwnsAtLeastOneCompany($user);

        $ownedCompanyIds = Company::query()
            ->where('owner_user_id', $user->id)
            ->whereNull('deleted_at')
            ->pluck('id');

        $query = Branch::query()
            ->with(['company:id,name,owner_user_id,deactivated_at'])
            ->whereIn('company_id', $ownedCompanyIds)
            ->withCount([
                'assignments as assigned_users_count' => fn (Builder $builder) => $builder
                    ->whereNull('deactivated_at'),
            ]);

        if ($companyId !== null && $companyId !== '') {
            if (! $ownedCompanyIds->contains($companyId)) {
                abort(403, 'Company filter is outside Owner designation.');
            }
            $query->where('company_id', $companyId);
        }

        if ($status === 'active') {
            $query->whereNull('deactivated_at')->whereNull('deleted_at');
        } elseif ($status === 'inactive') {
            $query->withTrashed()->where(function (Builder $builder): void {
                $builder->whereNotNull('deactivated_at')->orWhereNotNull('deleted_at');
            });
        } elseif ($status === 'all') {
            $query->withTrashed();
        } else {
            $query->whereNull('deactivated_at')->whereNull('deleted_at');
        }

        if ($search !== '') {
            CaseInsensitiveLike::whereContains($query, 'name', $search);
        }

        $direction = strtolower($direction) === 'desc' ? 'desc' : 'asc';
        $sortColumn = match ($sort) {
            'created_at' => 'created_at',
            'company' => 'company_id',
            default => 'name',
        };
        $query->orderBy($sortColumn, $direction)->orderBy('name');

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * @return array<string, mixed>
     */
    public function presentBranchRow(Branch $branch, User $user): array
    {
        $company = $branch->company;
        $companyActive = $company !== null && $company->isActive();

        return [
            'id' => $branch->id,
            'name' => $branch->name,
            'contact_number' => $branch->contact_number,
            'is_head_office' => (bool) $branch->is_head_office,
            'city' => $branch->city,
            'state' => $branch->state,
            'address' => $branch->address,
            'gst_mode' => $branch->gst_mode->value,
            'gstin' => $branch->gst_mode->value === 'independent'
                ? $branch->gstin
                : $company?->gstin,
            'status' => $branch->isActive() ? 'Active' : 'Deactivated',
            'assigned_users_count' => (int) ($branch->assigned_users_count ?? 0),
            'created_at' => $branch->created_at?->toIso8601String(),
            'company' => [
                'id' => $company?->id,
                'name' => $company?->name,
                'status' => $companyActive ? 'Active' : 'Deactivated',
            ],
            'urls' => [
                'show' => $company === null
                    ? null
                    : SafeInternalRedirect::route('owner.companies.branches.show', [
                        'company' => $company,
                        'branch' => $branch,
                    ]),
                'company_context' => $company === null
                    ? null
                    : route('workspace.context.company', ['company' => $company]),
                'enter_branch_context' => ($company !== null && $companyActive && $branch->isActive())
                    ? route('workspace.context.branch', ['company' => $company, 'branch' => $branch])
                    : null,
                'enter_branch' => ($company !== null && $companyActive && $branch->isActive())
                    ? SafeInternalRedirect::route('branch.dashboard')
                    : null,
                'create_for_company' => ($company !== null && $companyActive)
                    ? SafeInternalRedirect::route('owner.companies.branches.create', ['company' => $company])
                    : null,
            ],
        ];
    }

    /**
     * @return LengthAwarePaginator<int, Company>
     */
    public function paginateOwnedSubscriptions(
        User $user,
        string $search = '',
        string $status = 'all',
        int $perPage = 20,
        ?string $companyId = null,
    ): LengthAwarePaginator {
        return $this->paginateOwnedCompanies($user, $search, $status, 'name', 'asc', $perPage, $companyId);
    }

    /**
     * @param  Collection<int, Company>  $companies
     * @return list<array<string, mixed>>
     */
    public function presentSubscriptionRows(Collection $companies): array
    {
        if ($companies->isEmpty()) {
            return [];
        }

        $batch = $this->subscriptions->evaluateBatch($companies);

        return array_values($companies->map(function (Company $company) use ($batch): array {
            $entry = $batch[$company->id] ?? null;

            return $this->formatSubscriptionRow(
                $company,
                $entry['lifecycle'] ?? $this->subscriptions->evaluate($company),
                $entry !== null ? $entry['active_subscription'] : $this->latestActiveSubscription($company),
            );
        })->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function presentSubscriptionRow(Company $company): array
    {
        return $this->formatSubscriptionRow(
            $company,
            $this->subscriptions->evaluate($company),
            $this->latestActiveSubscription($company),
        );
    }

    private function latestActiveSubscription(Company $company): ?CompanySubscription
    {
        return CompanySubscription::query()
            ->where('company_id', $company->id)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->with('items')
            ->orderByRaw('CASE WHEN activated_at IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('activated_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @param  array{
     *     status: SubscriptionLifecycleStatus,
     *     trial_ends_at: ?string,
     *     paid_through_date: ?string,
     *     notes: list<string>
     * }  $lifecycle
     * @return array<string, mixed>
     */
    private function formatSubscriptionRow(
        Company $company,
        array $lifecycle,
        ?CompanySubscription $activeSubscription,
    ): array {
        $activeModules = $activeSubscription === null
            ? []
            : $activeSubscription->items
                ->pluck('module')
                ->filter(fn (mixed $module): bool => is_string($module) && $module !== '')
                ->unique()
                ->values()
                ->all();

        return [
            'id' => $company->id,
            'name' => $company->name,
            'status' => $company->isActive() ? 'Active' : 'Deactivated',
            'subscription_status' => $lifecycle['status']->value,
            'active_modules' => array_values($activeModules),
            'trial_ends_at' => $lifecycle['trial_ends_at'],
            'paid_through_date' => $lifecycle['paid_through_date'],
            'common_renewal_date' => $activeSubscription?->common_renewal_date?->toDateString(),
            'notes' => $lifecycle['notes'],
            'urls' => [
                'context' => route('workspace.context.company', ['company' => $company]),
                'subscription' => SafeInternalRedirect::route('owner.companies.subscription', ['company' => $company]),
                'purchase' => route('owner.companies.subscription.purchase', ['company' => $company]),
                'company_settings' => SafeInternalRedirect::route('owner.companies.settings', ['company' => $company]),
            ],
        ];
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    public function ownedCompanyFilterOptions(User $user): array
    {
        $options = Company::query()
            ->where('owner_user_id', $user->id)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Company $company): array => [
                'id' => $company->id,
                'name' => $company->name,
            ])
            ->values()
            ->all();

        return array_values($options);
    }

    /**
     * Factual compatibility snapshot for Party/Vehicle/Bank scope vs company visibility.
     *
     * @return array{
     *     companies_checked: int,
     *     shared_companies_with_branch_scoped_masters: int,
     *     restricted_companies_with_shared_masters: int,
     *     samples: list<array{company_id: string, company_name: string, issue: string}>
     * }
     */
    public function masterVisibilityCompatibilityReport(): array
    {
        $samples = [];
        $sharedWithBranch = 0;
        $restrictedWithShared = 0;

        $companies = Company::query()->whereNull('deleted_at')->get(['id', 'name', 'data_visibility']);
        $companyIds = $companies->pluck('id')->all();

        $scopeFlags = function (string $modelClass) use ($companyIds): array {
            if ($companyIds === []) {
                return [];
            }

            /** @var Collection<int, object{company_id: string, branch_cnt: int|string, shared_cnt: int|string}> $rows */
            $rows = $modelClass::query()
                ->whereIn('company_id', $companyIds)
                ->selectRaw('company_id, SUM(CASE WHEN branch_id IS NOT NULL THEN 1 ELSE 0 END) as branch_cnt, SUM(CASE WHEN branch_id IS NULL THEN 1 ELSE 0 END) as shared_cnt')
                ->groupBy('company_id')
                ->get();

            $map = [];
            foreach ($rows as $row) {
                $map[(string) $row->company_id] = [
                    'branch' => ((int) $row->branch_cnt) > 0,
                    'shared' => ((int) $row->shared_cnt) > 0,
                ];
            }

            return $map;
        };

        $partyFlags = $scopeFlags(Party::class);
        $vehicleFlags = $scopeFlags(Vehicle::class);
        $bankFlags = $scopeFlags(BankCashAccount::class);

        foreach ($companies as $company) {
            $visibility = $company->data_visibility ?? DataVisibility::SharedData;
            $cid = (string) $company->id;
            $branchScoped = ($partyFlags[$cid]['branch'] ?? false)
                || ($vehicleFlags[$cid]['branch'] ?? false)
                || ($bankFlags[$cid]['branch'] ?? false);
            $sharedScoped = ($partyFlags[$cid]['shared'] ?? false)
                || ($vehicleFlags[$cid]['shared'] ?? false)
                || ($bankFlags[$cid]['shared'] ?? false);

            if ($visibility === DataVisibility::SharedData && $branchScoped) {
                $sharedWithBranch++;
                if (count($samples) < 20) {
                    $samples[] = [
                        'company_id' => $company->id,
                        'company_name' => $company->name,
                        'issue' => 'Shared Data company has branch-scoped master records (preserved; new creates are company-wide).',
                    ];
                }
            }

            if ($visibility === DataVisibility::BranchWiseRestricted && $sharedScoped) {
                $restrictedWithShared++;
                if (count($samples) < 20) {
                    $samples[] = [
                        'company_id' => $company->id,
                        'company_name' => $company->name,
                        'issue' => 'Branch-wise Restricted company has shared (branch_id null) master records (preserved; new creates are branch-scoped).',
                    ];
                }
            }
        }

        return [
            'companies_checked' => $companies->count(),
            'shared_companies_with_branch_scoped_masters' => $sharedWithBranch,
            'restricted_companies_with_shared_masters' => $restrictedWithShared,
            'samples' => $samples,
        ];
    }
}
