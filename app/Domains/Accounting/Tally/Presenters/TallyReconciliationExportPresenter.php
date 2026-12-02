<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Tally\Presenters;

use App\Domains\Accounting\Tally\OfficeOpenXmlSpreadsheetWriter;
use App\Domains\Accounting\Tally\TallyPrimeTemplates;
use App\Domains\Accounting\Tally\TallySpreadsheetSanitizer;
use App\Domains\Accounting\Tally\TallyVoucherQuery;
use App\Models\AccountingVoucher;
use App\Models\TallyExportBatch;
use Illuminate\Support\Collection;

final class TallyReconciliationExportPresenter
{
    /**
     * @param  Collection<int, AccountingVoucher>  $vouchers
     * @param  array<string, array{fingerprint: string, exported: bool, imported: bool}>  $history
     * @return array{binary: string, count: int}
     */
    public function build(Collection $vouchers, array $history): array
    {
        $rows = [];
        foreach ($vouchers as $voucher) {
            $identity = $history[$voucher->id] ?? null;
            $fingerprint = $identity['fingerprint'] ?? TallyVoucherQuery::voucherFingerprint($voucher);
            $rows[] = [
                $voucher->id,
                $voucher->voucher_date->toDateString(),
                $voucher->voucher_type->label(),
                $voucher->voucher_number,
                TallySpreadsheetSanitizer::money((string) $voucher->total_debit),
                TallySpreadsheetSanitizer::money((string) $voucher->total_credit),
                (string) $voucher->lines->count(),
                $fingerprint,
                ($identity['exported'] ?? false) ? 'Yes' : 'No',
                ($identity['imported'] ?? false) ? 'Yes' : 'No',
                $voucher->status->value,
            ];
        }

        $writer = new OfficeOpenXmlSpreadsheetWriter;
        $writer->addSheet(
            TallyPrimeTemplates::WORKSHEET_RECONCILIATION,
            TallyPrimeTemplates::reconciliationColumns(),
            $rows,
        );

        return [
            'binary' => $writer->toBinary(),
            'count' => count($rows),
        ];
    }

    /**
     * @param  array<int, TallyExportBatch>|list<TallyExportBatch>  $batches
     * @return array<string, array{fingerprint: string, exported: bool, imported: bool}>
     */
    public static function historyIndex(array $batches): array
    {
        $index = [];

        foreach ($batches as $batch) {
            foreach ($batch->voucher_identities as $identity) {
                if (! is_array($identity)) {
                    continue;
                }

                $id = $identity['id'] ?? null;
                if (! is_string($id) || $id === '') {
                    continue;
                }

                $fingerprint = $identity['fingerprint'] ?? '';
                $importedAt = $identity['imported_at'] ?? null;

                $index[$id] = [
                    'fingerprint' => is_string($fingerprint) ? $fingerprint : '',
                    'exported' => true,
                    'imported' => is_string($importedAt) ? $importedAt !== '' : $importedAt !== null,
                ];
            }
        }

        return $index;
    }
}
