<?php

namespace App\Domains\Subscription\Pricing;

use App\Domains\Subscription\Support\DecimalMath;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\SubscriptionBillingPeriod;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionDiscountRule;
use App\Models\SubscriptionPricingPolicy;
use Carbon\CarbonImmutable;

/**
 * Evaluates Admin-configured global pricing toggles, discount rules, stacking policies,
 * monetary caps, and effective date windows. Single source of truth for checkout and simulator.
 */
final class CommercialPricingPolicyService
{
    public function __construct(
        private readonly SubscriptionPricingCalculator $calculator = new SubscriptionPricingCalculator,
    ) {}

    public function currentPolicy(): SubscriptionPricingPolicy
    {
        return SubscriptionPricingPolicy::current() ?? new SubscriptionPricingPolicy([
            'code' => 'default',
            'bundle_discount_enabled' => true,
            'period_discount_enabled' => true,
            'renewal_discount_enabled' => true,
            'mid_term_discount_enabled' => true,
            'promo_codes_enabled' => true,
            'proration_enabled' => true,
            'monetary_cap_enabled' => true,
            'monetary_cap_percent' => '30.00',
            'stacking_mode' => SubscriptionPricingPolicy::STACKING_COMPOUND,
            'quote_expiry_minutes' => 60,
        ]);
    }

