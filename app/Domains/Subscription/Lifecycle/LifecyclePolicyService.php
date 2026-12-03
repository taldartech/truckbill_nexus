<?php

namespace App\Domains\Subscription\Lifecycle;

use App\Models\SubscriptionLifecyclePolicy;

/**
 * Resolves Admin-configurable subscription lifecycle & operational thresholds
 * with clean fallback to config/subscription.php defaults.
 */
final class LifecyclePolicyService
{
    public function current(): SubscriptionLifecyclePolicy
    {
        return SubscriptionLifecyclePolicy::current() ?? new SubscriptionLifecyclePolicy([
            'code' => 'default',
            'trial_days' => (int) config('subscription.trial.days', 15),
            'trial_enabled' => true,
            'trial_include_accounting' => (bool) config('subscription.trial.include_accounting', false),
            'paid_grace_days' => (int) config('subscription.paid_grace.days', 10),
            'owner_is_billable_seat' => (bool) config('subscription.capacity.owner_is_billable_seat', false),
            'storage_alert_percent' => (int) config('subscription.storage.alert_percent', 80),
            'storage_block_percent' => (int) config('subscription.storage.block_percent', 100),
            'quota_alert_percent' => (int) config('subscription.quota.alert_percent', 80),
            'quota_block_percent' => (int) config('subscription.quota.block_percent', 100),
            'display_list_divisor' => '0.75',
        ]);
    }

    public function trialDays(): int
    {
        return max(0, (int) $this->current()->trial_days);
    }

    public function trialEnabled(): bool
    {
        return (bool) $this->current()->trial_enabled;
    }

    public function trialIncludeAccounting(): bool
    {
        return (bool) $this->current()->trial_include_accounting;
    }

    public function paidGraceDays(): int
    {
        return max(0, (int) $this->current()->paid_grace_days);
    }

    public function ownerIsBillableSeat(): bool
    {
        return (bool) $this->current()->owner_is_billable_seat;
    }
}
