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
    /**
     * @param  array{
     *     prefix: string|null,
     *     suffix: string|null,
     *     number_of_digits: int,
     *     include_financial_year: bool,
     *     include_branch_code: bool,
     *     configured: bool,
     *     default_prefix: string|null,
     *     default_digits: int
     * }  $format
     */
    public function format(
        int $value,
        array $format,
        ?string $branchCode,
        ?string $financialYearShort,
    ): string {
        if (! $format['configured']) {
            $prefix = $format['default_prefix'];
            $digits = $format['default_digits'];
            if ($prefix !== null && $digits > 0) {
                return sprintf('%s-%0'.$digits.'d', $prefix, $value);
            }

            return (string) $value;
        }

        $padded = $this->pad($value, $format['number_of_digits']);
        $prefix = trim((string) ($format['prefix'] ?? ''));
        $suffix = (string) ($format['suffix'] ?? '');
        $separator = $this->separator($prefix);

        $segments = [];
        if ($format['include_branch_code'] && filled($branchCode)) {
            $segments[] = $branchCode;
        }
        if ($prefix !== '') {
            $segments[] = rtrim($prefix, '-/');
        }
        if ($format['include_financial_year'] && filled($financialYearShort)) {
            $segments[] = $financialYearShort;
        }
        $segments[] = $padded;

        return implode($separator, $segments).$suffix;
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
     * @return array{label: string, short: string}
     */
    public function financialYear(Company $company, ?string $documentDate = null): array
    {
        $timezone = CompanyBusinessClock::timezone($company);
        $asOf = $documentDate !== null && trim($documentDate) !== ''
            ? CarbonImmutable::parse($documentDate, $timezone)
            : CompanyBusinessClock::now($company);

        $year = (int) $asOf->year;
        $startYear = ((int) $asOf->month) < 4 ? $year - 1 : $year;
        $endYear = $startYear + 1;

        return [
            'label' => sprintf('%d-%02d', $startYear, $endYear % 100),
            'short' => sprintf('%02d-%02d', $startYear % 100, $endYear % 100),
        ];
    }

    public function financialYearKey(
        DocumentNumberResetFrequency $resetFrequency,
        Company $company,
        ?string $documentDate,
    ): string {
        if ($resetFrequency !== DocumentNumberResetFrequency::FinancialYear) {
            return '';
        }

        return $this->financialYear($company, $documentDate)['label'];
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

    private function separator(string $prefix): string
    {
        if (str_contains($prefix, '/')) {
            return '/';
        }

        return '-';
    }

    public function usesLegacyRawNumber(DocumentNumberType $type, bool $configured): bool
    {
        if ($configured) {
            return false;
        }

        $definition = DocumentNumberCatalog::definition($type);

        return $definition['default_prefix'] === null;
    }
}
