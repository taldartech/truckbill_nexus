<?php

namespace App\Domains\Subscription\Catalogue;

use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Support\DecimalMath;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionAddonPeriodPrice;
use App\Models\SubscriptionBillingPeriod;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPeriodPrice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Resolves Admin-configured dynamic billing periods and period-specific price overrides.
 */
final class BillingPeriodService
{
    /**
     * @return Collection<int, SubscriptionBillingPeriod>
     */
    public function listAll(): Collection
    {
        return SubscriptionBillingPeriod::query()
            ->orderBy('sort_order')
            ->orderBy('billing_months')
            ->get();
    }

    /**
     * @return Collection<int, SubscriptionBillingPeriod>
     */
    public function listActive(?string $context = null): Collection
    {
        return SubscriptionBillingPeriod::query()
            ->where('is_active', true)
            ->when($context === 'initial', fn ($q) => $q->where('allow_new_purchase', true))
            ->when($context === 'renewal', fn ($q) => $q->where('allow_renewal', true))
            ->orderBy('sort_order')
            ->orderBy('billing_months')
            ->get();
    }

    public function resolveOrFail(?string $code, ?string $context = null, bool $allowInactiveFallback = false): SubscriptionBillingPeriod
    {
        $normalized = trim((string) ($code ?? ''));
        if ($normalized === '') {
            $default = $this->listActive($context)->firstWhere('code', SubscriptionTenure::Yearly->value)
                ?? $this->listActive($context)->first();
            if ($default !== null) {
                return $default;
            }
            if ($allowInactiveFallback) {
                return $this->syntheticFromTenure(SubscriptionTenure::Yearly);
            }

            throw new SubscriptionDomainException('No active billing period is currently available for this operation.');
        }

        $period = SubscriptionBillingPeriod::query()->where('code', $normalized)->first();
        if ($period !== null) {
            if (! $allowInactiveFallback && ! $period->is_active) {
                throw new SubscriptionDomainException("Billing period \"{$period->name}\" is currently disabled.");
            }
            if (! $allowInactiveFallback && $context === 'initial' && ! $period->allow_new_purchase) {
                throw new SubscriptionDomainException("Billing period \"{$period->name}\" is not available for new purchases.");
            }
            if (! $allowInactiveFallback && $context === 'renewal' && ! $period->allow_renewal) {
                throw new SubscriptionDomainException("Billing period \"{$period->name}\" is not available for renewals.");
            }

            return $period;
        }

        $enum = SubscriptionTenure::tryFrom($normalized);
        if ($enum !== null && ($allowInactiveFallback || ! SubscriptionBillingPeriod::query()->exists())) {
            return $this->syntheticFromTenure($enum);
        }

        throw new SubscriptionDomainException("Selected billing period [{$normalized}] does not exist or is unavailable.");
    }

    public function tryToEnum(SubscriptionBillingPeriod $period): ?SubscriptionTenure
    {
        return SubscriptionTenure::tryFrom($period->code);
    }

    /**
     * Compute period base price before discount:
     * checks Admin period-specific price override first; otherwise scales annual price proportionally.
     *
     * @return array{amount: string, is_override: bool}
     */
    public function resolvePlanPeriodPrice(SubscriptionPlan $plan, SubscriptionBillingPeriod $period): array
    {
        /** @var SubscriptionPlanPeriodPrice|null $override */
        $override = $plan->relationLoaded('periodPrices')
            ? $plan->periodPrices->first(fn (SubscriptionPlanPeriodPrice $p): bool => $p->billing_period_code === $period->code && $p->is_active)
            : SubscriptionPlanPeriodPrice::query()
                ->where('subscription_plan_id', $plan->id)
                ->where('billing_period_code', $period->code)
                ->where('is_active', true)
                ->first();

        if ($override !== null) {
            return [
                'amount' => DecimalMath::of((string) $override->price, 2),
                'is_override' => true,
            ];
        }

        return [
            'amount' => $this->scaleAnnualPrice((string) $plan->annual_price, $period),
            'is_override' => false,
        ];
    }

