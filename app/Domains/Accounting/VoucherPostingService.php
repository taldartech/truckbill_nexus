<?php

namespace App\Domains\Accounting;

use App\Domains\Accounting\Enums\AccountingPostingStatus;
use App\Domains\Accounting\Enums\AccountingVoucherStatus;
use App\Domains\Accounting\Enums\AccountingVoucherType;
use App\Domains\Accounting\Exceptions\AccountingDomainException;
use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Numbering\DocumentNumberAllocator;
use App\Domains\Numbering\DocumentNumberCatalog;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Exceptions\DocumentNumberConflictException;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\AccountingVoucherLine;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\CostCentre;
use App\Models\GlLedger;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Posts balanced, immutable accounting vouchers with source-event idempotency.
 */
final class VoucherPostingService
{
    public function __construct(
        private readonly AuditedTransaction $audited = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly AccountingPeriodService $periods = new AccountingPeriodService,
        private readonly SystemLedgerResolver $ledgers = new SystemLedgerResolver,
        private readonly DocumentNumberAllocator $numbers = new DocumentNumberAllocator,
    ) {}

    /**
     * @param  list<array{
     *     gl_ledger_id: string,
     *     debit_amount?: numeric-string|float|int|string|null,
     *     credit_amount?: numeric-string|float|int|string|null,
     *     narration?: string|null,
     *     branch_id?: string|null,
     *     broker_invoice_id?: string|null,
     *     reconciliation_date?: string|null,
     *     cost_centre_id?: string|null
     * }>  $lines
     * @param  array{
     *     voucher_type: AccountingVoucherType|string,
     *     voucher_date: CarbonImmutable|string,
     *     narration?: string|null,
     *     challan_bsr_code?: string|null,
     *     challan_serial_no?: string|null,
     *     challan_tender_date?: string|null,
     *     challan_head?: string|null,
     *     branch_id?: string|null,
     *     voucher_number?: string|null,
     *     source_type?: string|null,
     *     source_id?: string|null,
     *     posting_purpose?: string|null,
     * }  $header
     */
    public function postManual(
        Company $company,
        User $actor,
        array $header,
        array $lines,
        ?Branch $branch = null,
        bool $allowControlledCorrection = false,
    ): AccountingVoucher {
        if (! $allowControlledCorrection
            && ! app(CompanyCapabilityResolver::class)->allowsMutate($company, CompanyCapabilities::ACCOUNTING)) {
            throw new AccountingDomainException('Accounting add-on entitlement is required to post accounting vouchers.');
        }

        $type = $header['voucher_type'] instanceof AccountingVoucherType
            ? $header['voucher_type']
            : AccountingVoucherType::from((string) $header['voucher_type']);

        $date = $header['voucher_date'] instanceof CarbonImmutable
            ? $header['voucher_date']
            : CarbonImmutable::parse((string) $header['voucher_date'], 'Asia/Kolkata');

        $period = $this->periods->periodForDate($company, $date);
        $this->periods->assertOpenForPosting($period);

        $normalized = $this->normalizeLines($company, $lines);
        $sourceType = $header['source_type'] ?? null;
        $purpose = $header['posting_purpose'] ?? 'manual';
        if ($type === AccountingVoucherType::Receipt
            && ($sourceType === 'manual' || $sourceType === null)
            && $purpose === 'manual') {
            $normalized = $this->retargetUnallocatedCustomerReceiptCredits($company, $normalized);
        }

        [$totalDebit, $totalCredit] = $this->totals($normalized);
        if (bccomp($totalDebit, $totalCredit, 2) !== 0) {
            throw ValidationException::withMessages([
                'lines' => 'Accounting voucher debit and credit totals must balance.',
            ]);
        }
        if (bccomp($totalDebit, '0', 2) !== 1) {
            throw ValidationException::withMessages([
                'lines' => 'Accounting voucher must have a positive total amount.',
            ]);
        }

        $sourceId = $header['source_id'] ?? null;

        if (($sourceType === 'manual' || $sourceType === null) && $purpose === 'manual') {
            $debitLedgers = [];
            $creditLedgers = [];
            foreach ($normalized as $line) {
                if (bccomp($line['debit_amount'], '0', 2) === 1) {
                    $debitLedgers[] = $line['gl_ledger_id'];
                }
                if (bccomp($line['credit_amount'], '0', 2) === 1) {
                    $creditLedgers[] = $line['gl_ledger_id'];
                }
            }
            if (array_intersect($debitLedgers, $creditLedgers) !== []) {
                throw ValidationException::withMessages([
                    'lines' => 'Debit and Credit ledgers cannot be identical.',
                ]);
            }
        }

        if (is_string($sourceType) && $sourceType !== '' && is_string($sourceId) && $sourceId !== '') {
            $existing = AccountingPostingLink::query()
                ->where('company_id', $company->id)
                ->where('source_type', $sourceType)
                ->where('source_id', $sourceId)
                ->where('posting_purpose', $purpose)
                ->where('status', AccountingPostingStatus::Posted->value)
                ->first();
            if ($existing?->accounting_voucher_id) {
                $voucher = AccountingVoucher::query()->find($existing->accounting_voucher_id);
                if ($voucher !== null) {
                    return $voucher->load('lines');
                }
            }
        }

        $branchId = $header['branch_id'] ?? $branch?->id;

        try {
            return $this->audited->run(function () use (
                $company,
                $actor,
                $type,
                $date,
                $period,
                $normalized,
                $totalDebit,
                $totalCredit,
                $header,
                $sourceType,
                $sourceId,
                $purpose,
                $branchId,
            ): AccountingVoucher {
                return $this->withTenant($company, $branchId, function () use (
                    $company,
                    $actor,
                    $type,
                    $date,
                    $period,
                    $normalized,
                    $totalDebit,
                    $totalCredit,
                    $header,
                    $sourceType,
                    $sourceId,
                    $purpose,
                    $branchId,
                ): AccountingVoucher {
                    $number = trim((string) ($header['voucher_number'] ?? ''));
                    $documentType = DocumentNumberCatalog::accountingType($type);
                    if ($number === '') {
                        try {
                            $number = $this->numbers->allocateNext(
                                companyId: $company->id,
                                documentType: $documentType,
                                scopeType: DocumentNumberScopeType::Company,
                                branchId: $branchId,
                                documentDate: $date->toDateString(),
                            )['number'];
                        } catch (DocumentNumberConflictException $e) {
                            throw ValidationException::withMessages([
                                'voucher_number' => $e->getMessage(),
                            ]);
                        }
                    } elseif (AccountingVoucher::query()
                        ->where('company_id', $company->id)
                        ->where('voucher_number', $number)
                        ->whereNull('deleted_at')
                        ->exists()) {
                        throw ValidationException::withMessages([
                            'voucher_number' => "Voucher number {$number} already exists.",
                        ]);
                    } else {
                        try {
                            $this->numbers->allocateManual(
                                companyId: $company->id,
                                documentType: $documentType,
                                scopeType: DocumentNumberScopeType::Company,
                                number: $number,
                                branchId: $branchId,
                            );
                        } catch (DocumentNumberConflictException) {
                            throw ValidationException::withMessages([
                                'voucher_number' => "Voucher number {$number} already exists.",
                            ]);
                        }
                    }

                    $voucher = AccountingVoucher::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'branch_id' => $branchId,
                        'accounting_period_id' => $period->id,
                        'voucher_type' => $type,
                        'voucher_number' => $number,
                        'voucher_date' => $date->toDateString(),
                        'status' => AccountingVoucherStatus::Posted,
                        'narration' => $header['narration'] ?? null,
                        'challan_bsr_code' => filled($header['challan_bsr_code'] ?? null) ? trim((string) $header['challan_bsr_code']) : null,
                        'challan_serial_no' => filled($header['challan_serial_no'] ?? null) ? trim((string) $header['challan_serial_no']) : null,
                        'challan_tender_date' => filled($header['challan_tender_date'] ?? null)
                            ? CarbonImmutable::parse((string) $header['challan_tender_date'])->toDateString()
                            : null,
                        'challan_head' => filled($header['challan_head'] ?? null) ? trim((string) $header['challan_head']) : null,
                        'total_debit' => $totalDebit,
                        'total_credit' => $totalCredit,
                        'posted_at' => now(),
                        'posted_by_user_id' => $actor->id,
                        'created_by_user_id' => $actor->id,
                    ]);

                    foreach ($normalized as $index => $line) {
                        AccountingVoucherLine::query()->create([
                            'id' => (string) Str::uuid(),
                            'company_id' => $company->id,
                            'accounting_voucher_id' => $voucher->id,
                            'gl_ledger_id' => $line['gl_ledger_id'],
                            'broker_invoice_id' => $line['broker_invoice_id'],
                            'branch_id' => $line['branch_id'] ?? $branchId,
                            'cost_centre_id' => $line['cost_centre_id'] ?? null,
                            'line_no' => $index + 1,
                            'debit_amount' => $line['debit_amount'],
                            'credit_amount' => $line['credit_amount'],
                            'narration' => $line['narration'],
                            'reconciliation_date' => $line['reconciliation_date'],
                        ]);

                        if ($line['broker_invoice_id'] !== null && bccomp($line['credit_amount'], '0', 2) === 1 && $purpose === 'manual') {
                            $this->applyInvoiceAllocation(
                                company: $company,
                                invoiceId: $line['broker_invoice_id'],
                                creditAmount: $line['credit_amount'],
                                voucherNumber: $voucher->voucher_number,
                            );
                        }
                    }

                    if (is_string($sourceType) && $sourceType !== '' && is_string($sourceId) && $sourceId !== '') {
                        $existingLink = AccountingPostingLink::query()
                            ->where('company_id', $company->id)
                            ->where('source_type', $sourceType)
                            ->where('source_id', $sourceId)
                            ->where('posting_purpose', $purpose)
                            ->first();

                        if ($existingLink !== null && $existingLink->status === AccountingPostingStatus::Reversed) {
                            $existingLink->forceFill([
                                'accounting_voucher_id' => $voucher->id,
                                'status' => AccountingPostingStatus::Posted,
                                'failure_message' => null,
                            ])->save();
                        } else {
                            AccountingPostingLink::query()->create([
                                'id' => (string) Str::uuid(),
                                'company_id' => $company->id,
                                'source_type' => $sourceType,
                                'source_id' => $sourceId,
                                'posting_purpose' => $purpose,
                                'accounting_voucher_id' => $voucher->id,
                                'status' => AccountingPostingStatus::Posted,
                            ]);
                        }
                    }

                    $this->audit->write(
                        AuditAction::Created,
                        AccountingVoucher::class,
                        $voucher->id,
                        remark: null,
                        before: null,
                        after: [
                            'voucher_number' => $voucher->voucher_number,
                            'voucher_type' => $type->value,
                            'total_debit' => $totalDebit,
                            'total_credit' => $totalCredit,
                            'status' => AccountingVoucherStatus::Posted->value,
                        ],
                    );

                    return $voucher->load('lines');
                });
            });
        } catch (UniqueConstraintViolationException $e) {
            if (is_string($sourceType) && $sourceType !== '' && is_string($sourceId) && $sourceId !== '') {
                $link = AccountingPostingLink::query()
                    ->where('company_id', $company->id)
                    ->where('source_type', $sourceType)
                    ->where('source_id', $sourceId)
                    ->where('posting_purpose', $purpose)
                    ->first();
                if ($link?->accounting_voucher_id) {
                    $voucher = AccountingVoucher::query()->find($link->accounting_voucher_id);
                    if ($voucher !== null) {
                        return $voucher->load('lines');
                    }
                }
            }

            throw new AccountingDomainException('Unable to post accounting voucher due to a uniqueness conflict.', 0, $e);
        }
    }

    public function reverse(
        AccountingVoucher $voucher,
        User $actor,
        string $remark,
        bool $allowControlledCorrection = false,
    ): AccountingVoucher {
        if ($voucher->reversal_of_voucher_id !== null) {
            throw new AccountingDomainException('Cannot reverse an existing reversal voucher.');
        }

        if ($voucher->status === AccountingVoucherStatus::Reversed) {
            throw new AccountingDomainException('This voucher has already been reversed.');
        }

        if ($voucher->status !== AccountingVoucherStatus::Posted) {
            throw new AccountingDomainException('Only posted vouchers can be reversed.');
        }

        $company = Company::query()->findOrFail($voucher->company_id);
        if (! $allowControlledCorrection
            && ! app(CompanyCapabilityResolver::class)->allowsMutate($company, CompanyCapabilities::ACCOUNTING)) {
            throw new AccountingDomainException('Accounting add-on entitlement is required to reverse accounting vouchers.');
        }

        $voucher->loadMissing('lines');
        $period = $this->periods->periodForDate(
            $company,
            $voucher->voucher_date->toDateString(),
        );
        $this->periods->assertOpenForPosting($period);

        $reversalLines = $voucher->lines->map(fn (AccountingVoucherLine $line): array => [
            'gl_ledger_id' => $line->gl_ledger_id,
            'broker_invoice_id' => $line->broker_invoice_id,
            'debit_amount' => $this->money($line->credit_amount, 'debit_amount'),
            'credit_amount' => $this->money($line->debit_amount, 'credit_amount'),
            'narration' => 'Reversal of '.$voucher->voucher_number,
            'branch_id' => $line->branch_id,
        ])->values()->all();

        $reversalLines = array_values($reversalLines);

        $reversal = $this->postManual(
            $company,
            $actor,
            [
                'voucher_type' => AccountingVoucherType::Journal,
                'voucher_date' => $voucher->voucher_date->toDateString(),
                'narration' => $remark,
                'branch_id' => $voucher->branch_id,
                'source_type' => 'accounting.voucher.reversal',
                'source_id' => $voucher->id,
                'posting_purpose' => 'reversal',
            ],
            $reversalLines,
            allowControlledCorrection: $allowControlledCorrection,
        );

        return $this->audited->run(function () use ($voucher, $reversal, $remark, $company): AccountingVoucher {
            return $this->withTenant($company, $voucher->branch_id, function () use ($company, $voucher, $reversal, $remark): AccountingVoucher {
                $reversal->forceFill([
                    'reversal_of_voucher_id' => $voucher->id,
                ])->save();

                foreach ($voucher->lines as $line) {
                    $creditAmount = $line->credit_amount;
                    if ($line->broker_invoice_id !== null && bccomp($creditAmount, '0', 2) === 1) {
                        $this->restoreInvoiceAllocation(
                            $company,
                            $line->broker_invoice_id,
                            $creditAmount,
                            $voucher->voucher_number,
                        );
                    }
                }

                $before = $voucher->toArray();
                $voucher->forceFill([
                    'status' => AccountingVoucherStatus::Reversed,
                ])->save();

                $this->audit->write(
                    AuditAction::Updated,
                    AccountingVoucher::class,
                    $voucher->id,
                    remark: $remark,
                    before: $before,
                    after: $voucher->fresh()?->toArray(),
                );

                return $reversal->fresh(['lines']);
            });
        });
    }

    private function withTenant(Company $company, ?string $branchId, callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::inject(new TenantContext(
            companyId: $company->id,
            branchId: $branchId,
            ownerId: (string) $company->owner_user_id,
            isInternal: false,
            isOwnerScope: false,
        ));

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::inject($previous);
            }
        }
    }

    /**
     * An on-account customer receipt is a liability, not a reduction of receivables.
     * Invoice-allocated credits stay on Customer Receivables. Operational invoice
     * payments are already allocated and use a different posting purpose, so they
     * are left unchanged. Set-off of an existing advance against a later invoice is
     * an explicit voucher (debit Customer Advances, credit Customer Receivables
     * against the bill) so the same cash is never counted in both ledgers.
     * Transporter and driver advances are separate ledgers and are not retargeted.
     *
     * @param  list<array{
     *     gl_ledger_id: string,
     *     debit_amount: numeric-string,
     *     credit_amount: numeric-string,
     *     narration: string|null,
     *     branch_id: string|null,
     *     broker_invoice_id: string|null,
     *     cost_centre_id: string|null,
     *     reconciliation_date: string|null
     * }>  $lines
     * @return list<array{
     *     gl_ledger_id: string,
     *     debit_amount: numeric-string,
     *     credit_amount: numeric-string,
     *     narration: string|null,
     *     branch_id: string|null,
     *     broker_invoice_id: string|null,
     *     cost_centre_id: string|null,
     *     reconciliation_date: string|null
     * }>
     */
    private function retargetUnallocatedCustomerReceiptCredits(Company $company, array $lines): array
    {
        $ledgerIds = [];
        foreach ($lines as $line) {
            if (bccomp($line['credit_amount'], '0', 2) === 1 && $line['broker_invoice_id'] === null) {
                $ledgerIds[] = $line['gl_ledger_id'];
            }
        }
        if ($ledgerIds === []) {
            return $lines;
        }

        $ledgers = GlLedger::query()
            ->where('company_id', $company->id)
            ->whereIn('id', array_values(array_unique($ledgerIds)))
            ->with('accountGroup:id,name')
            ->get()
            ->keyBy('id');

        $advancesId = null;
        foreach ($lines as $index => $line) {
            if (bccomp($line['credit_amount'], '0', 2) !== 1 || $line['broker_invoice_id'] !== null) {
                continue;
            }

            $ledger = $ledgers->get($line['gl_ledger_id']);
            if (! $ledger instanceof GlLedger || ! $this->isCustomerReceivableLedger($ledger)) {
                continue;
            }

            $advancesId ??= $this->ledgers->requireByName($company, 'Customer Advances')->id;
            if ($line['gl_ledger_id'] === $advancesId) {
                continue;
            }

            $lines[$index]['gl_ledger_id'] = $advancesId;
            if (! filled($lines[$index]['narration'])) {
                $lines[$index]['narration'] = 'Customer advance (on account)';
            }
        }

        return $lines;
    }

    private function isCustomerReceivableLedger(GlLedger $ledger): bool
    {
        if ($ledger->name === 'Customer Receivables') {
            return true;
        }

        return $ledger->accountGroup?->name === 'Sundry Debtors';
    }

    /**
     * @param  list<array{
     *     gl_ledger_id: string,
     *     debit_amount?: numeric-string|float|int|string|null,
     *     credit_amount?: numeric-string|float|int|string|null,
     *     narration?: string|null,
     *     branch_id?: string|null,
     *     broker_invoice_id?: string|null,
     *     cost_centre_id?: string|null,
     *     reconciliation_date?: string|null
     * }>  $lines
     * @return list<array{
     *     gl_ledger_id: string,
     *     debit_amount: numeric-string,
     *     credit_amount: numeric-string,
     *     narration: string|null,
     *     branch_id: string|null,
     *     broker_invoice_id: string|null,
     *     cost_centre_id: string|null,
     *     reconciliation_date: string|null
     * }>
     */
    private function normalizeLines(Company $company, array $lines): array
    {
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'At least two accounting lines are required.']);
        }

        $normalized = [];
        foreach ($lines as $index => $line) {
            $ledgerId = (string) $line['gl_ledger_id'];
            $ledger = GlLedger::query()
                ->where('company_id', $company->id)
                ->whereKey($ledgerId)
                ->whereNull('deleted_at')
                ->where('is_active', true)
                ->first();
            if ($ledger === null) {
                throw ValidationException::withMessages([
                    "lines.{$index}.gl_ledger_id" => 'Ledger not found for this company.',
                ]);
            }

            $debit = $this->money($line['debit_amount'] ?? 0, "lines.{$index}.debit_amount");
            $credit = $this->money($line['credit_amount'] ?? 0, "lines.{$index}.credit_amount");

            if (bccomp($debit, '0', 2) === 1 && bccomp($credit, '0', 2) === 1) {
                throw ValidationException::withMessages([
                    "lines.{$index}" => 'A line cannot have both debit and credit amounts.',
                ]);
            }
            if (bccomp($debit, '0', 2) !== 1 && bccomp($credit, '0', 2) !== 1) {
                throw ValidationException::withMessages([
                    "lines.{$index}" => 'A line must have either a debit or a credit amount.',
                ]);
            }

            $brokerInvoiceId = filled($line['broker_invoice_id'] ?? null)
                ? trim((string) $line['broker_invoice_id'])
                : null;
            if ($brokerInvoiceId !== null) {
                $exists = BrokerInvoice::query()
                    ->where('company_id', $company->id)
                    ->whereKey($brokerInvoiceId)
                    ->whereNull('deleted_at')
                    ->exists();
                if (! $exists) {
                    throw ValidationException::withMessages([
                        "lines.{$index}.broker_invoice_id" => 'Selected invoice does not belong to this company.',
                    ]);
                }
            }

            $costCentreId = filled($line['cost_centre_id'] ?? null)
                ? trim((string) $line['cost_centre_id'])
                : null;
            if ($costCentreId !== null) {
                $centreExists = CostCentre::query()
                    ->where('company_id', $company->id)
                    ->whereKey($costCentreId)
                    ->whereNull('deleted_at')
                    ->where('is_active', true)
                    ->exists();
                if (! $centreExists) {
                    throw ValidationException::withMessages([
                        "lines.{$index}.cost_centre_id" => 'Cost Centre was not found for this company.',
                    ]);
                }
            }

            $reconciliationDate = filled($line['reconciliation_date'] ?? null)
                ? CarbonImmutable::parse((string) $line['reconciliation_date'])->toDateString()
                : null;

            $normalized[] = [
                'gl_ledger_id' => $ledger->id,
                'debit_amount' => $debit,
                'credit_amount' => $credit,
                'narration' => isset($line['narration']) ? trim((string) $line['narration']) : null,
                'branch_id' => $line['branch_id'] ?? null,
                'broker_invoice_id' => $brokerInvoiceId,
                'cost_centre_id' => $costCentreId,
                'reconciliation_date' => $reconciliationDate,
            ];
        }

        if (count($normalized) < 2) {
            throw ValidationException::withMessages(['lines' => 'At least two accounting lines are required.']);
        }

        return $normalized;
    }

    /**
     * @param  numeric-string  $creditAmount
     */
    private function applyInvoiceAllocation(
        Company $company,
        string $invoiceId,
        string $creditAmount,
        string $voucherNumber,
    ): void {
        $invoice = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->whereKey($invoiceId)
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->firstOrFail();

        if ($invoice->status === BrokerInvoiceStatus::Cancelled) {
            throw ValidationException::withMessages([
                'lines' => 'Cannot allocate an accounting voucher against a cancelled invoice.',
            ]);
        }

        $balanceDue = number_format((float) $invoice->balance_due, 2, '.', '');
        if (bccomp($creditAmount, $balanceDue, 2) === 1) {
            throw ValidationException::withMessages([
                'lines' => 'Voucher allocation exceeds remaining balance due on invoice '.$invoice->invoice_number.'.',
            ]);
        }

        $newBalance = bcsub($balanceDue, $creditAmount, 2);
        $before = $invoice->toArray();

        $invoice->forceFill([
            'balance_due' => $newBalance,
            'payment_status' => bccomp($newBalance, '0', 2) === 0
                ? BrokerInvoicePaymentStatus::Paid->value
                : BrokerInvoicePaymentStatus::Partial->value,
            'status' => bccomp($newBalance, '0', 2) === 0
                ? BrokerInvoiceStatus::Paid
                : BrokerInvoiceStatus::Issued,
        ])->save();

        $this->audit->write(
            AuditAction::Updated,
            BrokerInvoice::class,
            $invoice->id,
            remark: 'Allocated via Accounting Voucher '.$voucherNumber,
            before: $before,
            after: $invoice->fresh()?->toArray(),
        );
    }

    /**
     * @param  numeric-string  $creditAmount
     */
    private function restoreInvoiceAllocation(
        Company $company,
        string $invoiceId,
        string $creditAmount,
        string $voucherNumber,
    ): void {
        $invoice = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->whereKey($invoiceId)
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->first();
        if ($invoice === null || $invoice->status === BrokerInvoiceStatus::Cancelled) {
            return;
        }

        $currentBalance = number_format((float) $invoice->balance_due, 2, '.', '');
        $invoiceTotal = number_format((float) $invoice->invoice_total, 2, '.', '');
        $restored = bcadd($currentBalance, $creditAmount, 2);
        if (bccomp($restored, $invoiceTotal, 2) === 1) {
            $restored = $invoiceTotal;
        }

        $before = $invoice->toArray();
        $invoice->forceFill([
            'balance_due' => $restored,
            'payment_status' => bccomp($restored, $invoiceTotal, 2) === 0
                ? BrokerInvoicePaymentStatus::Unpaid->value
                : BrokerInvoicePaymentStatus::Partial->value,
            'status' => BrokerInvoiceStatus::Issued,
        ])->save();

        $this->audit->write(
            AuditAction::Updated,
            BrokerInvoice::class,
            $invoice->id,
            remark: 'Reversed allocation from Accounting Voucher '.$voucherNumber,
            before: $before,
            after: $invoice->fresh()?->toArray(),
        );
    }

    /**
     * @param  list<array{debit_amount: numeric-string, credit_amount: numeric-string}>  $lines
     * @return array{0: numeric-string, 1: numeric-string}
     */
    private function totals(array $lines): array
    {
        $debit = '0.00';
        $credit = '0.00';
        foreach ($lines as $line) {
            $debit = bcadd($debit, $line['debit_amount'], 2);
            $credit = bcadd($credit, $line['credit_amount'], 2);
        }

        return [$debit, $credit];
    }

    /**
     * @return numeric-string
     */
    private function money(mixed $value, string $field): string
    {
        if ($value === null || $value === '') {
            return '0.00';
        }
        if (! is_numeric($value)) {
            throw ValidationException::withMessages([$field => 'A valid amount is required.']);
        }

        return number_format((float) $value, 2, '.', '');
    }
}
