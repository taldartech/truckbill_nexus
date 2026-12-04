<?php

namespace App\Domains\Broker\Delivery;

use App\Domains\Broker\Enums\BrokerDeliveryStatus;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Broker\Exceptions\BrokerAuthorizationException;
use App\Domains\Broker\Exceptions\BrokerConflictException;
use App\Domains\Broker\Exceptions\BrokerDomainException;
use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Document\DocumentAttachmentService;
use App\Domains\Document\DocumentParentTypes;
use App\Domains\Document\DocumentTypeCatalog;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Branch;
use App\Models\BrokerDelivery;
use App\Models\Company;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Broker delivery memo/POD and LR delivery recording (PRD §13).
 * The Bilty (`broker_deliveries.lorry_receipt_id`) is the single authoritative POD/Memo store.
 * Assigning Memo / POD marks the Bilty Delivered (and keeps any earlier delivery date).
 */
final class BrokerDeliveryService
{
    private const AUDITED_DELIVERY_FIELDS = ['memo_number', 'memo_date', 'pod_number', 'status', 'delivery_date'];

    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly CoreModuleEntitlementResolver $entitlements = new CoreModuleEntitlementResolver,
        private readonly SubscriptionEntitlementGate $entitlementGate = new SubscriptionEntitlementGate,
        private readonly DocumentAttachmentService $documents = new DocumentAttachmentService,
    ) {}

    /**
     * @return LengthAwarePaginator<int, LorryReceipt>
     */
    public function searchEligible(
        Company $company,
        Branch $branch,
        ?string $billingCustomerId = null,
        int $perPage = 25,
    ): LengthAwarePaginator {
        $this->ensureTenantMatches($company, $branch);

        $builder = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->where('status', LrStatus::InProgress->value)
            ->whereNull('delivered_at')
            ->whereNull('deleted_at')
            ->whereHas('lorryHire', function ($query): void {
                $query->whereNull('deleted_at')
                    ->where('status', '!=', LorryHireStatus::Cancelled->value);
            })
            ->with([
                'billingCustomer',
                'lorryHire',
                'delivery',
                'fromStation',
                'toStation',
            ])
            ->orderByDesc('lr_date')
            ->orderByDesc('created_at');

        if (filled($billingCustomerId)) {
            $builder->where('billing_customer_party_id', $billingCustomerId);
        }

        return $builder->paginate($perPage);
    }

    /**
     * @return LengthAwarePaginator<int, BrokerDelivery>
     */
    public function searchRecent(Company $company, Branch $branch, int $perPage = 15): LengthAwarePaginator
    {
        $this->ensureTenantMatches($company, $branch);

        return BrokerDelivery::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->with(['lorryReceipt.billingCustomer', 'lorryHire'])
            ->orderByDesc('updated_at')
            ->paginate($perPage);
    }

    /**
     * Bilties a Memo / POD modal may open: one billing customer, an active hire, not invoiced and no memo yet.
     * Delivery status is not a condition — a memo may be assigned before or after delivery.
     *
     * @param  list<string>  $lorryReceiptIds
     * @return Collection<int, LorryReceipt>
     */
    public function memoCandidates(Company $company, Branch $branch, array $lorryReceiptIds): Collection
    {
        $this->ensureTenantMatches($company, $branch);

        return $this->resolveMemoCandidates($company, $branch, $lorryReceiptIds, lock: false);
    }

    /**
     * One customer-facing Memo / POD reference shared by the selected Bilties.
     * Successful assignment always marks each Bilty Delivered (memo date) unless already delivered —
     * an existing delivery date is never overwritten. Document uploads are optional evidence.
     *
     * @param  array{
     *     lorry_receipt_ids: list<string>,
     *     memo_number: string,
     *     memo_date?: string|null,
     *     pod_document?: UploadedFile|null,
     *     mark_delivered?: bool
     * }  $payload
     * @return Collection<int, BrokerDelivery>
     */
    public function assignMemoPod(Company $company, Branch $branch, User $actor, array $payload): Collection
    {
        $this->ensureTenantMatches($company, $branch);
        $this->assertCanManage($actor, $company, $branch);
        $this->assertBrokerEntitled($company);

        $memoNumber = trim($payload['memo_number']);
        if ($memoNumber === '') {
            throw ValidationException::withMessages(['memo_number' => 'Enter the Memo / POD number.']);
        }

        $memoDate = $this->notFutureDate($company, $payload['memo_date'] ?? null, 'memo_date', 'The memo date cannot be in the future.');

        /** @var UploadedFile|null $podDocument */
        $podDocument = $payload['pod_document'] ?? null;

        return $this->auditedTransaction->run(function () use ($company, $branch, $actor, $payload, $memoNumber, $memoDate, $podDocument): Collection {
            return $this->withTenant($company, $branch, function () use ($company, $branch, $actor, $payload, $memoNumber, $memoDate, $podDocument): Collection {
                $receipts = $this->resolveMemoCandidates($company, $branch, $payload['lorry_receipt_ids'], lock: true);
                $receipts->each(function (LorryReceipt $receipt): void {
                    if (! $this->isAlreadyDelivered($receipt)) {
                        $this->assertEligibleForDelivery($receipt);
                    }
                });
                $this->assertMemoNumberAvailable($company, $memoNumber, (string) $receipts->first()?->billing_customer_party_id);

                $sharedStoredFile = null;

                return $receipts->map(function (LorryReceipt $receipt) use ($company, $branch, $actor, $memoNumber, $memoDate, $podDocument, &$sharedStoredFile): BrokerDelivery {
                    if (! $this->isAlreadyDelivered($receipt)) {
                        $this->deliverReceipt($company, $branch, $actor, $receipt, $memoDate, null);
                        $receipt->refresh()->load(['lorryHire', 'delivery']);
                    }
                    $delivery = $this->applyMemo($company, $branch, $actor, $receipt, $memoNumber, $memoDate);

                    if ($podDocument !== null) {
                        if ($sharedStoredFile === null) {
                            $attachment = $this->documents->uploadAndAttach(
                                $actor,
                                $company,
                                $branch,
                                DocumentParentTypes::BROKER_DELIVERY,
                                $delivery->id,
                                $podDocument,
                                documentType: DocumentTypeCatalog::POD,
                                remark: 'Attach common POD for memo '.$memoNumber,
                            );
                            $attachment->load('storedFile');
                            $sharedStoredFile = $attachment->storedFile;
                        } else {
                            $this->documents->attachExistingFile(
                                $actor,
                                $company,
                                $branch,
                                DocumentParentTypes::BROKER_DELIVERY,
                                $delivery->id,
                                $sharedStoredFile,
                                documentType: DocumentTypeCatalog::POD,
                                label: 'POD — '.$memoNumber,
                                remark: 'Attach shared POD for memo '.$memoNumber.' LR '.$receipt->lr_number,
                            );
                        }
                    }

                    return $delivery;
                })->values();
            });
        });
    }

    /**
     * Why the Bilty cannot take a Memo / POD now, or null when it can.
     */
    public function memoAssignmentBlocker(LorryReceipt $receipt): ?string
    {
        $receipt->loadMissing(['lorryHire', 'delivery']);
        $bilty = 'Bilty '.$receipt->lr_number;

        return match (true) {
            $receipt->workflow_context !== LrWorkflowContext::Broker => 'Only Broker Bilties can take a Memo / POD.',
            $receipt->status === LrStatus::Invoiced => $bilty.' is invoiced; its Memo / POD cannot change.',
            $receipt->status === LrStatus::Cancelled => $bilty.' is cancelled.',
            ! in_array($receipt->status, [LrStatus::InProgress, LrStatus::Delivered], true) => $bilty.' must be In Progress or Delivered.',
            ! $this->hasActiveHire($receipt) => $bilty.' needs an active Lorry Hire.',
            filled($receipt->delivery?->memo_number) => $bilty.' already has Memo / POD '.$receipt->delivery->memo_number.'.',
            default => null,
        };
    }

    /**
     * Why the Bilty cannot be marked Delivered now, or null when it can.
     */
    public function deliveryBlocker(LorryReceipt $receipt): ?string
    {
        $receipt->loadMissing(['lorryHire', 'delivery']);

        return match (true) {
            $receipt->workflow_context !== LrWorkflowContext::Broker => 'Only Broker LRs are eligible for delivery.',
            $this->isAlreadyDelivered($receipt) => 'Lorry Receipt is already delivered.',
            $receipt->status === LrStatus::Invoiced => 'Invoiced LRs cannot be re-delivered.',
            $receipt->status === LrStatus::Cancelled => 'Cancelled LRs cannot be delivered.',
            $receipt->status !== LrStatus::InProgress => 'Lorry Receipt must be In Progress (with Lorry Hire) before delivery.',
            ! $this->hasActiveHire($receipt) => 'Lorry Hire is required to record delivery.',
            default => null,
        };
    }

    /**
     * @param  list<string>  $lorryReceiptIds
     * @return Collection<int, LorryReceipt>
     */
    private function resolveMemoCandidates(Company $company, Branch $branch, array $lorryReceiptIds, bool $lock): Collection
    {
        $ids = array_values(array_unique(array_map('strval', $lorryReceiptIds)));
        if ($ids === []) {
            throw ValidationException::withMessages(['lorry_receipt_ids' => 'Select at least one Bilty.']);
        }

        $query = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereIn('id', $ids)
            ->whereNull('deleted_at')
            ->with(['lorryHire.adjustments', 'delivery', 'billingCustomer', 'vehicle', 'goodsRows'])
            ->orderBy('lr_date');
        if ($lock) {
            $query->lockForUpdate();
        }
        $receipts = $query->get();

        if ($receipts->count() !== count($ids)) {
            throw new BrokerDomainException('One or more Bilties were not found.');
        }

        $this->assertSameBillingCustomer($receipts);

        foreach ($receipts as $receipt) {
            $blocker = $this->memoAssignmentBlocker($receipt);
            if ($blocker !== null) {
                throw new BrokerConflictException($blocker);
            }
        }

        return $receipts;
    }

    /**
     * One memo number belongs to one customer, and an invoiced memo cannot take more Bilties (legacy rules).
     */
    private function assertMemoNumberAvailable(Company $company, string $memoNumber, string $customerId): void
    {
        $usages = BrokerDelivery::query()
            ->where('company_id', $company->id)
            ->where('memo_number', $memoNumber)
            ->whereNull('deleted_at')
            ->with('lorryReceipt:id,billing_customer_party_id,status')
            ->get();

        if ($usages->contains(fn (BrokerDelivery $row): bool => $row->lorryReceipt?->billing_customer_party_id !== $customerId)) {
            throw ValidationException::withMessages(['memo_number' => 'This Memo / POD number is already used by another customer.']);
        }

        if ($usages->contains(fn (BrokerDelivery $row): bool => $row->lorryReceipt?->status === LrStatus::Invoiced)) {
            throw ValidationException::withMessages(['memo_number' => 'An invoice is already generated on this Memo / POD number. Choose a unique one.']);
        }
    }

    /**
     * Sets the memo on the Bilty's single delivery record. Status stays Delivered when the Bilty is delivered.
     */
    private function applyMemo(
        Company $company,
        Branch $branch,
        User $actor,
        LorryReceipt $receipt,
        string $memoNumber,
        CarbonImmutable $memoDate,
    ): BrokerDelivery {
        $delivery = $receipt->delivery ?? $this->newDelivery($company, $branch, $actor, $receipt);
        $before = $delivery->exists ? $delivery->only(self::AUDITED_DELIVERY_FIELDS) : null;

        $delivery->forceFill([
            'lorry_hire_id' => $receipt->lorryHire?->id,
            'memo_number' => $memoNumber,
            'pod_number' => $memoNumber,
            'memo_date' => $memoDate,
            'status' => BrokerDeliveryStatus::Delivered->value,
        ])->save();

        $this->audit->write(
            $before === null ? AuditAction::Created : AuditAction::Updated,
            BrokerDelivery::class,
            $delivery->id,
            remark: 'Assign Memo / POD '.$memoNumber.' to LR '.$receipt->lr_number,
            before: $before,
            after: $delivery->only(self::AUDITED_DELIVERY_FIELDS),
        );

        $receipt->setRelation('delivery', $delivery);
        app(OperationalNotificationBridge::class)->memoAssigned($company, $branch, $delivery, $receipt, $actor);

        return $delivery;
    }

    /**
     * Marks the Bilty Delivered on its single delivery record, keeping any memo already assigned.
     * Existing delivery dates are preserved (later Memo / POD assignment must not overwrite them).
     */
    private function deliverReceipt(
        Company $company,
        Branch $branch,
        User $actor,
        LorryReceipt $receipt,
        CarbonImmutable $deliveryDate,
        ?string $remarks,
    ): BrokerDelivery {
        $delivery = $receipt->delivery ?? $this->newDelivery($company, $branch, $actor, $receipt);
        $before = $delivery->exists ? $delivery->only(self::AUDITED_DELIVERY_FIELDS) : null;
        $preserveDeliveryDate = $delivery->delivery_date !== null || $receipt->delivered_at !== null;
        $resolvedDeliveryDate = $preserveDeliveryDate
            ? ($delivery->delivery_date !== null
                ? CarbonImmutable::parse($delivery->delivery_date->format('Y-m-d'), $company->timezone ?: 'Asia/Kolkata')
                : CarbonImmutable::parse($receipt->delivered_at)->setTimezone($company->timezone ?: 'Asia/Kolkata')->startOfDay())
            : $deliveryDate;

        $delivery->forceFill([
            'lorry_hire_id' => $receipt->lorryHire?->id,
            'status' => BrokerDeliveryStatus::Delivered->value,
            'delivery_date' => $resolvedDeliveryDate,
            'remarks' => $remarks ?? $delivery->remarks,
        ])->save();

        $lrBefore = [
            'status' => $receipt->status->value,
            'delivered_at' => $receipt->delivered_at?->toIso8601String(),
        ];

        if ($receipt->status !== LrStatus::Delivered || $receipt->delivered_at === null) {
            $receipt->forceFill([
                'status' => LrStatus::Delivered,
                'delivered_at' => $receipt->delivered_at ?? $resolvedDeliveryDate->setTimezone('UTC'),
            ])->save();

            $this->audit->write(
                AuditAction::Updated,
                LorryReceipt::class,
                $receipt->id,
                remark: 'Record Broker LR delivery',
                before: $lrBefore,
                after: [
                    'status' => LrStatus::Delivered->value,
                    'delivered_at' => $receipt->delivered_at?->toIso8601String(),
                ],
            );
        }

        $this->audit->write(
            $before === null ? AuditAction::Created : AuditAction::Updated,
            BrokerDelivery::class,
            $delivery->id,
            remark: 'Record delivery for LR '.$receipt->lr_number,
            before: $before,
            after: $delivery->only(self::AUDITED_DELIVERY_FIELDS),
        );

        $receipt->setRelation('delivery', $delivery);
        app(OperationalNotificationBridge::class)->brokerDeliveryCompleted($company, $branch, $delivery, $receipt, $actor);

        return $delivery;
    }

    private function isAlreadyDelivered(LorryReceipt $receipt): bool
    {
        return $receipt->status === LrStatus::Delivered
            || $receipt->delivered_at !== null
            || $receipt->delivery?->status === BrokerDeliveryStatus::Delivered
            || $receipt->delivery?->delivery_date !== null;
    }

    private function newDelivery(Company $company, Branch $branch, User $actor, LorryReceipt $receipt): BrokerDelivery
    {
        return new BrokerDelivery([
            'id' => (string) Str::uuid(),
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'lorry_receipt_id' => $receipt->id,
            'created_by_user_id' => $actor->id,
        ]);
    }

    /**
     * Marks a Bilty Delivered without a Memo / POD (it can be assigned later). The Bilty row is locked and its
     * eligibility re-checked inside the transaction, so a repeated or concurrent request cannot deliver twice.
     *
     * @param  array{
     *     delivery_date?: string|null,
     *     remarks?: string|null
     * }  $payload
     */
    public function recordDelivery(
        LorryReceipt $lorryReceipt,
        User $actor,
        array $payload,
    ): BrokerDelivery {
        $company = Company::query()->findOrFail($lorryReceipt->company_id);
        $branch = Branch::query()->findOrFail($lorryReceipt->branch_id);

        $this->ensureTenantMatches($company, $branch);
        $this->assertBelongsToBranch($lorryReceipt, $company, $branch);
        $this->assertCanManage($actor, $company, $branch);
        $this->assertBrokerEntitled($company);

        $deliveryDate = $this->notFutureDate($company, $payload['delivery_date'] ?? null, 'delivery_date', 'The delivery date cannot be in the future.');
        $remarks = filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null;

        return $this->auditedTransaction->run(function () use ($company, $branch, $actor, $lorryReceipt, $deliveryDate, $remarks): BrokerDelivery {
            return $this->withTenant($company, $branch, function () use ($company, $branch, $actor, $lorryReceipt, $deliveryDate, $remarks): BrokerDelivery {
                $receipt = LorryReceipt::query()
                    ->where('company_id', $company->id)
                    ->where('branch_id', $branch->id)
                    ->whereKey($lorryReceipt->id)
                    ->with(['lorryHire', 'delivery'])
                    ->lockForUpdate()
                    ->firstOrFail();
                $this->assertEligibleForDelivery($receipt);

                return $this->deliverReceipt($company, $branch, $actor, $receipt, $deliveryDate, $remarks);
            });
        });
    }

    /**
     * A company-timezone calendar date that defaults to today and may not be in the future.
     */
    private function notFutureDate(Company $company, ?string $value, string $field, string $futureMessage): CarbonImmutable
    {
        $timezone = $company->timezone ?: 'Asia/Kolkata';
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $date = filled($value) ? CarbonImmutable::parse($value, $timezone)->startOfDay() : $today;
        if ($date->greaterThan($today)) {
            throw ValidationException::withMessages([$field => $futureMessage]);
        }

        return $date;
    }

    private function hasActiveHire(LorryReceipt $receipt): bool
    {
        return $receipt->lorryHire !== null && $receipt->lorryHire->status !== LorryHireStatus::Cancelled;
    }

    public function attachPodDocument(
        BrokerDelivery $delivery,
        User $actor,
        UploadedFile $upload,
        ?string $label = null,
    ): void {
        $company = Company::query()->findOrFail($delivery->company_id);
        $branch = Branch::query()->findOrFail($delivery->branch_id);

        $this->ensureTenantMatches($company, $branch);
        $this->assertCanManage($actor, $company, $branch);

        $status = $delivery->status;
        if ($status !== BrokerDeliveryStatus::Delivered && $status !== BrokerDeliveryStatus::MemoAssigned) {
            throw new BrokerConflictException('POD can only attach to memo-assigned or delivered records.');
        }

        $this->documents->uploadAndAttach(
            $actor,
            $company,
            $branch,
            DocumentParentTypes::BROKER_DELIVERY,
            $delivery->id,
            $upload,
            documentType: DocumentTypeCatalog::POD,
            label: $label,
            remark: 'Attach POD for delivery '.$delivery->id,
        );
    }

    /**
     * @param  Collection<int, LorryReceipt>  $receipts
     */
    private function assertSameBillingCustomer(Collection $receipts): void
    {
        $billingIds = $receipts
            ->map(fn (LorryReceipt $receipt): ?string => $receipt->billing_customer_party_id)
            ->unique()
            ->values();

        if ($billingIds->contains(null)) {
            throw ValidationException::withMessages([
                'lorry_receipt_ids' => 'Every selected LR must have a billing customer.',
            ]);
        }

        if ($billingIds->count() > 1) {
            throw new BrokerConflictException('Bulk memo assignment requires the same billing customer on every LR.');
        }
    }

    private function assertEligibleForDelivery(LorryReceipt $receipt): void
    {
        $blocker = $this->deliveryBlocker($receipt);
        if ($blocker !== null) {
            throw new BrokerConflictException($blocker);
        }
    }

    /**
     * Lorry Hire editors and delivery managers may correct an assigned Memo / POD number.
     */
    public function mayCorrectMemoNumber(User $actor, Company $company, Branch $branch): bool
    {
        return $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_LORRY_HIRE_EDIT, $company, $branch)
            || $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_DELIVERY_MANAGE, $company, $branch);
    }

    /**
     * Correct an assigned Memo / POD number without changing delivery or creating a new POD operation.
     *
     * @param  array{memo_number: string, remark: string}  $payload
     */
    public function correctMemoNumber(LorryHire $hire, User $actor, array $payload): BrokerDelivery
    {
        $company = Company::query()->findOrFail($hire->company_id);
        $branch = Branch::query()->findOrFail($hire->branch_id);

        $this->ensureTenantMatches($company, $branch);
        $this->assertBrokerEntitled($company);

        if (! $this->mayCorrectMemoNumber($actor, $company, $branch)) {
            throw new BrokerAuthorizationException('Not authorized to correct Memo / POD numbers.');
        }

        $memoNumber = trim($payload['memo_number']);
        if ($memoNumber === '') {
            throw ValidationException::withMessages(['memo_number' => 'Enter the Memo / POD number.']);
        }

        return $this->auditedTransaction->run(function () use ($hire, $company, $branch, $actor, $memoNumber, $payload): BrokerDelivery {
            return $this->withTenant($company, $branch, function () use ($hire, $company, $branch, $actor, $memoNumber, $payload): BrokerDelivery {
                $lockedHire = LorryHire::query()->whereKey($hire->id)->lockForUpdate()->firstOrFail();
                $receipt = LorryReceipt::query()
                    ->whereKey($lockedHire->lorry_receipt_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($receipt->status === LrStatus::Invoiced) {
                    throw new BrokerConflictException('This Bilty is invoiced. Memo / POD cannot be changed from this screen.');
                }

                $delivery = $receipt->delivery;
                if ($delivery === null || ! filled($delivery->memo_number)) {
                    throw new BrokerConflictException('No Memo / POD is assigned to this Bilty yet.');
                }

                if ($delivery->memo_number === $memoNumber) {
                    throw ValidationException::withMessages(['memo_number' => 'Enter a different Memo / POD number or cancel the correction.']);
                }

                $customerId = (string) $receipt->billing_customer_party_id;
                $this->assertMemoNumberAvailable($company, $memoNumber, $customerId);

                $before = $delivery->only(['memo_number']);
                $delivery->forceFill(['memo_number' => $memoNumber])->save();

                $this->audit->write(
                    AuditAction::Updated,
                    BrokerDelivery::class,
                    $delivery->id,
                    remark: trim($payload['remark']),
                    before: $before,
                    after: $delivery->only(['memo_number']),
                );

                $fresh = $delivery->fresh() ?? $delivery;
                app(OperationalNotificationBridge::class)->memoAssigned($company, $branch, $fresh, $receipt, $actor);

                return $fresh;
            });
        });
    }

    private function assertBelongsToBranch(LorryReceipt $receipt, Company $company, Branch $branch): void
    {
        if ($receipt->company_id !== $company->id || $receipt->branch_id !== $branch->id) {
            throw new BrokerDomainException('Lorry Receipt does not belong to branch.');
        }
    }

    private function assertCanManage(User $actor, Company $company, Branch $branch): void
    {
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_DELIVERY_MANAGE, $company, $branch)) {
            throw new BrokerAuthorizationException('Not authorized to manage Broker deliveries.');
        }
    }

    private function assertBrokerEntitled(Company $company): void
    {
        $this->entitlementGate->assertBranchMutationAllowed($company);

        if (! $this->entitlements->isEntitled($company, SubscriptionModule::Broker)) {
            throw new BrokerDomainException('Broker module is not entitled for this company.');
        }
    }

    private function ensureTenantMatches(Company $company, Branch $branch): void
    {
        if ($branch->company_id !== $company->id) {
            throw new BrokerDomainException('Branch does not belong to company.');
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
