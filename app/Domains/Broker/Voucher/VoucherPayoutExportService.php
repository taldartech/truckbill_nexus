<?php

namespace App\Domains\Broker\Voucher;

use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Exceptions\BrokerAuthorizationException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Party;
use App\Models\TransporterVoucher;
use App\Models\User;
use App\Support\Export\SpreadsheetFormulaSanitizer;
use App\Support\Money\DecimalMoney;
use App\Support\Presentation\FreightAmountPresentation;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Bank payout CSV for Pending / In Progress bank-mode transporter vouchers.
 * Legacy reference: VoucherPaymentController::exportPayoutFile (read-only treasury file).
 */
final class VoucherPayoutExportService
{
    public function __construct(
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly ?CompanyCapabilityResolver $capabilities = null,
    ) {}

    /**
     * @param  array{
     *     status?: string|null,
     *     date_from?: string|null,
     *     date_to?: string|null,
     * }  $filters
     */
    public function streamCsv(
        Company $company,
        Branch $branch,
        User $actor,
        array $filters = [],
    ): StreamedResponse {
        $this->assertCanExport($actor, $company, $branch);

        $vouchers = $this->queryVouchers($company, $branch, $filters);
        $filename = 'bank_payout_'.$company->id.'_'.now()->format('Ymd_His').'.csv';

        return response()->streamDownload(function () use ($vouchers): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, [
                'Voucher No',
                'Payment Date',
                'Debit Account No',
                'Debit Bank',
                'Beneficiary Name',
                'Beneficiary Account / ID',
                'Amount',
                'Payment Mode',
                'LR No',
                'Truck No',
                'Transporter PAN',
                'Reference / UTR',
                'Status',
                'Narration / Remarks',
            ]);

            foreach ($vouchers as $voucher) {
                fputcsv($handle, $this->row($voucher));
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @param  array{
     *     status?: string|null,
     *     date_from?: string|null,
     *     date_to?: string|null,
     * }  $filters
     * @return Collection<int, TransporterVoucher>
     */
    private function queryVouchers(Company $company, Branch $branch, array $filters): Collection
    {
        $builder = TransporterVoucher::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->where('payment_mode', VoucherPaymentMode::Bank->value)
            ->with([
                'bankCashAccount',
                'transporter',
                'lorryHire.lorryReceipt',
                'lorryHire.vehicle',
            ])
            ->orderByDesc('voucher_date')
            ->orderByDesc('created_at');

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $builder->where('status', $status);
        } else {
            $builder->whereIn('status', [
                VoucherStatus::Pending->value,
                VoucherStatus::InProgress->value,
            ]);
        }

        if (filled($filters['date_from'] ?? null)) {
            $builder->whereDate('voucher_date', '>=', $filters['date_from']);
        }

        if (filled($filters['date_to'] ?? null)) {
            $builder->whereDate('voucher_date', '<=', $filters['date_to']);
        }

        return $builder->limit(5000)->get();
    }

    /**
     * @return list<string>
     */
    private function row(TransporterVoucher $voucher): array
    {
        $account = $voucher->bankCashAccount;
        $transporter = $voucher->transporter;
        $hire = $voucher->lorryHire;
        $lr = $hire !== null ? $hire->lorryReceipt : null;
        $lrNo = $lr !== null ? (string) $lr->lr_number : '-';
        $truckNo = $hire !== null && $hire->vehicle !== null
            ? (string) $hire->vehicle->registration_number
            : '-';
        $beneficiaryId = $this->beneficiaryId($transporter);
        $debitAcct = $account !== null
            ? (string) ($account->getAttributes()['account_number'] ?? '')
            : '';
        $debitBank = $account !== null
            ? (string) ($account->bank_name ?? $account->name)
            : '';
        $amount = DecimalMoney::normalize($voucher->amount, 2);
        $mode = $voucher->payment_mode->value;
        if (bccomp($amount, '200000', 2) !== -1 && $mode === VoucherPaymentMode::Bank->value) {
            $mode = 'RTGS';
        } elseif ($mode === VoucherPaymentMode::Bank->value) {
            $mode = 'NEFT';
        }

        $narration = trim((string) ($voucher->remark ?? ''));
        if ($narration === '') {
            $narration = "Freight payout LR {$lrNo} Truck {$truckNo}";
        }

        return [
            SpreadsheetFormulaSanitizer::neutralize((string) $voucher->voucher_number, preserveNumeric: false),
            SpreadsheetFormulaSanitizer::neutralize($voucher->voucher_date?->format('Y-m-d') ?? '', preserveNumeric: false),
            SpreadsheetFormulaSanitizer::neutralize($debitAcct, preserveNumeric: false),
            SpreadsheetFormulaSanitizer::neutralize($debitBank, preserveNumeric: false),
            SpreadsheetFormulaSanitizer::neutralize($transporter !== null ? (string) $transporter->name : 'Vendor', preserveNumeric: false),
            SpreadsheetFormulaSanitizer::neutralize($beneficiaryId, preserveNumeric: false),
            $amount,
            SpreadsheetFormulaSanitizer::neutralize(strtoupper($mode), preserveNumeric: false),
            SpreadsheetFormulaSanitizer::neutralize($lrNo, preserveNumeric: false),
            SpreadsheetFormulaSanitizer::neutralize($truckNo, preserveNumeric: false),
            SpreadsheetFormulaSanitizer::neutralize($transporter !== null ? (string) ($transporter->pan ?? '') : '', preserveNumeric: false),
            SpreadsheetFormulaSanitizer::neutralize((string) ($voucher->cash_reference ?? ''), preserveNumeric: false),
            SpreadsheetFormulaSanitizer::neutralize($voucher->status->value, preserveNumeric: false),
            SpreadsheetFormulaSanitizer::neutralize($narration, preserveNumeric: false),
        ];
    }

    private function beneficiaryId(?Party $transporter): string
    {
        if ($transporter === null) {
            return '';
        }

        foreach ([$transporter->bank_beneficiary_id, $transporter->bank_account_number] as $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function assertCanExport(User $actor, Company $company, Branch $branch): void
    {
        $capabilities = $this->capabilities ?? app(CompanyCapabilityResolver::class);
        if (! $capabilities->allowsRead($company, CompanyCapabilities::BROKER_VOUCHERS)) {
            throw new BrokerAuthorizationException('Broker module is not entitled for this company.');
        }

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_VOUCHER_VIEW, $company, $branch)
            || ! $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_EXPORT, $company, $branch)) {
            throw new BrokerAuthorizationException('Not authorized to export voucher payouts.');
        }

        if (! (new FreightAmountPresentation($this->authorizer))->viewerMaySeeFreight($actor, $company, $branch)) {
            throw new BrokerAuthorizationException('Not authorized to export monetary payout files under No-Freight restrictions.');
        }
    }
}
