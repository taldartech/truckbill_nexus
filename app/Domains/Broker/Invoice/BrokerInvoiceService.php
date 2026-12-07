<?php

namespace App\Domains\Broker\Invoice;

use App\Domains\Accounting\OperationalAccountingPoster;
use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Broker\Exceptions\BrokerAuthorizationException;
use App\Domains\Broker\Exceptions\BrokerConflictException;
use App\Domains\Broker\Exceptions\BrokerDomainException;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\Company\MasterDataVisibilityResolver;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\CustomerInvoice\Ftl\Exceptions\FtlInvoiceAuthorizationException;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceAccess;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceCalculator;
use App\Domains\Numbering\DocumentNumberAllocator;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\Numbering\Exceptions\DocumentNumberConflictException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoiceLine;
use App\Models\BrokerInvoicePayment;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Broker customer invoices — multi-LR consolidated billing after delivery (Rules §11 / PRD §13).
 */
final class BrokerInvoiceService
{
    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly CoreModuleEntitlementResolver $entitlements = new CoreModuleEntitlementResolver,
        private readonly SubscriptionEntitlementGate $entitlementGate = new SubscriptionEntitlementGate,
        private readonly DocumentNumberAllocator $numbers = new DocumentNumberAllocator,
        private readonly FtlInvoiceCalculator $calculator = new FtlInvoiceCalculator,
        private readonly MasterDataVisibilityResolver $visibility = new MasterDataVisibilityResolver,
        private readonly OperationalAccountingPoster $accounting = new OperationalAccountingPoster,
        private readonly ?FtlInvoiceAccess $ftlAccess = null,
    ) {}

    private function ftlAccess(): FtlInvoiceAccess
    {
        return $this->ftlAccess ?? app(FtlInvoiceAccess::class);
    }

    /**
     * @return LengthAwarePaginator<int, BrokerInvoice>
     */
    public function search(
        Company $company,
        Branch $branch,
        ?string $paymentStatus = null,
        int $perPage = 15,
    ): LengthAwarePaginator {
        $this->ensureTenantMatches($company, $branch);

        $builder = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->with(['billingCustomer'])
            ->orderByDesc('invoice_date')
            ->orderByDesc('created_at');

        if (filled($paymentStatus)) {
            $builder->where('payment_status', $paymentStatus);
        }

        return $builder->paginate($perPage);
    }

    /**
     * @return array{
     *     with_memo: Collection<int, LorryReceipt>,
     *     without_memo: Collection<int, LorryReceipt>
     * }
     */
    public function listEligibleLorryReceipts(
        Company $company,
        Branch $branch,
        ?string $billingCustomerId = null,
        ?string $excludeInvoiceId = null,
    ): array {
        $this->ensureTenantMatches($company, $branch);

        $receipts = $this->eligibleReceiptsQuery($company, $branch, $billingCustomerId, $excludeInvoiceId)->get();

        $withMemo = new Collection;
        $withoutMemo = new Collection;

        foreach ($receipts as $receipt) {
            $memo = $receipt->delivery?->memo_number;
            if (filled($memo)) {
                $withMemo->push($receipt);
            } else {
                $withoutMemo->push($receipt);
            }
        }

        return [
            'with_memo' => $withMemo,
            'without_memo' => $withoutMemo,
        ];
    }

    /**
     * @param  list<string>  $memoNumbers
     * @return array<string, Collection<int, LorryReceipt>>
     */
    public function listEligibleByMemos(
        Company $company,
        Branch $branch,
        array $memoNumbers,
        ?string $billingCustomerId = null,
        ?string $excludeInvoiceId = null,
    ): array {
        $this->ensureTenantMatches($company, $branch);

        $normalized = array_values(array_unique(array_filter(array_map(
            static fn (string $memo): string => trim($memo),
            $memoNumbers,
        ), static fn (string $memo): bool => $memo !== '')));

        if ($normalized === []) {
            return [];
        }

        $receipts = $this->eligibleReceiptsQuery($company, $branch, $billingCustomerId, $excludeInvoiceId)
            ->whereHas('delivery', function ($query) use ($normalized): void {
                $query->whereIn('memo_number', $normalized)
                    ->whereNull('deleted_at');
            })
            ->with(['billingCustomer', 'consignor', 'consignee', 'vehicle', 'lorryHire', 'delivery'])
            ->get();

        $grouped = $receipts->groupBy(fn (LorryReceipt $lr): string => (string) ($lr->delivery->memo_number ?? ''));

        $result = [];
        foreach ($normalized as $memo) {
            /** @var Collection<int, LorryReceipt> $bucket */
            $bucket = $grouped->get($memo, new Collection);
            $result[$memo] = $bucket;
        }

        return $result;
    }

    public function lookupByLrNumber(Company $company, Branch $branch, string $lrNumber): ?LorryReceipt
    {
        $this->ensureTenantMatches($company, $branch);

        $normalized = trim($lrNumber);
        if ($normalized === '') {
            return null;
        }

        return LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', LrStatus::Cancelled->value)
            ->whereRaw('LOWER(lr_number) = ?', [strtolower($normalized)])
            ->with(['billingCustomer', 'lorryHire'])
            ->first();
    }

    /**
     * Create a standalone Custom Invoice (Rate Difference / Shortage-Damage) linked to an existing LR
     * without altering the LR's standard invoice lifecycle or status.
     *
     * @param  array{
     *     custom_invoice_type: string,
     *     lr_number: string,
     *     billing_customer_party_id: string,
     *     amount: numeric-string|float|int,
     *     manual_invoice_number?: string|null,
     *     invoice_date?: string|null,
     *     due_date?: string|null,
     *     portal_rate?: numeric-string|float|int|null,
     *     diff?: numeric-string|float|int|null,
     *     damage_qty?: numeric-string|float|int|null,
     *     damage_rate?: numeric-string|float|int|null,
     *     shortage_qty?: numeric-string|float|int|null,
     *     remark?: string|null
     * }  $payload
     */
    public function createCustomInvoice(Company $company, Branch $branch, User $actor, array $payload): BrokerInvoice
    {
        $this->ensureTenantMatches($company, $branch);
        $this->assertCanCreate($actor, $company, $branch);
        $this->assertBrokerEntitled($company);

        $type = trim((string) $payload['custom_invoice_type']);
        if (! in_array($type, ['rate_difference', 'shortage_damage'], true)) {
            throw ValidationException::withMessages([
                'custom_invoice_type' => 'Custom invoice type must be rate_difference or shortage_damage.',
            ]);
        }

        $lrNumber = trim((string) $payload['lr_number']);
        $lr = $this->lookupByLrNumber($company, $branch, $lrNumber);
        if ($lr === null) {
            throw ValidationException::withMessages([
                'lr_number' => 'Selected LR Number was not found in this branch.',
            ]);
        }

        $billingCustomerId = (string) $payload['billing_customer_party_id'];
        $billingCustomer = Party::query()
            ->where('company_id', $company->id)
            ->whereKey($billingCustomerId)
            ->whereNull('deleted_at')
            ->first();

        if ($billingCustomer === null) {
            throw ValidationException::withMessages([
                'billing_customer_party_id' => 'Selected billing customer is invalid.',
            ]);
        }

        $amount = $this->storedDecimal($payload['amount']);
        if (bccomp($amount, '0', 2) <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'Custom invoice amount must be greater than zero.',
            ]);
        }

        ['invoice_date' => $invoiceDate, 'due_date' => $dueDate, 'manual_invoice_number' => $manualNumber] =
            $this->validateDatesAndManualNumber($company, $payload);

        $remark = filled($payload['remark'] ?? null) ? trim((string) $payload['remark']) : null;
        $details = $this->buildCustomInvoiceDetails($type, $lr, $payload);

        try {
            return $this->auditedTransaction->run(function () use (
                $company,
                $branch,
                $actor,
                $lr,
                $billingCustomer,
                $type,
                $details,
                $amount,
                $invoiceDate,
                $dueDate,
                $manualNumber,
                $remark,
            ): BrokerInvoice {
                return $this->withTenant($company, $branch, function () use (
                    $company,
                    $branch,
                    $actor,
                    $lr,
                    $billingCustomer,
                    $type,
                    $details,
                    $amount,
                    $invoiceDate,
                    $dueDate,
                    $manualNumber,
                    $remark,
                ): BrokerInvoice {
                    [$taxable, $gstAmount, $invoiceTotal, $gstSnapshot] = $this->computeTaxTotals(
                        $company,
                        $branch,
                        $amount,
                        '0.00',
                        $billingCustomer,
                    );

                    try {
                        $allocation = $this->numbers->allocateNext(
                            companyId: $company->id,
                            documentType: DocumentNumberType::BrokerInvoice,
                            scopeType: DocumentNumberScopeType::Company,
                            branchId: null,
                        );
                    } catch (DocumentNumberConflictException $e) {
                        throw new BrokerConflictException($e->getMessage(), previous: $e);
                    }

                    $invoice = BrokerInvoice::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'branch_id' => $branch->id,
                        'lorry_receipt_id' => $lr->id,
                        'lorry_hire_id' => $lr->lorryHire?->id,
                        'billing_customer_party_id' => $billingCustomer->id,
                        'invoice_number' => $allocation['number'],
                        'manual_invoice_number' => $manualNumber,
                        'status' => BrokerInvoiceStatus::Issued,
                        'payment_status' => BrokerInvoicePaymentStatus::Unpaid->value,
                        'custom_invoice_type' => $type,
                        'custom_invoice_details' => $details,
                        'remark' => $remark,
                        'invoice_date' => $invoiceDate,
                        'due_date' => $dueDate,
                        'taxable_total' => $taxable,
                        'gst_amount' => $gstAmount,
                        'invoice_total' => $invoiceTotal,
                        'amount_received' => '0.00',
                        'customer_tds_amount' => '0.00',
                        'balance_due' => $invoiceTotal,
                        'gst_rate_snapshot' => $gstSnapshot,
                        'created_by_user_id' => $actor->id,
                    ]);

                    $typeLabel = $type === 'rate_difference' ? 'Rate Difference' : 'Shortage / Damage';

                    BrokerInvoiceLine::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'broker_invoice_id' => $invoice->id,
                        'lorry_receipt_id' => null,
                        'lorry_hire_id' => $lr->lorryHire?->id,
                        'memo_number' => null,
                        'pod_number' => null,
                        'description' => 'Custom ('.$typeLabel.') — LR '.$lr->lr_number,
                        'freight_amount' => $taxable,
                        'charges_amount' => '0.00',
                        'shortage_damage_amount' => '0.00',
                        'line_total' => $taxable,
                        'amount' => $taxable,
                        'position' => 1,
                    ]);

                    $this->audit->write(
                        AuditAction::Created,
                        BrokerInvoice::class,
                        $invoice->id,
                        remark: $remark ?? 'Create Broker custom invoice',
                        before: null,
                        after: $invoice->fresh(['lines', 'billingCustomer'])?->toArray(),
                    );

                    $fresh = $invoice->fresh(['lines', 'payments', 'billingCustomer']) ?? $invoice;
                    $this->accounting->postBrokerInvoiceIssued($fresh, $actor);
                    app(OperationalNotificationBridge::class)->brokerInvoiceIssued($company, $branch, $fresh, $actor);

                    return $fresh;
                });
            });
        } catch (UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages([
                'manual_invoice_number' => 'This manual invoice number is already used in this company.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function buildCustomInvoiceDetails(string $type, LorryReceipt $lr, array $payload): array
    {
        $details = [
            'lr_number' => $lr->lr_number,
            'lorry_receipt_id' => $lr->id,
        ];

        $keys = $type === 'rate_difference'
            ? ['portal_rate', 'diff']
            : ['damage_qty', 'damage_rate', 'shortage_qty'];

        foreach ($keys as $key) {
            if (array_key_exists($key, $payload) && $payload[$key] !== null && $payload[$key] !== '') {
                $details[$key] = is_numeric($payload[$key]) ? $this->storedDecimal($payload[$key]) : trim((string) $payload[$key]);
            }
        }

        return $details;
    }

    /**
     * @return Collection<int, BrokerInvoice>
     */
    public function companyInvoiceNumbers(
        Company $company,
        Branch $branch,
        ?string $customerId = null,
    ): Collection {
        $this->ensureTenantMatches($company, $branch);

        $query = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value)
            ->when(filled($customerId), fn ($q) => $q->where('billing_customer_party_id', (string) $customerId))
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (! $this->visibility->isShared($company)) {
            $query->where('branch_id', $branch->id);
        }

        return $query->get(['id', 'invoice_number', 'manual_invoice_number', 'billing_customer_party_id']);
    }

    /**
     * @param  list<string>  $lorryReceiptIds
     * @return array{
     *     lines: list<array{
     *         lorry_receipt_id: string,
     *         lr_number: string,
     *         freight_amount: string,
     *         charges_amount: string,
     *         shortage_damage_amount: string,
     *         line_total: string
     *     }>,
     *     freight_total: string,
     *     charges_total: string,
     *     shortage_damage_total: string,
     *     taxable_total: string,
     *     gst_amount: string,
     *     cgst_amount: string,
     *     sgst_amount: string,
     *     igst_amount: string,
     *     cgst_rate: mixed,
     *     sgst_rate: mixed,
     *     igst_rate: mixed,
     *     supply_type: mixed,
     *     tax_liability: mixed,
     *     invoice_total: string,
     *     gst_rate_snapshot: array<string, mixed>|null,
     *     billing_customer: Party|null
     * }
     */
    public function previewAmounts(Company $company, Branch $branch, array $lorryReceiptIds): array
    {
        $this->ensureTenantMatches($company, $branch);

        $receipts = $this->resolvePreviewReceipts($company, $branch, $lorryReceiptIds);
        $lines = [];
        $freightSum = '0.00';
        $chargesSum = '0.00';
        $shortageSum = '0.00';
        $taxableBase = '0.00';

        foreach ($receipts as $receipt) {
            $line = $this->computeLineAmounts($receipt);
            $lines[] = $line;
            $freightSum = bcadd($freightSum, $this->storedDecimal($line['freight_amount']), 2);
            $chargesSum = bcadd($chargesSum, $this->storedDecimal($line['charges_amount']), 2);
            $shortageSum = bcadd($shortageSum, $this->storedDecimal($line['shortage_damage_amount']), 2);
            $taxableBase = bcadd($taxableBase, $this->storedDecimal($line['line_total']), 2);
        }

        $billingCustomer = $receipts->first()?->billingCustomer;
        [$taxable, $gstAmount, $invoiceTotal, $snapshot] = $this->computeTaxTotals(
            $company,
            $branch,
            $taxableBase,
            '0.00',
            $billingCustomer,
        );

        return [
            'lines' => $lines,
            'freight_total' => $freightSum,
            'charges_total' => $chargesSum,
            'shortage_damage_total' => $shortageSum,
            'taxable_total' => $taxable,
            'gst_amount' => $gstAmount,
            'cgst_amount' => is_array($snapshot) ? ($snapshot['cgst_amount'] ?? '0.00') : '0.00',
            'sgst_amount' => is_array($snapshot) ? ($snapshot['sgst_amount'] ?? '0.00') : '0.00',
            'igst_amount' => is_array($snapshot) ? ($snapshot['igst_amount'] ?? '0.00') : '0.00',
            'cgst_rate' => is_array($snapshot) ? ($snapshot['cgst_rate'] ?? null) : null,
            'sgst_rate' => is_array($snapshot) ? ($snapshot['sgst_rate'] ?? null) : null,
            'igst_rate' => is_array($snapshot) ? ($snapshot['igst_rate'] ?? null) : null,
            'supply_type' => is_array($snapshot) ? ($snapshot['supply_type'] ?? null) : null,
            'tax_liability' => is_array($snapshot) ? ($snapshot['tax_liability'] ?? null) : null,
            'invoice_total' => $invoiceTotal,
            'gst_rate_snapshot' => is_array($snapshot) ? $snapshot : null,
            'billing_customer' => $billingCustomer,
        ];
    }

    /**
     * @param  array{
     *     billing_customer_party_id: string,
     *     lorry_receipt_ids?: list<string>,
     *     memo_numbers?: list<string>,
     *     manual_invoice_number?: string|null,
     *     invoice_date?: string|null,
     *     due_date?: string|null,
     *     custom_invoice_type?: string|null,
     *     remark?: string|null
     * }  $payload
     */
    public function createInvoice(Company $company, Branch $branch, User $actor, array $payload): BrokerInvoice
    {
        $this->ensureTenantMatches($company, $branch);
        $this->assertCanCreate($actor, $company, $branch);
        $this->assertBrokerEntitled($company);

        $billingCustomerId = (string) $payload['billing_customer_party_id'];
        $lorryReceiptIds = $this->resolveReceiptIdsFromPayload($company, $branch, $payload, $billingCustomerId);

        if ($lorryReceiptIds === []) {
            throw ValidationException::withMessages([
                'lorry_receipt_ids' => 'Select at least one delivered Lorry Receipt.',
            ]);
        }

        ['invoice_date' => $invoiceDate, 'due_date' => $dueDate, 'manual_invoice_number' => $manualNumber] =
            $this->validateDatesAndManualNumber($company, $payload);

        $customInvoiceType = filled($payload['custom_invoice_type'] ?? null)
            ? trim((string) $payload['custom_invoice_type'])
            : null;

        try {
            return $this->auditedTransaction->run(function () use (
                $company,
                $branch,
                $actor,
                $payload,
                $lorryReceiptIds,
                $billingCustomerId,
                $invoiceDate,
                $dueDate,
                $manualNumber,
                $customInvoiceType,
            ): BrokerInvoice {
                return $this->withTenant($company, $branch, function () use (
                    $company,
                    $branch,
                    $actor,
                    $payload,
                    $lorryReceiptIds,
                    $billingCustomerId,
                    $invoiceDate,
                    $dueDate,
                    $manualNumber,
                    $customInvoiceType,
                ): BrokerInvoice {
                    $receipts = $this->resolveEligibleReceiptsForCreate($company, $branch, $lorryReceiptIds, $billingCustomerId);

                    foreach ($receipts as $receipt) {
                        LorryReceipt::query()->whereKey($receipt->id)->lockForUpdate()->first();
                        $this->assertNotAlreadyInvoiced($company, $receipt->id);
                    }

                    $preview = $this->buildLinePayloads($receipts);
                    $taxableBase = $preview['taxable_base'];
                    $billingCustomer = Party::query()
                        ->where('company_id', $company->id)
                        ->whereKey($billingCustomerId)
                        ->whereNull('deleted_at')
                        ->first();
                    [$taxable, $gstAmount, $invoiceTotal, $gstSnapshot] = $this->computeTaxTotals(
                        $company,
                        $branch,
                        $taxableBase,
                        '0.00',
                        $billingCustomer,
                    );

                    try {
                        $allocation = $this->numbers->allocateNext(
                            companyId: $company->id,
                            documentType: DocumentNumberType::BrokerInvoice,
                            scopeType: DocumentNumberScopeType::Company,
                            branchId: null,
                        );
                    } catch (DocumentNumberConflictException $e) {
                        throw new BrokerConflictException($e->getMessage(), previous: $e);
                    }

                    $firstReceipt = $receipts->first();
                    $firstHire = $firstReceipt?->lorryHire;

                    $invoice = BrokerInvoice::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'branch_id' => $branch->id,
                        'lorry_receipt_id' => $receipts->count() === 1 ? $firstReceipt?->id : null,
                        'lorry_hire_id' => $receipts->count() === 1 ? $firstHire?->id : null,
                        'billing_customer_party_id' => $billingCustomerId,
                        'invoice_number' => $allocation['number'],
                        'manual_invoice_number' => $manualNumber,
                        'status' => BrokerInvoiceStatus::Issued,
                        'payment_status' => BrokerInvoicePaymentStatus::Unpaid->value,
                        'custom_invoice_type' => $customInvoiceType,
                        'invoice_date' => $invoiceDate,
                        'due_date' => $dueDate,
                        'taxable_total' => $taxable,
                        'gst_amount' => $gstAmount,
                        'invoice_total' => $invoiceTotal,
                        'amount_received' => '0.00',
                        'customer_tds_amount' => '0.00',
                        'balance_due' => $invoiceTotal,
                        'gst_rate_snapshot' => $gstSnapshot,
                        'created_by_user_id' => $actor->id,
                    ]);

                    $position = 1;
                    foreach ($preview['lines'] as $line) {
                        BrokerInvoiceLine::query()->create([
                            'id' => (string) Str::uuid(),
                            'company_id' => $company->id,
                            'broker_invoice_id' => $invoice->id,
                            'lorry_receipt_id' => $line['lorry_receipt_id'],
                            'lorry_hire_id' => $line['lorry_hire_id'],
                            'memo_number' => $line['memo_number'],
                            'pod_number' => $line['pod_number'],
                            'description' => 'LR '.$line['lr_number'],
                            'freight_amount' => $line['freight_amount'],
                            'charges_amount' => $line['charges_amount'],
                            'shortage_damage_amount' => $line['shortage_damage_amount'],
                            'line_total' => $line['line_total'],
                            'amount' => $line['line_total'],
                            'position' => $position,
                        ]);

                        if ($customInvoiceType === null) {
                            LorryReceipt::query()
                                ->where('id', $line['lorry_receipt_id'])
                                ->where('company_id', $company->id)
                                ->where('status', LrStatus::Delivered->value)
                                ->update(['status' => LrStatus::Invoiced->value]);
                        }
                        $position++;
                    }

                    $this->audit->write(
                        AuditAction::Created,
                        BrokerInvoice::class,
                        $invoice->id,
                        remark: filled($payload['remark'] ?? null) ? trim((string) $payload['remark']) : 'Create Broker customer invoice',
                        before: null,
                        after: $invoice->fresh(['lines', 'billingCustomer'])?->toArray(),
                    );

                    $fresh = $invoice->fresh(['lines', 'payments', 'billingCustomer']) ?? $invoice;
                    $this->accounting->postBrokerInvoiceIssued($fresh, $actor);
                    app(OperationalNotificationBridge::class)->brokerInvoiceIssued($company, $branch, $fresh, $actor);

                    return $fresh;
                });
            });
        } catch (UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages([
                'manual_invoice_number' => 'This manual invoice number is already used in this company.',
            ]);
        }
    }

    /**
     * @param  array{
     *     lorry_receipt_ids?: list<string>,
     *     memo_numbers?: list<string>,
     *     manual_invoice_number?: string|null,
     *     invoice_date?: string|null,
     *     due_date?: string|null,
     *     remark?: string|null
     * }  $payload
     */
    public function updateInvoice(BrokerInvoice $invoice, User $actor, array $payload): BrokerInvoice
    {
        $company = Company::query()->findOrFail($invoice->company_id);
        $branch = Branch::query()->findOrFail($invoice->branch_id);
        $this->assertSourceWorkflowMutation($actor, $company, $branch, $invoice, 'edit');

        try {
            return $this->auditedTransaction->run(function () use ($invoice, $company, $branch, $actor, $payload): BrokerInvoice {
                return $this->withTenant($company, $branch, function () use ($invoice, $company, $branch, $actor, $payload): BrokerInvoice {
                    $locked = BrokerInvoice::query()
                        ->whereKey($invoice->id)
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->firstOrFail();

                    if ($locked->status === BrokerInvoiceStatus::Cancelled) {
                        throw new BrokerConflictException('Cancelled invoices cannot be modified.');
                    }

                    $this->assertNoPaymentsRecorded($locked, 'Cannot edit an invoice after payments have been recorded.');

                    $datePayload = array_merge($payload, [
                        'invoice_date' => filled($payload['invoice_date'] ?? null)
                            ? $payload['invoice_date']
                            : $locked->invoice_date?->toDateString(),
                    ]);

                    if (! array_key_exists('manual_invoice_number', $payload)) {
                        $datePayload['manual_invoice_number'] = $locked->manual_invoice_number;
                    }
                    if (! array_key_exists('due_date', $payload)) {
                        $datePayload['due_date'] = $locked->due_date?->toDateString();
                    }

                    ['invoice_date' => $invoiceDate, 'due_date' => $dueDate, 'manual_invoice_number' => $manualNumber] =
                        $this->validateDatesAndManualNumber($company, $datePayload, $locked->id);

                    $before = $locked->fresh(['lines'])?->toArray();
                    $originalDate = $locked->invoice_date?->toDateString();
                    $originalTotal = $this->storedDecimal($locked->invoice_total);

                    $updates = [
                        'manual_invoice_number' => $manualNumber,
                        'invoice_date' => $invoiceDate,
                        'due_date' => $dueDate,
                    ];

                    $hasLrSelection = array_key_exists('lorry_receipt_ids', $payload) || array_key_exists('memo_numbers', $payload);
                    if ($locked->custom_invoice_type === null && $hasLrSelection) {
                        $billingCustomerId = (string) $locked->billing_customer_party_id;
                        $lorryReceiptIds = $this->resolveReceiptIdsFromPayload(
                            $company,
                            $branch,
                            $payload,
                            $billingCustomerId,
                            $locked->id,
                        );

                        if ($lorryReceiptIds === []) {
                            throw ValidationException::withMessages([
                                'lorry_receipt_ids' => 'Select at least one delivered Lorry Receipt.',
                            ]);
                        }

                        $receipts = $this->resolveEligibleReceiptsForUpdate(
                            $company,
                            $branch,
                            $lorryReceiptIds,
                            $billingCustomerId,
                            $locked->id,
                        );

                        $oldLrIds = BrokerInvoiceLine::query()
                            ->where('broker_invoice_id', $locked->id)
                            ->whereNull('deleted_at')
                            ->pluck('lorry_receipt_id')
                            ->filter()
                            ->map(fn (mixed $id): string => (string) $id)
                            ->values()
                            ->all();

                        $newLrIds = $receipts->pluck('id')->map(fn (mixed $id): string => (string) $id)->values()->all();
                        $removedLrIds = array_values(array_diff($oldLrIds, $newLrIds));
                        $addedLrIds = array_values(array_diff($newLrIds, $oldLrIds));

                        foreach ($receipts as $receipt) {
                            LorryReceipt::query()->whereKey($receipt->id)->lockForUpdate()->first();
                            $this->assertNotAlreadyInvoiced($company, $receipt->id, $locked->id);
                        }

                        BrokerInvoiceLine::query()
                            ->where('broker_invoice_id', $locked->id)
                            ->whereNull('deleted_at')
                            ->each(fn (BrokerInvoiceLine $line) => $line->delete());

                        if ($removedLrIds !== []) {
                            LorryReceipt::query()
                                ->whereIn('id', $removedLrIds)
                                ->where('company_id', $company->id)
                                ->where('status', LrStatus::Invoiced->value)
                                ->update(['status' => LrStatus::Delivered->value]);
                        }

                        $preview = $this->buildLinePayloads($receipts);
                        $billingCustomer = Party::query()
                            ->where('company_id', $company->id)
                            ->whereKey($billingCustomerId)
                            ->whereNull('deleted_at')
                            ->first();
                        [$taxable, $gstAmount, $invoiceTotal, $gstSnapshot] = $this->computeTaxTotals(
                            $company,
                            $branch,
                            $preview['taxable_base'],
                            '0.00',
                            $billingCustomer,
                        );

                        $position = 1;
                        foreach ($preview['lines'] as $line) {
                            BrokerInvoiceLine::query()->create([
                                'id' => (string) Str::uuid(),
                                'company_id' => $company->id,
                                'broker_invoice_id' => $locked->id,
                                'lorry_receipt_id' => $line['lorry_receipt_id'],
                                'lorry_hire_id' => $line['lorry_hire_id'],
                                'memo_number' => $line['memo_number'],
                                'pod_number' => $line['pod_number'],
                                'description' => 'LR '.$line['lr_number'],
                                'freight_amount' => $line['freight_amount'],
                                'charges_amount' => $line['charges_amount'],
                                'shortage_damage_amount' => $line['shortage_damage_amount'],
                                'line_total' => $line['line_total'],
                                'amount' => $line['line_total'],
                                'position' => $position,
                            ]);
                            $position++;
                        }

                        if ($addedLrIds !== []) {
                            LorryReceipt::query()
                                ->whereIn('id', $addedLrIds)
                                ->where('company_id', $company->id)
                                ->where('status', LrStatus::Delivered->value)
                                ->update(['status' => LrStatus::Invoiced->value]);
                        }

                        $firstReceipt = $receipts->first();
                        $firstHire = $firstReceipt?->lorryHire;
                        $updates = array_merge($updates, [
                            'lorry_receipt_id' => $receipts->count() === 1 ? $firstReceipt?->id : null,
                            'lorry_hire_id' => $receipts->count() === 1 ? $firstHire?->id : null,
                            'taxable_total' => $taxable,
                            'gst_amount' => $gstAmount,
                            'invoice_total' => $invoiceTotal,
                            'balance_due' => $invoiceTotal,
                            'gst_rate_snapshot' => $gstSnapshot,
                        ]);
                    }

                    $locked->forceFill($updates)->save();

                    $remark = filled($payload['remark'] ?? null)
                        ? trim((string) $payload['remark'])
                        : 'Update Broker customer invoice';

                    $this->audit->write(
                        AuditAction::Updated,
                        BrokerInvoice::class,
                        $locked->id,
                        remark: $remark,
                        before: $before,
                        after: $locked->fresh(['lines', 'billingCustomer'])?->toArray(),
                    );

                    $fresh = $locked->fresh() ?? $locked;
                    if ($originalDate !== $invoiceDate || bccomp($originalTotal, $this->storedDecimal($fresh->invoice_total), 2) !== 0) {
                        $this->accounting->postBrokerInvoiceRevised($fresh, $actor, $remark);
                    }

                    return $locked->fresh(['lines', 'payments', 'billingCustomer']) ?? $locked;
                });
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'manual_invoice_number' => 'This manual invoice number is already used in this company.',
            ]);
        }
    }

    /**
     * @param  array{
     *     amount_received: numeric-string|float|int,
     *     tds_amount?: numeric-string|float|int,
     *     deduction_amount?: numeric-string|float|int,
     *     deduction_reason?: string|null,
     *     payment_mode?: string|null,
     *     payment_date?: string|null,
     *     reference?: string|null,
     *     remark?: string|null,
     *     bank_cash_account_id?: string|null
     * }  $payload
     */
    public function recordPayment(BrokerInvoice $invoice, User $actor, array $payload): BrokerInvoicePayment
    {
        $company = Company::query()->findOrFail($invoice->company_id);
        $branch = Branch::query()->findOrFail($invoice->branch_id);
        $this->assertSourceWorkflowMutation($actor, $company, $branch, $invoice, 'pay');

        return $this->auditedTransaction->run(function () use ($invoice, $company, $branch, $actor, $payload): BrokerInvoicePayment {
            return $this->withTenant($company, $branch, function () use ($invoice, $company, $branch, $actor, $payload): BrokerInvoicePayment {
                $locked = BrokerInvoice::query()
                    ->whereKey($invoice->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($locked->status === BrokerInvoiceStatus::Cancelled) {
                    throw new BrokerConflictException('Payments cannot be recorded on cancelled invoices.');
                }

                $amountReceived = $this->money($payload['amount_received'], 'amount_received');
                $tdsAmount = $this->money($payload['tds_amount'] ?? '0', 'tds_amount');
                $deductionAmount = $this->money($payload['deduction_amount'] ?? '0', 'deduction_amount');

                foreach (['amount_received' => $amountReceived, 'tds_amount' => $tdsAmount, 'deduction_amount' => $deductionAmount] as $field => $val) {
                    if (bccomp($val, '0', 2) === -1) {
                        throw ValidationException::withMessages([$field => 'Value cannot be negative.']);
                    }
                }

                $settlement = bcadd($amountReceived, bcadd($tdsAmount, $deductionAmount, 2), 2);
                if (bccomp($settlement, '0', 2) !== 1) {
                    throw ValidationException::withMessages([
                        'amount_received' => 'Payment settlement must be greater than zero.',
                    ]);
                }

                $remaining = $this->storedDecimal($locked->balance_due);
                if (bccomp($settlement, $remaining, 2) === 1) {
                    throw new BrokerConflictException('Settlement cannot exceed the remaining balance.');
                }

                $paymentDate = filled($payload['payment_date'] ?? null)
                    ? CarbonImmutable::parse((string) $payload['payment_date'])->toDateString()
                    : CarbonImmutable::now('Asia/Kolkata')->toDateString();

                $paymentId = (string) Str::uuid();
                $receiptAllocation = $this->numbers->allocateNext(
                    companyId: $company->id,
                    documentType: DocumentNumberType::BrokerCustomerReceipt,
                    scopeType: DocumentNumberScopeType::Company,
                    branchId: null,
                    allocatedToId: $paymentId,
                    allocatedToType: BrokerInvoicePayment::class,
                );

                $payment = BrokerInvoicePayment::query()->create([
                    'id' => $paymentId,
                    'company_id' => $company->id,
                    'broker_invoice_id' => $locked->id,
                    'receipt_number' => $receiptAllocation['number'],
                    'amount_received' => $amountReceived,
                    'tds_amount' => $tdsAmount,
                    'deduction_amount' => $deductionAmount,
                    'deduction_reason' => filled($payload['deduction_reason'] ?? null) ? trim((string) $payload['deduction_reason']) : null,
                    'payment_date' => $paymentDate,
                    'payment_mode' => filled($payload['payment_mode'] ?? null) ? trim((string) $payload['payment_mode']) : null,
                    'reference_number' => filled($payload['reference'] ?? null) ? trim((string) $payload['reference']) : null,
                    'bank_cash_account_id' => filled($payload['bank_cash_account_id'] ?? null) ? (string) $payload['bank_cash_account_id'] : null,
                    'remark' => filled($payload['remark'] ?? null) ? trim((string) $payload['remark']) : null,
                    'created_by_user_id' => $actor->id,
                ]);

                $newReceived = bcadd($this->storedDecimal($locked->amount_received), $amountReceived, 2);
                $newTds = bcadd($this->storedDecimal($locked->customer_tds_amount), $tdsAmount, 2);
                // OwnFleet Rules §10: cumulative invoice TDS cannot exceed the freight basis stored at issue.
                if ($locked->tds_basis_freight !== null && bccomp($newTds, $this->storedDecimal($locked->tds_basis_freight), 2) === 1) {
                    throw ValidationException::withMessages([
                        'tds_amount' => 'Customer TDS cannot exceed the invoice TDS freight basis.',
                    ]);
                }
                $newBalance = bcsub($remaining, $settlement, 2);
                if (bccomp($newBalance, '0', 2) === -1) {
                    $newBalance = '0.00';
                }

                $paymentStatus = BrokerInvoicePaymentStatus::Partial;
                $invoiceStatus = BrokerInvoiceStatus::Issued;
                if (bccomp($newBalance, '0', 2) === 0) {
                    $paymentStatus = BrokerInvoicePaymentStatus::Paid;
                    $invoiceStatus = BrokerInvoiceStatus::Paid;
                } elseif (bccomp($newBalance, $this->storedDecimal($locked->invoice_total), 2) === 0) {
                    $paymentStatus = BrokerInvoicePaymentStatus::Unpaid;
                }

                $before = $locked->toArray();
                $locked->forceFill([
                    'amount_received' => $newReceived,
                    'customer_tds_amount' => $newTds,
                    'balance_due' => $newBalance,
                    'payment_status' => $paymentStatus->value,
                    'status' => $invoiceStatus,
                    'charges_locked_at' => $locked->charges_locked_at ?? CarbonImmutable::now('UTC'),
                ])->save();

                $this->audit->write(
                    AuditAction::Updated,
                    BrokerInvoice::class,
                    $locked->id,
                    remark: 'Record Broker customer invoice payment',
                    before: $before,
                    after: $locked->fresh(['payments'])?->toArray(),
                );

                $freshInvoice = $locked->fresh() ?? $locked;
                $this->accounting->postBrokerInvoicePayment($payment, $freshInvoice, $actor);
                app(OperationalNotificationBridge::class)->brokerInvoicePaymentReceived(
                    $company,
                    $branch,
                    $freshInvoice,
                    $payment,
                    $invoiceStatus === BrokerInvoiceStatus::Paid,
                    $actor,
                );

                return $payment;
            });
        });
    }

    public function reversePayment(
        BrokerInvoice $invoice,
        BrokerInvoicePayment $payment,
        User $actor,
        string $reason,
    ): BrokerInvoice {
        $company = Company::query()->findOrFail($invoice->company_id);
        $branch = Branch::query()->findOrFail($invoice->branch_id);
        $this->assertSourceWorkflowMutation($actor, $company, $branch, $invoice, 'pay');

        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reversal_remark' => 'Reversal reason is required.']);
        }

        return $this->auditedTransaction->run(function () use ($invoice, $payment, $company, $actor, $reason): BrokerInvoice {
            return $this->withTenant($company, Branch::query()->findOrFail($invoice->branch_id), function () use ($invoice, $payment, $actor, $reason): BrokerInvoice {
                $locked = BrokerInvoice::query()
                    ->whereKey($invoice->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($locked->status === BrokerInvoiceStatus::Cancelled) {
                    throw new BrokerConflictException('Payments cannot be reversed on cancelled invoices.');
                }

                $lockedPayment = BrokerInvoicePayment::query()
                    ->whereKey($payment->id)
                    ->where('broker_invoice_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->firstOrFail();

                $before = $locked->toArray();
                $paymentBefore = $lockedPayment->toArray();

                $this->accounting->reverseBrokerInvoicePayment($lockedPayment, $actor, $reason);

                $lockedPayment->forceFill([
                    'remark' => trim(($lockedPayment->remark ? $lockedPayment->remark.' | ' : '').'Reversed: '.$reason),
                ])->save();
                $lockedPayment->delete();

                $activePayments = BrokerInvoicePayment::query()
                    ->where('broker_invoice_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->get();

                $newReceived = '0.00';
                $newTds = '0.00';
                $newSettled = '0.00';
                foreach ($activePayments as $row) {
                    $rowReceived = $this->storedDecimal($row->amount_received);
                    $rowTds = $this->storedDecimal($row->tds_amount);
                    $rowDeduction = $this->storedDecimal($row->deduction_amount);
                    $newReceived = bcadd($newReceived, $rowReceived, 2);
                    $newTds = bcadd($newTds, $rowTds, 2);
                    $newSettled = bcadd($newSettled, bcadd($rowReceived, bcadd($rowTds, $rowDeduction, 2), 2), 2);
                }

                $invoiceTotal = $this->storedDecimal($locked->invoice_total);
                $newBalance = bcsub($invoiceTotal, $newSettled, 2);
                if (bccomp($newBalance, '0', 2) === -1) {
                    $newBalance = '0.00';
                }

                $paymentStatus = BrokerInvoicePaymentStatus::Partial;
                $invoiceStatus = BrokerInvoiceStatus::Issued;
                if (bccomp($newBalance, '0', 2) === 0 && bccomp($invoiceTotal, '0', 2) === 1) {
                    $paymentStatus = BrokerInvoicePaymentStatus::Paid;
                    $invoiceStatus = BrokerInvoiceStatus::Paid;
                } elseif (bccomp($newSettled, '0', 2) === 0) {
                    $paymentStatus = BrokerInvoicePaymentStatus::Unpaid;
                }

                $locked->forceFill([
                    'amount_received' => $newReceived,
                    'customer_tds_amount' => $newTds,
                    'balance_due' => $newBalance,
                    'payment_status' => $paymentStatus->value,
                    'status' => $invoiceStatus,
                    'charges_locked_at' => $activePayments->isEmpty() ? null : $locked->charges_locked_at,
                ])->save();

                $this->audit->write(
                    AuditAction::Updated,
                    BrokerInvoicePayment::class,
                    $lockedPayment->id,
                    remark: 'Reverse Broker customer invoice payment: '.$reason,
                    before: $paymentBefore,
                    after: null,
                );

                $this->audit->write(
                    AuditAction::Updated,
                    BrokerInvoice::class,
                    $locked->id,
                    remark: 'Recalculate invoice after payment reversal: '.$reason,
                    before: $before,
                    after: $locked->fresh(['payments'])?->toArray(),
                );

                return $locked->fresh(['payments']) ?? $locked;
            });
        });
    }

    public function cancel(BrokerInvoice $invoice, User $actor, string $reason): BrokerInvoice
    {
        $company = Company::query()->findOrFail($invoice->company_id);
        $branch = Branch::query()->findOrFail($invoice->branch_id);
        $this->assertSourceWorkflowMutation($actor, $company, $branch, $invoice, 'cancel');

        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['cancellation_remark' => 'Cancellation reason is required.']);
        }

        return $this->auditedTransaction->run(function () use ($invoice, $company, $branch, $actor, $reason): BrokerInvoice {
            return $this->withTenant($company, $branch, function () use ($invoice, $company, $branch, $actor, $reason): BrokerInvoice {
                $locked = BrokerInvoice::query()
                    ->whereKey($invoice->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($locked->status === BrokerInvoiceStatus::Cancelled) {
                    throw new BrokerConflictException('Invoice is already cancelled.');
                }

                $this->assertNoPaymentsRecorded($locked, 'Invoices with payments cannot be cancelled.');

                $before = $locked->toArray();

                $receiptIds = BrokerInvoiceLine::query()
                    ->where('broker_invoice_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->pluck('lorry_receipt_id')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                BrokerInvoiceLine::query()
                    ->where('broker_invoice_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->each(fn (BrokerInvoiceLine $line) => $line->delete());

                if ($locked->custom_invoice_type === null && $receiptIds !== []) {
                    LorryReceipt::query()
                        ->whereIn('id', $receiptIds)
                        ->where('status', LrStatus::Invoiced->value)
                        ->update(['status' => LrStatus::Delivered->value]);
                }

                $locked->forceFill([
                    'status' => BrokerInvoiceStatus::Cancelled,
                    'payment_status' => BrokerInvoicePaymentStatus::Unpaid->value,
                    'cancelled_at' => CarbonImmutable::now('UTC'),
                    'cancellation_remark' => $reason,
                ])->save();

                $this->audit->write(
                    AuditAction::Updated,
                    BrokerInvoice::class,
                    $locked->id,
                    remark: 'Cancel Broker customer invoice: '.$reason,
                    before: $before,
                    after: $locked->fresh(['lines'])?->toArray(),
                );

                $fresh = $locked->fresh(['lines', 'payments', 'billingCustomer']) ?? $locked;
                $this->accounting->postBrokerInvoiceCancelled($locked, $actor, $reason);
                app(OperationalNotificationBridge::class)->brokerInvoiceCancelled($company, $branch, $fresh, $reason, $actor);

                return $fresh;
            });
        });
    }

    public function softDelete(BrokerInvoice $invoice, User $actor, string $remark): void
    {
        $company = Company::query()->findOrFail($invoice->company_id);
        $branch = Branch::query()->findOrFail($invoice->branch_id);
        $this->assertSourceWorkflowMutation($actor, $company, $branch, $invoice, 'cancel');

        $remark = trim($remark);
        if ($remark === '') {
            throw ValidationException::withMessages(['delete_remark' => 'Deletion reason is required.']);
        }

        $this->auditedTransaction->run(function () use ($invoice, $company, $branch, $actor, $remark): void {
            $this->withTenant($company, $branch, function () use ($invoice, $company, $branch, $actor, $remark): void {
                $locked = BrokerInvoice::query()
                    ->whereKey($invoice->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($locked->status === BrokerInvoiceStatus::Cancelled) {
                    throw new BrokerConflictException('Cancelled invoices cannot be deleted.');
                }

                $this->assertNoPaymentsRecorded($locked, 'Invoices with payments cannot be deleted.');
                $this->assertLatestDeletableInScope($locked, $company, $branch);

                $before = $locked->toArray();

                $receiptIds = BrokerInvoiceLine::query()
                    ->where('broker_invoice_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->pluck('lorry_receipt_id')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                $this->accounting->postBrokerInvoiceCancelled($locked, $actor, $remark);

                BrokerInvoiceLine::query()
                    ->where('broker_invoice_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->each(fn (BrokerInvoiceLine $line) => $line->delete());

                if ($locked->custom_invoice_type === null && $receiptIds !== []) {
                    LorryReceipt::query()
                        ->whereIn('id', $receiptIds)
                        ->where('status', LrStatus::Invoiced->value)
                        ->update(['status' => LrStatus::Delivered->value]);
                }

                $locked->forceFill([
                    'cancellation_remark' => $remark,
                ])->save();

                $locked->delete();

                $this->audit->write(
                    AuditAction::Deleted,
                    BrokerInvoice::class,
                    $locked->id,
                    remark: 'Delete Broker customer invoice: '.$remark,
                    before: $before,
                    after: null,
                );
            });
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function resolveReceiptIdsFromPayload(
        Company $company,
        Branch $branch,
        array $payload,
        string $billingCustomerId,
        ?string $excludeInvoiceId = null,
    ): array {
        $ids = array_values(array_unique(array_map('strval', $payload['lorry_receipt_ids'] ?? [])));
        if ($ids !== []) {
            return $ids;
        }

        $memoNumbers = array_values(array_unique(array_filter(array_map(
            static fn (mixed $m): string => trim((string) $m),
            is_array($payload['memo_numbers'] ?? null) ? $payload['memo_numbers'] : [],
        ), static fn (string $m): bool => $m !== '')));

        if ($memoNumbers === []) {
            return [];
        }

        $receipts = $this->eligibleReceiptsQuery($company, $branch, $billingCustomerId, $excludeInvoiceId)
            ->whereHas('delivery', function ($query) use ($memoNumbers): void {
                $query->whereIn('memo_number', $memoNumbers)
                    ->whereNull('deleted_at');
            })
            ->with('delivery')
            ->get();

        $foundMemos = $receipts
            ->map(fn (LorryReceipt $lr): string => (string) ($lr->delivery->memo_number ?? ''))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (count($foundMemos) !== count($memoNumbers)) {
            throw ValidationException::withMessages([
                'memo_numbers' => 'One or more selected memos are invalid or ineligible for this customer.',
            ]);
        }

        return array_values($receipts->pluck('id')->map(fn (mixed $id): string => (string) $id)->all());
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{invoice_date: string, due_date: string|null, manual_invoice_number: string|null}
     */
    private function validateDatesAndManualNumber(
        Company $company,
        array $payload,
        ?string $ignoreInvoiceId = null,
    ): array {
        $invoiceDate = filled($payload['invoice_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['invoice_date'])->toDateString()
            : CarbonImmutable::now('Asia/Kolkata')->toDateString();

        $dueDate = filled($payload['due_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['due_date'])->toDateString()
            : null;

        if ($dueDate !== null && $dueDate < $invoiceDate) {
            throw ValidationException::withMessages([
                'due_date' => 'Due date cannot be earlier than invoice date.',
            ]);
        }

        $manualNumber = filled($payload['manual_invoice_number'] ?? null)
            ? trim((string) $payload['manual_invoice_number'])
            : null;

        if ($manualNumber !== null) {
            if (mb_strlen($manualNumber) > 64) {
                throw ValidationException::withMessages([
                    'manual_invoice_number' => 'Manual invoice number may not exceed 64 characters.',
                ]);
            }

            if (! preg_match('/^[A-Za-z0-9\-\/_. ]+$/', $manualNumber)) {
                throw ValidationException::withMessages([
                    'manual_invoice_number' => 'Manual invoice number must be alphanumeric.',
                ]);
            }

            $exists = BrokerInvoice::query()
                ->where('company_id', $company->id)
                ->where('manual_invoice_number', $manualNumber)
                ->whereNull('deleted_at')
                ->when($ignoreInvoiceId !== null, fn ($q) => $q->where('id', '!=', $ignoreInvoiceId))
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages([
                    'manual_invoice_number' => 'This manual invoice number is already used in this company.',
                ]);
            }
        }

        return [
            'invoice_date' => $invoiceDate,
            'due_date' => $dueDate,
            'manual_invoice_number' => $manualNumber,
        ];
    }

    private function assertNoPaymentsRecorded(BrokerInvoice $invoice, string $message): void
    {
        if (
            $invoice->payments()->whereNull('deleted_at')->exists()
            || $invoice->payment_status !== BrokerInvoicePaymentStatus::Unpaid
            || bccomp($this->storedDecimal($invoice->amount_received), '0', 2) === 1
            || bccomp($this->storedDecimal($invoice->customer_tds_amount), '0', 2) === 1
        ) {
            throw new BrokerConflictException($message);
        }
    }

    private function assertLatestDeletableInScope(BrokerInvoice $invoice, Company $company, Branch $branch): void
    {
        $query = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at');

        if (! $this->visibility->isShared($company)) {
            $query->where('branch_id', $branch->id);
        }

        $latest = $query
            ->orderByDesc('created_at')
            ->orderByRaw('LENGTH(invoice_number) DESC')
            ->orderByDesc('invoice_number')
            ->orderByDesc('id')
            ->first();

        if ($latest === null || $latest->id !== $invoice->id) {
            throw new BrokerConflictException('Only the latest eligible invoice in scope can be deleted.');
        }
    }

    /**
     * @param  Collection<int, LorryReceipt>  $receipts
     * @return array{
     *     lines: list<array<string, mixed>>,
     *     taxable_base: string
     * }
     */
    private function buildLinePayloads(Collection $receipts): array
    {
        $lines = [];
        $taxableBase = '0.00';

        foreach ($receipts as $receipt) {
            $amounts = $this->computeLineAmounts($receipt);
            $hire = $receipt->lorryHire;
            $lines[] = [
                'lorry_receipt_id' => $receipt->id,
                'lorry_hire_id' => $hire?->id,
                'lr_number' => $receipt->lr_number,
                'memo_number' => $receipt->delivery?->memo_number,
                'pod_number' => $receipt->delivery?->pod_number,
                ...$amounts,
            ];
            $taxableBase = bcadd($taxableBase, $this->storedDecimal($amounts['line_total']), 2);
        }

        return ['lines' => $lines, 'taxable_base' => $taxableBase];
    }

    /**
     * @return array{
     *     lorry_receipt_id: string,
     *     lr_number: string,
     *     freight_amount: string,
     *     charges_amount: string,
     *     shortage_damage_amount: string,
     *     line_total: string
     * }
     */
    private function computeLineAmounts(LorryReceipt $receipt): array
    {
        return [
            'lorry_receipt_id' => $receipt->id,
            'lr_number' => (string) $receipt->lr_number,
            ...$this->calculator->lineAmounts([$receipt])[(string) $receipt->id],
        ];
    }

    /**
     * @param  list<string>  $lorryReceiptIds
     * @return Collection<int, LorryReceipt>
     */
    private function resolvePreviewReceipts(Company $company, Branch $branch, array $lorryReceiptIds): Collection
    {
        if ($lorryReceiptIds === []) {
            throw ValidationException::withMessages([
                'lorry_receipt_ids' => 'Select at least one Lorry Receipt.',
            ]);
        }

        $receipts = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereIn('id', $lorryReceiptIds)
            ->whereNull('deleted_at')
            ->with(['lorryHire', 'delivery', 'billingCustomer'])
            ->get();

        if ($receipts->count() !== count($lorryReceiptIds)) {
            throw ValidationException::withMessages([
                'lorry_receipt_ids' => 'One or more Lorry Receipts are invalid.',
            ]);
        }

        return $receipts;
    }

    /**
     * @param  list<string>  $lorryReceiptIds
     * @return Collection<int, LorryReceipt>
     */
    private function resolveEligibleReceiptsForCreate(
        Company $company,
        Branch $branch,
        array $lorryReceiptIds,
        string $billingCustomerId,
    ): Collection {
        $receipts = $this->resolvePreviewReceipts($company, $branch, $lorryReceiptIds);
        $customerIds = [];

        foreach ($receipts as $receipt) {
            $this->assertDeliveredBrokerReceipt($receipt);

            if ($receipt->billing_customer_party_id !== $billingCustomerId) {
                throw new BrokerConflictException('All selected LRs must share the same billing customer.');
            }

            $customerIds[$receipt->billing_customer_party_id ?? ''] = true;

            if ($receipt->lorryHire === null || $receipt->lorryHire->status === LorryHireStatus::Cancelled) {
                throw new BrokerConflictException('Each LR must have an active Lorry Hire.');
            }
        }

        if (count($customerIds) !== 1) {
            throw new BrokerConflictException('All selected LRs must share the same billing customer.');
        }

        return $receipts;
    }

    /**
     * @param  list<string>  $lorryReceiptIds
     * @return Collection<int, LorryReceipt>
     */
    private function resolveEligibleReceiptsForUpdate(
        Company $company,
        Branch $branch,
        array $lorryReceiptIds,
        string $billingCustomerId,
        string $invoiceId,
    ): Collection {
        $receipts = $this->resolvePreviewReceipts($company, $branch, $lorryReceiptIds);
        $existingIds = BrokerInvoiceLine::query()
            ->where('broker_invoice_id', $invoiceId)
            ->whereNull('deleted_at')
            ->pluck('lorry_receipt_id')
            ->filter()
            ->map(fn (mixed $id): string => (string) $id)
            ->all();
        $existingSet = array_flip($existingIds);

        foreach ($receipts as $receipt) {
            if ($receipt->workflow_context !== LrWorkflowContext::Broker) {
                throw new BrokerConflictException('Only Broker workflow LRs can be invoiced.');
            }

            $isCurrentlyOnInvoice = isset($existingSet[$receipt->id]);
            $validStatus = $receipt->status === LrStatus::Delivered
                || ($isCurrentlyOnInvoice && $receipt->status === LrStatus::Invoiced);

            if (! $validStatus || $receipt->delivered_at === null) {
                throw new BrokerConflictException('Only delivered LRs can be invoiced.');
            }

            if ($receipt->billing_customer_party_id !== $billingCustomerId) {
                throw new BrokerConflictException('All selected LRs must share the same billing customer.');
            }

            if ($receipt->lorryHire === null || $receipt->lorryHire->status === LorryHireStatus::Cancelled) {
                throw new BrokerConflictException('Each LR must have an active Lorry Hire.');
            }
        }

        return $receipts;
    }

    private function assertNotAlreadyInvoiced(Company $company, string $lorryReceiptId, ?string $excludeInvoiceId = null): void
    {
        $exists = BrokerInvoiceLine::query()
            ->where('company_id', $company->id)
            ->where('lorry_receipt_id', $lorryReceiptId)
            ->whereNull('deleted_at')
            ->whereHas('brokerInvoice', function ($query) use ($excludeInvoiceId): void {
                $query->whereNull('deleted_at')
                    ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value)
                    ->when($excludeInvoiceId !== null, fn ($q) => $q->where('id', '!=', $excludeInvoiceId));
            })
            ->exists();

        if ($exists) {
            throw new BrokerConflictException('One or more LRs are already on an active customer invoice.');
        }
    }

    private function assertDeliveredBrokerReceipt(LorryReceipt $receipt): void
    {
        if ($receipt->workflow_context !== LrWorkflowContext::Broker) {
            throw new BrokerConflictException('Only Broker workflow LRs can be invoiced.');
        }

        if ($receipt->status !== LrStatus::Delivered || $receipt->delivered_at === null) {
            throw new BrokerConflictException('Only delivered LRs can be invoiced.');
        }
    }

    /**
     * @return Builder<LorryReceipt>
     */
    private function eligibleReceiptsQuery(
        Company $company,
        Branch $branch,
        ?string $billingCustomerId,
        ?string $excludeInvoiceId = null,
    ) {
        $invoicedIds = BrokerInvoiceLine::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->whereHas('brokerInvoice', function ($query) use ($excludeInvoiceId): void {
                $query->whereNull('deleted_at')
                    ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value)
                    ->when($excludeInvoiceId !== null, fn ($q) => $q->where('id', '!=', $excludeInvoiceId));
            })
            ->pluck('lorry_receipt_id');

        $currentInvoiceLrIds = $excludeInvoiceId === null
            ? []
            : BrokerInvoiceLine::query()
                ->where('broker_invoice_id', $excludeInvoiceId)
                ->whereNull('deleted_at')
                ->pluck('lorry_receipt_id')
                ->filter()
                ->all();

        $builder = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->where(function ($query) use ($currentInvoiceLrIds): void {
                $query->where('status', LrStatus::Delivered->value);
                if ($currentInvoiceLrIds !== []) {
                    $query->orWhere(function ($q) use ($currentInvoiceLrIds): void {
                        $q->whereIn('id', $currentInvoiceLrIds)
                            ->where('status', LrStatus::Invoiced->value);
                    });
                }
            })
            ->whereNotNull('delivered_at')
            ->whereNull('deleted_at')
            ->whereNotIn('id', $invoicedIds)
            ->whereHas('lorryHire', function ($query): void {
                $query->whereNull('deleted_at')
                    ->where('status', '!=', LorryHireStatus::Cancelled->value);
            })
            ->with(['billingCustomer', 'lorryHire', 'delivery'])
            ->orderBy('lr_date')
            ->orderBy('lr_number');

        if (filled($billingCustomerId)) {
            $builder->where('billing_customer_party_id', $billingCustomerId);
        }

        return $builder;
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: array<string, mixed>|null}
     */
    private function computeTaxTotals(
        Company $company,
        Branch $branch,
        string $baseFreight,
        string $additional,
        ?Party $billingCustomer = null,
    ): array {
        $taxableBase = bcadd($this->storedDecimal($baseFreight), $this->storedDecimal($additional), 2);
        $tax = $this->calculator->taxTotals($company, $branch, $taxableBase, $billingCustomer);

        return [$tax['taxable_total'], $tax['gst_amount'], $tax['invoice_total'], $tax['gst_rate_snapshot']];
    }

    private function assertCanCreate(User $actor, Company $company, Branch $branch): void
    {
        if ($actor->id === $company->owner_user_id) {
            return;
        }

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_INVOICE_CREATE, $company, $branch)) {
            throw new BrokerAuthorizationException('Not authorized to create Broker customer invoices.');
        }
    }

    private function assertCanEdit(User $actor, Company $company, Branch $branch): void
    {
        if ($actor->id === $company->owner_user_id) {
            return;
        }

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_INVOICE_EDIT, $company, $branch)) {
            throw new BrokerAuthorizationException('Not authorized to edit Broker customer invoices.');
        }
    }

    private function assertCanCancel(User $actor, Company $company, Branch $branch): void
    {
        if ($actor->id === $company->owner_user_id) {
            return;
        }

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_INVOICE_CANCEL, $company, $branch)) {
            throw new BrokerAuthorizationException('Not authorized to cancel Broker customer invoices.');
        }
    }

    private function assertBrokerEntitled(Company $company): void
    {
        $this->entitlementGate->assertBranchMutationAllowed($company);

        if (! $this->entitlements->isEntitled($company, SubscriptionModule::Broker)) {
            throw new BrokerDomainException('Broker module is not entitled for this company.');
        }

        $capabilities = app(CompanyCapabilityResolver::class);
        if (! $capabilities->allowsMutate($company, CompanyCapabilities::BROKER_INVOICES)) {
            throw new BrokerDomainException($capabilities->denyMessage($company, CompanyCapabilities::BROKER_INVOICES));
        }
    }

    /**
     * HTTP / service entry for source-workflow authorization on an existing invoice.
     *
     * @param  'edit'|'pay'|'cancel'|'print'|'view'  $operation
     */
    public function assertAuthorizedForInvoice(
        User $actor,
        Company $company,
        Branch $branch,
        BrokerInvoice $invoice,
        string $operation,
    ): void {
        if (in_array($operation, ['view', 'print'], true)) {
            $this->assertSourceWorkflowAccess($actor, $company, $branch, $invoice, $operation);

            return;
        }

        $this->assertSourceWorkflowMutation($actor, $company, $branch, $invoice, $operation);
    }

    /**
     * Authorize mutate/pay/cancel against the invoice's actual Bilty workflow sources.
     * OwnFleet-only invoices must not require the Broker Invoice add-on.
     *
     * @param  'edit'|'pay'|'cancel'  $operation
     */
    private function assertSourceWorkflowMutation(
        User $actor,
        Company $company,
        Branch $branch,
        BrokerInvoice $invoice,
        string $operation,
    ): void {
        $this->entitlementGate->assertBranchMutationAllowed($company);
        $this->assertSourceWorkflowAccess($actor, $company, $branch, $invoice, $operation);
    }

    /**
     * @param  'edit'|'pay'|'cancel'|'print'|'view'  $operation
     */
    private function assertSourceWorkflowAccess(
        User $actor,
        Company $company,
        Branch $branch,
        BrokerInvoice $invoice,
        string $operation,
    ): void {
        $required = $this->workflowContextsForInvoice($invoice);
        $access = $this->ftlAccess();
        $allowed = match ($operation) {
            'view' => $access->viewableContexts($actor, $company, $branch),
            'edit' => $access->editableContexts($actor, $company, $branch),
            'pay' => $access->payableContexts($actor, $company, $branch),
            'cancel' => $access->cancellableContexts($actor, $company, $branch),
            'print' => $access->printableContexts($actor, $company, $branch),
            default => throw new BrokerDomainException('Unsupported invoice settlement operation.'),
        };

        try {
            $access->assertCovers($required, $allowed, $operation);
        } catch (FtlInvoiceAuthorizationException $e) {
            throw new BrokerAuthorizationException($e->getMessage(), previous: $e);
        }
    }

    /**
     * @return list<LrWorkflowContext>
     */
    private function workflowContextsForInvoice(BrokerInvoice $invoice): array
    {
        $receiptIds = BrokerInvoiceLine::query()
            ->where('broker_invoice_id', $invoice->id)
            ->whereNotNull('lorry_receipt_id')
            ->pluck('lorry_receipt_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($receiptIds === []) {
            // Custom Broker invoices without LR linkage remain Broker-scoped.
            return [LrWorkflowContext::Broker];
        }

        $contexts = LorryReceipt::query()
            ->whereIn('id', $receiptIds)
            ->get(['workflow_context'])
            ->map(static function (LorryReceipt $receipt): LrWorkflowContext {
                $value = $receipt->workflow_context;

                return $value instanceof LrWorkflowContext
                    ? $value
                    : LrWorkflowContext::from((string) $value);
            })
            ->unique(static fn (LrWorkflowContext $context): string => $context->value)
            ->values()
            ->all();

        if ($contexts === []) {
            throw new BrokerDomainException('Invoice source workflow cannot be determined.');
        }

        return $contexts;
    }

    private function ensureTenantMatches(Company $company, Branch $branch): void
    {
        if ($branch->company_id !== $company->id) {
            throw new BrokerDomainException('Branch does not belong to company.');
        }
    }

    /**
     * @return numeric-string
     */
    private function money(mixed $value, ?string $field = null): string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            if ($field !== null) {
                throw ValidationException::withMessages([$field => 'Amount is invalid.']);
            }

            return '0.00';
        }

        return number_format((float) $value, 2, '.', '');
    }

    /**
     * @return numeric-string
     */
    private function storedDecimal(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0.00';
        }

        return number_format((float) $value, 2, '.', '');
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function withTenant(Company $company, Branch $branch, callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::inject(new TenantContext(
            companyId: $company->id,
            branchId: $branch->id,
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
}
