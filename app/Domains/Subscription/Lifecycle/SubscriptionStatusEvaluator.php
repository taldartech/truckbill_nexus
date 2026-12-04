<?php

namespace App\Domains\Subscription\Lifecycle;

use App\Domains\Subscription\Enums\SubscriptionLifecycleStatus;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionTrial;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Derives effective subscription lifecycle status from persisted facts.
 * Does not enforce route/action permissions (AUD-CON-006 Pending).
 */
final class SubscriptionStatusEvaluator
{
    private readonly SubscriptionClock $clock;

    public function __construct(
        ?SubscriptionClock $clock = null,
    ) {
        $this->clock = $clock ?? app(SubscriptionClock::class);
    }

    /**
     * @return array{
     *     status: SubscriptionLifecycleStatus,
     *     company_admin_active: bool,
     *     trial_ends_at: ?string,
     *     paid_through_date: ?string,
     *     grace_ends_on: ?string,
     *     cancellation_effective_on: ?string,
     *     notes: list<string>
     * }
     */
    public function evaluate(Company $company): array
    {
        $now = $this->clock->now();
        $trial = CompanySubscriptionTrial::query()->where('company_id', $company->id)->first();

        // Active paid contracts take precedence so stale/abandoned draft or pending_payment
        // rows never mask an active or paid-grace subscription.
        $activeSubscription = CompanySubscription::query()
            ->where('company_id', $company->id)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->orderByRaw('CASE WHEN activated_at IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('activated_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if ($activeSubscription !== null) {
            $activeDecision = $this->evaluateActiveSubscription(
                $activeSubscription,
                $now,
                $company->isActive(),
                $trial,
                $company->isActive() ? [] : ['Company administrative status is deactivated; subscription term is not paused.'],
            );
            if (in_array($activeDecision['status'], [
                SubscriptionLifecycleStatus::Active,
                SubscriptionLifecycleStatus::PaidGrace,
            ], true)) {
                return $activeDecision;
            }

            $newerNonActive = CompanySubscription::query()
                ->where('company_id', $company->id)
                ->whereIn('status', ['draft', 'pending_payment', 'cancelled'])
                ->whereNull('deleted_at')
                ->where('created_at', '>', $activeSubscription->created_at)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();
            $nonActiveList = $newerNonActive !== null ? collect([$newerNonActive]) : collect();
        } else {
            $latestNonActive = CompanySubscription::query()
                ->where('company_id', $company->id)
                ->whereIn('status', ['draft', 'pending_payment', 'cancelled'])
                ->whereNull('deleted_at')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();
            $nonActiveList = $latestNonActive !== null ? collect([$latestNonActive]) : collect();
        }

        return $this->evaluateFromPreloaded(
            $company,
            $trial,
            $activeSubscription,
            $nonActiveList,
            $now,
        );
    }

    /**
     * Batch-evaluate lifecycle status and latest active subscription (with items) for N companies.
     *
     * @param  Collection<int, Company>  $companies
     * @return array<string, array{
     *     lifecycle: array{
     *         status: SubscriptionLifecycleStatus,
     *         company_admin_active: bool,
     *         trial_ends_at: ?string,
     *         paid_through_date: ?string,
     *         grace_ends_on: ?string,
     *         cancellation_effective_on: ?string,
     *         notes: list<string>
     *     },
     *     active_subscription: ?CompanySubscription
     * }>
     */
    public function evaluateBatch(Collection $companies): array
    {
        if ($companies->isEmpty()) {
            return [];
        }

        $now = $this->clock->now();
        $companyIds = $companies->pluck('id')->all();

        $trials = CompanySubscriptionTrial::query()
            ->whereIn('company_id', $companyIds)
            ->get()
            ->keyBy('company_id');

        $activeByCompany = CompanySubscription::query()
            ->whereIn('company_id', $companyIds)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->with('items')
            ->orderByRaw('CASE WHEN activated_at IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('activated_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy('company_id')
            ->map(fn (Collection $group): ?CompanySubscription => $group->first());

        $nonActivesByCompany = CompanySubscription::query()
            ->whereIn('company_id', $companyIds)
            ->whereIn('status', ['draft', 'pending_payment', 'cancelled'])
            ->whereNull('deleted_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy('company_id');

        $results = [];
        foreach ($companies as $company) {
            /** @var CompanySubscriptionTrial|null $trial */
            $trial = $trials->get($company->id);
            /** @var CompanySubscription|null $active */
            $active = $activeByCompany->get($company->id);
            /** @var Collection<int, CompanySubscription> $nonActives */
            $nonActives = $nonActivesByCompany->get($company->id, collect());

            $results[$company->id] = [
                'lifecycle' => $this->evaluateFromPreloaded(
                    $company,
                    $trial,
                    $active,
                    $nonActives,
                    $now,
                ),
                'active_subscription' => $active,
            ];
        }

        return $results;
    }

    /**
     * @param  Collection<int, CompanySubscription>  $nonActiveSubscriptions
     * @return array{
     *     status: SubscriptionLifecycleStatus,
     *     company_admin_active: bool,
     *     trial_ends_at: ?string,
     *     paid_through_date: ?string,
     *     grace_ends_on: ?string,
     *     cancellation_effective_on: ?string,
     *     notes: list<string>
     * }
     */
    private function evaluateFromPreloaded(
        Company $company,
        ?CompanySubscriptionTrial $trial,
        ?CompanySubscription $activeSubscription,
        Collection $nonActiveSubscriptions,
        CarbonImmutable $now,
    ): array {
        $notes = [];
        $adminActive = $company->isActive();

        if (! $adminActive) {
            $notes[] = 'Company administrative status is deactivated; subscription term is not paused.';
        }

        if ($activeSubscription !== null) {
            $activeDecision = $this->evaluateActiveSubscription($activeSubscription, $now, $adminActive, $trial, $notes);
            if (in_array($activeDecision['status'], [
                SubscriptionLifecycleStatus::Active,
                SubscriptionLifecycleStatus::PaidGrace,
            ], true)) {
                return $activeDecision;
            }

            $newerNonActive = $nonActiveSubscriptions->first(
                fn (CompanySubscription $sub): bool => $sub->created_at !== null
                    && $activeSubscription->created_at !== null
                    && $sub->created_at->gt($activeSubscription->created_at),
            );

            if ($newerNonActive === null) {
                return $activeDecision;
            }

            $subscription = $newerNonActive;
        } else {
            $subscription = $nonActiveSubscriptions->first();
        }

        if ($subscription !== null && $subscription->status === 'cancelled') {
            return $this->payload(SubscriptionLifecycleStatus::Cancelled, $adminActive, $trial, $subscription, $notes);
        }

        if ($subscription !== null && $subscription->status === 'draft') {
            return $this->payload(SubscriptionLifecycleStatus::Draft, $adminActive, $trial, $subscription, $notes);
        }

        if ($subscription !== null && $subscription->status === 'pending_payment') {
            return $this->payload(SubscriptionLifecycleStatus::PendingPayment, $adminActive, $trial, $subscription, $notes);
        }

        if ($trial !== null) {
            $ends = CarbonImmutable::parse($trial->ends_at)->timezone(config('subscription.timezone', 'UTC'));
            if ($now->lessThanOrEqualTo($ends)) {
                return $this->payload(SubscriptionLifecycleStatus::Trial, $adminActive, $trial, $subscription, $notes);
            }

            $notes[] = 'Trial expired with no grace. Action restrictions Pending (AUD-CON-006).';

            return $this->payload(SubscriptionLifecycleStatus::Restricted, $adminActive, $trial, $subscription, $notes);
        }

        return $this->payload(SubscriptionLifecycleStatus::None, $adminActive, null, $subscription, $notes);
    }

    /**
     * @param  list<string>  $notes
     * @return array{
     *     status: SubscriptionLifecycleStatus,
     *     company_admin_active: bool,
     *     trial_ends_at: ?string,
     *     paid_through_date: ?string,
     *     grace_ends_on: ?string,
     *     cancellation_effective_on: ?string,
     *     notes: list<string>
     * }
     */
    private function evaluateActiveSubscription(
        CompanySubscription $subscription,
        CarbonImmutable $now,
        bool $adminActive,
        ?CompanySubscriptionTrial $trial,
        array $notes,
    ): array {
        if ($subscription->cancellation_effective_on !== null
            && ! $now->startOfDay()->lessThan(CarbonImmutable::parse($subscription->cancellation_effective_on)->startOfDay())
        ) {
            $notes[] = 'Cancellation effective on common renewal date.';

            return $this->payload(SubscriptionLifecycleStatus::Cancelled, $adminActive, $trial, $subscription, $notes);
        }

        $paidThrough = $subscription->paid_through_date !== null
            ? CarbonImmutable::parse($subscription->paid_through_date)->startOfDay()
            : null;

        if ($paidThrough !== null && $now->startOfDay()->lessThanOrEqualTo($paidThrough)) {
            return $this->payload(SubscriptionLifecycleStatus::Active, $adminActive, $trial, $subscription, $notes);
        }

        $graceEnds = $subscription->grace_ends_on !== null
            ? CarbonImmutable::parse($subscription->grace_ends_on)->startOfDay()
            : null;

        if ($graceEnds !== null && $now->startOfDay()->lessThanOrEqualTo($graceEnds)) {
            $notes[] = 'Paid grace is conceptually view-only; action matrix Pending (AUD-CON-006).';

            return $this->payload(SubscriptionLifecycleStatus::PaidGrace, $adminActive, $trial, $subscription, $notes);
        }

        $notes[] = 'Past paid-through and grace; restricted/expired. Exact Branch action blocks Pending (AUD-CON-006).';

        return $this->payload(SubscriptionLifecycleStatus::Restricted, $adminActive, $trial, $subscription, $notes);
    }

    /**
     * @param  list<string>  $notes
     * @return array{
     *     status: SubscriptionLifecycleStatus,
     *     company_admin_active: bool,
     *     trial_ends_at: ?string,
     *     paid_through_date: ?string,
     *     grace_ends_on: ?string,
     *     cancellation_effective_on: ?string,
     *     notes: list<string>
     * }
     */
    private function payload(
        SubscriptionLifecycleStatus $status,
        bool $adminActive,
        ?CompanySubscriptionTrial $trial,
        ?CompanySubscription $subscription,
        array $notes,
    ): array {
        return [
            'status' => $status,
            'company_admin_active' => $adminActive,
            'trial_ends_at' => $trial?->ends_at?->toIso8601String(),
            'paid_through_date' => $subscription?->paid_through_date?->toDateString(),
            'grace_ends_on' => $subscription?->grace_ends_on?->toDateString(),
            'cancellation_effective_on' => $subscription?->cancellation_effective_on?->toDateString(),
            'notes' => $notes,
        ];
    }
}
