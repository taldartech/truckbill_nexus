<?php

declare(strict_types=1);

namespace App\Domains\Company;

use App\Models\Company;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Exception;
use Illuminate\Http\Request;

/**
 * Date-range filter for Owner and Branch dashboards.
 *
 * Tenant identifiers are never accepted here. Company timezone is used when a
 * company context exists; otherwise Asia/Kolkata.
 */
final readonly class DashboardPeriod
{
    public function __construct(
        public string $key,
        public string $label,
        public string $from,
        public string $to,
    ) {}

    public static function fromRequest(Request $request, ?Company $company = null): self
    {
        $today = CompanyBusinessClock::now($company)->startOfDay();
        $key = $request->string('period')->toString() ?: 'this_month';

        return match ($key) {
            'today' => new self('today', 'Today', $today->toDateString(), $today->toDateString()),
            'yesterday' => self::yesterday($today),
            '7d' => new self('7d', 'Last 7 days', $today->subDays(6)->toDateString(), $today->toDateString()),
            'last_month' => self::lastMonth($today),
            'financial_year' => self::financialYear($today),
            'custom' => self::custom(
                $today,
                $request->string('from_date')->toString() ?: null,
                $request->string('to_date')->toString() ?: null,
            ),
            default => new self(
                'this_month',
                'This month',
                $today->startOfMonth()->toDateString(),
                $today->toDateString(),
            ),
        };
    }

    /**
     * @return array{key: string, label: string, from: string, to: string}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'from' => $this->from,
            'to' => $this->to,
        ];
    }

    /**
     * Equal-length window immediately before this period.
     */
    public function previousEquivalent(): self
    {
        $from = CarbonImmutable::parse($this->from, CompanyBusinessClock::DEFAULT_TIMEZONE)->startOfDay();
        $to = CarbonImmutable::parse($this->to, CompanyBusinessClock::DEFAULT_TIMEZONE)->startOfDay();
        $days = $from->diffInDays($to) + 1;
        $previousTo = $from->subDay();
        $previousFrom = $previousTo->subDays($days - 1);

        return new self(
            'previous',
            'Previous period',
            $previousFrom->toDateString(),
            $previousTo->toDateString(),
        );
    }

    private static function yesterday(CarbonImmutable $today): self
    {
        $day = $today->subDay();

        return new self('yesterday', 'Yesterday', $day->toDateString(), $day->toDateString());
    }

    private static function lastMonth(CarbonImmutable $today): self
    {
        $start = $today->subMonthNoOverflow()->startOfMonth();

        return new self('last_month', 'Last month', $start->toDateString(), $start->endOfMonth()->toDateString());
    }

    private static function financialYear(CarbonImmutable $today): self
    {
        $startYear = $today->month < 4 ? $today->year - 1 : $today->year;

        return new self(
            'financial_year',
            'This financial year',
            sprintf('%d-04-01', $startYear),
            $today->toDateString(),
        );
    }

    private static function custom(CarbonImmutable $today, ?string $from, ?string $to): self
    {
        $fromDate = self::parseDate($from) ?? $today->startOfMonth();
        $toDate = self::parseDate($to) ?? $today;

        if ($fromDate->greaterThan($toDate)) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }

        return new self(
            'custom',
            $fromDate->toDateString().' to '.$toDate->toDateString(),
            $fromDate->toDateString(),
            $toDate->toDateString(),
        );
    }

    private static function parseDate(?string $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, CompanyBusinessClock::DEFAULT_TIMEZONE)->startOfDay();
        } catch (Exception) {
            return null;
        }
    }
}
