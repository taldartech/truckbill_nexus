<?php

declare(strict_types=1);

namespace App\Domains\CustomerInvoice\Ftl;

use App\Domains\Accounting\OperationalAccountingPoster;
use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\CustomerInvoice\Enums\InvoiceAdjustmentEntryKind;
use App\Domains\CustomerInvoice\Enums\InvoiceAdjustmentTaxTreatment;
use App\Domains\CustomerInvoice\Ftl\Exceptions\FtlInvoiceConflictException;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\OwnFleet\Invoice\Enums\TripInvoiceChargeType;
use App\Domains\OwnFleet\Invoice\Enums\TripInvoiceParticularsMode;
use App\Domains\OwnFleet\Invoice\TripInvoiceTdsResolver;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoiceCharge;
use App\Models\BrokerInvoiceLine;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Models\TripRouteLeg;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Money\DecimalMoney;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Unified FTL customer invoice lifecycle for Broker and OwnFleet Bilties (PO unified FTL invoice):
 * eligibility, authoritative preview, atomic creation and audited revision.
 *
 * FTL invoices persist in `broker_invoices` / `broker_invoice_lines` so payments, printing,
 * cancellation and accounting reuse the existing customer-invoice lifecycle. Partload billing
 * stays independent.
 */
final class FtlInvoiceService
{
    private const LINE_UNIQUE_INDEX = 'broker_inv_lines_company_lr_active_unique';

    private const FTL_CONTEXTS = [LrWorkflowContext::Broker, LrWorkflowContext::OwnFleet, LrWorkflowContext::Partload];

    public function __construct(
        private readonly FtlInvoiceAccess $access,
        private readonly FtlInvoiceEligibility $eligibility = new FtlInvoiceEligibility,
        private readonly FtlInvoiceCalculator $calculator = new FtlInvoiceCalculator,
        private readonly FtlInvoiceNumbering $numbering = new FtlInvoiceNumbering,
        private readonly FtlInvoiceBiltyGroups $groups = new FtlInvoiceBiltyGroups,
        private readonly FtlInvoiceChargeNormalizer $charges = new FtlInvoiceChargeNormalizer,
        private readonly TripInvoiceTdsResolver $tdsResolver = new TripInvoiceTdsResolver,
        private readonly OperationalAccountingPoster $accounting = new OperationalAccountingPoster,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * Invoice party visible in the Branch.
     *
     * Broker / OwnFleet require an active Customer role. Partload TBB invoices may bill the
     * Consignor without requiring an extra Customer role on that party.
     */
    public function resolveCustomer(Company $company, Branch $branch, string $customerId): Party
    {
        $party = Party::query()
            ->visibleInBranch($company->id, $branch->id)
            ->whereNull('deleted_at')
            ->whereKey($customerId)
            ->first();

        if ($party === null) {
            throw ValidationException::withMessages([
                'billing_customer_party_id' => 'Select a valid Customer.',
            ]);
        }

        $hasCustomerRole = $party->roles()
            ->where('role', PartyRoleType::Customer->value)
            ->whereNull('deleted_at')
            ->whereNull('deactivated_at')
            ->exists();

        if ($hasCustomerRole) {
            return $party;
        }

        if ($this->isPartloadTbbInvoiceParty($company, $branch, $party->id)) {
            return $party;
        }

        throw ValidationException::withMessages([
            'billing_customer_party_id' => 'Select a valid Customer.',
        ]);
    }

    /**
     * Whether this party is (or was) the derived billing party for a Partload TBB Bilty
     * in this branch — used to allow invoice selection without a Customer role.
     */
    public function isPartloadTbbInvoiceParty(Company $company, Branch $branch, string $partyId): bool
    {
        return LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Partload->value)
            ->where('freight_payment_term', PartloadFreightPaymentTerm::ToBeBilled->value)
            ->whereNull('deleted_at')
            ->where(function ($query) use ($partyId): void {
                $query->where('consignor_party_id', $partyId)
                    ->orWhere('billing_customer_party_id', $partyId);
            })
            ->exists();
    }

