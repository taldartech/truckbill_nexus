<?php

declare(strict_types=1);

namespace App\Domains\Crm;

use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Enums\LeadStatus;
use App\Models\Crm\Lead;
use App\Models\Crm\LeadActivity;
use App\Models\Crm\LeadFollowUp;
use App\Models\User;
use App\Support\Database\CaseInsensitiveLike;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * CRM lead register filters. Visibility is applied before requested filters.
 */
final class LeadIndexFilter
{
    /**
     * Open pipeline defaults, mapped from the legacy listing:
     * new, contacted, qualified, demo_scheduled, proposal_sent.
     *
     * @var list<string>
     */
    public const DEFAULT_STATUSES = [
        LeadStatus::New->value,
        LeadStatus::Contacted->value,
        LeadStatus::Qualified->value,
        LeadStatus::OnboardingInviteSent->value,
    ];

    /**
     * Nexus active pipeline, including later in-progress statuses.
     *
     * @var list<string>
     */
    public const ACTIVE_STATUSES = [
        LeadStatus::New->value,
        LeadStatus::Contacted->value,
        LeadStatus::Qualified->value,
        LeadStatus::OnboardingInviteSent->value,
        LeadStatus::Onboarded->value,
        LeadStatus::Trial->value,
    ];

    /** @var list<string> */
    private const ALLOWED_SORTS = [
        'name',
        'contact_name',
        'company_name',
        'status',
        'created_at',
        'last_action_at',
        'next_follow_up_at',
    ];

    /** @var list<string> */
    private const FOLLOW_UP_FILTERS = ['overdue', 'due_today', 'upcoming'];

    public function __construct(
        private readonly LeadAccess $leadAccess = new LeadAccess,
        private readonly CrmLeadWorkspacePresenter $workspace = new CrmLeadWorkspacePresenter,
    ) {}

    /**
     * @return array{
     *     q: string,
     *     status: list<string>,
     *     status_scope: string,
     *     product: string,
     *     assigned_to: string,
     *     follow_up: string,
     *     subscription_status: string,
     *     sort: string,
     *     direction: 'asc'|'desc'
     * }
     */
    public function resolve(Request $request, User $actor): array
    {
        $search = trim((string) ($request->query('q') ?? $request->query('search', '')));
        $statuses = $this->resolveStatuses($request);
        $product = $this->resolveProduct($request);
        $assignedTo = $this->leadAccess->canViewAll($actor)
            ? $this->resolveAssignedTo($request)
            : '';
        $followUp = $this->resolveFollowUp($request);
        $subscriptionStatus = trim((string) $request->query('subscription_status', 'all'));
        if ($subscriptionStatus === '') {
            $subscriptionStatus = 'all';
        }

        $requestedSort = trim((string) $request->query('sort', 'created_at'));
        $requestedDirection = strtolower(trim((string) $request->query('direction', 'desc')));

        return [
            'q' => $search,
            'status' => $statuses,
            'status_scope' => $this->statusScope($request, $statuses),
            'product' => $product,
            'assigned_to' => $assignedTo,
            'follow_up' => $followUp,
            'subscription_status' => $subscriptionStatus,
            'sort' => in_array($requestedSort, self::ALLOWED_SORTS, true) ? $requestedSort : 'created_at',
            'direction' => $requestedDirection === 'asc' ? 'asc' : 'desc',
        ];
    }

    /**
     * @param  array{
     *     q: string,
     *     status: list<string>,
     *     status_scope: string,
     *     product: string,
     *     assigned_to: string,
     *     follow_up: string,
     *     subscription_status: string,
     *     sort: string,
     *     direction: 'asc'|'desc'
     * }  $filters
     * @return Builder<Lead>
     */
    public function query(User $actor, array $filters): Builder
    {
        $query = Lead::query()
            ->with([
                'assignee:id,name,email',
                'convertedCompany:id,name,gstin',
            ])
            ->withMax('activities as last_action_at', 'created_at')
            ->withMin(['followUps as next_open_follow_up_at' => fn ($q) => $q->whereNull('completed_at')], 'due_at');

        $this->leadAccess->scopeVisible($query, $actor);
        $this->applySearch($query, $filters['q']);
        $this->applySubscriptionStatus($query, $filters['subscription_status']);
        $this->applyStatuses($query, $filters['status'], $filters['status_scope']);
        $this->applyProduct($query, $filters['product']);
        $this->applyAssignedTo($query, $actor, $filters['assigned_to']);
        $this->applyFollowUp($query, $filters['follow_up']);
        $this->applySort($query, $filters['sort'], $filters['direction']);

        return $query;
    }

    /**
     * @return list<string>
     */
    private function resolveStatuses(Request $request): array
    {
        if (! $this->statusWasSubmitted($request)) {
            return self::DEFAULT_STATUSES;
        }

        $raw = $request->input('status');

        if ($raw === 'all' || $raw === '' || $raw === []) {
            return [];
        }

        if ($raw === 'active') {
            return self::ACTIVE_STATUSES;
        }

        $allowed = array_map(static fn (LeadStatus $status): string => $status->value, LeadStatus::cases());

        return array_values(array_intersect($this->statusValues($raw), $allowed));
    }

    /**
     * @param  list<string>  $statuses
     */
    private function statusScope(Request $request, array $statuses): string
    {
        if (! $this->statusWasSubmitted($request)) {
            return 'default';
        }

        $raw = $request->input('status');
        if ($raw === 'active') {
            return 'active';
        }

        if ($statuses === []) {
            return 'all';
        }

        return 'custom';
    }

