<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\Accounting\Concerns;

use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;

/**
 * Excel and print-HTML links that keep the report filters currently on screen.
 */
trait BuildsAccountingReportExportUrls
{
    /**
     * @param  array<string, scalar|null>  $filters
     * @return array{excel: string|null, pdf: string|null, tally?: string|null}
     */
    protected function authorizedAccountingReportExportUrls(
        User $actor,
        Company $company,
        Branch $branch,
        PermissionAuthorizer $authorizer,
        string $report,
        array $filters,
        ?string $tallyTarget = null,
        bool $includeTally = true,
    ): array {
        $urls = $this->accountingReportExportUrls($report, $filters, $tallyTarget, $includeTally);
        $canExport = $authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_EXPORT, $company, $branch);
        $canTally = $includeTally
            && $authorizer->allowsCustomer($actor, PermissionCodes::BRANCH_ACCOUNTING_TALLY_EXPORT, $company, $branch);

        if (! $canExport) {
            $urls['excel'] = null;
            $urls['pdf'] = null;
        }

        if (! $canTally) {
            $urls['tally'] = null;
        }

        return $urls;
    }

    /**
     * @param  array<string, scalar|null>  $filters
     * @return array{excel: string, pdf: string, tally?: string|null}
     */
    protected function accountingReportExportUrls(
        string $report,
        array $filters,
        ?string $tallyTarget = null,
        bool $includeTally = true,
    ): array {
        $query = ['report' => $report];

        foreach ($filters as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            $query[$key] = $value;
        }

        $tally = null;
        if ($includeTally) {
            $resolvedTarget = $tallyTarget ?? $this->tallyTargetForReport($report, $filters);
            if ($resolvedTarget !== null) {
                $tallyQuery = $filters;
                $tallyQuery['target'] = $resolvedTarget;
                $tallyQuery['record'] = '0';
                $tally = route('branch.accounting.tally.export', $tallyQuery, absolute: false);
            }
        }

        return [
            'excel' => route('branch.accounting.reports.export', [...$query, 'format' => 'excel'], absolute: false),
            'pdf' => route('branch.accounting.reports.export', [...$query, 'format' => 'pdf'], absolute: false),
            'tally' => $tally,
        ];
    }

    /**
     * @param  array<string, scalar|null>  $filters
     */
    protected function tallyTargetForReport(string $report, array $filters): ?string
    {
        if ($report === 'day_book') {
            $type = $filters['voucher_type'] ?? null;

            return is_string($type) && $type !== '' ? $type : 'day_book';
        }

        return match ($report) {
            'ledger_statement' => 'ledger_statement',
            'cash_bank_book' => 'day_book',
            default => null,
        };
    }

    /**
     * @return array{excel?: string|null, pdf?: string|null, tally?: string|null}
     */
    protected function accountingMasterExportUrls(string $tallyTarget): array
    {
        return [
            'tally' => route('branch.accounting.tally.export', [
                'target' => $tallyTarget,
                'record' => '0',
            ], absolute: false),
        ];
    }
}