    /**
     * Delivered Bilties of this customer the actor may invoice (plus those already on `$invoice`).
     *
     * @return Collection<int, LorryReceipt>
     */
    public function eligibleReceipts(
        User $actor,
        Company $company,
        Branch $branch,
        Party $customer,
        ?BrokerInvoice $invoice = null,
    ): Collection {
        return $this->eligibility->eligibleReceipts(
            $company,
            $branch,
            $customer->id,
            $this->contextsFor($actor, $company, $branch, $invoice),
            $invoice?->id,
        );
    }

    /**
     * @return Collection<int, TripRouteLeg>
     */
    public function eligibleLegs(
        User $actor,
        Company $company,
        Branch $branch,
        Party $customer,
        ?BrokerInvoice $invoice = null,
    ): Collection {
        return $this->eligibility->eligibleLegs(
            $company,
            $branch,
            $customer->id,
            $this->contextsFor($actor, $company, $branch, $invoice),
            $invoice?->id,
        );
    }

    /**
     * Authoritative amounts for the current selection; nothing is persisted.
     *
     * @param  list<string>  $lorryReceiptIds
     * @param  array<mixed>  $rawCharges
     * @param  array<mixed>  $rawDeductions
     * @param  list<string>  $tripRouteLegIds
     * @return array<string, mixed>
     */
    public function preview(
        User $actor,
        Company $company,
        Branch $branch,
        Party $customer,
        array $lorryReceiptIds,
        ?BrokerInvoice $invoice = null,
        array $rawCharges = [],
        array $rawDeductions = [],
        array $tripRouteLegIds = [],
    ): array {
        ['receipts' => $receipts, 'legs' => $legs] = $this->eligibility->selectedItems(
            $company,
            $branch,
            $customer->id,
            $lorryReceiptIds,
            $tripRouteLegIds,
            $this->contextsFor($actor, $company, $branch, $invoice),
            $invoice?->id,
        );
        $charges = $this->charges->normalize($rawCharges);
        $deductions = $this->charges->normalizeDeductions($rawDeductions);
        $totals = $this->withTdsMeta(
            $this->calculator->invoiceTotalsForItems(
                $company,
                $branch,
                $receipts,
                $legs,
                $customer,
                $charges,
                $deductions,
            ),
            $customer,
        );

        return [
            'receipts' => $receipts,
            'legs' => $legs,
            'charges' => $charges,
            'deductions' => $deductions,
            'totals' => $totals,
        ];
    }

    public function suggestedInvoiceNumber(Company $company): string
    {
        return $this->numbering->suggestedNumber($company);
    }

