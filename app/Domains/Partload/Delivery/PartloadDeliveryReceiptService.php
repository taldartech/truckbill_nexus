<?php

namespace App\Domains\Partload\Delivery;

use App\Domains\Accounting\AccountingPeriodService;
use App\Domains\Accounting\Exceptions\AccountingDomainException;
use App\Domains\Accounting\OperationalAccountingPoster;
use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Numbering\DocumentNumberAllocator;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadDeliveryPaymentMode;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Enums\PartloadInwardDisposition;
use App\Domains\Partload\Enums\PartloadInwardLineStatus;
use App\Domains\Partload\Exceptions\PartloadAuthorizationException;
use App\Domains\Partload\Exceptions\PartloadConflictException;
use App\Domains\Partload\Exceptions\PartloadDomainException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Tax\EffectiveGstConfigurationResolver;
use App\Models\AccountingPostingLink;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\BrokerInvoiceLine;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\PartloadChallanLine;
use App\Models\PartloadDeliveryReceipt;
use App\Models\PartloadInwardLine;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Money\DecimalMoney;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * One Delivery Receipt per Delivery-disposition Inward GR (Rules §12 reconstruction).
 * Does not write LorryReceipt Delivered (legacy parity / PL-WF-008).
 */
final class PartloadDeliveryReceiptService
{
    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly CoreModuleEntitlementResolver $entitlements = new CoreModuleEntitlementResolver,
        private readonly SubscriptionEntitlementGate $entitlementGate = new SubscriptionEntitlementGate,
        private readonly DocumentNumberAllocator $numbers = new DocumentNumberAllocator,
        private readonly OperationalAccountingPoster $accounting = new OperationalAccountingPoster,
        private readonly EffectiveGstConfigurationResolver $gstResolver = new EffectiveGstConfigurationResolver,
        private readonly AccountingPeriodService $periods = new AccountingPeriodService,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
    ) {}

    /**
     * @return LengthAwarePaginator<int, PartloadDeliveryReceipt>
     */
    public function search(
        Company $company,
        Branch $branch,
        ?string $search = null,
        ?string $fromDate = null,
        ?string $toDate = null,
        ?string $consigneePartyId = null,
        int $perPage = 15,
    ): LengthAwarePaginator {
        $this->ensureTenantMatches($company, $branch);

        $builder = PartloadDeliveryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->with([
                'lorryReceipt.toStation',
                'lorryReceipt.goodsRows',
                'consignee',
                'dueFromParty',
                'bankCashAccount',
                'inwardLine.inwardRegister',
            ])
            ->orderByDesc('dr_date')
            ->orderByDesc('created_at');

        $q = trim((string) $search);
        if ($q !== '') {
            $builder->where(function (Builder $query) use ($q): void {
                CaseInsensitiveLike::whereAnyContains($query, ['dr_number', 'haste'], $q)
                    ->orWhereHas('lorryReceipt', fn (Builder $lr) => CaseInsensitiveLike::whereContains($lr, 'lr_number', $q))
                    ->orWhereHas('consignee', fn (Builder $c) => CaseInsensitiveLike::whereContains($c, 'name', $q));
            });
        }

        if (filled($fromDate)) {
            $builder->whereDate('dr_date', '>=', trim((string) $fromDate));
        }

        if (filled($toDate)) {
            $builder->whereDate('dr_date', '<=', trim((string) $toDate));
        }

        if (filled($consigneePartyId)) {
            $builder->where('consignee_party_id', trim((string) $consigneePartyId));
        }

        return $builder->paginate($perPage);
    }

    public function findForBranch(Company $company, Branch $branch, string $drId): PartloadDeliveryReceipt
    {
        $this->ensureTenantMatches($company, $branch);

        $dr = PartloadDeliveryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->with([
                'lorryReceipt.consignor',
                'lorryReceipt.consignee',
                'lorryReceipt.fromStation',
                'lorryReceipt.toStation',
                'lorryReceipt.goodsRows.goodsType',
                'inwardLine.inwardRegister',
                'inwardLine.consignor',
                'inwardLine.consignee',
                'inwardLine.fromStation',
                'inwardLine.toStation',
                'inwardLine.goodsType',
                'consignee',
                'dueFromParty',
                'bankCashAccount',
            ])
            ->find($drId);

        if ($dr === null) {
            throw new PartloadDomainException('Delivery Receipt was not found in this branch.');
        }

        return $dr;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function grSources(Company $company, Branch $branch, bool $maySeeFreight = true): array
    {
        $this->ensureTenantMatches($company, $branch);

        $inwardLines = $this->pendingDeliveryLines($company, $branch)
            ->with([
                'consignee',
                'fromStation',
                'toStation',
                'goodsType',
                'lorryReceipt.consignee',
                'lorryReceipt.consignor',
                'lorryReceipt.fromStation',
                'lorryReceipt.toStation',
                'lorryReceipt.goodsRows.goodsType',
                'inwardRegister',
            ])
            ->orderByDesc('created_at')
            ->get();

        // Legacy grSourceOptions: only inward lines with disposition delivery + pending (no origin-local skip).
        $sources = [];

        foreach ($inwardLines as $line) {
            if (! filled($line->lorry_receipt_id)) {
                $context = $this->serializeExternalInwardContext($line, $maySeeFreight);
                $collectsFreight = $this->collectsFreightAtDelivery(null, $line);
                $sources[] = [
                    'key' => 'inward:'.$line->id,
                    'label' => $this->grSourceLabel(null, $line),
                    'lorry_receipt_id' => null,
                    'partload_inward_line_id' => $line->id,
                    ...$context,
                    'freight' => $collectsFreight
                        ? $context['freight']
                        : $this->freightPresentation->presentAmount('0.00', $maySeeFreight),
                    'freight_collectable' => $collectsFreight,
                    'collection_timing' => $this->collectionTiming(null, $line),
                    // Approved DR reconstruction: Haste defaults to Consignee name (editable free text).
                    'haste' => $line->consignee?->name,
                ];

                continue;
            }

            $lr = $line->lorryReceipt;
            if ($lr === null) {
                continue;
            }
            $context = $this->serializeBiltyOperationalContext($lr, $line, $maySeeFreight);
            $collectsFreight = $this->collectsFreightAtDelivery($lr, $line);
            $sources[] = [
                'key' => 'inward:'.$line->id,
                'label' => $this->grSourceLabel($lr, $line),
                'lorry_receipt_id' => $lr->id,
                'partload_inward_line_id' => $line->id,
                ...$context,
                'freight' => $collectsFreight
                    ? $context['freight']
                    : $this->freightPresentation->presentAmount('0.00', $maySeeFreight),
                'freight_collectable' => $collectsFreight,
                'collection_timing' => $this->collectionTiming($lr, $line),
                'haste' => $lr->consignee?->name ?: $line->consignee?->name,
            ];
        }

        return $sources;
    }

    /**
     * @return array<string, mixed>
     */
    public function grLookup(Company $company, Branch $branch, string $key, bool $maySeeFreight = true): array
    {
        $this->ensureTenantMatches($company, $branch);

        $rawKey = trim($key);
        $lineId = null;
        $lorryReceiptId = null;

        if (str_starts_with($rawKey, 'inward:')) {
            $lineId = substr($rawKey, 7);
        } elseif (str_starts_with($rawKey, 'lr:')) {
            $lorryReceiptId = substr($rawKey, 3);
        } elseif ($rawKey !== '') {
            $lineId = $rawKey;
        }

        $query = $this->pendingDeliveryLines($company, $branch)
            ->with([
                'consignee',
                'fromStation',
                'toStation',
                'goodsType',
                'lorryReceipt.consignee',
                'lorryReceipt.consignor',
                'lorryReceipt.fromStation',
                'lorryReceipt.toStation',
                'lorryReceipt.goodsRows.goodsType',
                'inwardRegister',
            ]);

        if ($lineId !== null) {
            $query->whereKey($lineId);
        } elseif ($lorryReceiptId !== null) {
            $query->where('lorry_receipt_id', $lorryReceiptId)->orderByDesc('created_at');
        }

        $inwardLine = $query->first();

        if ($inwardLine === null) {
            throw ValidationException::withMessages([
                'key' => 'Selected GR is not a pending delivery inward line in this branch.',
            ]);
        }

        if (! filled($inwardLine->lorry_receipt_id)) {
            $context = $this->serializeExternalInwardContext($inwardLine, $maySeeFreight);
            $collectsFreight = $this->collectsFreightAtDelivery(null, $inwardLine);
            $homeDelivery = DecimalMoney::normalize($inwardLine->home_delivery_charge, 2);

            return [
                'lorry_receipt_id' => null,
                'partload_inward_line_id' => $inwardLine->id,
                'consignee_party_id' => $inwardLine->consignee_party_id,
                ...$context,
                'freight' => $collectsFreight
                    ? $context['freight']
                    : $this->freightPresentation->presentAmount('0.00', $maySeeFreight),
                'freight_collectable' => $collectsFreight,
                'collection_timing' => $this->collectionTiming(null, $inwardLine),
                'haste' => $inwardLine->consignee?->name,
                'handling_charge' => $this->freightPresentation->presentAmount('0.00', $maySeeFreight),
                'delivery_charge' => $this->freightPresentation->presentAmount($homeDelivery, $maySeeFreight),
                'stationery_charge' => $this->freightPresentation->presentAmount('0.00', $maySeeFreight),
                'demurrage' => $this->freightPresentation->presentAmount('0.00', $maySeeFreight),
                'cartage_charge' => $this->freightPresentation->presentAmount('0.00', $maySeeFreight),
                'other_charge' => $this->freightPresentation->presentAmount('0.00', $maySeeFreight),
                'gst_on' => 'total_charge',
                'gst_pay_by' => 'Consignee',
            ];
        }

        $lr = $inwardLine->lorryReceipt;
        if ($lr === null) {
            throw ValidationException::withMessages([
                'key' => 'Selected GR is not a pending delivery inward line in this branch.',
            ]);
        }

        $collectsFreight = $this->collectsFreightAtDelivery($lr, $inwardLine);
        $context = $this->serializeBiltyOperationalContext($lr, $inwardLine, $maySeeFreight);
        $homeDelivery = DecimalMoney::normalize($inwardLine->home_delivery_charge, 2);

        return [
            'lorry_receipt_id' => $lr->id,
            'partload_inward_line_id' => $inwardLine->id,
            'consignee_party_id' => $lr->consignee_party_id,
            ...$context,
            'freight' => $collectsFreight
                ? $context['freight']
                : $this->freightPresentation->presentAmount('0.00', $maySeeFreight),
            'freight_collectable' => $collectsFreight,
            'collection_timing' => $this->collectionTiming($lr, $inwardLine),
            'haste' => $lr->consignee?->name ?: $inwardLine->consignee?->name,
            'handling_charge' => $this->freightPresentation->presentAmount('0.00', $maySeeFreight),
            'delivery_charge' => $this->freightPresentation->presentAmount($homeDelivery, $maySeeFreight),
            'stationery_charge' => $this->freightPresentation->presentAmount('0.00', $maySeeFreight),
            'demurrage' => $this->freightPresentation->presentAmount('0.00', $maySeeFreight),
            'cartage_charge' => $this->freightPresentation->presentAmount('0.00', $maySeeFreight),
            'other_charge' => $this->freightPresentation->presentAmount('0.00', $maySeeFreight),
            'gst_on' => 'total_charge',
            'gst_pay_by' => 'Consignee',
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function create(Company $company, Branch $branch, User $actor, array $payload): PartloadDeliveryReceipt
    {
        $this->assertEntitled($company);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_DR_CREATE);
        $this->ensureTenantMatches($company, $branch);

        if (! filled($payload['partload_inward_line_id'] ?? null)) {
            throw ValidationException::withMessages([
                'partload_inward_line_id' => 'Delivery Receipt requires a delivery-disposition Inward GR line.',
            ]);
        }

        $inwardLine = PartloadInwardLine::query()
            ->where('company_id', $company->id)
            ->whereKey((string) $payload['partload_inward_line_id'])
            ->whereNull('deleted_at')
            ->with(['inwardRegister', 'consignee'])
            ->first();

        if ($inwardLine === null) {
            throw ValidationException::withMessages([
                'partload_inward_line_id' => 'Inward line was not found.',
            ]);
        }

        if ($inwardLine->inwardRegister?->branch_id !== $branch->id) {
            throw ValidationException::withMessages([
                'partload_inward_line_id' => 'Inward line does not belong to this branch.',
            ]);
        }

        if ($inwardLine->disposition !== PartloadInwardDisposition::Delivery) {
            throw new PartloadConflictException('Only Delivery-disposition Inward lines can create a DR.');
        }

        if ($inwardLine->status !== PartloadInwardLineStatus::Pending) {
            throw new PartloadConflictException('Only pending Inward goods receipts can create a Delivery Receipt.');
        }

        // External Inward lines stay independent of outgoing Challans, but a Delivery Receipt
        // may still optionally reference the TruckBill Bilty being delivered so invoice locks apply.
        $resolvedLrId = filled($inwardLine->lorry_receipt_id)
            ? (string) $inwardLine->lorry_receipt_id
            : (filled($payload['lorry_receipt_id'] ?? null) ? (string) $payload['lorry_receipt_id'] : null);

        $lr = null;
        if ($resolvedLrId !== null) {
            $lr = LorryReceipt::query()
                ->where('company_id', $company->id)
                ->whereKey($resolvedLrId)
                ->whereNull('deleted_at')
                ->first();

            if ($lr === null) {
                throw ValidationException::withMessages([
                    'lorry_receipt_id' => 'Bilty was not found.',
                ]);
            }

            if (filled($inwardLine->lorry_receipt_id) && $inwardLine->lorry_receipt_id !== $lr->id) {
                throw ValidationException::withMessages([
                    'partload_inward_line_id' => 'Inward line was not found for this Bilty.',
                ]);
            }

            if ($lr->status === LrStatus::Delivered || $lr->status === LrStatus::Invoiced) {
                throw new PartloadConflictException('Bilty is already delivered or invoiced.');
            }

            if ($lr->status === LrStatus::Cancelled) {
                throw new PartloadConflictException('Cancelled Bilties cannot receive a Delivery Receipt.');
            }

            $existing = PartloadDeliveryReceipt::query()
                ->where('company_id', $company->id)
                ->where('lorry_receipt_id', $lr->id)
                ->whereNull('deleted_at')
                ->exists();

            if ($existing) {
                throw new PartloadConflictException('A Delivery Receipt already exists for this Bilty.');
            }
        }

        $existingLine = PartloadDeliveryReceipt::query()
            ->where('company_id', $company->id)
            ->where('partload_inward_line_id', $inwardLine->id)
            ->whereNull('deleted_at')
            ->exists();

        if ($existingLine) {
            throw new PartloadConflictException('A Delivery Receipt already exists for this Goods Receipt line.');
        }

        $mode = PartloadDeliveryPaymentMode::from((string) $payload['payment_mode']);
        $this->validatePaymentParties($company, $branch, $mode, $payload);

        $charges = $this->normalizeChargesAndGst($company, $branch, $payload, $lr, $inwardLine);

        try {
            return $this->auditedTransaction->run(function () use (
                $company,
                $branch,
                $actor,
                $payload,
                $lr,
                $mode,
                $inwardLine,
                $charges,
            ): PartloadDeliveryReceipt {
                return $this->withTenant($company, $branch, function () use (
                    $company,
                    $branch,
                    $actor,
                    $payload,
                    $lr,
                    $mode,
                    $inwardLine,
                    $charges,
                ): PartloadDeliveryReceipt {
                    $lockedLr = null;
                    if ($lr !== null) {
                        $lockedLr = LorryReceipt::query()
                            ->where('company_id', $company->id)
                            ->whereKey($lr->id)
                            ->whereNull('deleted_at')
                            ->lockForUpdate()
                            ->firstOrFail();

                        if ($lockedLr->status === LrStatus::Delivered || $lockedLr->status === LrStatus::Invoiced) {
                            throw new PartloadConflictException('Bilty is already delivered or invoiced.');
                        }

                        if ($lockedLr->status === LrStatus::Cancelled) {
                            throw new PartloadConflictException('Cancelled Bilties cannot receive a Delivery Receipt.');
                        }

                        $existingForBilty = PartloadDeliveryReceipt::query()
                            ->where('company_id', $company->id)
                            ->where('lorry_receipt_id', $lockedLr->id)
                            ->whereNull('deleted_at')
                            ->lockForUpdate()
                            ->exists();

                        if ($existingForBilty) {
                            throw new PartloadConflictException('A Delivery Receipt already exists for this Bilty.');
                        }
                    }

                    $existingForLine = PartloadDeliveryReceipt::query()
                        ->where('company_id', $company->id)
                        ->where('partload_inward_line_id', $inwardLine->id)
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->exists();

                    if ($existingForLine) {
                        throw new PartloadConflictException('A Delivery Receipt already exists for this Goods Receipt line.');
                    }

                    $allocation = $this->numbers->allocateNext(
                        companyId: $company->id,
                        documentType: DocumentNumberType::PartloadDeliveryReceipt,
                        scopeType: DocumentNumberScopeType::Company,
                        branchId: $branch->id,
                        documentDate: filled($payload['dr_date'] ?? null) ? (string) $payload['dr_date'] : null,
                    );

                    $dr = PartloadDeliveryReceipt::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'branch_id' => $branch->id,
                        'dr_number' => $allocation['number'],
                        'dr_date' => filled($payload['dr_date'] ?? null)
                            ? CarbonImmutable::parse((string) $payload['dr_date'])->toDateString()
                            : CompanyBusinessClock::today($company),
                        'lorry_receipt_id' => $lockedLr !== null ? $lockedLr->id : null,
                        'partload_inward_line_id' => $inwardLine->id,
                        'consignee_party_id' => $lockedLr !== null
                            ? $lockedLr->consignee_party_id
                            : $inwardLine->consignee_party_id,
                        'haste' => filled($payload['haste'] ?? null) ? trim((string) $payload['haste']) : null,
                        'payment_mode' => $mode,
                        'payment_due_from_party_id' => $mode === PartloadDeliveryPaymentMode::Due
                            ? (string) ($payload['payment_due_from_party_id'] ?? '')
                            : null,
                        'bank_cash_account_id' => $mode !== PartloadDeliveryPaymentMode::Due
                            ? (string) ($payload['bank_cash_account_id'] ?? '')
                            : null,
                        ...$charges,
                        'status' => 'posted',
                        'remark' => filled($payload['remark'] ?? null) ? trim((string) $payload['remark']) : null,
                        'created_by_user_id' => $actor->id,
                    ]);

                    // Legacy DeliveryReceiptController does not assign bilty Delivered.
                    // Leave LR status as-is; TBB invoicing does not require Delivered.

                    $this->audit->write(
                        AuditAction::Created,
                        PartloadDeliveryReceipt::class,
                        $dr->id,
                        remark: 'Partload Delivery Receipt created',
                        before: null,
                        after: [
                            'dr_number' => $dr->dr_number,
                            'lorry_receipt_id' => $lockedLr?->id,
                            'final_amount' => $dr->final_amount,
                        ],
                    );

                    $posted = $dr->fresh(['lorryReceipt']) ?? $dr;
                    $this->accounting->postPartloadDeliveryReceipt($posted, $actor);
                    app(OperationalNotificationBridge::class)->partloadDeliveryCompleted($company, $branch, $posted, $actor);

                    return $posted;
                });
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new PartloadConflictException(
                'A Delivery Receipt already exists for this Bilty.',
                previous: $e,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function update(PartloadDeliveryReceipt $dr, User $actor, array $payload): PartloadDeliveryReceipt
    {
        $company = Company::query()->findOrFail($dr->company_id);
        $branch = Branch::query()->findOrFail($dr->branch_id);

        $this->assertEntitled($company);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_DR_EDIT);
        $this->ensureTenantMatches($company, $branch);

        $existingDate = $dr->dr_date?->toDateString() ?: CompanyBusinessClock::today($company);
        $newDate = filled($payload['dr_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['dr_date'])->toDateString()
            : $existingDate;

        $this->assertPeriodOpen($company, $existingDate);
        if ($newDate !== $existingDate) {
            $this->assertPeriodOpen($company, $newDate);
        }

        $editRemark = trim((string) ($payload['edit_remark'] ?? ''));
        if ($editRemark === '') {
            throw ValidationException::withMessages(['edit_remark' => 'Edit remark is required.']);
        }

        $mode = PartloadDeliveryPaymentMode::from((string) ($payload['payment_mode'] ?? $dr->payment_mode->value));
        $this->validatePaymentParties($company, $branch, $mode, $payload);

        $lr = null;
        if (filled($dr->lorry_receipt_id)) {
            $lr = LorryReceipt::query()->findOrFail($dr->lorry_receipt_id);
        }

        $inwardLine = null;
        if (filled($dr->partload_inward_line_id)) {
            $inwardLine = PartloadInwardLine::query()
                ->where('company_id', $company->id)
                ->whereKey((string) $dr->partload_inward_line_id)
                ->whereNull('deleted_at')
                ->first();
        }

        $charges = $this->normalizeChargesAndGst($company, $branch, $payload, $lr, $inwardLine);

        return $this->auditedTransaction->run(function () use (
            $company,
            $branch,
            $actor,
            $dr,
            $mode,
            $newDate,
            $payload,
            $charges,
            $editRemark,
        ): PartloadDeliveryReceipt {
            return $this->withTenant($company, $branch, function () use (
                $company,
                $branch,
                $actor,
                $dr,
                $mode,
                $newDate,
                $payload,
                $charges,
                $editRemark,
            ): PartloadDeliveryReceipt {
                $locked = PartloadDeliveryReceipt::query()
                    ->where('company_id', $company->id)
                    ->where('branch_id', $branch->id)
                    ->whereKey($dr->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->firstOrFail();

                $before = $locked->toArray();

                $dueFromId = $mode === PartloadDeliveryPaymentMode::Due
                    ? (string) $payload['payment_due_from_party_id']
                    : null;
                $bankAccountId = $mode !== PartloadDeliveryPaymentMode::Due
                    ? (string) $payload['bank_cash_account_id']
                    : null;

                $financialChanged = ($locked->dr_date?->toDateString() !== $newDate)
                    || ($locked->payment_mode !== $mode)
                    || ($locked->payment_due_from_party_id !== $dueFromId)
                    || ($locked->bank_cash_account_id !== $bankAccountId)
                    || ((string) $locked->final_amount !== $charges['final_amount'])
                    || ((string) $locked->gst_amount !== $charges['gst_amount'])
                    || ((string) $locked->freight !== $charges['freight'])
                    || ((string) $locked->handling_charge !== $charges['handling_charge'])
                    || ((string) $locked->delivery_charge !== $charges['delivery_charge'])
                    || ((string) $locked->stationery_charge !== $charges['stationery_charge'])
                    || ((string) $locked->demurrage !== $charges['demurrage'])
                    || ((string) $locked->cartage_charge !== $charges['cartage_charge'])
                    || ((string) $locked->other_charge !== $charges['other_charge'])
                    || ((string) $locked->gst_on !== $charges['gst_on'])
                    || ((string) $locked->gst_pay_by !== $charges['gst_pay_by'])
                    || ((string) $locked->less_amount !== $charges['less_amount']);

                $locked->forceFill([
                    'dr_date' => $newDate,
                    'haste' => array_key_exists('haste', $payload)
                        ? (filled($payload['haste']) ? trim((string) $payload['haste']) : null)
                        : $locked->haste,
                    'payment_mode' => $mode,
                    'payment_due_from_party_id' => $dueFromId,
                    'bank_cash_account_id' => $bankAccountId,
                    ...$charges,
                    'remark' => array_key_exists('remark', $payload)
                        ? (filled($payload['remark']) ? trim((string) $payload['remark']) : null)
                        : $locked->remark,
                    'edit_remark' => $editRemark,
                ])->save();

                $updated = $locked->fresh(['lorryReceipt', 'consignee', 'dueFromParty']) ?? $locked;

                $this->audit->write(
                    AuditAction::Updated,
                    PartloadDeliveryReceipt::class,
                    $updated->id,
                    remark: $editRemark,
                    before: $before,
                    after: $updated->toArray(),
                );

                if ($financialChanged) {
                    $hasPostedLink = AccountingPostingLink::query()
                        ->where('company_id', $company->id)
                        ->where('source_type', PartloadDeliveryReceipt::class)
                        ->where('source_id', $updated->id)
                        ->where('posting_purpose', 'partload_delivery_receipt')
                        ->where('status', 'posted')
                        ->exists();

                    if ($hasPostedLink) {
                        $this->accounting->reversePartloadDeliveryReceipt(
                            $updated,
                            $actor,
                            'Edit Delivery Receipt '.$updated->dr_number.': '.$editRemark,
                        );
                    }

                    $this->accounting->postPartloadDeliveryReceipt($updated, $actor);
                }

                return $updated;
            });
        });
    }

    public function delete(PartloadDeliveryReceipt $dr, User $actor, string $deleteRemark): void
    {
        $company = Company::query()->findOrFail($dr->company_id);
        $branch = Branch::query()->findOrFail($dr->branch_id);

        $this->assertEntitled($company);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_DR_DELETE);
        $this->ensureTenantMatches($company, $branch);

        $remark = trim($deleteRemark);
        if ($remark === '') {
            throw ValidationException::withMessages(['delete_remark' => 'Delete remark is required.']);
        }

        $this->assertPeriodOpen($company, $dr->dr_date?->toDateString() ?: CompanyBusinessClock::today($company));

        $this->auditedTransaction->run(function () use ($company, $branch, $actor, $dr, $remark): void {
            $this->withTenant($company, $branch, function () use ($company, $branch, $actor, $dr, $remark): void {
                $locked = PartloadDeliveryReceipt::query()
                    ->where('company_id', $company->id)
                    ->where('branch_id', $branch->id)
                    ->whereKey($dr->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->firstOrFail();

                $linkedInvoiceExists = $this->hasActiveInvoiceBlockingDelete($company, $locked);

                if ($linkedInvoiceExists) {
                    throw new PartloadConflictException('Cannot delete Delivery Receipt linked to an active invoice.');
                }

                $before = $locked->toArray();

                $this->accounting->reversePartloadDeliveryReceipt(
                    $locked,
                    $actor,
                    'Delete Delivery Receipt '.$locked->dr_number.': '.$remark,
                );

                $locked->forceFill(['delete_remark' => $remark])->save();
                $locked->delete();

                $this->numbers->releaseForAllocatedDocument(
                    PartloadDeliveryReceipt::class,
                    $locked->id,
                );

                $lr = LorryReceipt::query()->whereKey($locked->lorry_receipt_id)->lockForUpdate()->first();
                if ($lr !== null && $lr->status === LrStatus::Delivered) {
                    $hasInwardOrDispatched = $locked->partload_inward_line_id !== null
                        || PartloadChallanLine::query()
                            ->where('company_id', $lr->company_id)
                            ->where('lorry_receipt_id', $lr->id)
                            ->whereNull('deleted_at')
                            ->whereHas('challan', fn (Builder $c) => $c->whereNull('deleted_at')->whereIn('status', [
                                ...PartloadChallanStatus::occupyingValues(),
                            ]))
                            ->exists();

                    $lr->forceFill([
                        'status' => $hasInwardOrDispatched ? LrStatus::InProgress : LrStatus::Pending,
                        'delivered_at' => null,
                    ])->save();
                }

                $this->audit->write(
                    AuditAction::Deleted,
                    PartloadDeliveryReceipt::class,
                    $locked->id,
                    remark: $remark,
                    before: $before,
                    after: null,
                );
            });
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function validatePaymentParties(Company $company, Branch $branch, PartloadDeliveryPaymentMode $mode, array $payload): void
    {
        if ($mode === PartloadDeliveryPaymentMode::Due && ! filled($payload['payment_due_from_party_id'] ?? null)) {
            throw ValidationException::withMessages([
                'payment_due_from_party_id' => 'Payment Due From is required for Due mode.',
            ]);
        }

        if (! in_array($mode, [PartloadDeliveryPaymentMode::Cash, PartloadDeliveryPaymentMode::Bank], true)) {
            return;
        }

        if (! filled($payload['bank_cash_account_id'] ?? null)) {
            throw ValidationException::withMessages([
                'bank_cash_account_id' => $mode === PartloadDeliveryPaymentMode::Cash
                    ? 'Cash account is required for Cash collection.'
                    : 'Bank account is required for Bank collection.',
            ]);
        }

        $account = BankCashAccount::query()
            ->where('company_id', $company->id)
            ->where(function (Builder $query) use ($branch): void {
                $query->whereNull('branch_id')->orWhere('branch_id', $branch->id);
            })
            ->whereKey((string) $payload['bank_cash_account_id'])
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->first();

        $expectedKind = $mode === PartloadDeliveryPaymentMode::Cash ? 'cash' : 'bank';
        if ($account === null || strtolower((string) $account->account_kind) !== $expectedKind) {
            throw ValidationException::withMessages([
                'bank_cash_account_id' => $mode === PartloadDeliveryPaymentMode::Cash
                    ? 'Select an active cash account for Cash collection.'
                    : 'Select an active bank account for Bank collection.',
            ]);
        }
    }

    private function assertPeriodOpen(Company $company, string $date): void
    {
        try {
            $period = $this->periods->periodForDate($company, $date);
            $this->periods->assertOpenForPosting($period);
        } catch (AccountingDomainException $e) {
            throw ValidationException::withMessages([
                'financial_year_id' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     freight: string,
     *     handling_charge: string,
     *     delivery_charge: string,
     *     stationery_charge: string,
     *     demurrage: string,
     *     cartage_charge: string,
     *     other_charge: string,
     *     gst_on: string,
     *     gst_rate: string,
     *     gst_amount: string,
     *     gst_pay_by: string,
     *     less_amount: string,
     *     final_amount: string
     * }
     */
    private function normalizeChargesAndGst(
        Company $company,
        Branch $branch,
        array $payload,
        ?LorryReceipt $lr,
        ?PartloadInwardLine $inwardLine = null,
    ): array {
        $freight = $this->collectableFreight($lr, $payload, $inwardLine);
        $handling = DecimalMoney::normalize($payload['handling_charge'] ?? 0, 2);
        $delivery = DecimalMoney::normalize($payload['delivery_charge'] ?? 0, 2);
        $stationery = DecimalMoney::normalize($payload['stationery_charge'] ?? 0, 2);
        $demurrage = DecimalMoney::normalize($payload['demurrage'] ?? 0, 2);
        $cartage = DecimalMoney::normalize($payload['cartage_charge'] ?? 0, 2);
        $other = DecimalMoney::normalize($payload['other_charge'] ?? 0, 2);
        $less = DecimalMoney::normalize($payload['less_amount'] ?? 0, 2);

        $gstOn = $this->canonicalGstOn($payload['gst_on'] ?? null);

        $gstPayBy = filled($payload['gst_pay_by'] ?? null) ? trim((string) $payload['gst_pay_by']) : 'Consignee';

        $effectiveGst = $this->gstResolver->resolve($company, $branch);
        $configuredRate = DecimalMoney::normalize($effectiveGst->gstRateSnapshot['rate_percent'] ?? 0, 4);
        $exemptionLimit = DecimalMoney::normalize($effectiveGst->gstExemptionLimit, 2);

        $otherSum = DecimalMoney::sum([$handling, $delivery, $stationery, $demurrage, $cartage, $other], 2);
        $grossSum = bcadd($freight, $otherSum, 2);

        $taxableBase = match ($gstOn) {
            'freight_only' => $freight,
            'delivery_charge' => $otherSum,
            default => $grossSum,
        };

        $isExempted = strcasecmp($gstPayBy, 'Exempted') === 0
            || (bccomp($exemptionLimit, '0.00', 2) === 1 && bccomp($taxableBase, $exemptionLimit, 2) <= 0)
            || bccomp($configuredRate, '0.0000', 4) <= 0;

        $recomputeFromConfig = (bool) ($payload['recompute_gst_from_config'] ?? false)
            || ! array_key_exists('gst_amount', $payload);

        $gst = $recomputeFromConfig
            ? ($isExempted ? '0.00' : DecimalMoney::percentage($taxableBase, $configuredRate, 2))
            : DecimalMoney::normalize($payload['gst_amount'], 2);

        $gstInTotal = strcasecmp($gstPayBy, 'Transporter') === 0 ? $gst : '0.00';
        $subtotal = bcsub(bcadd($grossSum, $gstInTotal, 2), $less, 2);

        return [
            'freight' => $freight,
            'handling_charge' => $handling,
            'delivery_charge' => $delivery,
            'stationery_charge' => $stationery,
            'demurrage' => $demurrage,
            'cartage_charge' => $cartage,
            'other_charge' => $other,
            'gst_on' => $gstOn,
            'gst_rate' => $configuredRate,
            'gst_amount' => $gst,
            'gst_pay_by' => $gstPayBy,
            'less_amount' => $less,
            'final_amount' => $subtotal,
        ];
    }

    private function assertEntitled(Company $company): void
    {
        $this->entitlementGate->assertBranchMutationAllowed($company);

        if (! $this->entitlements->isEntitled($company, SubscriptionModule::Partload)) {
            throw new PartloadAuthorizationException('Partload module is not entitled for this company.');
        }

        $capabilities = app(CompanyCapabilityResolver::class);
        if (! $capabilities->allowsMutate($company, CompanyCapabilities::PARTLOAD_DELIVERY_RECEIPTS)) {
            throw new PartloadAuthorizationException($capabilities->denyMessage($company, CompanyCapabilities::PARTLOAD_DELIVERY_RECEIPTS));
        }
    }

    private function assertPermission(User $actor, Company $company, Branch $branch, string $code): void
    {
        if ((int) $actor->id === (int) $company->owner_user_id) {
            return;
        }

        if (! $this->authorizer->allowsCustomer($actor, $code, $company, $branch)) {
            throw new PartloadAuthorizationException('You are not authorized for this Partload action.');
        }
    }

    private function ensureTenantMatches(Company $company, Branch $branch): void
    {
        if ($branch->company_id !== $company->id) {
            throw new PartloadDomainException('Branch does not belong to company.');
        }
    }

    private function grSourceLabel(?LorryReceipt $lr, ?PartloadInwardLine $inwardLine): string
    {
        if ($lr === null && $inwardLine !== null) {
            $consigneeName = $inwardLine->consignee?->name ?: 'Consignee';
            $base = $inwardLine->displayGrNumber().' ('.$consigneeName.')';
        } elseif ($lr !== null) {
            $consigneeName = $lr->consignee?->name ?: 'Consignee';
            $base = ($lr->lr_number ?? 'GR').' ('.$consigneeName.')';
        } else {
            $base = 'GR (Consignee)';
        }
        $inwardNumber = $inwardLine?->inwardRegister?->inward_number;
        if ($inwardNumber === null || trim($inwardNumber) === '') {
            return $base;
        }

        return $base.' · GR '.$inwardNumber;
    }

    /**
     * Pending Delivery-disposition goods receipts at this branch that do not already have a Delivery Receipt.
     *
     * @return Builder<PartloadInwardLine>
     */
    private function pendingDeliveryLines(Company $company, Branch $branch): Builder
    {
        return PartloadInwardLine::query()
            ->where('company_id', $company->id)
            ->where('disposition', PartloadInwardDisposition::Delivery->value)
            ->where('status', PartloadInwardLineStatus::Pending->value)
            ->whereNull('deleted_at')
            ->whereHas('inwardRegister', fn (Builder $q) => $q->where('branch_id', $branch->id)->whereNull('deleted_at'))
            ->where(function (Builder $query): void {
                $query->whereNull('lorry_receipt_id')
                    ->orWhereHas('lorryReceipt', function (Builder $q): void {
                        $q->whereNull('deleted_at')
                            ->whereNull('cancelled_at')
                            ->whereNotIn('status', [LrStatus::Delivered->value, LrStatus::Invoiced->value, LrStatus::Cancelled->value])
                            ->whereDoesntHave('partloadDeliveryReceipt', fn (Builder $dr) => $dr->whereNull('deleted_at'));
                    });
            })
            ->whereDoesntHave('deliveryReceipt', fn (Builder $dr) => $dr->whereNull('deleted_at'));
    }

    private function collectsFreightAtDelivery(?LorryReceipt $lr, ?PartloadInwardLine $line = null): bool
    {
        if ($line !== null && ! filled($line->lorry_receipt_id)) {
            return $line->basis_of_booking === 'To Pay';
        }

        $term = $lr !== null
            ? ($lr->freight_payment_term ?? PartloadFreightPaymentTerm::ToPay)
            : PartloadFreightPaymentTerm::ToPay;

        return $term === PartloadFreightPaymentTerm::ToPay;
    }

    private function collectionTiming(?LorryReceipt $lr, ?PartloadInwardLine $line = null): string
    {
        if ($line !== null && ! filled($line->lorry_receipt_id)) {
            return $line->basis_of_booking === 'To Pay'
                ? 'To Pay freight is collected on this Delivery Receipt.'
                : 'Paid freight was collected at booking.';
        }

        $term = $lr !== null
            ? ($lr->freight_payment_term ?? PartloadFreightPaymentTerm::ToPay)
            : PartloadFreightPaymentTerm::ToPay;

        return match ($term) {
            PartloadFreightPaymentTerm::Paid => 'Paid freight was collected at booking.',
            PartloadFreightPaymentTerm::ToPay => 'To Pay freight is collected on this Delivery Receipt.',
            PartloadFreightPaymentTerm::ToBeBilled => 'To Be Billed freight is collected on the customer invoice.',
            PartloadFreightPaymentTerm::Foc => 'FOC freight is not collected.',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeExternalInwardContext(PartloadInwardLine $line, bool $maySeeFreight): array
    {
        return [
            'lr_number' => $line->displayGrNumber(),
            'consignor_name' => $line->consignor?->name,
            'consignee_name' => $line->consignee?->name,
            'consignee_address' => $line->consignee?->address,
            'consignee_city' => $line->consignee?->city,
            'from_station_name' => $line->fromStation?->name,
            'to_station_name' => $line->toStation?->name,
            'goods_name' => $line->goodsType?->name,
            'private_marka' => $line->private_marka,
            'basis_of_booking' => $line->basis_of_booking,
            'gr_date' => $this->optionalDateString($line->gr_date),
            'received_date' => $this->optionalDateString($line->inwardRegister?->inward_date),
            'packages' => (string) $line->packages,
            'weight_kg' => (string) $line->weight_kg,
            'inward_number' => $line->inwardRegister?->inward_number,
            'freight_payment_term_label' => $line->basis_of_booking,
            'freight' => $maySeeFreight ? DecimalMoney::normalize($line->freight, 2) : null,
        ];
    }

    private function optionalDateString(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toDateString();
        }

        if (is_string($value) && $value !== '') {
            return $value;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return numeric-string
     */
    private function collectableFreight(?LorryReceipt $lr, array $payload, ?PartloadInwardLine $inwardLine = null): string
    {
        if ($lr === null && $inwardLine !== null) {
            $basis = (string) $inwardLine->basis_of_booking;
            $requested = array_key_exists('freight', $payload)
                ? DecimalMoney::normalize($payload['freight'], 2)
                : ($basis === 'To Pay' ? DecimalMoney::normalize($inwardLine->freight, 2) : '0.00');

            if ($basis === 'To Pay') {
                return $requested;
            }

            if (bccomp($requested, '0.00', 2) === 1) {
                throw ValidationException::withMessages([
                    'freight' => 'Paid freight was collected at booking and cannot be collected again on the Delivery Receipt.',
                ]);
            }

            return '0.00';
        }

        if ($lr === null) {
            return '0.00';
        }

        $term = $lr->freight_payment_term ?? PartloadFreightPaymentTerm::ToPay;
        $requested = array_key_exists('freight', $payload)
            ? DecimalMoney::normalize($payload['freight'], 2)
            : ($term === PartloadFreightPaymentTerm::ToPay
                ? DecimalMoney::normalize($lr->freight_total, 2)
                : '0.00');

        if ($term === PartloadFreightPaymentTerm::ToPay) {
            return $requested;
        }

        if (bccomp($requested, '0.00', 2) === 1) {
            throw ValidationException::withMessages([
                'freight' => match ($term) {
                    PartloadFreightPaymentTerm::Paid => 'Paid freight was collected at booking and cannot be collected again on the Delivery Receipt.',
                    PartloadFreightPaymentTerm::ToBeBilled => 'To Be Billed freight is collected on the customer invoice, not on the Delivery Receipt.',
                    PartloadFreightPaymentTerm::Foc => 'FOC freight is not collected on the Delivery Receipt.',
                },
            ]);
        }

        return '0.00';
    }

    private function canonicalGstOn(mixed $value): string
    {
        return match ((string) $value) {
            'delivery_charge', 'other_charges' => 'delivery_charge',
            'freight_only' => 'freight_only',
            default => 'total_charge',
        };
    }

    /**
     * @return array{
     *     lr_number: string,
     *     consignor_name: ?string,
     *     consignee_name: ?string,
     *     consignee_address: ?string,
     *     consignee_city: ?string,
     *     from_station_name: ?string,
     *     to_station_name: ?string,
     *     goods_name: ?string,
     *     private_marka: ?string,
     *     basis_of_booking: ?string,
     *     gr_date: ?string,
     *     received_date: ?string,
     *     packages: string,
     *     weight_kg: string,
     *     inward_number: ?string,
     *     freight_payment_term_label: ?string,
     *     freight: ?string
     * }
     */
    public function serializeBiltyOperationalContext(
        LorryReceipt $lr,
        ?PartloadInwardLine $inwardLine,
        bool $maySeeFreight,
    ): array {
        $quantities = $this->lineQuantities($lr, $inwardLine);
        $lr->loadMissing(['consignee', 'goodsRows.goodsType']);
        $goodsRow = $lr->goodsRows->first();
        $goodsTypeName = $goodsRow?->goodsType?->name;
        $basisOfBooking = $inwardLine?->basis_of_booking;

        return [
            'lr_number' => (string) $lr->lr_number,
            'consignor_name' => $lr->consignor?->name,
            'consignee_name' => $lr->consignee?->name,
            'consignee_address' => $lr->consignee?->address,
            'consignee_city' => $lr->consignee?->city,
            'from_station_name' => $lr->fromStation->name ?? $lr->from_text,
            'to_station_name' => $lr->toStation->name ?? $lr->to_text,
            'goods_name' => $goodsTypeName ?? ($goodsRow !== null ? $goodsRow->goods_description : null),
            'private_marka' => $inwardLine?->private_marka,
            'basis_of_booking' => $basisOfBooking ?? $lr->freight_payment_term?->label(),
            'gr_date' => $lr->lr_date?->toDateString(),
            'received_date' => $inwardLine?->inwardRegister?->inward_date?->toDateString(),
            'packages' => $quantities['packages'],
            'weight_kg' => $quantities['weight_kg'],
            'inward_number' => $inwardLine?->inwardRegister?->inward_number,
            'freight_payment_term_label' => $lr->freight_payment_term?->label(),
            'freight' => $maySeeFreight ? DecimalMoney::normalize($lr->freight_total, 2) : null,
            'freight_collectable' => $this->collectsFreightAtDelivery($lr, $inwardLine),
            'collection_timing' => $this->collectionTiming($lr, $inwardLine),
        ];
    }

    /**
     * @return array{packages: string, weight_kg: string}
     */
    private function lineQuantities(LorryReceipt $lr, ?PartloadInwardLine $inwardLine): array
    {
        if ($inwardLine !== null) {
            return [
                'packages' => (string) $inwardLine->packages,
                'weight_kg' => (string) $inwardLine->weight_kg,
            ];
        }

        $packages = 0;
        $weightKg = '0.000';
        foreach ($lr->goodsRows ?? [] as $row) {
            $packages += (int) ($row->package_count ?? 0);
            $weight = trim((string) ($row->charged_weight ?? '0'));
            if ($weight !== '' && is_numeric($weight)) {
                $weightKg = bcadd($weightKg, $weight, 3);
            }
        }

        return [
            'packages' => (string) $packages,
            'weight_kg' => $weightKg,
        ];
    }

    /**
     * Active (non-cancelled) customer invoices that reference this Delivery Receipt's Bilty
     * must block deletion until the invoice is cancelled.
     */
    private function hasActiveInvoiceBlockingDelete(Company $company, PartloadDeliveryReceipt $dr): bool
    {
        $lorryReceiptIds = [];
        if (filled($dr->lorry_receipt_id)) {
            $lorryReceiptIds[] = (string) $dr->lorry_receipt_id;
        }

        $inwardLrId = $dr->inwardLine?->lorry_receipt_id;
        if (filled($inwardLrId)) {
            $lorryReceiptIds[] = (string) $inwardLrId;
        }

        $lorryReceiptIds = array_values(array_unique($lorryReceiptIds));
        if ($lorryReceiptIds === []) {
            return false;
        }

        return BrokerInvoiceLine::query()
            ->where('company_id', $company->id)
            ->whereIn('lorry_receipt_id', $lorryReceiptIds)
            ->whereHas(
                'brokerInvoice',
                fn (Builder $inv) => $inv
                    ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value),
            )
            ->exists();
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
