<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Tally\Presenters;

use App\Domains\Accounting\Enums\AccountingVoucherType;
use App\Domains\Accounting\Tally\OfficeOpenXmlSpreadsheetWriter;
use App\Domains\Accounting\Tally\TallyNameMapper;
use App\Domains\Accounting\Tally\TallyPrimeTemplates;
use App\Domains\Accounting\Tally\TallySpreadsheetSanitizer;
use App\Domains\Accounting\Tally\TallyVoucherQuery;
use App\Models\AccountingVoucher;
use App\Models\AccountingVoucherLine;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyTallyExportSetting;
use App\Models\GlLedger;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class TallyVoucherExportPresenter
{
    public function __construct(
        private readonly TallyNameMapper $mapper,
        private readonly TallyVoucherQuery $voucherQuery,
    ) {}

    /**
     * @param  list<AccountingVoucherType>|null  $types
     * @return array{binary: string, count: int, vouchers: Collection<int, AccountingVoucher>}
     */
    public function build(
        Company $company,
        ?Branch $branch,
        ?CompanyTallyExportSetting $settings,
        ?string $fromDate,
        ?string $toDate,
        ?array $types,
        ?GlLedger $ledger,
        string $scope,
    ): array {
        $vouchers = $this->voucherQuery->postedVouchers(
            $company,
            $branch,
            $fromDate,
            $toDate,
            $types,
            $ledger,
            $scope,
        );

        return $this->buildFromCollection($vouchers, $settings);
    }

    /**
     * @param  Collection<int, AccountingVoucher>  $vouchers
     * @return array{binary: string, count: int, vouchers: Collection<int, AccountingVoucher>}
     */
    public function buildFromCollection(Collection $vouchers, ?CompanyTallyExportSetting $settings): array
    {
        foreach ($vouchers as $voucher) {
            if (bccomp($voucher->total_debit, $voucher->total_credit, 2) !== 0) {
                throw ValidationException::withMessages([
                    'export' => "Voucher {$voucher->voucher_number} is not balanced and cannot be exported to Tally.",
                ]);
            }
        }

        $rows = [];
        foreach ($vouchers as $voucher) {
            foreach ($voucher->lines as $line) {
                $rows[] = $this->rowForLine($voucher, $line, $settings);
            }
        }

        $writer = new OfficeOpenXmlSpreadsheetWriter;
        $writer->addSheet(TallyPrimeTemplates::WORKSHEET_VOUCHERS, TallyPrimeTemplates::voucherColumns(), $rows);

        return [
            'binary' => $writer->toBinary(),
            'count' => $vouchers->count(),
            'vouchers' => $vouchers,
        ];
    }

    /**
     * @return list<string|float>
     */
    private function rowForLine(
        AccountingVoucher $voucher,
        AccountingVoucherLine $line,
        ?CompanyTallyExportSetting $settings,
    ): array {
        $ledger = $line->ledger;
        $ledgerName = $ledger !== null
            ? $this->mapper->ledgerName($ledger, $settings)
            : '';

        [$billName, $billType, $billAmount] = $this->billAllocation($voucher, $line, $ledger);

        $narration = $line->narration !== null && $line->narration !== ''
            ? $line->narration
            : ($voucher->narration ?? '');

        return [
            $voucher->voucher_date->format(TallyPrimeTemplates::voucherDateFormat()),
            $this->mapper->voucherTypeLabel($voucher->voucher_type, $settings),
            TallySpreadsheetSanitizer::cellString((string) $voucher->voucher_number),
            $ledgerName,
            TallySpreadsheetSanitizer::money((string) $line->debit_amount) ?: '',
            TallySpreadsheetSanitizer::money((string) $line->credit_amount) ?: '',
            TallySpreadsheetSanitizer::cellString((string) $narration),
            $billName,
            $billType,
            $billAmount,
            $line->costCentre !== null
                ? $this->mapper->costCentreName($line->costCentre, $settings)
                : '',
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: string|float}
     */
    private function billAllocation(
        AccountingVoucher $voucher,
        AccountingVoucherLine $line,
        ?GlLedger $ledger,
    ): array {
        if ($line->brokerInvoice !== null) {
            $name = $line->brokerInvoice->invoice_number
                ?? $line->brokerInvoice->manual_invoice_number
                ?? $voucher->voucher_number;

            $billAmount = max(
                TallySpreadsheetSanitizer::money((string) $line->debit_amount),
                TallySpreadsheetSanitizer::money((string) $line->credit_amount),
            );

            return [
                TallySpreadsheetSanitizer::cellString((string) $name),
                'Agst Ref',
                $billAmount > 0 ? $billAmount : '',
            ];
        }

        $partyLine = $ledger?->party_id !== null;
        $amount = max(
            TallySpreadsheetSanitizer::money((string) $line->debit_amount),
            TallySpreadsheetSanitizer::money((string) $line->credit_amount),
        );

        if (! $partyLine || $amount <= 0) {
            return ['', '', ''];
        }

        if (in_array($voucher->voucher_type, [AccountingVoucherType::Sales, AccountingVoucherType::Purchase, AccountingVoucherType::DebitNote, AccountingVoucherType::CreditNote], true)) {
            return [
                TallySpreadsheetSanitizer::cellString((string) $voucher->voucher_number),
                'New Ref',
                $amount,
            ];
        }

        return [
            '',
            'On Account',
            $amount,
        ];
    }
}