    /**
     * @param  list<string>  $selectedModuleCodes
     * @return array{
     *     policy: array<string, mixed>,
     *     bundle_percent: string,
     *     period_percent: string,
     *     renewal_percent: string,
     *     mid_term_percent: string,
     *     extra_percent: string,
     *     extra_fixed: string,
     *     extra_months: int,
     *     cap_enabled: bool,
     *     cap_percent: string,
     *     stacking_mode: string,
     *     promo_codes_enabled: bool,
     *     proration_enabled: bool,
     *     quote_expiry_minutes: int,
     *     applied_rules: list<array<string, mixed>>,
     *     rejected_rules: list<array<string, mixed>>
     * }
     */
    public function evaluate(
        ?SubscriptionCatalogueVersion $catalogue,
        string $mode,
        int $moduleCount,
        int $existingModuleCount,
        SubscriptionBillingPeriod $period,
        array $selectedModuleCodes = [],
        int $totalCapacityUnits = 0,
        ?CarbonImmutable $asOf = null,
    ): array {
        $policy = $this->currentPolicy();
        $now = $asOf ?? app(SubscriptionClock::class)->now();
        $isPeriodMode = in_array($mode, ['initial', 'renewal'], true);

        $applied = [];
        $rejected = [];

        $rules = $catalogue === null
            ? collect()
            : SubscriptionDiscountRule::query()
                ->where('catalogue_version_id', $catalogue->id)
                ->orderBy('priority')
                ->orderBy('name')
                ->get();

        $hasConfiguredRules = $rules->isNotEmpty();

        $bundlePercent = '0';
        $renewalPercent = '0';
        $midTermPercent = '0';
        $periodPercent = ($policy->period_discount_enabled && $isPeriodMode)
            ? $period->formattedDiscountPercent()
            : '0';
        $extraPercent = '0';
        $extraFixed = '0.00';
        $extraMonths = 0;
        $mutuallyExclusiveWinner = null;

        if (! $hasConfiguredRules) {
            if ($mode !== 'upgrade' && $moduleCount > 0) {
                if ($policy->bundle_discount_enabled) {
                    $bundlePercent = $this->calculator->bundleDiscountPercent($moduleCount);
                } else {
                    $rejected[] = [
                        'id' => null,
                        'code' => 'default_bundle',
                        'name' => 'Default Bundle Tier',
                        'rule_type' => SubscriptionDiscountRule::TYPE_BUNDLE_TIER,
                        'reason' => 'Bundle discounts are globally disabled by Admin policy.',
                    ];
                }
            }
            if ($mode === 'renewal') {
                if ($policy->renewal_discount_enabled) {
                    $renewalPercent = SubscriptionPricingCalculator::RENEWAL_DISCOUNT_PERCENT;
                } else {
                    $rejected[] = [
                        'id' => null,
                        'code' => 'default_renewal',
                        'name' => 'Renewal Loyalty Discount',
                        'rule_type' => SubscriptionDiscountRule::TYPE_RENEWAL,
                        'reason' => 'Renewal discounts are globally disabled by Admin policy.',
                    ];
                }
            }
            if ($mode === 'upgrade') {
                if ($policy->mid_term_discount_enabled) {
                    $midTermPercent = $this->calculator->midTermModuleDiscountPercent($existingModuleCount);
                } else {
                    $rejected[] = [
                        'id' => null,
                        'code' => 'default_mid_term',
                        'name' => 'Mid-Term Module Discount',
                        'rule_type' => SubscriptionDiscountRule::TYPE_MID_TERM_MODULE,
                        'reason' => 'Mid-term upgrade discounts are globally disabled by Admin policy.',
                    ];
                }
            }
        } else {
            foreach ($rules as $rule) {
                $skipReason = $this->rejectionReason(
                    $rule,
                    $policy,
                    $mode,
                    $moduleCount,
                    $existingModuleCount,
                    $period->code,
                    $selectedModuleCodes,
                    $totalCapacityUnits,
                    $now,
                );

                if ($skipReason !== null) {
                    $rejected[] = [
                        'id' => $rule->id,
                        'code' => $rule->code,
                        'name' => $rule->name,
                        'rule_type' => $rule->rule_type,
                        'reason' => $skipReason,
                    ];

                    continue;
                }

                if ($mutuallyExclusiveWinner !== null) {
                    $rejected[] = [
                        'id' => $rule->id,
                        'code' => $rule->code,
                        'name' => $rule->name,
                        'rule_type' => $rule->rule_type,
                        'reason' => "Skipped due to mutually exclusive rule \"{$mutuallyExclusiveWinner}\".",
                    ];

                    continue;
                }

                if ($rule->stacking_policy === SubscriptionDiscountRule::STACK_MUTUALLY_EXCLUSIVE) {
                    if ($applied !== []) {
                        $rejected[] = [
                            'id' => $rule->id,
                            'code' => $rule->code,
                            'name' => $rule->name,
                            'rule_type' => $rule->rule_type,
                            'reason' => 'Mutually exclusive rule skipped because higher-priority discounts already applied.',
                        ];

                        continue;
                    }
                    $mutuallyExclusiveWinner = $rule->name;
                    $periodPercent = '0';
                }

                $val = $rule->formattedValue();
                if ($rule->rule_type === SubscriptionDiscountRule::TYPE_BUNDLE_TIER) {
                    if (DecimalMath::compare($val, $bundlePercent, 2) > 0) {
                        $bundlePercent = $val;
                    }
                } elseif ($rule->rule_type === SubscriptionDiscountRule::TYPE_BILLING_PERIOD) {
                    if (DecimalMath::compare($val, $periodPercent, 2) > 0) {
                        $periodPercent = $val;
                    }
                } elseif ($rule->rule_type === SubscriptionDiscountRule::TYPE_RENEWAL) {
                    if (DecimalMath::compare($val, $renewalPercent, 2) > 0) {
                        $renewalPercent = $val;
                    }
                } elseif ($rule->rule_type === SubscriptionDiscountRule::TYPE_MID_TERM_MODULE) {
                    if (DecimalMath::compare($val, $midTermPercent, 2) > 0) {
                        $midTermPercent = $val;
                    }
                } elseif (in_array($rule->rule_type, [SubscriptionDiscountRule::TYPE_CAPACITY_TIER, SubscriptionDiscountRule::TYPE_CUSTOM_PROMOTIONAL], true)) {
                    if ($rule->discount_method === SubscriptionDiscountRule::METHOD_PERCENTAGE) {
                        $extraPercent = DecimalMath::add($extraPercent, $val, 2);
                    } elseif ($rule->discount_method === SubscriptionDiscountRule::METHOD_FIXED_AMOUNT) {
                        $extraFixed = DecimalMath::add($extraFixed, $val, 2);
                    } elseif ($rule->discount_method === SubscriptionDiscountRule::METHOD_EXTRA_MONTHS) {
                        $extraMonths += max(0, (int) $rule->extra_months);
                    }
                }

                $applied[] = [
                    'id' => $rule->id,
                    'code' => $rule->code,
                    'name' => $rule->name,
                    'rule_type' => $rule->rule_type,
                    'discount_method' => $rule->discount_method,
                    'discount_value' => $rule->discount_method === SubscriptionDiscountRule::METHOD_EXTRA_MONTHS
                        ? (string) $rule->extra_months.' months'
                        : $val,
                    'stacking_policy' => $rule->stacking_policy,
                    'reason' => 'Matched active rule criteria.',
                ];
            }
        }

        if ($isPeriodMode && DecimalMath::compare($period->formattedDiscountPercent(), '0', 2) > 0) {
            if (! $policy->period_discount_enabled) {
                $rejected[] = [
                    'id' => null,
                    'code' => 'period_'.$period->code,
                    'name' => $period->name.' Period Discount',
                    'rule_type' => SubscriptionDiscountRule::TYPE_BILLING_PERIOD,
                    'reason' => 'Billing-period discounts are globally disabled by Admin policy.',
                ];
            } elseif ($mutuallyExclusiveWinner !== null) {
                $rejected[] = [
                    'id' => null,
                    'code' => 'period_'.$period->code,
                    'name' => $period->name.' Period Discount',
                    'rule_type' => SubscriptionDiscountRule::TYPE_BILLING_PERIOD,
                    'reason' => "Skipped due to mutually exclusive rule \"{$mutuallyExclusiveWinner}\".",
                ];
            } elseif (DecimalMath::compare($periodPercent, '0', 2) > 0) {
                $applied[] = [
                    'id' => null,
                    'code' => 'period_'.$period->code,
                    'name' => $period->name.' Period Discount',
                    'rule_type' => SubscriptionDiscountRule::TYPE_BILLING_PERIOD,
                    'discount_method' => SubscriptionDiscountRule::METHOD_PERCENTAGE,
                    'discount_value' => $periodPercent,
                    'stacking_policy' => SubscriptionDiscountRule::STACK_COMBINE,
                    'reason' => 'Applied billing-period discount.',
                ];
            }
        }

        // Honor highest_only global stacking mode across percentage tiers (initial/renewal)
        if ($policy->stacking_mode === SubscriptionPricingPolicy::STACKING_HIGHEST_ONLY && $mode !== 'upgrade') {
            $winner = $bundlePercent;
            $winnerType = 'bundle';
            if (DecimalMath::compare($periodPercent, $winner, 2) > 0) {
                $winner = $periodPercent;
                $winnerType = 'period';
            }
            if (DecimalMath::compare($renewalPercent, $winner, 2) > 0) {
                $winner = $renewalPercent;
                $winnerType = 'renewal';
            }
            if (DecimalMath::compare($extraPercent, $winner, 2) > 0) {
                $winner = $extraPercent;
                $winnerType = 'extra';
            }
            $bundlePercent = $winnerType === 'bundle' ? $winner : '0';
            $periodPercent = $winnerType === 'period' ? $winner : '0';
            $renewalPercent = $winnerType === 'renewal' ? $winner : '0';
            $extraPercent = $winnerType === 'extra' ? $winner : '0';
        }

        return [
            'policy' => [
                'bundle_discount_enabled' => (bool) $policy->bundle_discount_enabled,
                'period_discount_enabled' => (bool) $policy->period_discount_enabled,
                'renewal_discount_enabled' => (bool) $policy->renewal_discount_enabled,
                'mid_term_discount_enabled' => (bool) $policy->mid_term_discount_enabled,
                'promo_codes_enabled' => (bool) $policy->promo_codes_enabled,
                'proration_enabled' => (bool) $policy->proration_enabled,
                'monetary_cap_enabled' => (bool) $policy->monetary_cap_enabled,
                'monetary_cap_percent' => $this->formatDecimal((string) $policy->monetary_cap_percent),
                'stacking_mode' => (string) $policy->stacking_mode,
                'quote_expiry_minutes' => max(5, (int) $policy->quote_expiry_minutes),
            ],
            'bundle_percent' => $bundlePercent,
            'period_percent' => $periodPercent,
            'renewal_percent' => $renewalPercent,
            'mid_term_percent' => $midTermPercent,
            'extra_percent' => $extraPercent,
            'extra_fixed' => $extraFixed,
            'extra_months' => $extraMonths,
            'cap_enabled' => (bool) $policy->monetary_cap_enabled,
            'cap_percent' => $this->formatDecimal((string) $policy->monetary_cap_percent),
            'stacking_mode' => (string) $policy->stacking_mode,
            'promo_codes_enabled' => (bool) $policy->promo_codes_enabled,
            'proration_enabled' => (bool) $policy->proration_enabled,
            'quote_expiry_minutes' => max(5, (int) $policy->quote_expiry_minutes),
            'applied_rules' => $applied,
            'rejected_rules' => $rejected,
        ];
    }

