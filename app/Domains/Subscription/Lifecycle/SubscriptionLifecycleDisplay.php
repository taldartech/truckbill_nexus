<?php

namespace App\Domains\Subscription\Lifecycle;

use App\Domains\Subscription\Enums\SubscriptionLifecycleStatus;

/**
 * Maps effective lifecycle status to the Owner/Admin date label and value.
 */
final class SubscriptionLifecycleDisplay
{
    /**
     * @return array{display_date_label: string|null, display_date: string|null}
     */
    public static function resolve(
        SubscriptionLifecycleStatus $status,
        ?string $trialEndsAt,
        ?string $paidThroughDate,
        ?string $graceEndsOn,
        ?string $cancellationEffectiveOn,
        ?string $cancelledAt,
        ?string $commonRenewalDate,
    ): array {
        $date = match ($status) {
            SubscriptionLifecycleStatus::Trial => $trialEndsAt,
            SubscriptionLifecycleStatus::Active => $commonRenewalDate ?? $paidThroughDate,
            SubscriptionLifecycleStatus::PaidGrace => $graceEndsOn,
            SubscriptionLifecycleStatus::Restricted => $graceEndsOn ?? $paidThroughDate ?? $trialEndsAt,
            SubscriptionLifecycleStatus::Cancelled => $cancelledAt ?? $cancellationEffectiveOn,
            default => null,
        };

        $label = match ($status) {
            SubscriptionLifecycleStatus::Trial => 'Trial Ends On',
            SubscriptionLifecycleStatus::Active => 'Renewal Date',
            SubscriptionLifecycleStatus::PaidGrace => 'Grace Period Ends On',
            SubscriptionLifecycleStatus::Restricted => 'Expired On',
            SubscriptionLifecycleStatus::Cancelled => 'Cancellation Date',
            default => null,
        };

        if ($label === null || $date === null || $date === '') {
            return [
                'display_date_label' => null,
                'display_date' => null,
            ];
        }

        return [
            'display_date_label' => $label,
            'display_date' => $date,
        ];
    }
}