    private function statusWasSubmitted(Request $request): bool
    {
        return $request->exists('status');
    }

    /**
     * @return list<string>
     */
    private function statusValues(mixed $raw): array
    {
        if (is_string($raw)) {
            $parts = str_contains($raw, ',') ? explode(',', $raw) : [$raw];

            return array_values(array_filter(
                array_map(static fn (string $item): string => trim($item), $parts),
                static fn (string $item): bool => $item !== '',
            ));
        }

        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $item): string => is_scalar($item) ? trim((string) $item) : '', $raw),
            static fn (string $item): bool => $item !== '',
        ));
    }

    private function resolveProduct(Request $request): string
    {
        $product = trim((string) $request->query('product', ''));
        if ($product === '' || $product === 'all') {
            return '';
        }

        $productEnum = InterestedProduct::tryFrom($product);

        return $productEnum === null ? '' : $productEnum->value;
    }

    private function resolveAssignedTo(Request $request): string
    {
        $assignedTo = trim((string) $request->query('assigned_to', ''));
        if ($assignedTo === '' || $assignedTo === 'all') {
            return '';
        }

        if ($assignedTo === 'unassigned' || ctype_digit($assignedTo)) {
            return $assignedTo;
        }

        return '';
    }

    private function resolveFollowUp(Request $request): string
    {
        $followUp = trim((string) $request->query('follow_up', ''));

        return in_array($followUp, self::FOLLOW_UP_FILTERS, true) ? $followUp : '';
    }

    /**
     * @param  Builder<Lead>  $query
     */
    private function applySearch(Builder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $query->where(function (Builder $builder) use ($search): void {
            CaseInsensitiveLike::whereAnyContains(
                $builder,
                ['contact_name', 'email', 'mobile', 'company_name', 'city', 'state'],
                $search,
            );
            $builder->orWhereHas('convertedCompany', function ($companyQuery) use ($search): void {
                CaseInsensitiveLike::whereAnyContains($companyQuery, ['name', 'gstin'], $search);
            });
        });
    }

    /**
     * @param  Builder<Lead>  $query
     */
    private function applySubscriptionStatus(Builder $query, string $subscriptionStatus): void
    {
        if ($subscriptionStatus === 'none') {
            $query->whereNull('converted_company_id');

            return;
        }

        if ($subscriptionStatus === '' || $subscriptionStatus === 'all') {
            return;
        }

        $matchingCompanyIds = $this->workspace->companyIdsMatchingSubscriptionFilter($subscriptionStatus);
        $query->whereIn('converted_company_id', $matchingCompanyIds);
    }

    /**
     * @param  Builder<Lead>  $query
     * @param  list<string>  $statuses
     */
    private function applyStatuses(Builder $query, array $statuses, string $statusScope): void
    {
        if ($statusScope === 'all' || $statuses === []) {
            return;
        }

        $query->whereIn('status', $statuses);
    }

    /**
     * @param  Builder<Lead>  $query
     */
    private function applyProduct(Builder $query, string $product): void
    {
        if ($product === '') {
            return;
        }

        $productEnum = InterestedProduct::from($product);
        if (in_array($productEnum->value, InterestedProductModules::SELECTABLE, true)) {
            $query->where(function (Builder $builder) use ($productEnum): void {
                $builder->where('interested_product', $productEnum->value)
                    ->orWhereJsonContains('interested_products', $productEnum->value);
            });

            return;
        }

        $query->where('interested_product', $productEnum->value);
    }

    /**
     * @param  Builder<Lead>  $query
     */
    private function applyAssignedTo(Builder $query, User $actor, string $assignedTo): void
    {
        if (! $this->leadAccess->canViewAll($actor) || $assignedTo === '') {
            return;
        }

        if ($assignedTo === 'unassigned') {
            $query->whereNull('assigned_to_user_id');

            return;
        }

        $query->where('assigned_to_user_id', (int) $assignedTo);
    }

    /**
     * @param  Builder<Lead>  $query
     */
    private function applyFollowUp(Builder $query, string $followUp): void
    {
        if ($followUp === '') {
            return;
        }

        $now = Carbon::now();
        $todayStart = $now->copy()->startOfDay();
        $todayEnd = $now->copy()->endOfDay();

        $query->whereHas('followUps', function ($followUpQuery) use ($followUp, $todayStart, $todayEnd): void {
            $followUpQuery->whereNull('completed_at');
            if ($followUp === 'overdue') {
                $followUpQuery->where('due_at', '<', $todayStart);
            } elseif ($followUp === 'due_today') {
                $followUpQuery->whereBetween('due_at', [$todayStart, $todayEnd]);
            } else {
                $followUpQuery->where('due_at', '>', $todayEnd);
            }
        });
    }

    /**
     * @param  Builder<Lead>  $query
     * @param  'asc'|'desc'  $direction
     */
    private function applySort(Builder $query, string $sort, string $direction): void
    {
        match ($sort) {
            'name', 'contact_name' => $query->orderBy('contact_name', $direction),
            'company_name' => $query->orderBy('company_name', $direction),
            'status' => $query->orderBy('status', $direction),
            'last_action_at' => $query->orderBy(
                LeadActivity::query()->selectRaw('max(created_at)')->whereColumn('lead_id', 'crm_leads.id'),
                $direction,
            ),
            'next_follow_up_at' => $query->orderBy(
                LeadFollowUp::query()->selectRaw('min(due_at)')->whereColumn('lead_id', 'crm_leads.id')->whereNull('completed_at'),
                $direction,
            ),
            default => $query->orderBy('created_at', $direction),
        };
    }
}
