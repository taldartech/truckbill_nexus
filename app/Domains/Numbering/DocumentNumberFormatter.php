<?php

namespace App\Domains\Numbering;

use App\Domains\Numbering\Enums\DocumentNumberResetFrequency;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Models\Branch;
use App\Models\Company;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

final class DocumentNumberFormatter
{
    public function __construct(
        private readonly DocumentNumberPattern $pattern = new DocumentNumberPattern,
    ) {}

    /**
     * @param  array{
     *     numbering_pattern?: string|null,
     *     number_of_digits: int,
     *     configured: bool,
     *     default_prefix: string|null,
     *     default_digits: int
     * }  $format
     */
    public function format(
        int $value,
        array $format,
        Company $company,
        ?string $documentDate,
        ?string $branchCode,
    ): string {
        if (! $format['configured']) {
            $prefix = $format['default_prefix'];
            $digits = $format['default_digits'];
            if ($prefix !== null && $digits > 0) {
                return sprintf('%s-%0'.$digits.'d', $prefix, $value);
            }

            return (string) $value;
        }

        $parts = $this->dateParts($company, $documentDate);

        return $this->pattern->render(
            (string) ($format['numbering_pattern'] ?? '{NUMBER}'),
            [
                'NUMBER' => $this->pad($value, $format['number_of_digits']),
                'YEAR' => $parts['year'],
                'YY' => $parts['yy'],
                'FY' => $parts['fy'],
                'FY_FULL' => $parts['fy_full'],
                'MONTH' => $parts['month'],
                'BRANCH' => (string) $branchCode,
            ],
        );
    }

    public function pad(int $value, int $digits): string
    {
        if ($digits <= 0) {
            return (string) $value;
        }

        return str_pad((string) $value, $digits, '0', STR_PAD_LEFT);
    }

    public function branchCode(?Branch $branch): ?string
    {
        if ($branch === null) {
            return null;
        }

        $alnum = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $branch->name));
        if ($alnum === '') {
            return strtoupper(substr(str_replace('-', '', $branch->id), 0, 3));
        }

        return substr($alnum, 0, 6);
    }

    /**
     * @return array{label: string, short: string, full: string}
     */
    public function financialYear(Company $company, ?string $documentDate = null): array
    {
        $asOf = $this->asOf($company, $documentDate);
        $year = (int) $asOf->year;
        $startYear = ((int) $asOf->month) < 4 ? $year - 1 : $year;
        $endYear = $startYear + 1;

        return [
            'label' => sprintf('%d-%02d', $startYear, $endYear % 100),
            'short' => sprintf('%02d-%02d', $startYear % 100, $endYear % 100),
            'full' => sprintf('%d-%d', $startYear, $endYear),
        ];
    }

    /**
     * @return array{year: string, yy: string, month: string, fy: string, fy_full: string}
     */
    public function dateParts(Company $company, ?string $documentDate = null): array
    {
        $asOf = $this->asOf($company, $documentDate);
        $financialYear = $this->financialYear($company, $documentDate);

        return [
            'year' => $asOf->format('Y'),
            'yy' => $asOf->format('y'),
            'month' => $asOf->format('m'),
            'fy' => $financialYear['short'],
            'fy_full' => $financialYear['full'],
        ];
    }

    public function sequencePeriodKey(
        DocumentNumberResetFrequency $resetFrequency,
        Company $company,
        ?string $documentDate,
    ): string {
        return match ($resetFrequency) {
            DocumentNumberResetFrequency::Never => '',
            DocumentNumberResetFrequency::CalendarYear => $this->asOf($company, $documentDate)->format('Y'),
            DocumentNumberResetFrequency::FinancialYear => $this->financialYear($company, $documentDate)['label'],
        };
    }

    public function today(Company $company): string
    {
        return CompanyBusinessClock::now($company)->toDateString();
    }

    public function dateString(?CarbonInterface $date, Company $company): string
    {
        if ($date === null) {
            return $this->today($company);
        }

        return CarbonImmutable::instance($date)
            ->setTimezone(CompanyBusinessClock::timezone($company))
            ->toDateString();
    }

    public function usesLegacyRawNumber(DocumentNumberType $type, bool $configured): bool
    {
        if ($configured) {
            return false;
        }

        $definition = DocumentNumberCatalog::definition($type);

        return $definition['default_prefix'] === null;
    }

    private function asOf(Company $company, ?string $documentDate): CarbonImmutable
    {
        $timezone = CompanyBusinessClock::timezone($company);

        return $documentDate !== null && trim($documentDate) !== ''
            ? CarbonImmutable::parse($documentDate, $timezone)
            : CompanyBusinessClock::now($company);
    }
}
