<?php

namespace App\Domains\Numbering;

use App\Domains\Numbering\Exceptions\DocumentNumberValidationException;

final class DocumentNumberPattern
{
    public const MAX_PATTERN_LENGTH = 64;

    public const MAX_NUMBER_LENGTH = 64;

    /** @var list<string> */
    public const PLACEHOLDERS = ['NUMBER', 'YEAR', 'YY', 'FY', 'FY_FULL', 'MONTH', 'BRANCH'];

    private const LITERAL_PATTERN = '/^[A-Za-z0-9\-\/_. ]*$/';

    private const GENERATED_PATTERN = '/^[A-Za-z0-9\-\/_. ]+$/';

    public static function fromLegacy(
        ?string $prefix,
        ?string $suffix,
        bool $includeFinancialYear,
        bool $includeBranchCode,
    ): string {
        $prefix = trim((string) $prefix);
        $separator = str_contains($prefix, '/') ? '/' : '-';
        $segments = [];

        if ($includeBranchCode) {
            $segments[] = '{BRANCH}';
        }
        if ($prefix !== '') {
            $trimmed = rtrim($prefix, '-/');
            if ($trimmed !== '') {
                $segments[] = $trimmed;
            }
        }
        if ($includeFinancialYear) {
            $segments[] = '{FY}';
        }
        $segments[] = '{NUMBER}';

        return implode($separator, $segments).(string) $suffix;
    }

    public static function defaultUnconfigured(?string $defaultPrefix): string
    {
        if (filled($defaultPrefix)) {
            return $defaultPrefix.'-{NUMBER}';
        }

        return '{NUMBER}';
    }

    public function assertValid(string $pattern): void
    {
        $pattern = trim($pattern);
        if ($pattern === '') {
            throw new DocumentNumberValidationException('Enter a numbering pattern.', field: 'numbering_pattern');
        }
        if (mb_strlen($pattern) > self::MAX_PATTERN_LENGTH) {
            throw new DocumentNumberValidationException(
                'Numbering pattern may not exceed '.self::MAX_PATTERN_LENGTH.' characters.',
                field: 'numbering_pattern',
            );
        }
        if (str_contains($pattern, '{{') || str_contains($pattern, '}}') || substr_count($pattern, '{') !== substr_count($pattern, '}')) {
            throw new DocumentNumberValidationException('Numbering pattern contains an incomplete placeholder.', field: 'numbering_pattern');
        }

        preg_match_all('/\{([^}]*)\}/', $pattern, $matches);
        $tokens = $matches[1];
        $numberCount = 0;

        foreach ($tokens as $token) {
            if (! in_array($token, self::PLACEHOLDERS, true)) {
                throw new DocumentNumberValidationException(
                    'Unsupported placeholder {'.$token.'}. Use only the listed numbering placeholders.',
                    field: 'numbering_pattern',
                );
            }
            if ($token === 'NUMBER') {
                $numberCount++;
            }
        }

        if ($numberCount !== 1) {
            throw new DocumentNumberValidationException(
                'Numbering pattern must contain exactly one {NUMBER} placeholder.',
                field: 'numbering_pattern',
            );
        }

        $literals = preg_replace('/\{[A-Z_]+\}/', '', $pattern) ?? '';
        if (preg_match(self::LITERAL_PATTERN, $literals) !== 1) {
            throw new DocumentNumberValidationException(
                'Numbering pattern may contain only letters, numbers, spaces and - / _ .',
                field: 'numbering_pattern',
            );
        }
    }

    /**
     * @param  array{
     *     NUMBER: string,
     *     YEAR: string,
     *     YY: string,
     *     FY: string,
     *     FY_FULL: string,
     *     MONTH: string,
     *     BRANCH: string
     * }  $values
     */
    public function render(string $pattern, array $values): string
    {
        $this->assertValid($pattern);

        if (str_contains($pattern, '{BRANCH}') && $values['BRANCH'] === '') {
            throw new DocumentNumberValidationException(
                'A branch is required to generate this numbering pattern.',
                field: 'numbering_pattern',
            );
        }

        $rendered = preg_replace_callback(
            '/\{([A-Z_]+)\}/',
            static fn (array $match): string => $values[$match[1]],
            $pattern,
        ) ?? '';

        $this->assertGeneratedNumber($rendered);

        return $rendered;
    }

    public function assertGeneratedNumber(string $number): void
    {
        if ($number === '' || mb_strlen($number) > self::MAX_NUMBER_LENGTH) {
            throw new DocumentNumberValidationException(
                'Generated document number must be between 1 and '.self::MAX_NUMBER_LENGTH.' characters.',
                field: 'numbering_pattern',
            );
        }
        if (preg_match(self::GENERATED_PATTERN, $number) !== 1) {
            throw new DocumentNumberValidationException(
                'Generated document number may contain only letters, numbers, spaces and - / _ .',
                field: 'numbering_pattern',
            );
        }
    }

    /**
     * @return list<array{token: string, label: string}>
     */
    public static function placeholderButtons(): array
    {
        return [
            ['token' => '{NUMBER}', 'label' => 'Number'],
            ['token' => '{YEAR}', 'label' => 'Year'],
            ['token' => '{YY}', 'label' => 'Short year'],
            ['token' => '{FY}', 'label' => 'Financial year'],
            ['token' => '{FY_FULL}', 'label' => 'Full financial year'],
            ['token' => '{MONTH}', 'label' => 'Month'],
            ['token' => '{BRANCH}', 'label' => 'Branch code'],
        ];
    }
}