    /**
     * @param  array{
     *     billing_customer_party_id: string,
     *     lorry_receipt_ids: list<string>,
     *     trip_route_leg_ids?: list<string>,
     *     invoice_date: string,
     *     due_date?: string|null,
     *     invoice_number: string,
     *     suggested_invoice_number: string,
     *     remark?: string|null,
     *     particulars_mode?: string|null,
     *     charges?: array<mixed>,
     *     deductions?: array<mixed>
     * }  $payload
     */
    public function create(User $actor, Company $company, Branch $branch, array $payload): BrokerInvoice
    {
        $this->assertSameTenant($company, $branch);
        $customer = $this->resolveCustomer($company, $branch, $payload['billing_customer_party_id']);
        $creatable = $this->access->creatableContexts($actor, $company, $branch);
        ['invoice_date' => $invoiceDate, 'due_date' => $dueDate] = $this->dates($payload);
        $remark = $this->optionalText($payload['remark'] ?? null);
        $requestedNumber = trim($payload['invoice_number']);
        $particulars = $this->particularsMode($payload['particulars_mode'] ?? null);
        $normalizedCharges = $this->charges->normalize($payload['charges'] ?? []);
        $normalizedDeductions = $this->charges->normalizeDeductions($payload['deductions'] ?? []);

        try {
            return $this->auditedTransaction->run(fn (): BrokerInvoice => $this->withTenant($company, $branch, function () use (
                $actor, $company, $branch, $customer, $creatable, $payload, $invoiceDate, $dueDate, $remark, $requestedNumber, $particulars, $normalizedCharges, $normalizedDeductions,
            ): BrokerInvoice {
                ['receipts' => $receipts, 'legs' => $legs] = $this->eligibility->selectedItems(
                    $company,
                    $branch,
                    $customer->id,
                    $payload['lorry_receipt_ids'],
                    $payload['trip_route_leg_ids'] ?? [],
                    self::FTL_CONTEXTS,
                    lockForUpdate: true,
                );
                $contexts = $this->contextsOf($receipts);
                if ($legs->isNotEmpty() && ! in_array(LrWorkflowContext::OwnFleet, $contexts, true)) {
                    $contexts[] = LrWorkflowContext::OwnFleet;
                }
                $this->access->assertCovers($contexts, $creatable, 'create');

                $totals = $this->withTdsMeta(
                    $this->calculator->invoiceTotalsForItems($company, $branch, $receipts, $legs, $customer, $normalizedCharges, $normalizedDeductions),
                    $customer,
                );
                $invoiceId = (string) Str::uuid();
                $number = $this->numbering->reserve($company, $requestedNumber, $payload['suggested_invoice_number'], $invoiceId);
                $single = ($receipts->count() === 1 && $legs->isEmpty()) ? $receipts->first() : null;

                $invoice = BrokerInvoice::query()->create([
                    'id' => $invoiceId,
                    'company_id' => $company->id,
                    'branch_id' => $branch->id,
                    'lorry_receipt_id' => $single?->id,
                    'lorry_hire_id' => $single?->lorryHire?->id,
                    'billing_customer_party_id' => $customer->id,
                    'invoice_number' => $number,
                    'status' => BrokerInvoiceStatus::Issued,
                    'payment_status' => BrokerInvoicePaymentStatus::Unpaid->value,
                    'remark' => $remark,
                    'particulars_mode' => $particulars->value,
                    'invoice_date' => $invoiceDate,
                    'due_date' => $dueDate,
                    'taxable_total' => $totals['taxable_total'],
                    'additional_charges_total' => $totals['invoice_charges_total'],
                    'invoice_deductions_total' => $totals['invoice_deductions_total'],
                    'gst_amount' => $totals['gst_amount'],
                    'invoice_total' => $totals['invoice_total'],
                    'amount_received' => '0.00',
                    'customer_tds_amount' => '0.00',
                    'invoice_tds_rate_percent' => $totals['invoice_tds_rate_percent'],
                    'tds_basis_freight' => $totals['tds_basis_freight'],
                    'balance_due' => $totals['invoice_total'],
                    'gst_rate_snapshot' => $this->financialSnapshot($totals),
                    'created_by_user_id' => $actor->id,
                ]);

                $this->writeLines($invoice, $receipts, $totals['lines'], $legs, $totals['leg_lines']);
                $this->writeCharges($invoice, $normalizedCharges, $normalizedDeductions);
                $this->markInvoiced($company, $receipts->modelKeys());
                $legLrIds = [];
                foreach ($legs as $selectedLeg) {
                    $legReceiptId = $selectedLeg->lorry_receipt_id;
                    if (is_string($legReceiptId) && $legReceiptId !== '') {
                        $legLrIds[] = $legReceiptId;
                    }
                }
                $this->syncLegWiseLrStatuses($company, array_values(array_unique($legLrIds)));

                $this->audit->write(
                    AuditAction::Created,
                    BrokerInvoice::class,
                    $invoice->id,
                    remark: $remark ?? 'Create FTL customer invoice',
                    after: $invoice->fresh(['lines', 'billingCustomer'])?->toArray(),
                );

                $this->accounting->postBrokerInvoiceIssued($invoice->fresh() ?? $invoice, $actor);

                return $invoice->fresh(['lines', 'billingCustomer']) ?? $invoice;
            }));
        } catch (UniqueConstraintViolationException $e) {
            throw $this->translateUniqueViolation($e, $requestedNumber);
        }
    }

