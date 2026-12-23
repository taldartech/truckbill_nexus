<?php

namespace App\Domains\Broker\Voucher;

use App\Domains\Accounting\OperationalAccountingPoster;
use App\Domains\Broker\Enums\BookBalanceEntryType;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Exceptions\BrokerAuthorizationException;
use App\Domains\Broker\Exceptions\BrokerConflictException;
use App\Domains\Broker\Exceptions\BrokerDomainException;
use App\Domains\Broker\LinkedBilty\LinkedBiltyGroupLookup;
use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Numbering\DocumentNumberAllocator;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryHire;
use App\Models\Party;
use App\Models\TransporterBookBalanceEntry;
use App\Models\TransporterVoucher;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Formatting\DisplayNumberFormatter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Transporter voucher lifecycle for Broker Lorry Hires (Rules §11).
 */
final class TransporterVoucherService
{
    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly CoreModuleEntitlementResolver $entitlements = new CoreModuleEntitlementResolver,
        private readonly SubscriptionEntitlementGate $entitlementGate = new SubscriptionEntitlementGate,
        private readonly DocumentNumberAllocator $numbers = new DocumentNumberAllocator,
        private readonly LorryHireCalculationService $calculations = new LorryHireCalculationService,
        private readonly TransporterBookBalanceService $bookBalance = new TransporterBookBalanceService,
        private readonly OperationalAccountingPoster $accounting = new OperationalAccountingPoster,
        private readonly LinkedBiltyGroupLookup $linkedGroups = new LinkedBiltyGroupLookup,
    ) {}

    /**
     * @return LengthAwarePaginator<int, TransporterVoucher>
     */
    public function search(
        Company $company,
        Branch $branch,
        ?string $status = null,
        ?string $paymentMode = null,
        ?string $transporterPartyId = null,
        ?string $voucherDate = null,
        int $perPage = 25,
        ?string $search = null,
        ?string $lrNumber = null,
        ?string $hireNumber = null,
        ?string $vehicleRegistration = null,
        ?string $startDate = null,
        ?string $endDate = null,
    ): LengthAwarePaginator {
        $this->ensureTenantMatches($company, $branch);

        $builder = TransporterVoucher::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->with([
                'lorryHire.lorryReceipt.billingCustomer',
                'lorryHire.lorryReceipt.fromStation',
                'lorryHire.lorryReceipt.toStation',
                'lorryHire.vehicle',
                'lorryHire.transporter',
                'bankCashAccount',
            ])
            ->orderByDesc('voucher_date')
            ->orderByDesc('created_at');

        if (filled($status)) {
            $builder->where('status', $status);
        }
        if (filled($paymentMode)) {
            $builder->where('payment_mode', $paymentMode);
        }
        if (filled($transporterPartyId)) {
            $builder->where('transporter_party_id', $transporterPartyId);
        }
        if (filled($voucherDate)) {
            $builder->whereDate('voucher_date', $voucherDate);
        }

        if (filled($startDate) || filled($endDate)) {
            $start = filled($startDate)
                ? CarbonImmutable::parse($startDate)->startOfDay()
                : CarbonImmutable::parse((string) $endDate)->subDays(30)->startOfDay();
            $end = filled($endDate)
                ? CarbonImmutable::parse($endDate)->endOfDay()
                : CarbonImmutable::now()->endOfDay();

            if ($end->lessThan($start)) {
                $end = $start->endOfDay();
            }

            $builder->whereBetween('voucher_date', [$start->toDateString(), $end->toDateString()]);
        }

        $lrFilter = trim((string) $lrNumber);
        if ($lrFilter !== '') {
            $builder->whereHas(
                'lorryHire.lorryReceipt',
                fn ($receipt) => CaseInsensitiveLike::whereContains($receipt, 'lr_number', $lrFilter),
            );
        }

        $hireFilter = trim((string) $hireNumber);
        if ($hireFilter !== '') {
            $builder->whereHas(
                'lorryHire',
                fn ($hire) => CaseInsensitiveLike::whereContains($hire, 'hire_number', $hireFilter),
            );
        }

        $truckFilter = trim((string) $vehicleRegistration);
        if ($truckFilter !== '') {
            $builder->whereHas(
                'lorryHire.vehicle',
                fn ($vehicle) => CaseInsensitiveLike::whereContains($vehicle, 'registration_number', $truckFilter),
            );
        }

        $searchFilter = trim((string) $search);
        if ($searchFilter !== '') {
            $builder->where(function ($query) use ($searchFilter): void {
                CaseInsensitiveLike::whereContains($query, 'voucher_number', $searchFilter);
                $query->orWhereHas('lorryHire', function ($hire) use ($searchFilter): void {
                    CaseInsensitiveLike::whereContains($hire, 'hire_number', $searchFilter);
                });
                $query->orWhereHas('lorryHire.lorryReceipt', function ($receipt) use ($searchFilter): void {
                    CaseInsensitiveLike::whereContains($receipt, 'lr_number', $searchFilter);
                });
            });
        }

        return $builder->paginate(min(100, max(1, $perPage)));
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function registerTransporterOptions(Company $company, Branch $branch): array
    {
        $this->ensureTenantMatches($company, $branch);

        $ids = TransporterVoucher::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->whereNotNull('transporter_party_id')
            ->distinct()
            ->pluck('transporter_party_id');

        return array_values(Party::query()
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Party $party): array => [
                'value' => $party->id,
                'label' => (string) $party->name,
            ])
            ->values()
            ->all());
    }

    public function findForBranch(Company $company, Branch $branch, string $voucherId): TransporterVoucher
    {
        $this->ensureTenantMatches($company, $branch);

        $voucher = TransporterVoucher::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereKey($voucherId)
            ->whereNull('deleted_at')
            ->with([
                'lorryHire.lorryReceipt',
                'lorryHire.vehicle',
                'lorryHire.transporter',
                'lorryHire.vouchers' => fn ($query) => $query->orderByDesc('created_at'),
                'lorryHire.adjustments',
                'lorryHire.tdsSnapshot',
                'bankCashAccount',
                'transporter',
            ])
            ->first();

        if ($voucher === null) {
            throw new BrokerDomainException('Voucher not found.');
        }

        return $voucher;
    }

    /**
     * @param  array{
     *     amount: string|float|int,
     *     payment_type: string,
     *     payment_mode: string,
     *     voucher_date?: string|null,
     *     bank_cash_account_id?: string|null,
     *     cash_reference?: string|null,
     *     pump_reference?: string|null,
     *     pump_vendor_party_id?: string|null,
     *     remark?: string|null,
     *     linked_bilty_group_id?: string|null,
     *     linked_bilty_group_payment_id?: string|null,
     *     confirm_duplicate?: bool,
     * }  $payload
     */
    public function createForLorryHire(
        LorryHire $hire,
        User $actor,
        array $payload,
    ): TransporterVoucher {
        $company = Company::query()->findOrFail($hire->company_id);
        $branch = Branch::query()->findOrFail($hire->branch_id);

        $this->assertCanCreate($actor, $company, $branch);
        $this->assertBrokerEntitled($company);

        if ($hire->trashed() || $hire->status === LorryHireStatus::Cancelled) {
            throw new BrokerConflictException('Cannot create a voucher for a cancelled or deleted Lorry Hire.');
        }

        $paymentType = VoucherPaymentType::tryFrom((string) $payload['payment_type']);
        $paymentMode = VoucherPaymentMode::tryFrom((string) $payload['payment_mode']);
        if ($paymentType === null || $paymentMode === null) {
            throw ValidationException::withMessages([
                'payment_type' => 'Invalid payment type or mode.',
            ]);
        }

        $amount = $this->positiveMoney($payload['amount'], 'amount');
        $status = $this->defaultStatusForMode($paymentMode);
        $voucherDate = filled($payload['voucher_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['voucher_date'])->startOfDay()
            : CarbonImmutable::parse($this->defaultVoucherDate($company));

        try {
            return $this->auditedTransaction->run(function () use (
                $hire,
                $actor,
                $company,
                $branch,
                $payload,
                $paymentType,
                $paymentMode,
                $amount,
                $status,
                $voucherDate,
            ): TransporterVoucher {
                return $this->withTenant($company, $branch, function () use (
                    $hire,
                    $actor,
                    $company,
                    $branch,
                    $payload,
                    $paymentType,
                    $paymentMode,
                    $amount,
                    $status,
                    $voucherDate,
                ): TransporterVoucher {
                    $lockedHire = LorryHire::query()
                        ->whereKey($hire->id)
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->firstOrFail();

                    if (! filled($payload['linked_bilty_group_id'] ?? null) && $this->linkedGroups->isHireInOpenGroup($lockedHire)) {
                        throw new BrokerConflictException(
                            'Lorry Hire '.$lockedHire->hire_number.' belongs to an active Linked Bilty group; pay it through Combined Payment.',
                        );
                    }

                    $this->assertAmountWithinRemainingPayable($lockedHire, $amount);

                    if ($paymentMode === VoucherPaymentMode::AdjustInAdvance) {
                        $this->bookBalance->lockTransporter($company, (string) $lockedHire->transporter_party_id);
                        $this->bookBalance->assertAdjustmentWithinBalance(
                            $company,
                            $branch,
                            (string) $lockedHire->transporter_party_id,
                            $amount,
                        );
                    }

                    if (! ($payload['confirm_duplicate'] ?? false)) {
                        $this->assertNotDuplicate($lockedHire, $amount, $paymentMode, $voucherDate);
                    }

                    $allocation = $this->numbers->allocateNext(
                        companyId: $company->id,
                        documentType: DocumentNumberType::BrokerVoucher,
                        scopeType: DocumentNumberScopeType::Company,
                        branchId: $branch->id,
                        documentDate: $voucherDate->toDateString(),
                    );

                    $voucherId = (string) Str::uuid();
                    $voucher = TransporterVoucher::query()->create([
                        'id' => $voucherId,
                        'company_id' => $company->id,
                        'branch_id' => $branch->id,
                        'lorry_hire_id' => $lockedHire->id,
                        'linked_bilty_group_id' => filled($payload['linked_bilty_group_id'] ?? null)
                            ? (string) $payload['linked_bilty_group_id']
                            : null,
                        'linked_bilty_group_payment_id' => filled($payload['linked_bilty_group_payment_id'] ?? null)
                            ? (string) $payload['linked_bilty_group_payment_id']
                            : null,
                        'voucher_number' => $allocation['number'],
                        'voucher_date' => $voucherDate,
                        'transporter_party_id' => $lockedHire->transporter_party_id,
                        'vehicle_id' => $lockedHire->vehicle_id,
                        'amount' => $amount,
                        'payment_type' => $paymentType,
                        'payment_mode' => $paymentMode,
                        'status' => $status,
                        'bank_cash_account_id' => filled($payload['bank_cash_account_id'] ?? null)
                            ? (string) $payload['bank_cash_account_id']
                            : null,
                        'cash_reference' => filled($payload['cash_reference'] ?? null)
                            ? trim((string) $payload['cash_reference'])
                            : null,
                        ...$this->resolvePumpFields(
                            $company,
                            $branch,
                            $paymentMode,
                            filled($payload['pump_vendor_party_id'] ?? null) ? (string) $payload['pump_vendor_party_id'] : null,
                            filled($payload['pump_reference'] ?? null) ? (string) $payload['pump_reference'] : null,
                        ),
                        'remark' => filled($payload['remark'] ?? null)
                            ? trim((string) $payload['remark'])
                            : null,
                        'created_by_user_id' => $actor->id,
                    ]);

                    $allocation['allocation']->forceFill([
                        'allocated_to_id' => $voucherId,
                        'allocated_to_type' => TransporterVoucher::class,
                    ])->save();

                    if ($paymentMode === VoucherPaymentMode::AdjustInAdvance) {
                        $this->bookBalance->createSignedEntry($company, $branch, $actor, [
                            'transporter_party_id' => $lockedHire->transporter_party_id,
                            'lorry_hire_id' => $lockedHire->id,
                            'transporter_voucher_id' => $voucher->id,
                            'amount' => bcmul($amount, '-1', 2),
                            'entry_type' => BookBalanceEntryType::AdjustInAdvanceVoucher,
                            'entry_date' => $voucherDate->toDateString(),
                            'payment_mode' => $paymentMode->value,
                            'reference_number' => $voucher->voucher_number,
                            'source_type' => TransporterBookBalanceService::SOURCE_VOUCHER_ADJUST,
                            'source_id' => $voucher->id,
                            'remark' => 'Adjust in Advance voucher '.$voucher->voucher_number,
                        ]);
                    }

                    $this->refreshHireBalances($lockedHire);

                    $this->audit->write(
                        AuditAction::Created,
                        TransporterVoucher::class,
                        $voucher->id,
                        remark: 'Create transporter voucher for Lorry Hire '.$lockedHire->hire_number,
                        before: null,
                        after: [
                            'amount' => $amount,
                            'payment_mode' => $paymentMode->value,
                            'status' => $status->value,
                        ],
                    );

                    $fresh = $voucher->fresh(['lorryHire']) ?? $voucher;
                    app(OperationalNotificationBridge::class)->voucherCreated($company, $branch, $fresh, $actor);

                    return $fresh;
                });
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new BrokerConflictException('Voucher number conflict.', previous: $e);
        }
    }

    /**
     * Update a non-Paid single Transporter Voucher and recalculate Lorry Hire balances.
     *
     * @param  array{
     *     amount: string|float|int,
     *     payment_type?: string|null,
     *     payment_mode?: string|null,
     *     voucher_date?: string|null,
     *     bank_cash_account_id?: string|null,
     *     pump_reference?: string|null,
     *     pump_vendor_party_id?: string|null,
     *     remark: string,
     * }  $payload
     */
    public function updateVoucher(
        TransporterVoucher $voucher,
        User $actor,
        array $payload,
    ): TransporterVoucher {
        $company = Company::query()->findOrFail($voucher->company_id);
        $branch = Branch::query()->findOrFail($voucher->branch_id);

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_VOUCHER_EDIT, $company, $branch)) {
            throw new BrokerAuthorizationException('Not authorized to edit transporter vouchers.');
        }
        $this->assertBrokerEntitled($company);

        $remark = trim((string) $payload['remark']);
        if ($remark === '') {
            throw ValidationException::withMessages(['remark' => 'An edit remark is required.']);
        }

        $amount = $this->positiveMoney($payload['amount'], 'amount');
        $paymentType = filled($payload['payment_type'] ?? null)
            ? VoucherPaymentType::tryFrom((string) $payload['payment_type'])
            : $voucher->payment_type;
        $paymentMode = filled($payload['payment_mode'] ?? null)
            ? VoucherPaymentMode::tryFrom((string) $payload['payment_mode'])
            : $voucher->payment_mode;

        if ($paymentType === null || $paymentMode === null) {
            throw ValidationException::withMessages(['payment_type' => 'Invalid payment type or mode.']);
        }

        $voucherDate = filled($payload['voucher_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['voucher_date'])->startOfDay()
            : ($voucher->voucher_date?->toImmutable()->startOfDay() ?? CarbonImmutable::parse($this->defaultVoucherDate($company)));

        return $this->auditedTransaction->run(function () use (
            $voucher,
            $company,
            $branch,
            $actor,
            $payload,
            $amount,
            $paymentType,
            $paymentMode,
            $voucherDate,
            $remark,
        ): TransporterVoucher {
            return $this->withTenant($company, $branch, function () use (
                $voucher,
                $company,
                $branch,
                $actor,
                $payload,
                $amount,
                $paymentType,
                $paymentMode,
                $voucherDate,
                $remark,
            ): TransporterVoucher {
                $locked = TransporterVoucher::query()
                    ->whereKey($voucher->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($locked->status === VoucherStatus::Paid) {
                    throw new BrokerConflictException('Paid vouchers are terminal and cannot be edited.');
                }

                if ($locked->linked_bilty_group_id !== null) {
                    throw new BrokerConflictException('Linked Bilty combined vouchers cannot be edited individually.');
                }

                $lockedHire = LorryHire::query()
                    ->whereKey($locked->lorry_hire_id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedHire->status === LorryHireStatus::Cancelled) {
                    throw new BrokerConflictException('Cannot edit a voucher for a cancelled Lorry Hire.');
                }

                $oldAmount = $this->money($locked->amount);
                $oldMode = $locked->payment_mode;
                $maxAllowed = bcadd($this->allocatableAmount($lockedHire), $oldAmount, 2);

                if (bccomp($amount, $maxAllowed, 2) === 1) {
                    throw new BrokerConflictException(
                        'Payment amount cannot exceed the remaining payable of '.DisplayNumberFormatter::amount($maxAllowed)
                        .' for Lorry Hire '.$lockedHire->hire_number.'.',
                    );
                }

                if ($oldMode === VoucherPaymentMode::AdjustInAdvance || $paymentMode === VoucherPaymentMode::AdjustInAdvance) {
                    $this->bookBalance->lockTransporter($company, (string) $lockedHire->transporter_party_id);
                    $existingEntry = TransporterBookBalanceEntry::query()
                        ->where('company_id', $company->id)
                        ->where('source_type', TransporterBookBalanceService::SOURCE_VOUCHER_ADJUST)
                        ->where('source_id', $locked->id)
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->first();

                    if ($oldMode === VoucherPaymentMode::AdjustInAdvance && $paymentMode === VoucherPaymentMode::AdjustInAdvance) {
                        $delta = bcsub($amount, $oldAmount, 2);
                        if (bccomp($delta, '0', 2) === 1) {
                            $this->bookBalance->assertAdjustmentWithinBalance(
                                $company,
                                $branch,
                                (string) $lockedHire->transporter_party_id,
                                $delta,
                            );
                        }
                        if ($existingEntry !== null) {
                            $existingEntry->forceFill([
                                'amount' => bcmul($amount, '-1', 2),
                                'entry_date' => $voucherDate->toDateString(),
                            ])->save();
                        } else {
                            $this->bookBalance->createSignedEntry($company, $branch, $actor, [
                                'transporter_party_id' => $lockedHire->transporter_party_id,
                                'lorry_hire_id' => $lockedHire->id,
                                'transporter_voucher_id' => $locked->id,
                                'amount' => bcmul($amount, '-1', 2),
                                'entry_type' => BookBalanceEntryType::AdjustInAdvanceVoucher,
                                'entry_date' => $voucherDate->toDateString(),
                                'payment_mode' => $paymentMode->value,
                                'reference_number' => $locked->voucher_number,
                                'source_type' => TransporterBookBalanceService::SOURCE_VOUCHER_ADJUST,
                                'source_id' => $locked->id,
                                'remark' => 'Adjust in Advance voucher '.$locked->voucher_number,
                            ]);
                        }
                    } elseif ($oldMode === VoucherPaymentMode::AdjustInAdvance) {
                        $existingEntry?->delete();
                    } else {
                        $this->bookBalance->assertAdjustmentWithinBalance(
                            $company,
                            $branch,
                            (string) $lockedHire->transporter_party_id,
                            $amount,
                        );
                        $this->bookBalance->createSignedEntry($company, $branch, $actor, [
                            'transporter_party_id' => $lockedHire->transporter_party_id,
                            'lorry_hire_id' => $lockedHire->id,
                            'transporter_voucher_id' => $locked->id,
                            'amount' => bcmul($amount, '-1', 2),
                            'entry_type' => BookBalanceEntryType::AdjustInAdvanceVoucher,
                            'entry_date' => $voucherDate->toDateString(),
                            'payment_mode' => $paymentMode->value,
                            'reference_number' => $locked->voucher_number,
                            'source_type' => TransporterBookBalanceService::SOURCE_VOUCHER_ADJUST,
                            'source_id' => $locked->id,
                            'remark' => 'Adjust in Advance voucher '.$locked->voucher_number,
                        ]);
                    }
                }

                $before = $locked->toArray();

                $locked->forceFill([
                    'amount' => $amount,
                    'payment_type' => $paymentType,
                    'payment_mode' => $paymentMode,
                    'voucher_date' => $voucherDate,
                    'bank_cash_account_id' => $paymentMode === VoucherPaymentMode::Bank && filled($payload['bank_cash_account_id'] ?? null)
                        ? (string) $payload['bank_cash_account_id']
                        : null,
                    ...$this->resolvePumpFields(
                        $company,
                        $branch,
                        $paymentMode,
                        filled($payload['pump_vendor_party_id'] ?? null) ? (string) $payload['pump_vendor_party_id'] : null,
                        filled($payload['pump_reference'] ?? null) ? (string) $payload['pump_reference'] : null,
                        requirePumpVendor: ! ($locked->pump_vendor_party_id === null && filled($locked->pump_reference)),
                    ),
                    'remark' => $remark,
                ])->save();

                $this->refreshHireBalances($lockedHire);

                $this->audit->write(
                    AuditAction::Updated,
                    TransporterVoucher::class,
                    $locked->id,
                    remark: $remark,
                    before: $before,
                    after: $locked->fresh()?->toArray(),
                );

                return $locked->fresh(['lorryHire']) ?? $locked;
            });
        });
    }

    /**
     * @param  array{bank_cash_account_id?: string|null, cash_reference?: string|null}  $paymentDetails
     */
    public function transitionStatus(
        TransporterVoucher $voucher,
        User $actor,
        VoucherStatus $to,
        array $paymentDetails = [],
    ): TransporterVoucher {
        $company = Company::query()->findOrFail($voucher->company_id);
        $branch = Branch::query()->findOrFail($voucher->branch_id);

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_VOUCHER_STATUS, $company, $branch)) {
            throw new BrokerAuthorizationException('Not authorized to update voucher status.');
        }
        $this->assertBrokerEntitled($company);

        return $this->auditedTransaction->run(function () use ($voucher, $company, $branch, $actor, $to, $paymentDetails): TransporterVoucher {
            return $this->withTenant($company, $branch, function () use ($voucher, $company, $branch, $actor, $to, $paymentDetails): TransporterVoucher {
                $locked = TransporterVoucher::query()
                    ->whereKey($voucher->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->firstOrFail();

                $from = $locked->status;

                if ($from === VoucherStatus::Paid) {
                    throw new BrokerConflictException('Paid vouchers are terminal.');
                }

                if ($from === $to) {
                    return $locked->fresh(['lorryHire']) ?? $locked;
                }

                $allowed = [];
                if ($from === VoucherStatus::Pending) {
                    $allowed = [VoucherStatus::InProgress];
                } elseif ($from === VoucherStatus::InProgress) {
                    $allowed = [VoucherStatus::Paid];
                }

                if (! in_array($to, $allowed, true)) {
                    throw new BrokerConflictException("Cannot transition voucher from {$from->value} to {$to->value}.");
                }

                $before = $locked->toArray();
                $updates = ['status' => $to];

                if ($to === VoucherStatus::Paid) {
                    $updates = array_merge(
                        $updates,
                        $this->paymentRealizationUpdates($locked, $company, $branch, $paymentDetails),
                    );
                }

                $locked->forceFill($updates)->save();

                $hire = LorryHire::query()->whereKey($locked->lorry_hire_id)->lockForUpdate()->firstOrFail();
                $this->refreshHireBalances($hire);

                $this->audit->write(
                    AuditAction::Updated,
                    TransporterVoucher::class,
                    $locked->id,
                    remark: "Voucher status {$from->value} → {$to->value}",
                    before: $before,
                    after: $locked->fresh()?->toArray(),
                );

                $fresh = $locked->fresh(['lorryHire']) ?? $locked;
                if ($to === VoucherStatus::Paid) {
                    $this->accounting->postTransporterVoucherPaid($fresh, $actor);
                }
                app(OperationalNotificationBridge::class)->voucherStatusChanged($company, $branch, $fresh, $from->value, $to->value, $actor);

                return $fresh;
            });
        });
    }

    /**
     * Bank/Cash account is optional until payment is realized (Paid).
     *
     * @param  array{bank_cash_account_id?: string|null, cash_reference?: string|null}  $paymentDetails
     * @return array{bank_cash_account_id?: string, cash_reference?: string|null}
     */
    private function paymentRealizationUpdates(
        TransporterVoucher $voucher,
        Company $company,
        Branch $branch,
        array $paymentDetails,
    ): array {
        $mode = $voucher->payment_mode;
        if ($mode === null || $mode === VoucherPaymentMode::AdjustInAdvance || $mode === VoucherPaymentMode::PaidToPump) {
            return [];
        }

        $accountId = filled($paymentDetails['bank_cash_account_id'] ?? null)
            ? (string) $paymentDetails['bank_cash_account_id']
            : ($voucher->bank_cash_account_id !== null ? (string) $voucher->bank_cash_account_id : null);

        if ($accountId === null || $accountId === '') {
            $label = $mode === VoucherPaymentMode::Cash ? 'Cash Account' : 'Bank Account';
            throw ValidationException::withMessages([
                'bank_cash_account_id' => "Select the {$label} used for this payment.",
            ]);
        }

        $account = BankCashAccount::query()
            ->whereKey($accountId)
            ->where('company_id', $company->id)
            ->where(function ($query) use ($branch): void {
                $query->whereNull('branch_id')->orWhere('branch_id', $branch->id);
            })
            ->whereNull('deleted_at')
            ->first();

        if ($account === null) {
            throw ValidationException::withMessages([
                'bank_cash_account_id' => 'Selected bank or cash account is not active in this branch.',
            ]);
        }

        $updates = ['bank_cash_account_id' => $account->id];
        if (array_key_exists('cash_reference', $paymentDetails)) {
            $reference = trim((string) ($paymentDetails['cash_reference'] ?? ''));
            $updates['cash_reference'] = $reference !== '' ? $reference : null;
        }

        return $updates;
    }

    public function defaultStatusForMode(VoucherPaymentMode $mode): VoucherStatus
    {
        return match ($mode) {
            VoucherPaymentMode::Bank, VoucherPaymentMode::PaidToPump => VoucherStatus::Pending,
            VoucherPaymentMode::Cash, VoucherPaymentMode::AdjustInAdvance => VoucherStatus::InProgress,
        };
    }

    /**
     * Payment mode options with the status a new voucher starts in, for payment confirmations.
     *
     * @return list<array{value: string, label: string, initial_status_label: string}>
     */
    public function paymentModeOptions(): array
    {
        return array_map(fn (VoucherPaymentMode $mode): array => [
            'value' => $mode->value,
            'label' => $mode->label(),
            'initial_status_label' => $this->defaultStatusForMode($mode)->label(),
        ], VoucherPaymentMode::cases());
    }

    /**
     * Release Pending / In Progress vouchers when a Lorry Hire is cancelled.
     */
    public function releaseUnpaidReservationsForCancelledHire(
        Company $company,
        Branch $branch,
        User $actor,
        LorryHire $hire,
    ): void {
        $hire->loadMissing('vouchers');

        foreach ($hire->vouchers as $voucher) {
            if (! in_array($voucher->status, [VoucherStatus::Pending, VoucherStatus::InProgress], true)) {
                continue;
            }

            if ($voucher->payment_mode === VoucherPaymentMode::AdjustInAdvance) {
                $this->bookBalance->createSignedEntry($company, $branch, $actor, [
                    'transporter_party_id' => $hire->transporter_party_id,
                    'lorry_hire_id' => $hire->id,
                    'transporter_voucher_id' => $voucher->id,
                    'amount' => $this->money($voucher->amount),
                    'entry_type' => BookBalanceEntryType::ReversalCompensation,
                    'entry_date' => CompanyBusinessClock::today($company),
                    'reference_number' => $voucher->voucher_number,
                    'source_type' => 'transporter_voucher_cancelled',
                    'source_id' => $voucher->id,
                    'remark' => 'Released Adjust in Advance reservation for cancelled hire '.$hire->hire_number,
                ]);
            }

            $before = $voucher->toArray();
            $voucher->delete();
            $this->numbers->releaseForAllocatedDocument(
                TransporterVoucher::class,
                $voucher->id,
            );

            $this->audit->write(
                AuditAction::Deleted,
                TransporterVoucher::class,
                $voucher->id,
                remark: 'Released unpaid voucher reservation for cancelled Lorry Hire '.$hire->hire_number,
                before: $before,
                after: null,
            );
        }

        $this->refreshHireBalances($hire->fresh() ?? $hire);
    }

    public function refreshHireBalances(LorryHire $hire): void
    {
        $hire->load(['adjustments', 'vouchers', 'bookBalanceEntries']);
        $summary = $this->calculations->summarize($hire);

        $paid = '0.00';
        foreach ($hire->vouchers as $voucher) {
            if ($voucher->status === VoucherStatus::Paid) {
                $paid = bcadd($paid, $this->money($voucher->amount), 2);
            }
        }

        $hire->forceFill([
            'paid_amount' => $paid,
            'outstanding_amount' => $this->money($summary['outstanding_amount']),
        ])->save();
    }

    /**
     * Active vouchers (all statuses) reduce balance on creation; the cap is the summary's remaining payable.
     *
     * @param  numeric-string  $amount
     */
    private function assertAmountWithinRemainingPayable(LorryHire $hire, string $amount): void
    {
        $remaining = $this->allocatableAmount($hire);
        if (bccomp($amount, $remaining, 2) === 1) {
            throw new BrokerConflictException(
                'Payment amount cannot exceed the remaining payable of '.DisplayNumberFormatter::amount($remaining)
                .' for Lorry Hire '.$hire->hire_number.'.',
            );
        }
    }

    /**
     * A same-day voucher with identical amount and mode is treated as an accidental repeat unless confirmed.
     *
     * @param  numeric-string  $amount
     */
    private function assertNotDuplicate(
        LorryHire $hire,
        string $amount,
        VoucherPaymentMode $mode,
        CarbonImmutable $voucherDate,
    ): void {
        $exists = TransporterVoucher::query()
            ->where('lorry_hire_id', $hire->id)
            ->where('amount', $amount)
            ->where('payment_mode', $mode->value)
            ->whereDate('voucher_date', $voucherDate->toDateString())
            ->whereNull('deleted_at')
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'confirm_duplicate' => 'A '.DisplayNumberFormatter::amount($amount).' '.$mode->label().' voucher was already recorded for Lorry Hire '
                    .$hire->hire_number.' on '.$voucherDate->format('d-m-Y').'. Confirm to record it again.',
            ]);
        }
    }

    /**
     * @return numeric-string
     */
    public function allocatableAmount(LorryHire $hire): string
    {
        $hire->loadMissing(['adjustments', 'vouchers', 'bookBalanceEntries']);

        return $this->calculations->summarize($hire)['remaining_payable'];
    }

    /**
     * @param  list<string>  $voucherIds
     * @param  array{bank_cash_account_id?: string|null, cash_reference?: string|null}  $paymentDetails
     * @return list<TransporterVoucher>
     */
    public function bulkTransitionStatus(
        Company $company,
        Branch $branch,
        User $actor,
        array $voucherIds,
        VoucherStatus $targetStatus,
        array $paymentDetails = [],
    ): array {
        return $this->auditedTransaction->run(function () use ($company, $branch, $actor, $voucherIds, $targetStatus, $paymentDetails): array {
            $updated = [];
            foreach ($voucherIds as $voucherId) {
                $voucher = $this->findForBranch($company, $branch, $voucherId);
                $updated[] = $this->transitionStatus($voucher, $actor, $targetStatus, $paymentDetails);
            }

            return $updated;
        });
    }

    private function assertCanCreate(User $actor, Company $company, Branch $branch): void
    {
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

        $capabilities = app(CompanyCapabilityResolver::class);
        if (! $capabilities->allowsMutate($company, CompanyCapabilities::BROKER_VOUCHERS)) {
            throw new BrokerDomainException($capabilities->denyMessage($company, CompanyCapabilities::BROKER_VOUCHERS));
        }
    }

    private function ensureTenantMatches(Company $company, Branch $branch): void
    {
        if ($branch->company_id !== $company->id) {
            throw new BrokerDomainException('Branch does not belong to company.');
        }
    }

    /**
     * Today in the company timezone; the Voucher Payment date default.
     */
    public function defaultVoucherDate(Company $company): string
    {
        return CarbonImmutable::now($this->companyTimezone($company))->toDateString();
    }

    private function companyTimezone(Company $company): string
    {
        $timezone = $company->timezone ?? null;

        return is_string($timezone) && $timezone !== '' ? $timezone : 'Asia/Kolkata';
    }

    /**
     * @return numeric-string
     */
    private function positiveMoney(mixed $value, string $field): string
    {
        $money = $this->money($value);
        if (bccomp($money, '0', 2) <= 0) {
            throw ValidationException::withMessages([
                $field => 'Amount must be greater than zero.',
            ]);
        }

        return $money;
    }

    /**
     * Resolve pump vendor party ID and display name for Paid to Pump vouchers.
     *
     * @return array{pump_vendor_party_id: string|null, pump_reference: string|null}
     */
    public function resolvePumpFields(
        Company $company,
        Branch $branch,
        VoucherPaymentMode $paymentMode,
        ?string $pumpVendorPartyId,
        ?string $pumpReference,
        bool $requirePumpVendor = true,
    ): array {
        if ($paymentMode !== VoucherPaymentMode::PaidToPump) {
            return [
                'pump_vendor_party_id' => null,
                'pump_reference' => null,
            ];
        }

        if ($pumpVendorPartyId !== null && $pumpVendorPartyId !== '') {
            $pumpParty = Party::query()
                ->visibleInBranch($company->id, $branch->id)
                ->whereNull('deleted_at')
                ->whereKey($pumpVendorPartyId)
                ->whereHas('roles', function ($roleQuery): void {
                    $roleQuery->where('role', PartyRoleType::PumpVendor->value)
                        ->whereNull('deleted_at')
                        ->whereNull('deactivated_at');
                })
                ->first(['id', 'name']);

            if ($pumpParty === null) {
                throw ValidationException::withMessages([
                    'pump_vendor_party_id' => 'Select a valid Pump Vendor party.',
                ]);
            }

            return [
                'pump_vendor_party_id' => $pumpParty->id,
                'pump_reference' => mb_substr(trim($pumpParty->name), 0, 128),
            ];
        }

        if ($requirePumpVendor) {
            throw ValidationException::withMessages([
                'pump_vendor_party_id' => 'Select a valid Pump Vendor party.',
            ]);
        }

        return [
            'pump_vendor_party_id' => null,
            'pump_reference' => $pumpReference !== null && trim($pumpReference) !== ''
                ? trim($pumpReference)
                : null,
        ];
    }

    /**
     * @return numeric-string
     */
    private function money(mixed $value): string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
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