    /**
     * @param  list<string>  $selectedModuleCodes
     */
    private function rejectionReason(
        SubscriptionDiscountRule $rule,
        SubscriptionPricingPolicy $policy,
        string $mode,
        int $moduleCount,
        int $existingModuleCount,
        string $periodCode,
        array $selectedModuleCodes,
        int $totalCapacityUnits,
        CarbonImmutable $now,
    ): ?string {
        if (! $rule->is_enabled) {
            return 'Rule is disabled.';
        }

        if ($rule->effective_from !== null && $now->lessThan($rule->effective_from)) {
            return 'Not yet effective as of '.$now->toDateString().'.';
        }

        if ($rule->effective_until !== null && $now->greaterThan($rule->effective_until)) {
            return 'Expired before '.$now->toDateString().'.';
        }

        $modeAllowed = match ($mode) {
            'renewal' => (bool) $rule->allow_renewal,
            'upgrade' => (bool) $rule->allow_upgrade,
            default => (bool) $rule->allow_initial,
        };
        if (! $modeAllowed) {
            return "Not applicable for {$mode} flow.";
        }

        if ($rule->rule_type === SubscriptionDiscountRule::TYPE_BUNDLE_TIER && ! $policy->bundle_discount_enabled) {
            return 'Bundle discounts are globally disabled by Admin policy.';
        }
        if ($rule->rule_type === SubscriptionDiscountRule::TYPE_BILLING_PERIOD && ! $policy->period_discount_enabled) {
            return 'Billing-period discounts are globally disabled by Admin policy.';
        }
        if ($rule->rule_type === SubscriptionDiscountRule::TYPE_RENEWAL && ! $policy->renewal_discount_enabled) {
            return 'Renewal discounts are globally disabled by Admin policy.';
        }
        if ($rule->rule_type === SubscriptionDiscountRule::TYPE_MID_TERM_MODULE && ! $policy->mid_term_discount_enabled) {
            return 'Mid-term upgrade discounts are globally disabled by Admin policy.';
        }

        $countToCompare = $rule->rule_type === SubscriptionDiscountRule::TYPE_MID_TERM_MODULE
            ? $existingModuleCount
            : $moduleCount;

        if ($rule->min_modules !== null && $countToCompare < (int) $rule->min_modules) {
            return "Requires at least {$rule->min_modules} modules.";
        }
        if ($rule->max_modules !== null && $countToCompare > (int) $rule->max_modules) {
            return "Applies up to {$rule->max_modules} modules only.";
        }
        if ($rule->billing_period_code !== null && $rule->billing_period_code !== '' && $rule->billing_period_code !== $periodCode) {
            return "Restricted to billing period {$rule->billing_period_code}.";
        }
        if ($rule->min_capacity_units !== null && $totalCapacityUnits < (int) $rule->min_capacity_units) {
            return "Requires at least {$rule->min_capacity_units} capacity units.";
        }

        $targets = is_array($rule->target_modules) ? $rule->target_modules : [];
        if ($targets !== [] && array_intersect($targets, $selectedModuleCodes) === []) {
            return 'Selected modules do not match target scope.';
        }

        return null;
    }

    private function formatDecimal(string $raw): string
    {
        if (! str_contains($raw, '.')) {
            return $raw;
        }

        $trimmed = rtrim(rtrim($raw, '0'), '.');

        return $trimmed !== '' ? $trimmed : '0';
    }
}