    /**
     * @return array{amount: string, is_override: bool}
     */
    public function resolveAddonPeriodPrice(SubscriptionAddon $addon, SubscriptionBillingPeriod $period, int $quantity = 1): array
    {
        $qty = max(1, $quantity);
        /** @var SubscriptionAddonPeriodPrice|null $override */
        $override = $addon->relationLoaded('periodPrices')
            ? $addon->periodPrices->first(fn (SubscriptionAddonPeriodPrice $p): bool => $p->billing_period_code === $period->code && $p->is_active)
            : SubscriptionAddonPeriodPrice::query()
                ->where('subscription_addon_id', $addon->id)
                ->where('billing_period_code', $period->code)
                ->where('is_active', true)
                ->first();

        if ($override !== null) {
            return [
                'amount' => DecimalMath::mul((string) $override->price, (string) $qty, 2),
                'is_override' => true,
            ];
        }

        $unitScaled = $this->scaleAnnualPrice((string) $addon->annual_price, $period);

        return [
            'amount' => DecimalMath::mul($unitScaled, (string) $qty, 2),
            'is_override' => false,
        ];
    }

    public function scaleAnnualPrice(string $annualPrice, SubscriptionBillingPeriod $period): string
    {
        if ($period->duration_unit === 'day' && (int) ($period->duration_days ?? 0) > 0) {
            return DecimalMath::div(
                DecimalMath::mul($annualPrice, (string) $period->duration_days, 8),
                '365',
                2,
            );
        }

        $months = $this->effectiveMonths($period);
        if ($months === 12) {
            return DecimalMath::of($annualPrice, 2);
        }

        return DecimalMath::div(
            DecimalMath::mul($annualPrice, (string) $months, 8),
            '12',
            2,
        );
    }

    public function effectiveMonths(SubscriptionBillingPeriod $period): int
    {
        if ($period->duration_unit === 'day' && (int) ($period->duration_days ?? 0) > 0) {
            return 0;
        }

        if ($period->billing_months > 0) {
            return $period->billing_months;
        }

        return match ($period->duration_unit) {
            'year' => max(1, $period->duration_value * 12),
            'month' => max(1, $period->duration_value),
            default => 1,
        };
    }

    public function addPeriodEnd(CarbonImmutable $start, SubscriptionBillingPeriod $period, int $extraMonths = 0): CarbonImmutable
    {
        if ($period->duration_unit === 'day' && (int) ($period->duration_days ?? 0) > 0) {
            $base = $start->addDays((int) $period->duration_days);

            return ($extraMonths > 0 ? $base->addMonthsNoOverflow($extraMonths) : $base)->subDay();
        }

        $months = $this->effectiveMonths($period) + max(0, $extraMonths);

        return $start->addMonthsNoOverflow($months)->subDay();
    }

    private function syntheticFromTenure(SubscriptionTenure $tenure): SubscriptionBillingPeriod
    {
        $period = new SubscriptionBillingPeriod([
            'code' => $tenure->value,
            'name' => match ($tenure) {
                SubscriptionTenure::Monthly => 'Monthly',
                SubscriptionTenure::Quarterly => 'Quarterly',
                SubscriptionTenure::HalfYearly => 'Half-Yearly',
                SubscriptionTenure::Yearly => 'Yearly',
                SubscriptionTenure::ThreeYearFullAdvance => '3-Year Full Advance',
                SubscriptionTenure::ThreeYearAnnualInstalments => '3-Year Annual Instalments',
            },
            'duration_value' => $tenure->months() >= 12 ? intdiv($tenure->months(), 12) : $tenure->months(),
            'duration_unit' => $tenure->months() >= 12 ? 'year' : 'month',
            'billing_months' => $tenure->months(),
            'instalment_count' => $tenure === SubscriptionTenure::ThreeYearAnnualInstalments ? 3 : 1,
            'discount_percent' => DecimalMath::of($tenure->discountPercent(), 2),
            'is_active' => true,
            'allow_new_purchase' => true,
            'allow_renewal' => true,
        ]);

        return $period;
    }
}
