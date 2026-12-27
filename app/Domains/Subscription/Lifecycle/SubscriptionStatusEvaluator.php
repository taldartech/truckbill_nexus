<?php

namespace App\Domains\Subscription\Lifecycle;

use App\Domains\Subscription\Enums\SubscriptionLifecycleStatus;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionTrial;
use Carbon\CarbonImmutable;
use DateTimeInterface;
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
     * A company that has ever activated a paid contract is converted off trial.
     * The historical trial row is retained and must not restore Trial status.
     */
    public function companyHasActivatedPaidContract(Company|string $company): bool
    {
        $companyId = $company instanceof Company ? $company->id : $company;

        return CompanySubscription::query()
            ->where('company_id', $companyId)
            ->whereNotNull('activated_at')
            ->whereNull('deleted_at')
            ->exists();
    }

    /**
     * @return array{
     *     status: SubscriptionLifecycleStatus,
     *     company_admin_active: bool,
     *     trial_ends_at: ?string,
     *     paid_through_date: ?string,
     *     grace_ends_on: ?string,
     *     cancellation_effective_on: ?string,
     *     cancelled_at: ?string,
     *     common_renewal_date: ?string,
     *     has_activated_paid_contract: bool,
     *     display_date_label: ?string,
     *     display_date: ?string,
     *     notes: list<string>
     * }
     */
    public function evaluate(Company $company): array
    {
        $now = $this->clock->now();
        $trial = CompanySubscriptionTrial::query()->where('company_id', $company->id)->first();
        $hasActivatedPaid = $this->companyHasActivatedPaidContract($company);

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
                $company,
                $activeSubscription,
                $now,
                $company->isActive(),
                $trial,
                $company->isActive() ? [] : ['Company administrative status is deactivated; subscription term is not paused.'],
                $hasActivatedPaid,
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
            $hasActivatedPaid,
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
     *         cancelled_at: ?string,
     *         common_renewal_date: ?string,
     *         has_activated_paid_contract: bool,
     *         display_date_label: ?string,
     *         display_date: ?string,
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

        // Status values are draft|pending_payment|active|cancelled, so paid-activation
        // can be derived from the rows already loaded for lifecycle evaluation.
        $paidActivatedIds = $activeByCompany
            ->filter(fn (?CompanySubscription $subscription): bool => $subscription?->activated_at !== null)
            ->keys()
            ->merge(
                $nonActivesByCompany
                    ->filter(fn (Collection $group): bool => $group->contains(
                        fn (CompanySubscription $subscription): bool => $subscription->activated_at !== null,
                    ))
                    ->keys(),
            )
            ->unique()
            ->flip();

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
                    $paidActivatedIds->has($company->id),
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
     *     cancelled_at: ?string,
     *     common_renewal_date: ?string,
     *     has_activated_paid_contract: bool,
     *     display_date_label: ?string,
     *     display_date: ?string,
     *     notes: list<string>
     * }
     */
    private function evaluateFromPreloaded(
        Company $company,
        ?CompanySubscriptionTrial $trial,
        ?CompanySubscription $activeSubscription,
        Collection $nonActiveSubscriptions,
        CarbonImmutable $now,
        bool $hasActivatedPaid,
    ): array {
        $notes = [];
        $adminActive = $company->isActive();

        if (! $adminActive) {
            $notes[] = 'Company administrative status is deactivated; subscription term is not paused.';
        }

        if ($activeSubscription !== null) {
            $activeDecision = $this->evaluateActiveSubscription(
                $company,
                $activeSubscription,
                $now,
                $adminActive,
                $trial,
                $notes,
                $hasActivatedPaid,
            );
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
            return $this->payload(SubscriptionLifecycleStatus::Cancelled, $adminActive, $trial, $subscription, $notes, $hasActivatedPaid);
        }

        if ($subscription !== null && $subscription->status === 'draft') {
            return $this->payload(SubscriptionLifecycleStatus::Draft, $adminActive, $trial, $subscription, $notes, $hasActivatedPaid);
        }

        if ($subscription !== null && $subscription->status === 'pending_payment') {
            return $this->payload(SubscriptionLifecycleStatus::PendingPayment, $adminActive, $trial, $subscription, $notes, $hasActivatedPaid);
        }

        if ($trial !== null) {
            if ($hasActivatedPaid) {
                $notes[] = 'A paid subscription was activated; trial coverage is historical only.';

                return $this->payload(SubscriptionLifecycleStatus::Restricted, $adminActive, $trial, $subscription, $notes, $hasActivatedPaid);
            }

            $ends = CarbonImmutable::parse($trial->ends_at)->timezone(config('subscription.timezone', 'Asia/Kolkata'));
            if ($now->lessThanOrEqualTo($ends)) {
                return $this->payload(SubscriptionLifecycleStatus::Trial, $adminActive, $trial, $subscription, $notes, $hasActivatedPaid);
            }

            $notes[] = 'Trial expired with no grace. Action restrictions Pending (AUD-CON-006).';

            return $this->payload(SubscriptionLifecycleStatus::Restricted, $adminActive, $trial, $subscription, $notes, $hasActivatedPaid);
        }

        return $this->payload(SubscriptionLifecycleStatus::None, $adminActive, null, $subscription, $notes, $hasActivatedPaid);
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
     *     cancelled_at: ?string,
     *     common_renewal_date: ?string,
     *     has_activated_paid_contract: bool,
     *     display_date_label: ?string,
     *     display_date: ?string,
     *     notes: list<string>
     * }
     */
    private function evaluateActiveSubscription(
        Company $company,
        CompanySubscription $subscription,
        CarbonImmutable $now,
        bool $adminActive,
        ?CompanySubscriptionTrial $trial,
        array $notes,
        bool $hasActivatedPaid,
    ): array {
        $today = $this->businessDay($now, $company);

        if ($subscription->cancellation_effective_on !== null
            && ! $today->lessThan($this->calendarDay($subscription->cancellation_effective_on, $company))
        ) {
            $notes[] = 'Cancellation effective on common renewal date.';

            return $this->payload(SubscriptionLifecycleStatus::Cancelled, $adminActive, $trial, $subscription, $notes, $hasActivatedPaid);
        }

        $paidThrough = $subscription->paid_through_date !== null
            ? $this->calendarDay($subscription->paid_through_date, $company)
            : null;

        if ($paidThrough !== null && $today->lessThanOrEqualTo($paidThrough)) {
            return $this->payload(SubscriptionLifecycleStatus::Active, $adminActive, $trial, $subscription, $notes, $hasActivatedPaid);
        }

        $graceEnds = $subscription->grace_ends_on !== null
            ? $this->calendarDay($subscription->grace_ends_on, $company)
            : null;

        if ($graceEnds !== null && $today->lessThanOrEqualTo($graceEnds)) {
            $notes[] = 'Paid grace is conceptually view-only; action matrix Pending (AUD-CON-006).';

            return $this->payload(SubscriptionLifecycleStatus::PaidGrace, $adminActive, $trial, $subscription, $notes, $hasActivatedPaid);
        }

        $notes[] = 'Past paid-through and grace; restricted/expired. Exact Branch action blocks Pending (AUD-CON-006).';

        return $this->payload(SubscriptionLifecycleStatus::Restricted, $adminActive, $trial, $subscription, $notes, $hasActivatedPaid);
    }

    private function businessTimezone(Company $company): string
    {
        return filled($company->timezone) ? (string) $company->timezone : 'Asia/Kolkata';
    }

    private function businessDay(CarbonImmutable $instant, Company $company): CarbonImmutable
    {
        return $instant->timezone($this->businessTimezone($company))->startOfDay();
    }

    private function calendarDay(mixed $date, Company $company): CarbonImmutable
    {
        $raw = $date instanceof DateTimeInterface ? $date->format('Y-m-d') : (string) $date;

        return CarbonImmutable::parse($raw, $this->businessTimezone($company))->startOfDay();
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
     *     cancelled_at: ?string,
     *     common_renewal_date: ?string,
     *     has_activated_paid_contract: bool,
     *     display_date_label: ?string,
     *     display_date: ?string,
     *     notes: list<string>
     * }
     */
    private function payload(
        SubscriptionLifecycleStatus $status,
        bool $adminActive,
        ?CompanySubscriptionTrial $trial,
        ?CompanySubscription $subscription,
        array $notes,
        bool $hasActivatedPaid,
    ): array {
        $trialEndsAt = $trial?->ends_at?->toIso8601String();
        $paidThroughDate = $subscription?->paid_through_date?->toDateString();
        $graceEndsOn = $subscription?->grace_ends_on?->toDateString();
        $cancellationEffectiveOn = $subscription?->cancellation_effective_on?->toDateString();
        $cancelledAt = $subscription?->cancelled_at?->toDateString();
        $commonRenewalDate = $subscription?->common_renewal_date?->toDateString();
        $display = SubscriptionLifecycleDisplay::resolve(
            $status,
            $trialEndsAt,
            $paidThroughDate,
            $graceEndsOn,
            $cancellationEffectiveOn,
            $cancelledAt,
            $commonRenewalDate,
        );

        return [
            'status' => $status,
            'company_admin_active' => $adminActive,
            'trial_ends_at' => $trialEndsAt,
            'paid_through_date' => $paidThroughDate,
            'grace_ends_on' => $graceEndsOn,
            'cancellation_effective_on' => $cancellationEffectiveOn,
            'cancelled_at' => $cancelledAt,
            'common_renewal_date' => $commonRenewalDate,
            'has_activated_paid_contract' => $hasActivatedPaid,
            'display_date_label' => $display['display_date_label'],
            'display_date' => $display['display_date'],
            'notes' => $notes,
        ];
    }
}
