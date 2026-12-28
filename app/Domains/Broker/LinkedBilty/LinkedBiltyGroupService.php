<?php

namespace App\Domains\Broker\LinkedBilty;

use App\Domains\Broker\Exceptions\BrokerAuthorizationException;
use App\Domains\Broker\Exceptions\BrokerConflictException;
use App\Domains\Broker\Exceptions\BrokerDomainException;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\Exceptions\LorryReceiptConflictException;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Consignment\LrVehicleClassificationService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Numbering\DocumentNumberAllocator;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LinkedBiltyGroup;
use App\Models\LinkedBiltyGroupMember;
use App\Models\LorryReceipt;
use App\Models\LrAdditionalCharge;
use App\Models\LrEwayBill;
use App\Models\LrGoodsRow;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Linked Bilty groups — one Market vehicle trip carrying two or more independent Broker Bilties that share
 * date, vehicle, payee and reference (legacy create-linked / edit-linked; Rules §11).
 */
final class LinkedBiltyGroupService
{
    public const MIN_MEMBERS = 2;

    public const MAX_MEMBERS = 20;

    /** Bilty fields owned by the group header; errors on them belong to the shared section, not a member card. */
    private const SHARED_FIELDS = [
        'lr_date', 'vehicle_id', 'intended_payee_type', 'intended_payee_party_id',
        'reference_by', 'reference_by_party_id', 'workflow_context',
    ];

    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly CoreModuleEntitlementResolver $entitlements = new CoreModuleEntitlementResolver,
        private readonly SubscriptionEntitlementGate $entitlementGate = new SubscriptionEntitlementGate,
        private readonly DocumentNumberAllocator $numbers = new DocumentNumberAllocator,
        private readonly LorryHireService $lorryHires = new LorryHireService,
        private readonly LorryReceiptService $lorryReceipts = new LorryReceiptService,
        private readonly LrVehicleClassificationService $vehicleClassification = new LrVehicleClassificationService,
    ) {}

    /**
     * @return LengthAwarePaginator<int, LinkedBiltyGroup>
     */
    public function search(
        Company $company,
        Branch $branch,
        ?string $status = null,
        int $perPage = 15,
    ): LengthAwarePaginator {
        $this->ensureTenantMatches($company, $branch);

        $builder = LinkedBiltyGroup::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->with(['vehicle', 'payee', 'members.lorryReceipt'])
            ->withCount('members')
            ->orderByDesc('created_at');

        if (filled($status)) {
            $builder->where('status', $status);
        }

        return $builder->paginate($perPage);
    }

    public function findForBranch(Company $company, Branch $branch, string $groupId): LinkedBiltyGroup
    {
        $this->ensureTenantMatches($company, $branch);

        $group = LinkedBiltyGroup::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereKey($groupId)
            ->whereNull('deleted_at')
            ->with([
                'vehicle.ownerParty',
                'payee',
                'members' => fn ($query) => $query->whereNull('deleted_at')->orderBy('created_at')->orderBy('id'),
                'members.lorryReceipt.goodsRows.goodsType',
                'members.lorryReceipt.billingCustomer',
                'members.lorryReceipt.consignor',
                'members.lorryReceipt.consignee',
            ])
            ->first();

        if ($group === null) {
            throw new BrokerDomainException('Linked Bilty group not found.');
        }

        return $group;
    }

    /**
     * Operator Linked Bilty create: shared transport details plus two or more independent Bilties,
     * created atomically through the unified Bilty service (manual or automatic numbering per Bilty).
     *
     * @param  array{
     *     lr_date?: string|null,
     *     vehicle_id?: string|null,
     *     intended_payee_type?: string|null,
     *     intended_payee_party_id?: string|null,
     *     reference_by_party_id?: string|null,
     *     reference_by?: string|null,
     *     driver_name?: string|null,
     *     remarks?: string|null,
     *     creation_idempotency_key?: string|null,
     *     lrs?: list<array<string, mixed>>,
     * }  $payload
     */
    public function createWithBilties(User $actor, Company $company, Branch $branch, array $payload): LinkedBiltyGroup
    {
        $this->ensureTenantMatches($company, $branch);
        $this->assertCanCreate($actor, $company, $branch);
        $this->assertAllows($actor, $company, $branch, PermissionCodes::LR_CREATE, 'Not authorized to create Bilties.');
        $this->assertBrokerEntitled($company);

        $members = $payload['lrs'] ?? [];
        $this->assertMemberCount(count($members));
        $this->assertDistinctManualNumbers($members);
        $vehicle = $this->marketVehicle($company, $branch, (string) ($payload['vehicle_id'] ?? ''));

        $creationKey = $this->creationKey($payload);
        $existing = $this->findByCreationKey($company, $branch, $creationKey);
        if ($existing !== null) {
            return $existing;
        }

        $shared = $this->sharedBiltyFields($payload, $vehicle);

        try {
            return $this->auditedTransaction->run(function () use (
                $actor,
                $company,
                $branch,
                $payload,
                $members,
                $shared,
                $vehicle,
                $creationKey,
            ): LinkedBiltyGroup {
                return $this->withTenant($company, $branch, function () use (
                    $actor,
                    $company,
                    $branch,
                    $payload,
                    $members,
                    $shared,
                    $vehicle,
                    $creationKey,
                ): LinkedBiltyGroup {
                    $receipts = [];
                    foreach ($members as $index => $member) {
                        $receipts[] = $this->createMemberBilty($company, $branch, $actor, $index, array_merge(
                            $this->memberBiltyFields($member),
                            $shared,
                        ));
                    }

                    $group = $this->persistGroup($actor, $company, $branch, [
                        'group_date' => $receipts[0]->lr_date?->toDateString(),
                        'vehicle_id' => $vehicle->id,
                        'payee_party_id' => $shared['intended_payee_party_id'],
                        'driver_name' => $payload['driver_name'] ?? null,
                        'reference' => $receipts[0]->reference_by,
                        'remarks' => $payload['remarks'] ?? null,
                    ], $receipts, $creationKey);

                    return $this->findForBranch($company, $branch, $group->id);
                });
            });
        } catch (UniqueConstraintViolationException $e) {
            $raced = $this->findByCreationKey($company, $branch, $creationKey);
            if ($raced !== null) {
                return $raced;
            }

            throw new BrokerConflictException('Linked Bilty group number conflict. Submit again.', previous: $e);
        }
    }

    /**
     * Groups existing Pending Broker Bilties of one vehicle (fixtures and data import; the operator workflow is
     * {@see createWithBilties()}).
     *
     * @param  array{
     *     group_date?: string|null,
     *     vehicle_id: string,
     *     payee_party_id?: string|null,
     *     driver_name?: string|null,
     *     reference?: string|null,
     *     remarks?: string|null,
     *     lorry_receipt_ids: list<string>,
     * }  $payload
     */
    public function createGroup(User $actor, Company $company, Branch $branch, array $payload): LinkedBiltyGroup
    {
        $this->assertCanCreate($actor, $company, $branch);
        $this->assertBrokerEntitled($company);

        $receiptIds = array_values(array_unique(array_map('strval', $payload['lorry_receipt_ids'])));
        if (count($receiptIds) < self::MIN_MEMBERS) {
            throw ValidationException::withMessages([
                'lorry_receipt_ids' => 'At least two Broker Lorry Receipts are required.',
            ]);
        }

        $vehicleId = (string) $payload['vehicle_id'];
        if ($vehicleId === '') {
            throw ValidationException::withMessages([
                'vehicle_id' => 'Vehicle is required.',
            ]);
        }

        $receipts = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereIn('id', $receiptIds)
            ->whereNull('deleted_at')
            ->get();

        if ($receipts->count() !== count($receiptIds)) {
            throw new BrokerDomainException('One or more Lorry Receipts were not found.');
        }

        foreach ($receipts as $receipt) {
            if ($receipt->workflow_context !== LrWorkflowContext::Broker) {
                throw new BrokerConflictException('Linked Bilty groups accept Broker workflow Lorry Receipts only.');
            }
            if ((string) $receipt->vehicle_id !== $vehicleId) {
                throw new BrokerConflictException('All grouped Lorry Receipts must share the same vehicle.');
            }
        }

        $this->assertReceiptsNotInOpenGroup($company->id, $receiptIds);

        $groupDate = filled($payload['group_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['group_date'])->toDateString()
            : CarbonImmutable::now($this->companyTimezone($company))->toDateString();

        try {
            return $this->auditedTransaction->run(function () use ($actor, $company, $branch, $payload, $receipts, $vehicleId, $groupDate): LinkedBiltyGroup {
                return $this->withTenant($company, $branch, function () use ($actor, $company, $branch, $payload, $receipts, $vehicleId, $groupDate): LinkedBiltyGroup {
                    $group = $this->persistGroup($actor, $company, $branch, [
                        'group_date' => $groupDate,
                        'vehicle_id' => $vehicleId,
                        'payee_party_id' => $payload['payee_party_id'] ?? null,
                        'driver_name' => $payload['driver_name'] ?? null,
                        'reference' => $payload['reference'] ?? null,
                        'remarks' => $payload['remarks'] ?? null,
                    ], array_values($receipts->all()), null);

                    return $this->findForBranch($company, $branch, $group->id);
                });
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new BrokerConflictException('Linked Bilty group number conflict.', previous: $e);
        }
    }

    /**
     * Why the group cannot be edited, or null when every member is still an editable Pending Bilty
     * (legacy: delivered, invoiced or cancelled members block Linked edit).
     */
    public function editBlockReason(LinkedBiltyGroup $group): ?string
    {
        if ($group->status !== 'open') {
            return 'This Linked Bilty group is closed.';
        }

        $group->loadMissing(['members' => fn ($query) => $query->whereNull('deleted_at'), 'members.lorryReceipt']);

        foreach ($group->members as $member) {
            $receipt = $member->lorryReceipt;
            if ($receipt === null || $receipt->trashed()) {
                return 'A Linked Bilty member was deleted.';
            }
            if ($receipt->status !== LrStatus::Pending) {
                return 'Bilty '.$receipt->lr_number.' is '.strtolower($receipt->status->label())
                    .'; Linked Bilties can be edited only while every Bilty is Pending.';
            }
        }

        return null;
    }

    /**
     * Linked edit: shared transport details apply to every member; consignment details stay per Bilty.
     * Members are never added or removed; Bilty number and vehicle stay immutable.
     *
     * @param  array{
     *     lr_date?: string|null,
     *     intended_payee_type?: string|null,
     *     intended_payee_party_id?: string|null,
     *     reference_by_party_id?: string|null,
     *     reference_by?: string|null,
     *     driver_name?: string|null,
     *     remarks?: string|null,
     *     edit_remark?: string|null,
     *     lrs?: list<array<string, mixed>>,
     * }  $payload
     */
    public function updateWithBilties(LinkedBiltyGroup $group, User $actor, array $payload): LinkedBiltyGroup
    {
        $company = Company::query()->findOrFail($group->company_id);
        $branch = Branch::query()->findOrFail($group->branch_id);

        $this->assertCanCreate($actor, $company, $branch);
        $this->assertAllows($actor, $company, $branch, PermissionCodes::LR_EDIT, 'Not authorized to edit Bilties.');
        $this->assertBrokerEntitled($company);

        $editRemark = trim((string) ($payload['edit_remark'] ?? ''));
        if ($editRemark === '') {
            throw ValidationException::withMessages(['edit_remark' => 'Enter the reason for editing these Linked Bilties.']);
        }

        $group = $this->findForBranch($company, $branch, $group->id);
        $blockReason = $this->editBlockReason($group);
        if ($blockReason !== null) {
            throw new BrokerConflictException($blockReason);
        }

        $receiptsById = $group->members->mapWithKeys(fn (LinkedBiltyGroupMember $member): array => [
            (string) $member->lorry_receipt_id => $member->lorryReceipt,
        ]);
        $submitted = $payload['lrs'] ?? [];
        $submittedIds = array_map(fn (array $row): string => (string) ($row['lorry_receipt_id'] ?? ''), $submitted);
        $expectedIds = $receiptsById->keys()->all();
        sort($expectedIds);
        $sortedSubmitted = $submittedIds;
        sort($sortedSubmitted);
        if ($sortedSubmitted !== $expectedIds) {
            throw ValidationException::withMessages(['lrs' => 'Linked Bilty members cannot be added or removed during edit.']);
        }

        $vehicle = Vehicle::query()->where('company_id', $company->id)->findOrFail($group->vehicle_id);
        $shared = $this->sharedBiltyFields($payload, $vehicle);
        if (! filled($shared['lr_date'])) {
            $shared['lr_date'] = $group->group_date?->toDateString();
        }

        return $this->auditedTransaction->run(function () use ($actor, $company, $branch, $group, $payload, $submitted, $receiptsById, $shared, $editRemark): LinkedBiltyGroup {
            return $this->withTenant($company, $branch, function () use ($actor, $company, $branch, $group, $payload, $submitted, $receiptsById, $shared, $editRemark): LinkedBiltyGroup {
                $locked = LinkedBiltyGroup::query()->whereKey($group->id)->lockForUpdate()->firstOrFail();
                $before = $this->groupSnapshot($locked, $receiptsById->all());

                $updated = [];
                foreach ($submitted as $index => $row) {
                    /** @var LorryReceipt $receipt */
                    $receipt = $receiptsById[(string) $row['lorry_receipt_id']];
                    $updated[$receipt->id] = $this->updateMemberBilty($receipt, $actor, $index, array_merge(
                        $this->existingBiltyPayload($receipt),
                        $this->memberBiltyFields($row),
                        $shared,
                    ));
                }

                $first = reset($updated);
                $locked->forceFill([
                    'group_date' => $first instanceof LorryReceipt ? $first->lr_date?->toDateString() : $locked->group_date,
                    'payee_party_id' => $shared['intended_payee_party_id'],
                    'driver_name' => $this->optionalText($payload['driver_name'] ?? null),
                    'reference' => $first instanceof LorryReceipt ? $first->reference_by : $locked->reference,
                    'remarks' => $this->optionalText($payload['remarks'] ?? null),
                    'total_amount' => $this->freightTotal($updated),
                ])->save();

                $this->audit->write(
                    AuditAction::Updated,
                    LinkedBiltyGroup::class,
                    $locked->id,
                    remark: 'Edit Linked Bilty group '.$locked->group_number.': '.$editRemark,
                    before: $before,
                    after: $this->groupSnapshot($locked, $updated),
                );

                return $this->findForBranch($company, $branch, $locked->id);
            });
        });
    }

    /**
     * Shared transport details of an open-group member change only through Linked edit.
     *
     * @param  array<string, mixed>  $payload
     */
    public function assertMemberSharedFieldsUnchanged(LorryReceipt $receipt, array $payload): void
    {
        $inOpenGroup = LinkedBiltyGroupMember::query()
            ->where('company_id', $receipt->company_id)
            ->where('lorry_receipt_id', $receipt->id)
            ->whereNull('deleted_at')
            ->whereHas('group', fn (Builder $query) => $query->where('status', 'open')->whereNull('deleted_at'))
            ->exists();

        if (! $inOpenGroup) {
            return;
        }

        $changed = (string) ($payload['lr_date'] ?? '') !== (string) $receipt->lr_date?->toDateString()
            || (string) ($payload['intended_payee_type'] ?? '') !== (string) ($receipt->intended_payee_type ?? '')
            || (string) ($payload['intended_payee_party_id'] ?? '') !== (string) ($receipt->intended_payee_party_id ?? '')
            || (string) ($payload['reference_by_party_id'] ?? '') !== (string) ($receipt->reference_by_party_id ?? '');

        if ($changed) {
            throw ValidationException::withMessages([
                'lr_date' => 'This Bilty is linked. Change Bilty Date, Pay To, Payee or Reference By through Linked Bilty Edit.',
            ]);
        }
    }

    /**
     * @param  array{group_date: string|null, vehicle_id: string, payee_party_id: mixed, driver_name: mixed, reference: mixed, remarks: mixed}  $header
     * @param  list<LorryReceipt>  $receipts
     */
    private function persistGroup(
        User $actor,
        Company $company,
        Branch $branch,
        array $header,
        array $receipts,
        ?string $creationKey,
    ): LinkedBiltyGroup {
        $allocation = $this->numbers->allocateNext(
            companyId: $company->id,
            documentType: DocumentNumberType::LinkedBiltyGroup,
            scopeType: DocumentNumberScopeType::Company,
            branchId: $branch->id,
            documentDate: $header['group_date'] ?? null,
        );

        $group = LinkedBiltyGroup::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'group_number' => $allocation['number'],
            'group_date' => $header['group_date'],
            'vehicle_id' => $header['vehicle_id'],
            'payee_party_id' => $this->optionalText($header['payee_party_id']),
            'driver_name' => $this->optionalText($header['driver_name']),
            'reference' => $this->optionalText($header['reference']),
            'status' => 'open',
            'total_amount' => $this->freightTotal($receipts),
            'remarks' => $this->optionalText($header['remarks']),
            'creation_idempotency_key' => $creationKey,
            'created_by_user_id' => $actor->id,
        ]);

        foreach ($receipts as $receipt) {
            LinkedBiltyGroupMember::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'linked_bilty_group_id' => $group->id,
                'lorry_receipt_id' => $receipt->id,
                'lorry_hire_id' => $this->lorryHires->hireForLorryReceipt($receipt)?->id,
                'share_amount' => '0.00',
            ]);
        }

        $this->audit->write(
            AuditAction::Created,
            LinkedBiltyGroup::class,
            $group->id,
            remark: 'Create Linked Bilty group '.$group->group_number,
            before: null,
            after: [
                'member_count' => count($receipts),
                'lr_numbers' => array_map(fn (LorryReceipt $receipt): string => $receipt->lr_number, $receipts),
            ],
        );

        return $group;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createMemberBilty(Company $company, Branch $branch, User $actor, int $index, array $payload): LorryReceipt
    {
        try {
            return $this->lorryReceipts->create($company, $branch, $actor, $payload);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages($this->memberErrors($e->errors(), $index));
        } catch (LorryReceiptConflictException $e) {
            throw ValidationException::withMessages(["lrs.{$index}.lr_number" => $e->getMessage()]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function updateMemberBilty(LorryReceipt $receipt, User $actor, int $index, array $payload): LorryReceipt
    {
        try {
            return $this->lorryReceipts->update($receipt, $actor, $payload);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages($this->memberErrors($e->errors(), $index));
        }
    }

    /**
     * @param  array<string, list<string>>  $errors
     * @return array<string, list<string>>
     */
    private function memberErrors(array $errors, int $index): array
    {
        $mapped = [];
        foreach ($errors as $key => $messages) {
            $root = explode('.', $key)[0];
            $mapped[in_array($root, self::SHARED_FIELDS, true) ? $key : "lrs.{$index}.{$key}"] = $messages;
        }

        return $mapped;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sharedBiltyFields(array $payload, Vehicle $vehicle): array
    {
        return [
            'workflow_context' => LrWorkflowContext::Broker->value,
            'vehicle_id' => $vehicle->id,
            'lr_date' => $payload['lr_date'] ?? null,
            'intended_payee_type' => $payload['intended_payee_type'] ?? null,
            'intended_payee_party_id' => $payload['intended_payee_party_id'] ?? null,
            'reference_by_party_id' => $payload['reference_by_party_id'] ?? null,
            'reference_by' => $payload['reference_by'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $member
     * @return array<string, mixed>
     */
    private function memberBiltyFields(array $member): array
    {
        $fields = [];
        foreach ([
            'lr_number', 'billing_customer_party_id', 'consignor_party_id', 'consignee_party_id',
            'from_station_id', 'to_station_id', 'from_text', 'to_text',
            'external_gr_number', 'client_invoice_number', 'client_reference_number', 'lc_number', 'lc_date', 'seal_number', 'goods',
            'gst_payable_by_selection', 'gst_payable_by_party_id',
        ] as $key) {
            if (array_key_exists($key, $member)) {
                $fields[$key] = $member[$key];
            }
        }

        return $fields;
    }

    /**
     * Full update payload rebuilt from the persisted Bilty, so Linked edit never drops e-way bills,
     * additional charges or payment terms that the Linked form does not show.
     *
     * @return array<string, mixed>
     */
    private function existingBiltyPayload(LorryReceipt $receipt): array
    {
        $receipt->loadMissing(['goodsRows', 'ewayBills', 'additionalCharges']);

        return [
            'from_station_id' => $receipt->from_station_id,
            'to_station_id' => $receipt->to_station_id,
            'from_text' => $receipt->from_text,
            'to_text' => $receipt->to_text,
            'billing_customer_party_id' => $receipt->billing_customer_party_id,
            'consignor_party_id' => $receipt->consignor_party_id,
            'consignee_party_id' => $receipt->consignee_party_id,
            'external_gr_number' => $receipt->external_gr_number,
            'client_invoice_number' => $receipt->client_invoice_number,
            'client_reference_number' => $receipt->client_reference_number,
            'lc_number' => $receipt->lc_number,
            'lc_date' => $receipt->lc_date?->toDateString(),
            'seal_number' => $receipt->seal_number,
            'freight_payment_term' => $receipt->freight_payment_term?->value,
            'gst_liability_by' => $receipt->gst_liability_by,
            'gst_payable_by_selection' => $receipt->gst_payable_by_selection,
            'gst_payable_by_party_id' => $receipt->gst_payable_by_party_id,
            'less_advance_received' => $receipt->less_advance_received,
            'advance_payment_mode' => $receipt->advance_payment_mode,
            'goods' => $receipt->goodsRows->map(fn (LrGoodsRow $row): array => [
                'id' => $row->id,
                'goods_type_id' => $row->goods_type_id,
                'package_type_id' => $row->package_type_id,
                'goods_description' => $row->goods_description,
                'package_count' => $row->package_count,
                'actual_weight' => $row->actual_weight,
                'charged_weight' => $row->charged_weight,
                'freight_rate_type' => $row->freight_rate_type->value,
                'rate_semantics' => $row->rate_semantics->value,
                'freight_rate' => $row->freight_rate,
                'goods_value' => $row->goods_value,
            ])->values()->all(),
            'eway_bills' => $receipt->ewayBills->map(fn (LrEwayBill $bill): array => [
                'ewb_number' => $bill->ewb_number,
                'ewb_date' => $bill->ewb_date?->toDateString(),
                'valid_until' => $bill->valid_until?->toDateString(),
            ])->values()->all(),
            'additional_charges' => $receipt->additionalCharges->map(fn (LrAdditionalCharge $charge): array => [
                'description' => $charge->description,
                'amount' => $charge->amount,
            ])->values()->all(),
        ];
    }

    /**
     * @param  array<array-key, LorryReceipt|null>  $receipts
     * @return array<string, mixed>
     */
    private function groupSnapshot(LinkedBiltyGroup $group, array $receipts): array
    {
        return [
            'group_date' => $group->group_date?->toDateString(),
            'payee_party_id' => $group->payee_party_id,
            'driver_name' => $group->driver_name,
            'reference' => $group->reference,
            'remarks' => $group->remarks,
            'members' => array_values(array_map(fn (?LorryReceipt $receipt): array => [
                'lr_number' => $receipt?->lr_number,
                'billing_customer_party_id' => $receipt?->billing_customer_party_id,
                'consignor_party_id' => $receipt?->consignor_party_id,
                'consignee_party_id' => $receipt?->consignee_party_id,
                'freight_total' => $receipt === null ? null : (string) $receipt->freight_total,
            ], $receipts)),
        ];
    }

    /**
     * @param  array<array-key, LorryReceipt|null>  $receipts
     * @return numeric-string
     */
    private function freightTotal(array $receipts): string
    {
        $total = '0.00';
        foreach ($receipts as $receipt) {
            if ($receipt !== null) {
                $total = bcadd($total, number_format((float) $receipt->freight_total, 2, '.', ''), 2);
            }
        }

        return $total;
    }

    private function marketVehicle(Company $company, Branch $branch, string $vehicleId): Vehicle
    {
        if ($vehicleId === '') {
            throw ValidationException::withMessages(['vehicle_id' => 'Select the Market Vehicle.']);
        }

        $classified = $this->vehicleClassification->resolveFromVehicleId($company, $branch, $vehicleId);
        if ($classified['context'] !== LrWorkflowContext::Broker || $classified['vehicle']->ownership !== VehicleOwnership::Market) {
            throw ValidationException::withMessages([
                'vehicle_id' => 'Linked Bilties need a Market Vehicle (Broker workflow).',
            ]);
        }

        return $classified['vehicle'];
    }

    private function assertMemberCount(int $count): void
    {
        if ($count < self::MIN_MEMBERS) {
            throw ValidationException::withMessages(['lrs' => 'Add at least two Linked Bilties.']);
        }

        if ($count > self::MAX_MEMBERS) {
            throw ValidationException::withMessages(['lrs' => 'A Linked Bilty group can hold at most '.self::MAX_MEMBERS.' Bilties.']);
        }
    }

    /**
     * @param  list<mixed>  $members
     */
    private function assertDistinctManualNumbers(array $members): void
    {
        $seen = [];
        $errors = [];
        foreach ($members as $index => $member) {
            $number = is_array($member) ? strtoupper(trim((string) ($member['lr_number'] ?? ''))) : '';
            if ($number === '') {
                continue;
            }
            if (isset($seen[$number])) {
                $errors["lrs.{$index}.lr_number"] = 'Bilty No is repeated in this Linked Bilty.';
            }
            $seen[$number] = true;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function creationKey(array $payload): ?string
    {
        $key = trim((string) ($payload['creation_idempotency_key'] ?? ''));

        return $key === '' ? null : Str::limit($key, 128, '');
    }

    private function findByCreationKey(Company $company, Branch $branch, ?string $creationKey): ?LinkedBiltyGroup
    {
        if ($creationKey === null) {
            return null;
        }

        $groupId = LinkedBiltyGroup::query()
            ->where('company_id', $company->id)
            ->where('creation_idempotency_key', $creationKey)
            ->value('id');

        return $groupId === null ? null : $this->findForBranch($company, $branch, (string) $groupId);
    }

    /**
     * @param  list<string>  $receiptIds
     */
    private function assertReceiptsNotInOpenGroup(string $companyId, array $receiptIds): void
    {
        $conflict = LinkedBiltyGroupMember::query()
            ->where('company_id', $companyId)
            ->whereIn('lorry_receipt_id', $receiptIds)
            ->whereNull('deleted_at')
            ->whereHas('group', function (Builder $query): void {
                $query->where('status', 'open')->whereNull('deleted_at');
            })
            ->exists();

        if ($conflict) {
            throw new BrokerConflictException('One or more Lorry Receipts are already in an open Linked Bilty group.');
        }
    }

    private function assertCanCreate(User $actor, Company $company, Branch $branch): void
    {
        $this->assertAllows($actor, $company, $branch, PermissionCodes::BROKER_LINKED_BILTY_CREATE, 'Not authorized to create Linked Bilty groups.');
    }

    private function assertAllows(User $actor, Company $company, Branch $branch, string $permission, string $message): void
    {
        if (! $this->authorizer->allowsCustomer($actor, $permission, $company, $branch)) {
            throw new BrokerAuthorizationException($message);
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

    private function companyTimezone(Company $company): string
    {
        $timezone = $company->timezone ?? null;

        return is_string($timezone) && $timezone !== '' ? $timezone : 'Asia/Kolkata';
    }

    private function optionalText(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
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