    /**
     * Revise Bilties, dates and remarks of an unpaid invoice. The invoice number and customer
     * are immutable; the edit remark is mandatory and audited.
     *
     * @param  array{
     *     lorry_receipt_ids: list<string>,
     *     trip_route_leg_ids?: list<string>,
     *     invoice_date: string,
     *     due_date?: string|null,
     *     remark?: string|null,
     *     edit_remark: string,
     *     particulars_mode?: string|null,
     *     charges?: array<mixed>,
     *     deductions?: array<mixed>
     * }  $payload
     */
    public function update(User $actor, BrokerInvoice $invoice, array $payload): BrokerInvoice
    {
        $company = Company::query()->findOrFail($invoice->company_id);
        $branch = Branch::query()->findOrFail($invoice->branch_id);
        $editRemark = trim($payload['edit_remark']);
        if ($editRemark === '') {
            throw ValidationException::withMessages(['edit_remark' => 'Edit Remark is required.']);
        }
        ['invoice_date' => $invoiceDate, 'due_date' => $dueDate] = $this->dates($payload);
        $remark = $this->optionalText($payload['remark'] ?? null);
        $particulars = $this->particularsMode($payload['particulars_mode'] ?? null);
        $normalizedCharges = $this->charges->normalize($payload['charges'] ?? []);
        $normalizedDeductions = $this->charges->normalizeDeductions($payload['deductions'] ?? []);

        try {
            return $this->auditedTransaction->run(fn (): BrokerInvoice => $this->withTenant($company, $branch, function () use (
                $actor, $invoice, $company, $branch, $payload, $invoiceDate, $dueDate, $remark, $editRemark, $particulars, $normalizedCharges, $normalizedDeductions,
            ): BrokerInvoice {
                $locked = BrokerInvoice::query()
                    ->whereKey($invoice->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->firstOrFail();
                $previousReceipts = $this->assertEditable($actor, $company, $branch, $locked);
                $editable = $this->access->editableContexts($actor, $company, $branch);

                $previousLegLrIds = BrokerInvoiceLine::query()
                    ->where('company_id', $company->id)
                    ->where('broker_invoice_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->whereNotNull('trip_route_leg_id')
                    ->whereNotNull('lorry_receipt_id')
                    ->pluck('lorry_receipt_id')
                    ->all();

                $customer = $this->resolveCustomer($company, $branch, (string) $locked->billing_customer_party_id);
                ['receipts' => $receipts, 'legs' => $legs] = $this->eligibility->selectedItems(
                    $company,
                    $branch,
                    $customer->id,
                    $payload['lorry_receipt_ids'],
                    $payload['trip_route_leg_ids'] ?? [],
                    self::FTL_CONTEXTS,
                    $locked->id,
                    lockForUpdate: true,
                );
                $contexts = $this->contextsOf($receipts);
                if ($legs->isNotEmpty() && ! in_array(LrWorkflowContext::OwnFleet, $contexts, true)) {
                    $contexts[] = LrWorkflowContext::OwnFleet;
                }
                $this->access->assertCovers($contexts, $editable, 'edit');

                $before = $locked->fresh(['lines'])?->toArray();
                $previousDate = $locked->invoice_date?->toDateString();
                $previousAccounting = $this->accountingFingerprint($locked, $previousDate);
                if ($locked->charges_locked_at !== null) {
                    throw new FtlInvoiceConflictException('Additional charges are locked after the first payment.');
                }

                $totals = $this->withTdsMeta(
                    $this->calculator->invoiceTotalsForItems($company, $branch, $receipts, $legs, $customer, $normalizedCharges, $normalizedDeductions),
                    $customer,
                );

                $removedIds = array_values(array_diff($previousReceipts->modelKeys(), $receipts->modelKeys()));
                $addedIds = array_values(array_diff($receipts->modelKeys(), $previousReceipts->modelKeys()));

                BrokerInvoiceLine::query()
                    ->where('broker_invoice_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->each(fn (BrokerInvoiceLine $line) => $line->delete());
                $this->writeLines($locked, $receipts, $totals['lines'], $legs, $totals['leg_lines']);
                $this->replaceCharges($locked, $normalizedCharges, $normalizedDeductions);

                if ($removedIds !== []) {
                    $this->revertInvoicedStatuses($company, $removedIds);
                }
                $this->markInvoiced($company, $addedIds);
                $allLegParentLrIds = array_values(array_unique(array_merge(
                    $previousLegLrIds,
                    $legs->pluck('lorry_receipt_id')->filter()->all(),
                )));
                $this->syncLegWiseLrStatuses($company, $allLegParentLrIds);

                $single = ($receipts->count() === 1 && $legs->isEmpty()) ? $receipts->first() : null;
                $locked->forceFill([
                    'lorry_receipt_id' => $single?->id,
                    'lorry_hire_id' => $single?->lorryHire?->id,
                    'invoice_date' => $invoiceDate,
                    'due_date' => $dueDate,
                    'remark' => $remark,
                    'particulars_mode' => $particulars->value,
                    'taxable_total' => $totals['taxable_total'],
                    'additional_charges_total' => $totals['invoice_charges_total'],
                    'invoice_deductions_total' => $totals['invoice_deductions_total'],
                    'gst_amount' => $totals['gst_amount'],
                    'invoice_total' => $totals['invoice_total'],
                    'invoice_tds_rate_percent' => $totals['invoice_tds_rate_percent'],
                    'tds_basis_freight' => $totals['tds_basis_freight'],
                    'balance_due' => $totals['invoice_total'],
                    'gst_rate_snapshot' => $this->financialSnapshot($totals),
                ])->save();

                $this->audit->write(
                    AuditAction::Updated,
                    BrokerInvoice::class,
                    $locked->id,
                    remark: $editRemark,
                    before: $before,
                    after: $locked->fresh(['lines', 'billingCustomer'])?->toArray(),
                );

                $fresh = $locked->fresh() ?? $locked;
                if ($this->accountingFingerprint($fresh, $invoiceDate) !== $previousAccounting) {
                    $this->accounting->postBrokerInvoiceRevised($fresh, $actor, $editRemark);
                }

                return $locked->fresh(['lines', 'billingCustomer']) ?? $locked;
            }));
        } catch (UniqueConstraintViolationException $e) {
            throw $this->translateUniqueViolation($e, (string) $invoice->invoice_number);
        }
    }

    /**
     * Lifecycle restrictions plus the actor's edit access to every workflow already on the invoice.
     *
     * @return Collection<int, LorryReceipt> The invoice's current Bilties.
     */
    public function assertEditable(User $actor, Company $company, Branch $branch, BrokerInvoice $invoice): Collection
    {
        $this->assertRevisable($invoice);
        $receipts = $this->invoiceReceipts($invoice);
        $this->access->assertCovers(
            $this->contextsOf($receipts),
            $this->access->editableContexts($actor, $company, $branch),
            'edit',
        );

        return $receipts;
    }

    /**
     * Financial / lifecycle restrictions on revising an invoice.
     */
    public function assertRevisable(BrokerInvoice $invoice): void
    {
        $blocker = match (true) {
            $invoice->status === BrokerInvoiceStatus::Cancelled => 'Cancelled invoices cannot be edited.',
            $invoice->custom_invoice_type !== null => 'Custom invoices are not edited from the FTL invoice screen.',
            $invoice->payments()->whereNull('deleted_at')->exists(),
            $invoice->payment_status !== BrokerInvoicePaymentStatus::Unpaid,
            bccomp(DecimalMoney::normalize($invoice->amount_received, 2), '0.00', 2) === 1,
            bccomp(DecimalMoney::normalize($invoice->customer_tds_amount, 2), '0.00', 2) === 1 => 'Invoices with recorded payments cannot be edited.',
            default => null,
        };

        if ($blocker !== null) {
            throw new FtlInvoiceConflictException($blocker);
        }
    }

    /**
     * Bilties currently on the invoice.
     *
     * @return Collection<int, LorryReceipt>
     */
    public function invoiceReceipts(BrokerInvoice $invoice): Collection
    {
        $ids = BrokerInvoiceLine::query()
            ->where('broker_invoice_id', $invoice->id)
            ->whereNull('deleted_at')
            ->whereNotNull('lorry_receipt_id')
            ->pluck('lorry_receipt_id')
            ->all();

        return LorryReceipt::query()
            ->where('company_id', $invoice->company_id)
            ->whereIn('id', $ids)
            ->with(FtlInvoiceEligibility::PRESENTATION_RELATIONS)
            ->get();
    }

    /**
     * Workflows eligible for this actor: create rights for a new invoice, edit rights when revising.
     *
     * @return list<LrWorkflowContext>
     */
    private function contextsFor(User $actor, Company $company, Branch $branch, ?BrokerInvoice $invoice): array
    {
        return $invoice === null
            ? $this->access->creatableContexts($actor, $company, $branch)
            : $this->access->editableContexts($actor, $company, $branch);
    }

    /**
     * @param  Collection<int, LorryReceipt>  $receipts
     * @return list<LrWorkflowContext>
     */
    private function contextsOf(Collection $receipts): array
    {
        return array_values(array_unique(
            $receipts->map(fn (LorryReceipt $receipt): LrWorkflowContext => $receipt->workflow_context)->all(),
            SORT_REGULAR,
        ));
    }

    /**
     * @param  Collection<int, LorryReceipt>  $receipts
     * @param  array<string, array{freight_amount: numeric-string, charges_amount: numeric-string, shortage_damage_amount: numeric-string, line_total: numeric-string}>  $amounts
     * @param  Collection<int, TripRouteLeg>|null  $legs
     * @param  array<string, array{freight_amount: numeric-string, charges_amount: numeric-string, shortage_damage_amount: numeric-string, line_total: numeric-string}>  $legAmounts
     */
    private function writeLines(
        BrokerInvoice $invoice,
        Collection $receipts,
        array $amounts,
        ?Collection $legs = null,
        array $legAmounts = [],
    ): void {
        $position = 1;
        foreach ($this->groups->ordered($receipts) as $receipt) {
            $line = $amounts[(string) $receipt->id];
            BrokerInvoiceLine::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $invoice->company_id,
                'broker_invoice_id' => $invoice->id,
                'lorry_receipt_id' => $receipt->id,
                'lorry_hire_id' => $receipt->lorryHire?->id,
                'memo_number' => $receipt->delivery?->memo_number,
                'pod_number' => $receipt->delivery?->pod_number,
                'lc_number' => $receipt->lc_number,
                'lc_date' => $receipt->lc_date?->toDateString(),
                'description' => 'Bilty '.$receipt->lr_number,
                'freight_amount' => $line['freight_amount'],
                'charges_amount' => $line['charges_amount'],
                'shortage_damage_amount' => $line['shortage_damage_amount'],
                'line_total' => $line['line_total'],
                'amount' => $line['line_total'],
                'position' => $position++,
            ]);
        }

        if ($legs !== null) {
            foreach ($legs as $leg) {
                $line = $legAmounts[(string) $leg->id];
                $lr = $leg->lorryReceipt;
                $from = $leg->fromStation->name ?? '';
                $to = $leg->toStation->name ?? '';
                $routeSuffix = ($from !== '' && $to !== '') ? " ({$from} → {$to})" : '';
                $lrNumber = $lr !== null ? (string) $lr->lr_number : '';
                BrokerInvoiceLine::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $invoice->company_id,
                    'broker_invoice_id' => $invoice->id,
                    'lorry_receipt_id' => $leg->lorry_receipt_id,
                    'trip_route_leg_id' => $leg->id,
                    'lorry_hire_id' => null,
                    'memo_number' => $lr !== null ? $lr->delivery?->memo_number : null,
                    'pod_number' => $lr !== null ? $lr->delivery?->pod_number : null,
                    'lc_number' => $lr !== null ? $lr->lc_number : null,
                    'lc_date' => $lr !== null ? $lr->lc_date?->toDateString() : null,
                    'description' => 'Bilty '.$lrNumber.' · Stop '.$leg->sequence_no.$routeSuffix,
                    'freight_amount' => $line['freight_amount'],
                    'charges_amount' => $line['charges_amount'],
                    'shortage_damage_amount' => $line['shortage_damage_amount'],
                    'line_total' => $line['line_total'],
                    'amount' => $line['line_total'],
                    'position' => $position++,
                ]);
            }
        }
    }

    /**
     * @param  list<string>  $lorryReceiptIds
     */
    private function syncLegWiseLrStatuses(Company $company, array $lorryReceiptIds): void
    {
        foreach (array_values(array_unique($lorryReceiptIds)) as $lrId) {
            $lr = LorryReceipt::query()
                ->where('company_id', $company->id)
                ->whereKey($lrId)
                ->where('billing_scope', 'leg_wise')
                ->whereNull('deleted_at')
                ->first();

            if ($lr === null || $lr->delivered_at === null) {
                continue;
            }

            $hasUnbilledLoadedLeg = TripRouteLeg::query()
                ->where('company_id', $company->id)
                ->where('lorry_receipt_id', $lr->id)
                ->where('is_empty_leg', false)
                ->whereNull('deleted_at')
                ->whereDoesntHave('brokerInvoiceLines', function ($line): void {
                    $line->whereNull('deleted_at')
                        ->whereHas('brokerInvoice', function ($inv): void {
                            $inv->whereNull('deleted_at')
                                ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value);
                        });
                })
                ->exists();

            $targetStatus = $hasUnbilledLoadedLeg ? LrStatus::Delivered : LrStatus::Invoiced;
            if ($lr->status !== $targetStatus && in_array($lr->status, [LrStatus::Delivered, LrStatus::Invoiced], true)) {
                $lr->forceFill(['status' => $targetStatus])->save();
            }
        }
    }

    /**
     * @param  array<int, int|string>  $lorryReceiptIds
     */
    private function markInvoiced(Company $company, array $lorryReceiptIds): void
    {
        if ($lorryReceiptIds === []) {
            return;
        }

        $updated = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->whereIn('id', $lorryReceiptIds)
            ->where(function ($query): void {
                $query->where('status', LrStatus::Delivered->value)
                    ->orWhere(function ($partload): void {
                        $partload->where('workflow_context', LrWorkflowContext::Partload->value)
                            ->whereIn('status', [
                                LrStatus::Pending->value,
                                LrStatus::InProgress->value,
                                LrStatus::Delivered->value,
                            ]);
                    });
            })
            ->update(['status' => LrStatus::Invoiced->value]);

        if ($updated !== count($lorryReceiptIds)) {
            throw new FtlInvoiceConflictException('One or more selected Bilties are no longer eligible for invoicing.');
        }
    }

    /**
     * @param  array<int, int|string>  $lorryReceiptIds
     */
    private function revertInvoicedStatuses(Company $company, array $lorryReceiptIds): void
    {
        $receipts = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->whereIn('id', $lorryReceiptIds)
            ->where('status', LrStatus::Invoiced->value)
            ->get();

        foreach ($receipts as $receipt) {
            if ($receipt->delivered_at !== null || $receipt->workflow_context !== LrWorkflowContext::Partload) {
                $targetStatus = LrStatus::Delivered;
            } else {
                $dispatched = $receipt->partloadChallanLines()
                    ->whereNull('deleted_at')
                    ->whereHas('challan', fn ($q) => $q->whereNull('deleted_at')->whereIn('status', [
                        ...PartloadChallanStatus::occupyingValues(),
                    ]))
                    ->exists();
                $targetStatus = $dispatched ? LrStatus::InProgress : LrStatus::Pending;
            }

            $receipt->forceFill(['status' => $targetStatus])->save();
        }
    }

    /**
     * @param  list<array{charge_type: TripInvoiceChargeType, description: string, amount: numeric-string, tax_treatment: InvoiceAdjustmentTaxTreatment}>  $charges
     * @param  list<array{description: string, amount: numeric-string, tax_treatment: InvoiceAdjustmentTaxTreatment}>  $deductions
     */
    private function writeCharges(BrokerInvoice $invoice, array $charges, array $deductions = []): void
    {
        foreach ($charges as $charge) {
            BrokerInvoiceCharge::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $invoice->company_id,
                'broker_invoice_id' => $invoice->id,
                'entry_kind' => InvoiceAdjustmentEntryKind::Charge,
                ...$charge,
            ]);
        }

        foreach ($deductions as $deduction) {
            BrokerInvoiceCharge::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $invoice->company_id,
                'broker_invoice_id' => $invoice->id,
                'entry_kind' => InvoiceAdjustmentEntryKind::Deduction,
                'tax_treatment' => $deduction['tax_treatment'],
                'charge_type' => TripInvoiceChargeType::Other,
                'description' => $deduction['description'],
                'amount' => $deduction['amount'],
            ]);
        }
    }

    /**
     * @param  list<array{charge_type: TripInvoiceChargeType, description: string, amount: numeric-string, tax_treatment: InvoiceAdjustmentTaxTreatment}>  $charges
     * @param  list<array{description: string, amount: numeric-string, tax_treatment: InvoiceAdjustmentTaxTreatment}>  $deductions
     */
    private function replaceCharges(BrokerInvoice $invoice, array $charges, array $deductions = []): void
    {
        BrokerInvoiceCharge::query()
            ->where('broker_invoice_id', $invoice->id)
            ->whereNull('deleted_at')
            ->each(fn (BrokerInvoiceCharge $row) => $row->delete());
        $this->writeCharges($invoice, $charges, $deductions);
    }

    private function particularsMode(mixed $value): TripInvoiceParticularsMode
    {
        return TripInvoiceParticularsMode::tryFrom((string) ($value ?? ''))
            ?? TripInvoiceParticularsMode::SeparateLines;
    }

    /**
     * @param  array<string, mixed>  $totals
     * @return array<string, mixed>
     */
    private function withTdsMeta(array $totals, Party $customer): array
    {
        $totals['invoice_tds_rate_percent'] = $this->tdsResolver->resolvePercent($customer);
        $totals['tds_basis_freight'] = $totals['freight_total'];

        return $totals;
    }

    /**
     * Stable accounting identity for an issued invoice. A change revises the sales voucher
     * even when the grand total is unchanged (GST split, charges, or deductions).
     */
    private function accountingFingerprint(BrokerInvoice $invoice, ?string $invoiceDate): string
    {
        $snapshot = is_array($invoice->gst_rate_snapshot) ? $invoice->gst_rate_snapshot : [];
        $money = fn (mixed $value): string => DecimalMoney::normalize($value, 2);
        $lines = BrokerInvoiceCharge::query()
            ->where('broker_invoice_id', $invoice->id)
            ->get()
            ->map(function (BrokerInvoiceCharge $row) use ($money): string {
                return $row->entry_kind->value.':'.$row->tax_treatment->value.':'.$money($row->amount);
            })
            ->sort()
            ->implode(',');

        return implode('|', [
            (string) $invoiceDate,
            $money($invoice->taxable_total),
            $money($invoice->gst_amount),
            $money($invoice->invoice_total),
            $money($invoice->additional_charges_total),
            $money($invoice->invoice_deductions_total),
            $money($snapshot['cgst_amount'] ?? 0),
            $money($snapshot['sgst_amount'] ?? 0),
            $money($snapshot['igst_amount'] ?? 0),
            (string) ($snapshot['tax_liability'] ?? ''),
            $money($snapshot['round_off'] ?? 0),
            $lines,
        ]);
    }

    /**
     * GST snapshot extended with the invoice-level financial breakdown at issue time.
     *
     * @param  array<string, mixed>  $totals
     * @return array<string, mixed>
     */
    private function financialSnapshot(array $totals): array
    {
        return array_merge($totals['gst_rate_snapshot'], [
            'bilty_count' => $totals['bilty_count'],
            'charged_weight_kg' => $totals['charged_weight_kg'],
            'freight_total' => $totals['freight_total'],
            'charges_total' => $totals['charges_total'],
            'invoice_charges_total' => $totals['invoice_charges_total'],
            'invoice_deductions_total' => $totals['invoice_deductions_total'] ?? '0.00',
            'taxable_deductions_total' => $totals['taxable_deductions_total'] ?? '0.00',
            'deduction_total' => $totals['deduction_total'],
            'round_off' => $totals['round_off'],
            'invoice_tds_rate_percent' => $totals['invoice_tds_rate_percent'] ?? null,
            'tds_basis_freight' => $totals['tds_basis_freight'] ?? null,
        ]);
    }

    private function translateUniqueViolation(UniqueConstraintViolationException $e, string $number): Throwable
    {
        if (str_contains($e->getMessage(), self::LINE_UNIQUE_INDEX)) {
            return new FtlInvoiceConflictException('One or more selected Bilties were invoiced by another user. Refresh and select again.', previous: $e);
        }

        return $this->numbering->duplicateNumber($number);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{invoice_date: string, due_date: string|null}
     */
    private function dates(array $payload): array
    {
        $invoiceDate = CarbonImmutable::parse((string) $payload['invoice_date'])->toDateString();
        $dueDate = filled($payload['due_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['due_date'])->toDateString()
            : null;

        if ($dueDate !== null && $dueDate < $invoiceDate) {
            throw ValidationException::withMessages([
                'due_date' => 'Due Date cannot be earlier than the Invoice Date.',
            ]);
        }

        return ['invoice_date' => $invoiceDate, 'due_date' => $dueDate];
    }

    private function optionalText(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }

    private function assertSameTenant(Company $company, Branch $branch): void
    {
        if ($branch->company_id !== $company->id) {
            throw new FtlInvoiceConflictException('Branch does not belong to company.');
        }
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
