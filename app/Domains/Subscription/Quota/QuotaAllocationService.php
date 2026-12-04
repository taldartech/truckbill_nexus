<?php

namespace App\Domains\Subscription\Quota;

use App\Domains\Subscription\Catalogue\BillingPeriodService;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Lifecycle\LifecyclePolicyService;
use App\Domains\Subscription\Support\DecimalMath;
use App\Models\Company;
use App\Models\CompanyQuotaCounter;
use App\Models\SubscriptionBillingPeriod;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Broker/Partload quota foundations.
 */
final class QuotaAllocationService
{
    public function __construct(
        private readonly LifecyclePolicyService $policies = new LifecyclePolicyService,
        private readonly BillingPeriodService $periods = new BillingPeriodService,
    ) {}

    /**
     * Prorate included quota units for the selected tenure / billing period (floor fractional).
     */
    public function prorateIncludedUnits(string $annualIncludedUnits, SubscriptionTenure|SubscriptionBillingPeriod $tenure, int $couponExtraMonths = 0): string
    {
        if ($tenure instanceof SubscriptionBillingPeriod) {
            if ($tenure->duration_unit === 'day' && (int) ($tenure->duration_days ?? 0) > 0) {
                $days = min(365, (int) $tenure->duration_days);
                $base = DecimalMath::mul(
                    $annualIncludedUnits,
                    DecimalMath::div((string) $days, '365', 8),
                    8,
                );
            } else {
                $months = $this->periods->effectiveMonths($tenure);
                $annualCycleMonths = $months >= 12 ? 12 : $months;
                $base = DecimalMath::mul(
                    $annualIncludedUnits,
                    DecimalMath::div((string) $annualCycleMonths, '12', 8),
                    8,
                );
            }
        } else {
            $base = match ($tenure) {
                SubscriptionTenure::Monthly => DecimalMath::mul($annualIncludedUnits, DecimalMath::div('1', '12', 8), 8),
                SubscriptionTenure::Quarterly => DecimalMath::mul($annualIncludedUnits, DecimalMath::div('3', '12', 8), 8),
                SubscriptionTenure::HalfYearly => DecimalMath::mul($annualIncludedUnits, DecimalMath::div('6', '12', 8), 8),
                SubscriptionTenure::Yearly,
                SubscriptionTenure::ThreeYearFullAdvance,
                SubscriptionTenure::ThreeYearAnnualInstalments => DecimalMath::of($annualIncludedUnits, 8),
            };
        }

        if ($couponExtraMonths > 0) {
            $extra = DecimalMath::mul($annualIncludedUnits, DecimalMath::div((string) $couponExtraMonths, '12', 8), 8);
            $base = DecimalMath::add($base, $extra, 8);
        }

        // Floor fractional quotas (positive values only).
        return str_contains($base, '.') ? explode('.', $base, 2)[0] : $base;
    }

    /**
     * Three-year subscriptions refresh included quotas every twelve months.
     *
     * @return array{year_index: int, period_start: string, period_end: string}
     */
    public function threeYearQuotaWindow(CarbonInterface $termStart, CarbonInterface $asOf): array
    {
        $start = $termStart->startOfDay();
        $asOfDay = $asOf->startOfDay();
        if ($asOfDay->lessThan($start)) {
            throw new SubscriptionDomainException('asOf is before term start.');
        }

        $yearIndex = (int) floor($start->diffInDays($asOfDay) / 365);
        $yearIndex = max(0, min(2, $yearIndex));
        $periodStart = $start->addYears($yearIndex);
        $periodEnd = $periodStart->addYear()->subDay();

        return [
            'year_index' => $yearIndex,
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
        ];
    }

    public function ensureCounter(
        Company $company,
        string $quotaType,
        string $includedUnits,
        ?string $periodStart = null,
        ?string $periodEnd = null,
    ): CompanyQuotaCounter {
        return CompanyQuotaCounter::query()->firstOrCreate(
            [
                'company_id' => $company->id,
                'quota_type' => $quotaType,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
            ],
            [
                'id' => (string) Str::uuid(),
                'included_units' => $includedUnits,
                'used_units' => '0.0000',
            ],
        );
    }

    /**
     * @return array{percent_used: float, alert: bool, block: bool}
     */
    public function thresholdState(CompanyQuotaCounter $counter): array
    {
        $included = (float) $counter->included_units;
        $used = (float) $counter->used_units;
        $percent = $included <= 0.0 ? ($used > 0 ? 100.0 : 0.0) : ($used / $included) * 100.0;
        $policy = $this->policies->current();
        $alertAt = (float) ($policy->quota_alert_percent ?? config('subscription.quota.alert_percent', 80));
        $blockAt = (float) ($policy->quota_block_percent ?? config('subscription.quota.block_percent', 100));

        return [
            'percent_used' => round($percent, 2),
            'alert' => $percent >= $alertAt,
            'block' => $percent >= $blockAt,
        ];
    }
}
