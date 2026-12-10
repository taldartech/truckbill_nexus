<?php

namespace App\Domains\Broker\LinkedBilty;

use App\Domains\Broker\Enums\BookBalanceEntryType;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Exceptions\BrokerAuthorizationException;
use App\Domains\Broker\Exceptions\BrokerConflictException;
use App\Domains\Broker\Exceptions\BrokerDomainException;
use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Broker\Voucher\TransporterBookBalanceService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LinkedBiltyGroup;
use App\Models\LinkedBiltyGroupMember;
use App\Models\LinkedBiltyGroupPayment;
use App\Models\LinkedBiltyGroupPaymentIdempotency;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\TransporterVoucher;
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
use Ramsey\Uuid\Uuid;

/**
 * Linked Bilty Combined Payment (legacy storeCombinedPayment parity): one operator payment allocated across
 * every active member Lorry Hire by signed balance. Cash moves only through per-hire transporter vouchers;
 * negative member balances are settled internally against siblings with paired book entries.
 */
final class LinkedBiltyCombinedPaymentService
{
    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly CoreModuleEntitlementResolver $entitlements = new CoreModuleEntitlementResolver,
        private readonly SubscriptionEntitlementGate $entitlementGate = new SubscriptionEntitlementGate,
        private readonly LinkedGroupPaymentAllocator $allocator = new LinkedGroupPaymentAllocator,
        private readonly TransporterVoucherService $vouchers = new TransporterVoucherService,
        private readonly TransporterBookBalanceService $bookBalance = new TransporterBookBalanceService,
        private readonly LorryHireService $lorryHires = new LorryHireService,
        private readonly LorryHireCalculationService $calculations = new LorryHireCalculationService,
    ) {}

    /**
     * Active members with their Lorry Hire and signed remaining balance (outstanding − reserved).
     * Cancelled or deleted Bilties are excluded; an active Bilty without a Lorry Hire blocks payment.
     *
     * @return list<array{member: LinkedBiltyGroupMember, receipt: LorryReceipt, hire: LorryHire, balance: numeric-string}>
     */
    public function payableMembers(LinkedBiltyGroup $group): array
    {
        $members = LinkedBiltyGroupMember::query()
            ->where('company_id', $group->company_id)
            ->where('linked_bilty_group_id', $group->id)
            ->whereNull('deleted_at')
            ->with('lorryReceipt')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $rows = [];
        $missingHire = [];
        foreach ($members as $member) {
            $receipt = $member->lorryReceipt;
            if ($receipt === null || $receipt->trashed() || $receipt->status === LrStatus::Cancelled) {
                continue;
            }

            $hire = $this->lorryHires->hireForLorryReceipt($receipt);
            if ($hire === null) {
                $missingHire[] = $receipt->lr_number;

                continue;
            }

            $summary = $this->calculations->summarize($hire);
            $rows[] = [
                'member' => $member,
                'receipt' => $receipt,
                'hire' => $hire,
                'balance' => $summary['outstanding_amount'],
            ];
        }

        if ($missingHire !== []) {
            throw new BrokerConflictException(
                'Create the Lorry Hire for Bilty '.implode(', ', $missingHire).' before Combined Payment.',
            );
        }

        if ($rows === []) {
            throw new BrokerDomainException('No active Lorry Hire remains in this Linked Bilty group.');
        }

        $payees = array_unique(array_map(fn (array $row): string => (string) $row['hire']->transporter_party_id, $rows));
        if (count($payees) !== 1) {
            throw new BrokerConflictException('Combined Payment needs every Linked Bilty Lorry Hire to share one payee.');
        }

        return $rows;
    }

    /**
     * @return numeric-string
     */
    public function groupPayable(LinkedBiltyGroup $group): string
    {
        $net = '0.00';
        foreach ($this->payableMembers($group) as $row) {
            $net = bcadd($net, $row['balance'], 2);
        }

        return $net;
    }

    /**
     * @return array{
     *     payment_amount: numeric-string,
     *     offset_amount: numeric-string,
     *     group_payable: numeric-string,
     *     lines: list<array{
     *         member_id: string,
     *         lorry_receipt_id: string,
     *         lorry_hire_id: string,
     *         lr_number: string,
     *         hire_number: string,
     *         balance: numeric-string,
     *         allocation: numeric-string,
     *         cash: numeric-string,
     *         offset: numeric-string
     *     }>
     * }
     */
    public function preview(LinkedBiltyGroup $group, mixed $amount): array
    {
        $payment = $this->positiveMoney($amount);
        $members = $this->payableMembers($group);

        $balances = [];
        $net = '0.00';
        foreach ($members as $row) {
            $balances[$row['hire']->id] = $row['balance'];
            $net = bcadd($net, $row['balance'], 2);
        }

        try {
            $allocations = $this->allocator->allocateSigned($balances, $payment);
        } catch (BrokerDomainException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }

        $lines = [];
        $offsetTotal = '0.00';
        foreach ($members as $row) {
            $allocation = $allocations[$row['hire']->id];
            if (bccomp($allocation['offset'], '0', 2) === 1) {
                $offsetTotal = bcadd($offsetTotal, $allocation['offset'], 2);
            }
            $lines[] = [
                'member_id' => $row['member']->id,
                'lorry_receipt_id' => $row['receipt']->id,
                'lorry_hire_id' => $row['hire']->id,
                'lr_number' => $row['receipt']->lr_number,
                'hire_number' => $row['hire']->hire_number,
                'balance' => $row['balance'],
                'allocation' => $allocation['allocation'],
                'cash' => $allocation['cash'],
                'offset' => $allocation['offset'],
            ];
        }

        return [
            'payment_amount' => $payment,
            'offset_amount' => $offsetTotal,
            'group_payable' => $net,
            'lines' => $lines,
        ];
    }

    /**
     * @param  array{
     *     amount: mixed,
     *     payment_type: string,
     *     payment_mode: string,
     *     voucher_date?: string|null,
     *     bank_cash_account_id?: string|null,
     *     pump_reference?: string|null,
     *     pump_vendor_party_id?: string|null,
     *     remark?: string|null,
     *     idempotency_key?: string|null,
     *     confirm_duplicate?: bool,
     * }  $payload
     */
    public function pay(LinkedBiltyGroup $group, User $actor, array $payload): LinkedBiltyGroupPayment
    {
        $company = Company::query()->findOrFail($group->company_id);
        $branch = Branch::query()->findOrFail($group->branch_id);

        $this->assertCanPay($actor, $company, $branch);
        $this->assertBrokerEntitled($company);

        $paymentType = VoucherPaymentType::tryFrom((string) $payload['payment_type']);
        $paymentMode = VoucherPaymentMode::tryFrom((string) $payload['payment_mode']);
        if ($paymentType === null || $paymentMode === null) {
            throw ValidationException::withMessages(['payment_mode' => 'Select a valid payment type and mode.']);
        }

        $payment = $this->positiveMoney($payload['amount']);
        $paymentDate = filled($payload['voucher_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['voucher_date'])->toDateString()
            : $this->vouchers->defaultVoucherDate($company);
        $idempotencyKey = trim((string) ($payload['idempotency_key'] ?? ''));

        $replayed = $this->replayedPayment($company, $idempotencyKey);
        if ($replayed !== null) {
            return $replayed;
        }

        try {
            return $this->auditedTransaction->run(function () use ($group, $actor, $company, $branch, $payload, $paymentType, $paymentMode, $payment, $paymentDate, $idempotencyKey): LinkedBiltyGroupPayment {
                return $this->withTenant($company, $branch, function () use ($group, $actor, $company, $branch, $payload, $paymentType, $paymentMode, $payment, $paymentDate, $idempotencyKey): LinkedBiltyGroupPayment {
                    $locked = LinkedBiltyGroup::query()
                        ->whereKey($group->id)
                        ->where('company_id', $company->id)
                        ->where('branch_id', $branch->id)
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->first();

                    if ($locked === null) {
                        throw new BrokerDomainException('Linked Bilty group not found.');
                    }
                    if ($locked->status !== 'open') {
                        throw new BrokerConflictException('Linked Bilty group is not open for payment.');
                    }

                    $members = $this->payableMembers($locked);
                    LorryHire::query()
                        ->whereIn('id', array_map(fn (array $row): string => $row['hire']->id, $members))
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get(['id']);
                    $transporterId = (string) $members[0]['hire']->transporter_party_id;
                    $this->bookBalance->lockTransporter($company, $transporterId);

                    $preview = $this->preview($locked, $payment);
                    $pumpFields = $this->vouchers->resolvePumpFields(
                        $company,
                        $branch,
                        $paymentMode,
                        filled($payload['pump_vendor_party_id'] ?? null) ? (string) $payload['pump_vendor_party_id'] : null,
                        filled($payload['pump_reference'] ?? null) ? (string) $payload['pump_reference'] : null,
                    );

                    $record = LinkedBiltyGroupPayment::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'branch_id' => $branch->id,
                        'linked_bilty_group_id' => $locked->id,
                        'payment_date' => $paymentDate,
                        'payment_type' => $paymentType,
                        'payment_mode' => $paymentMode,
                        'bank_cash_account_id' => filled($payload['bank_cash_account_id'] ?? null) ? (string) $payload['bank_cash_account_id'] : null,
                        'pump_reference' => $pumpFields['pump_reference'],
                        'amount' => $preview['payment_amount'],
                        'offset_amount' => $preview['offset_amount'],
                        'allocation_lines' => [],
                        'remark' => filled($payload['remark'] ?? null) ? trim((string) $payload['remark']) : null,
                        'created_by_user_id' => $actor->id,
                    ]);

                    $hiresById = [];
                    foreach ($members as $row) {
                        $hiresById[$row['hire']->id] = $row['hire'];
                    }

                    foreach ($preview['lines'] as $line) {
                        if (bccomp($line['offset'], '0', 2) !== 0) {
                            $this->recordOffset($company, $branch, $actor, $record, $hiresById[$line['lorry_hire_id']], $line, $paymentDate);
                        }
                    }

                    $voucherIds = [];
                    $lines = [];
                    foreach ($preview['lines'] as $line) {
                        $voucher = null;
                        if (bccomp($line['cash'], '0', 2) === 1) {
                            $voucher = $this->vouchers->createForLorryHire($hiresById[$line['lorry_hire_id']], $actor, [
                                'amount' => $line['cash'],
                                'payment_type' => $paymentType->value,
                                'payment_mode' => $paymentMode->value,
                                'voucher_date' => $paymentDate,
                                'bank_cash_account_id' => $record->bank_cash_account_id,
                                'pump_reference' => $pumpFields['pump_reference'],
                                'pump_vendor_party_id' => $pumpFields['pump_vendor_party_id'],
                                'remark' => $record->remark,
                                'linked_bilty_group_id' => $locked->id,
                                'linked_bilty_group_payment_id' => $record->id,
                                'confirm_duplicate' => (bool) ($payload['confirm_duplicate'] ?? false),
                            ]);
                            $voucherIds[] = $voucher->id;
                        }

                        LinkedBiltyGroupMember::query()
                            ->whereKey($line['member_id'])
                            ->update([
                                'lorry_hire_id' => $line['lorry_hire_id'],
                                'share_amount' => bcadd($this->memberShare($line['member_id']), $line['allocation'], 2),
                            ]);

                        $lines[] = [
                            'lorry_hire_id' => $line['lorry_hire_id'],
                            'lorry_receipt_id' => $line['lorry_receipt_id'],
                            'lr_number' => $line['lr_number'],
                            'hire_number' => $line['hire_number'],
                            'balance' => $line['balance'],
                            'allocation' => $line['allocation'],
                            'cash' => $line['cash'],
                            'offset' => $line['offset'],
                            'transporter_voucher_id' => $voucher?->id,
                        ];
                    }

                    $record->forceFill(['allocation_lines' => $lines])->save();

                    $this->audit->write(
                        AuditAction::Created,
                        LinkedBiltyGroupPayment::class,
                        $record->id,
                        remark: 'Linked Bilty Combined Payment for group '.$locked->group_number,
                        before: null,
                        after: [
                            'amount' => $record->amount,
                            'offset_amount' => $record->offset_amount,
                            'payment_mode' => $paymentMode->value,
                            'voucher_count' => count($voucherIds),
                            'lines' => $lines,
                        ],
                    );

                    if ($idempotencyKey !== '') {
                        LinkedBiltyGroupPaymentIdempotency::query()->create([
                            'id' => (string) Str::uuid(),
                            'company_id' => $company->id,
                            'linked_bilty_group_id' => $locked->id,
                            'idempotency_key' => $idempotencyKey,
                            'transporter_voucher_ids' => $voucherIds,
                        ]);
                    }

                    return $record->fresh(['vouchers']) ?? $record;
                });
            });
        } catch (UniqueConstraintViolationException $e) {
            $raced = $this->replayedPayment($company, $idempotencyKey);
            if ($raced !== null) {
                return $raced;
            }

            throw new BrokerConflictException('Combined Payment could not be recorded. Submit again.', previous: $e);
        }
    }

    /**
     * Moves every unsettled voucher of one Combined Payment to the next status together.
     */
    /**
     * @param  array{bank_cash_account_id?: string|null, cash_reference?: string|null}  $paymentDetails
     */
    public function transitionStatus(
        LinkedBiltyGroupPayment $payment,
        User $actor,
        VoucherStatus $to,
        array $paymentDetails = [],
    ): LinkedBiltyGroupPayment {
        $company = Company::query()->findOrFail($payment->company_id);
        $branch = Branch::query()->findOrFail($payment->branch_id);

        $voucherIds = array_values(TransporterVoucher::query()
            ->where('company_id', $company->id)
            ->where('linked_bilty_group_payment_id', $payment->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', VoucherStatus::Paid->value)
            ->where('status', '!=', $to->value)
            ->orderBy('voucher_number')
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all());

        if ($voucherIds === []) {
            throw new BrokerConflictException('Every voucher of this Combined Payment is already '.$to->label().'.');
        }

        $this->vouchers->bulkTransitionStatus($company, $branch, $actor, $voucherIds, $to, $paymentDetails);

        if ($to === VoucherStatus::Paid && filled($paymentDetails['bank_cash_account_id'] ?? null)) {
            $payment->forceFill([
                'bank_cash_account_id' => (string) $paymentDetails['bank_cash_account_id'],
            ])->save();
        }

        return $payment->fresh(['vouchers']) ?? $payment;
    }

    /**
     * @param  array{lorry_hire_id: string, lr_number: string, offset: numeric-string}  $line
     */
    private function recordOffset(
        Company $company,
        Branch $branch,
        User $actor,
        LinkedBiltyGroupPayment $record,
        LorryHire $hire,
        array $line,
        string $paymentDate,
    ): void {
        $settlesNegative = bccomp($line['offset'], '0', 2) === -1;

        $this->bookBalance->createSignedEntry($company, $branch, $actor, [
            'transporter_party_id' => (string) $hire->transporter_party_id,
            'lorry_hire_id' => $hire->id,
            'amount' => bcmul($line['offset'], '-1', 2),
            'entry_type' => BookBalanceEntryType::AuthorizedBalanceTransfer,
            'entry_date' => $paymentDate,
            'reference_number' => $line['lr_number'],
            'source_type' => TransporterBookBalanceService::SOURCE_LINKED_OFFSET,
            'source_id' => Uuid::uuid5($record->id, $hire->id)->toString(),
            'remark' => ($settlesNegative ? 'Linked Bilty negative balance applied to siblings: LR#' : 'Linked Bilty sibling offset received: LR#')
                .$line['lr_number'],
        ]);

        $this->vouchers->refreshHireBalances($hire);
    }

    private function replayedPayment(Company $company, string $idempotencyKey): ?LinkedBiltyGroupPayment
    {
        if ($idempotencyKey === '') {
            return null;
        }

        $cached = LinkedBiltyGroupPaymentIdempotency::query()
            ->where('company_id', $company->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($cached === null) {
            return null;
        }

        $paymentId = TransporterVoucher::query()
            ->where('company_id', $company->id)
            ->whereIn('id', $cached->transporter_voucher_ids ?? [])
            ->whereNotNull('linked_bilty_group_payment_id')
            ->value('linked_bilty_group_payment_id');

        $payment = $paymentId === null
            ? null
            : LinkedBiltyGroupPayment::query()->with('vouchers')->whereKey((string) $paymentId)->first();
        if ($payment === null) {
            throw new BrokerConflictException('This Combined Payment was already submitted.');
        }

        return $payment;
    }

    /**
     * @return numeric-string
     */
    private function memberShare(string $memberId): string
    {
        $share = LinkedBiltyGroupMember::query()->whereKey($memberId)->value('share_amount');

        return is_numeric($share) ? number_format((float) $share, 2, '.', '') : '0.00';
    }

    private function assertCanPay(User $actor, Company $company, Branch $branch): void
    {
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_LINKED_BILTY_PAY, $company, $branch)) {
            throw new BrokerAuthorizationException('Not authorized to pay Linked Bilty groups.');
        }

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_VOUCHER_CREATE, $company, $branch)) {
            throw new BrokerAuthorizationException('Not authorized to create transporter vouchers.');
        }
    }

    private function assertBrokerEntitled(Company $company): void
    {
        $this->entitlementGate->assertBranchMutationAllowed($company);

        if (! $this->entitlements->isEntitled($company, SubscriptionModule::Broker)) {
            throw new BrokerDomainException('Broker module is not entitled for this company.');
        }
    }

    /**
     * @return numeric-string
     */
    private function positiveMoney(mixed $value): string
    {
        $money = is_numeric($value) ? number_format((float) $value, 2, '.', '') : '0.00';
        if (bccomp($money, '0', 2) <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter a Combined Payment amount greater than zero.']);
        }

        return $money;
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
