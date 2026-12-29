<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Tally;

use App\Domains\Accounting\Enums\AccountingVoucherStatus;
use App\Domains\Accounting\Enums\AccountingVoucherType;
use App\Models\AccountingVoucher;
use App\Models\Branch;
use App\Models\Company;
use App\Models\GlLedger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class TallyVoucherQuery
{
    /**
     * @param  list<AccountingVoucherType>|null  $types
     * @return Collection<int, AccountingVoucher>
     */
    public function postedVouchers(
        Company $company,
        ?Branch $branch,
        ?string $fromDate,
        ?string $toDate,
        ?array $types = null,
        ?GlLedger $ledger = null,
        string $scope = 'branch',
    ): Collection {
        $query = AccountingVoucher::query()
            ->where('company_id', $company->id)
            ->whereIn('status', AccountingVoucherStatus::balanceAffectingValues())
            ->whereNull('deleted_at')
            ->where('voucher_type', '!=', AccountingVoucherType::Opening)
            ->with([
                'lines.ledger.accountGroup',
                'lines.ledger.party',
                'lines.brokerInvoice',
                'lines.costCentre',
            ])
            ->orderBy('voucher_date')
            ->orderBy('voucher_number')
            ->orderBy('id');

        if ($fromDate !== null) {
            $query->whereDate('voucher_date', '>=', $fromDate);
        }

        if ($toDate !== null) {
            $query->whereDate('voucher_date', '<=', $toDate);
        }

        if ($types !== null && $types !== []) {
            $query->whereIn('voucher_type', array_map(
                static fn (AccountingVoucherType $type): string => $type->value,
                $types,
            ));
        }

        if ($scope === 'branch' && $branch !== null) {
            $query->where(function (Builder $scoped) use ($branch): void {
                $scoped->where('branch_id', $branch->id)
                    ->orWhereNull('branch_id');
            });
        }

        if ($ledger !== null) {
            $query->whereHas('lines', function (Builder $lineQuery) use ($ledger): void {
                $lineQuery->where('gl_ledger_id', $ledger->id);
            });
        }

        return $query->get();
    }

    public static function voucherFingerprint(AccountingVoucher $voucher): string
    {
        $linePayload = $voucher->lines
            ->sortBy('line_no')
            ->map(static fn ($line): string => implode('|', [
                (string) $line->gl_ledger_id,
                (string) $line->debit_amount,
                (string) $line->credit_amount,
                (string) $line->broker_invoice_id,
            ]))
            ->implode(';');

        return hash('sha256', implode('|', [
            $voucher->id,
            $voucher->updated_at?->toISOString() ?? '',
            (string) $voucher->total_debit,
            (string) $voucher->total_credit,
            $linePayload,
        ]));
    }
}
