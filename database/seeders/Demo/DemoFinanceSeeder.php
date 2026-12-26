<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Accounting\Enums\AccountingVoucherType;
use App\Domains\Accounting\Exceptions\AccountingDomainException;
use App\Domains\Accounting\OpeningBalanceService;
use App\Domains\Accounting\VoucherPostingService;
use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Exceptions\BrokerDomainException;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Models\AccountingVoucher;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoicePayment;
use App\Models\Company;
use App\Models\GlLedger;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;

class DemoFinanceSeeder extends Seeder
{
    /**
     * @param  array<string, mixed>  $masterContext
     * @param  array<string, mixed>  $operationalRecords
     * @return array<string, mixed>
     */
    public function run(array $masterContext = [], array $operationalRecords = []): array
    {
        return $this->seed($masterContext, $operationalRecords);
    }

    /**
     * Deterministically seed broker invoices (single, multi-bilty, partial, cancelled),
     * payments across all ageing buckets (Not Due, Due Today, 1-30d, 31-60d, 61-90d, 90+d),
     * and opening/voucher accounting entries.
     *
     * @param  array<string, mixed>  $masterContext
     * @param  array<string, mixed>  $operationalRecords
     * @return array{
     *     invoices: array<string, BrokerInvoice>,
     *     payments: list<BrokerInvoicePayment>,
     *     vouchers: array<string, AccountingVoucher>,
     * }
     */
    public function seed(array $masterContext, array $operationalRecords = []): array
    {
        if (isset($masterContext['companies']) && is_array($masterContext['companies'])) {
            $allInvoices = [];
            $allPayments = [];
            $allVouchers = [];

            foreach ($masterContext['companies'] as $companyKey => $company) {
                if (! $company instanceof Company) {
                    continue;
                }

                $branches = $masterContext['branches'][$companyKey] ?? [];
                $branch = is_array($branches) ? ($branches[0] ?? null) : $branches;
                if (! $branch instanceof Branch) {
                    $branch = Branch::query()->where('company_id', $company->id)->whereNull('deleted_at')->first();
                }
                if (! $branch instanceof Branch) {
                    continue;
                }

                $actor = User::query()->whereKey($company->owner_user_id)->first();
                if (! $actor instanceof User) {
                    continue;
                }

                $masters = $masterContext['masters'] ?? [];
                $customers = $masters['customers'][$companyKey] ?? [];
                $billingCustomer = is_array($customers) ? ($customers[0] ?? null) : null;

                $bankAccounts = $masters['bank_accounts'][$companyKey] ?? [];
                $bankAccount = null;
                $cashAccount = null;
                if (is_array($bankAccounts)) {
                    foreach ($bankAccounts as $acc) {
                        if ($acc instanceof BankCashAccount) {
                            if ($acc->account_kind === 'bank' && $bankAccount === null) {
                                $bankAccount = $acc;
                            } elseif ($acc->account_kind === 'cash' && $cashAccount === null) {
                                $cashAccount = $acc;
                            }
                        }
                    }
                }

                $result = $this->seedForCompany(
                    $company,
                    $branch,
                    $actor,
                    $billingCustomer instanceof Party ? $billingCustomer : null,
                    $bankAccount,
                    $cashAccount,
                    $operationalRecords,
                );

                $allInvoices[$companyKey] = $result['invoices'];
                $allPayments = array_merge($allPayments, $result['payments']);
                $allVouchers[$companyKey] = $result['vouchers'];
            }

            return [
                'invoices' => $allInvoices,
                'payments' => $allPayments,
                'vouchers' => $allVouchers,
            ];
        }

        $company = $masterContext['company'];
        $branch = $masterContext['branch'];
        $actor = $masterContext['actor'] ?? $masterContext['owner'];
        $billingCustomer = $masterContext['billing_customer'] ?? $masterContext['customer'] ?? null;
        $bankAccount = $masterContext['bank_account'] ?? null;
        $cashAccount = $masterContext['cash_account'] ?? null;

        assert($company instanceof Company);
        assert($branch instanceof Branch);
        assert($actor instanceof User);

        return $this->seedForCompany(
            $company,
            $branch,
            $actor,
            $billingCustomer instanceof Party ? $billingCustomer : null,
            $bankAccount instanceof BankCashAccount ? $bankAccount : null,
            $cashAccount instanceof BankCashAccount ? $cashAccount : null,
            $operationalRecords,
        );
    }

    /**
     * @param  array<string, mixed>  $operationalRecords
     * @return array{
     *     invoices: array<string, BrokerInvoice>,
     *     payments: list<BrokerInvoicePayment>,
     *     vouchers: array<string, AccountingVoucher>,
     * }
     */
    private function seedForCompany(
        Company $company,
        Branch $branch,
        User $actor,
        ?Party $billingCustomer,
        ?BankCashAccount $bankAccount,
        ?BankCashAccount $cashAccount,
        array $operationalRecords = [],
    ): array {

        if (! $billingCustomer instanceof Party) {
            $billingCustomer = Party::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->orderBy('created_at')
                ->firstOrFail();
        }

        if (! $bankAccount instanceof BankCashAccount) {
            $bankAccount = BankCashAccount::query()
                ->where('company_id', $company->id)
                ->where('account_kind', 'bank')
                ->whereNull('deleted_at')
                ->first();
        }

        if (! $cashAccount instanceof BankCashAccount) {
            $cashAccount = BankCashAccount::query()
                ->where('company_id', $company->id)
                ->where('account_kind', 'cash')
                ->whereNull('deleted_at')
                ->first();
        }

        $eligibleLrs = $this->resolveEligibleLorryReceipts($company, $branch, $billingCustomer, $operationalRecords);
        $today = CarbonImmutable::now('Asia/Kolkata')->startOfDay();

        $invoiceService = app(BrokerInvoiceService::class);
        $invoices = [];
        $payments = [];

        try {
            // 1. Single-bilty invoice (fully paid)
        $invoices['single'] = $this->ensureInvoice(
            $invoiceService,
            $company,
            $branch,
            $actor,
            $billingCustomer,
            'DEMO-INV-SINGLE-01',
            $eligibleLrs->splice(0, 1)->all(),
            $today->subDays(20),
            $today->addDays(10),
            'Demo single-bilty invoice (settled)',
        );
        if ($invoices['single'] !== null && bccomp((string) $invoices['single']->balance_due, '0', 2) === 1) {
            $payments[] = $invoiceService->recordPayment($invoices['single'], $actor, [
                'amount_received' => (string) $invoices['single']->balance_due,
                'payment_date' => $today->subDays(10)->toDateString(),
                'payment_mode' => 'bank_transfer',
                'reference_number' => 'DEMO-UTR-SINGLE-01',
                'bank_cash_account_id' => $bankAccount?->id,
                'remark' => 'Full settlement for single-bilty invoice',
            ]);
            $invoices['single']->refresh();
        }

        // 2. Multi-bilty invoice (2+ LRs if available)
        $multiLrs = $eligibleLrs->splice(0, 2)->all();
        $invoices['multi_bilty'] = $this->ensureInvoice(
            $invoiceService,
            $company,
            $branch,
            $actor,
            $billingCustomer,
            'DEMO-INV-MULTI-01',
            $multiLrs,
            $today->subDays(12),
            $today->addDays(18),
            'Demo multi-bilty consolidated invoice',
        );

        // 3. Partial-payment invoice (with TDS & deduction)
        $invoices['partial'] = $this->ensureInvoice(
            $invoiceService,
            $company,
            $branch,
            $actor,
            $billingCustomer,
            'DEMO-INV-PARTIAL-01',
            $eligibleLrs->splice(0, 1)->all(),
            $today->subDays(25),
            $today->addDays(5),
            'Demo partial-payment invoice with TDS and deduction',
        );
        if ($invoices['partial'] !== null && (int) $invoices['partial']->payments()->count() === 0) {
            $balance = (string) $invoices['partial']->balance_due;
            if (bccomp($balance, '100.00', 2) === 1) {
                $partAmount = bcmul($balance, '0.40', 2);
                $tdsAmount = bcmul($balance, '0.02', 2);
                $deductionAmount = '50.00';
                $payments[] = $invoiceService->recordPayment($invoices['partial'], $actor, [
                    'amount_received' => $partAmount,
                    'tds_amount' => $tdsAmount,
                    'deduction_amount' => $deductionAmount,
                    'deduction_reason' => 'Demo short-delivery adjustment',
                    'payment_date' => $today->subDays(8)->toDateString(),
                    'payment_mode' => 'cheque',
                    'reference_number' => 'DEMO-CHQ-PART-01',
                    'bank_cash_account_id' => $bankAccount?->id,
                    'remark' => 'Partial receipt with TDS and deduction',
                ]);
                $invoices['partial']->refresh();
            }
        }

        // 4. Cancelled invoice
        $invoices['cancelled'] = $this->ensureInvoice(
            $invoiceService,
            $company,
            $branch,
            $actor,
            $billingCustomer,
            'DEMO-INV-CANCEL-01',
            $eligibleLrs->splice(0, 1)->all(),
            $today->subDays(14),
            $today->addDays(16),
            'Demo cancelled invoice',
        );
        if ($invoices['cancelled'] !== null && $invoices['cancelled']->status !== BrokerInvoiceStatus::Cancelled) {
            $invoices['cancelled'] = $invoiceService->cancel(
                $invoices['cancelled'],
                $actor,
                'Demo cancellation for audit & void reporting',
            );
        }

        // 5. Ageing-bucket invoices (Not Due, Due Today, 1-30d, 31-60d, 61-90d, 90+d)
        $ageingSpecs = [
            'age_not_due' => [
                'number' => 'DEMO-INV-AGE-NOTDUE',
                'invoice_date' => $today->subDays(5),
                'due_date' => $today->addDays(25),
                'remark' => 'Ageing bucket: Not Due',
                'pay_fraction' => '0.25',
            ],
            'age_due_today' => [
                'number' => 'DEMO-INV-AGE-TODAY',
                'invoice_date' => $today->subDays(30),
                'due_date' => $today,
                'remark' => 'Ageing bucket: Due Today',
                'pay_fraction' => '0.20',
            ],
            'age_1_30' => [
                'number' => 'DEMO-INV-AGE-1-30',
                'invoice_date' => $today->subDays(15),
                'due_date' => $today->subDays(5),
                'remark' => 'Ageing bucket: 1-30 days',
                'pay_fraction' => '0.30',
            ],
            'age_31_60' => [
                'number' => 'DEMO-INV-AGE-31-60',
                'invoice_date' => $today->subDays(46),
                'due_date' => $today->subDays(16),
                'remark' => 'Ageing bucket: 31-60 days (MSME >45d)',
                'pay_fraction' => '0.15',
            ],
            'age_61_90' => [
                'number' => 'DEMO-INV-AGE-61-90',
                'invoice_date' => $today->subDays(75),
                'due_date' => $today->subDays(45),
                'remark' => 'Ageing bucket: 61-90 days',
                'pay_fraction' => '0.10',
            ],
            'age_90_plus' => [
                'number' => 'DEMO-INV-AGE-90P',
                'invoice_date' => $today->subDays(105),
                'due_date' => $today->subDays(75),
                'remark' => 'Ageing bucket: 90+ days',
                'pay_fraction' => '0.00',
            ],
        ];

        foreach ($ageingSpecs as $key => $spec) {
            $inv = $this->ensureInvoice(
                $invoiceService,
                $company,
                $branch,
                $actor,
                $billingCustomer,
                $spec['number'],
                $eligibleLrs->splice(0, 1)->all(),
                $spec['invoice_date'],
                $spec['due_date'],
                $spec['remark'],
            );
            $invoices[$key] = $inv;

            if ($inv !== null
                && bccomp($spec['pay_fraction'], '0.00', 2) === 1
                && (int) $inv->payments()->count() === 0
                && bccomp((string) $inv->balance_due, '10.00', 2) === 1) {
                $part = bcmul((string) $inv->balance_due, $spec['pay_fraction'], 2);
                if (bccomp($part, '0.00', 2) === 1) {
                    $payments[] = $invoiceService->recordPayment($inv, $actor, [
                        'amount_received' => $part,
                        'payment_date' => $today->subDays(2)->toDateString(),
                        'payment_mode' => $cashAccount !== null ? 'cash' : 'bank_transfer',
                        'reference_number' => 'DEMO-PAY-'.strtoupper($key),
                        'bank_cash_account_id' => $cashAccount?->id ?? $bankAccount?->id,
                        'remark' => 'Partial payment in '.$spec['remark'],
                    ]);
                    $inv->refresh();
                }
            }
        }
        } catch (BrokerDomainException) {
            // Company is not entitled to the Broker module; skip broker invoices/payments cleanly.
        }

        $vouchers = $this->seedAccountingEntries($company, $branch, $actor, $today);

        return [
            'invoices' => array_filter($invoices),
            'payments' => $payments,
            'vouchers' => $vouchers,
        ];
    }

    /**
     * @param  array<string, mixed>  $operationalRecords
     * @return Collection<int, LorryReceipt>
     */
    private function resolveEligibleLorryReceipts(
        Company $company,
        Branch $branch,
        Party $billingCustomer,
        array $operationalRecords,
    ): Collection {
        $provided = collect($operationalRecords['lorry_receipts'] ?? [])
            ->filter(fn ($lr): bool => $lr instanceof LorryReceipt);

        if ($provided->isNotEmpty()) {
            return $provided->values();
        }

        return LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('billing_customer_party_id', $billingCustomer->id)
            ->whereNull('deleted_at')
            ->whereNotExists(function ($query) use ($company): void {
                $query->selectRaw('1')
                    ->from('broker_invoice_lines')
                    ->whereColumn('broker_invoice_lines.lorry_receipt_id', 'lorry_receipts.id')
                    ->where('broker_invoice_lines.company_id', $company->id)
                    ->whereNull('broker_invoice_lines.deleted_at');
            })
            ->orderBy('created_at')
            ->get();
    }

    /**
     * @param  list<LorryReceipt>  $lorryReceipts
     */
    private function ensureInvoice(
        BrokerInvoiceService $invoiceService,
        Company $company,
        Branch $branch,
        User $actor,
        Party $billingCustomer,
        string $manualNumber,
        array $lorryReceipts,
        CarbonImmutable $invoiceDate,
        CarbonImmutable $dueDate,
        string $remark,
    ): ?BrokerInvoice {
        $existing = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->where('manual_invoice_number', $manualNumber)
            ->whereNull('deleted_at')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        if ($lorryReceipts === []) {
            return null;
        }

        return $invoiceService->createInvoice($company, $branch, $actor, [
            'billing_customer_party_id' => $billingCustomer->id,
            'lorry_receipt_ids' => array_map(static fn (LorryReceipt $lr): string => $lr->id, $lorryReceipts),
            'invoice_date' => $invoiceDate->toDateString(),
            'due_date' => $dueDate->toDateString(),
            'manual_invoice_number' => $manualNumber,
            'remark' => $remark,
        ]);
    }

    /**
     * @return array<string, AccountingVoucher>
     */
    private function seedAccountingEntries(
        Company $company,
        Branch $branch,
        User $actor,
        CarbonImmutable $today,
    ): array {
        $vouchers = [];

        try {
            $workspace = app(AccountingWorkspaceService::class);
            $workspace->bootstrap($company);

            $ledgers = GlLedger::query()
                ->where('company_id', $company->id)
                ->where('is_active', true)
                ->orderBy('name')
                ->get();

            $cashLedger = $ledgers->firstWhere('system_key', 'cash_in_hand')
                ?? $ledgers->first(fn (GlLedger $l): bool => str_contains(strtolower((string) $l->name), 'cash'));
            $bankLedger = $ledgers->firstWhere('system_key', 'bank_accounts')
                ?? $ledgers->first(fn (GlLedger $l): bool => str_contains(strtolower((string) $l->name), 'bank'));
            $capitalLedger = $ledgers->firstWhere('system_key', 'capital_account')
                ?? $ledgers->first(fn (GlLedger $l): bool => str_contains(strtolower((string) $l->name), 'capital'));
            $expenseLedger = $ledgers->first(fn (GlLedger $l): bool => str_contains(strtolower((string) $l->name), 'expense') || str_contains(strtolower((string) $l->name), 'office'));

            if ($cashLedger !== null && $capitalLedger !== null) {
                $existingOpening = AccountingVoucher::query()
                    ->where('company_id', $company->id)
                    ->where('voucher_type', AccountingVoucherType::Opening)
                    ->whereNull('deleted_at')
                    ->first();

                $vouchers['opening'] = $existingOpening ?? app(OpeningBalanceService::class)->post(
                    company: $company,
                    actor: $actor,
                    lines: [
                        [
                            'gl_ledger_id' => $cashLedger->id,
                            'debit_amount' => '150000.00',
                            'credit_amount' => '0.00',
                            'narration' => 'Demo opening cash balance',
                        ],
                        [
                            'gl_ledger_id' => $capitalLedger->id,
                            'debit_amount' => '0.00',
                            'credit_amount' => '150000.00',
                            'narration' => 'Demo opening capital balance',
                        ],
                    ],
                    branch: $branch,
                    asOfDate: $today->subDays(120)->toDateString(),
                    cutoverKey: 'demo-opening-v1',
                );
            }

            if ($bankLedger !== null && $expenseLedger !== null) {
                $journalSourceId = $company->id.':demo-journal-v1';
                $existingJournal = AccountingVoucher::query()
                    ->where('company_id', $company->id)
                    ->where('voucher_type', AccountingVoucherType::Journal)
                    ->where('narration', 'Demo office & operations expense accrual')
                    ->whereNull('deleted_at')
                    ->first();

                $vouchers['journal'] = $existingJournal ?? app(VoucherPostingService::class)->postManual(
                    company: $company,
                    actor: $actor,
                    header: [
                        'voucher_type' => AccountingVoucherType::Journal,
                        'voucher_date' => $today->subDays(3)->toDateString(),
                        'narration' => 'Demo office & operations expense accrual',
                        'branch_id' => $branch->id,
                        'source_type' => 'demo.finance',
                        'source_id' => $journalSourceId,
                        'posting_purpose' => 'demo_seed',
                    ],
                    lines: [
                        [
                            'gl_ledger_id' => $expenseLedger->id,
                            'debit_amount' => '4500.00',
                            'credit_amount' => '0.00',
                            'narration' => 'Demo office expense',
                        ],
                        [
                            'gl_ledger_id' => $bankLedger->id,
                            'debit_amount' => '0.00',
                            'credit_amount' => '4500.00',
                            'narration' => 'Paid via bank',
                        ],
                    ],
                    branch: $branch,
                );
            }
        } catch (AccountingDomainException) {
            // Company does not have accounting add-on enabled; skip GL vouchers cleanly.
        }

        return $vouchers;
    }
}
