<?php

namespace App\Domains\Consignment;

use App\Domains\Accounting\OperationalAccountingPoster;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\Company\BranchOperationalDependencyInspector;
use App\Domains\Company\Exceptions\CompanyDomainException;
use App\Domains\Company\MasterDataVisibilityResolver;
use App\Domains\Consignment\Dependency\CompositeLrDependencyGuard;
use App\Domains\Consignment\Enums\FreightRateSemantics;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\GstPayableBySelection;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\Exceptions\LorryReceiptAuthorizationException;
use App\Domains\Consignment\Exceptions\LorryReceiptConflictException;
use App\Domains\Consignment\Exceptions\LorryReceiptDomainException;
use App\Domains\Consignment\Freight\FreightCalculator;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\DriverType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Numbering\DocumentNumberAllocator;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\Numbering\Exceptions\DocumentNumberConflictException;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentComplianceService;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Print\BiltyGstPayableBy;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\Tax\EffectiveGstConfigurationResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DocumentNumberAllocation;
use App\Models\LinkedBiltyGroup;
use App\Models\LinkedBiltyGroupMember;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\LrAdditionalCharge;
use App\Models\LrEwayBill;
use App\Models\LrGoodsRow;
use App\Models\OwnerCatalogueItem;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\Station;
use App\Models\Trip;
use App\Models\TripDrop;
use App\Models\TripDropPickupAllocation;
use App\Models\TripPickup;
use App\Models\TripRouteLeg;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Money\DecimalMoney;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Unified Lorry Receipt create/update/cancel/soft-delete orchestration (Phase 4 Batch E).
 */
final class LorryReceiptService
{
    public function __construct(
        private readonly DocumentNumberAllocator $numbers = new DocumentNumberAllocator,
        private readonly FreightCalculator $freight = new FreightCalculator,
        private readonly MasterDataVisibilityResolver $visibility = new MasterDataVisibilityResolver,
        private readonly ?CompositeLrDependencyGuard $dependencyGuard = null,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly CoreModuleEntitlementResolver $entitlements = new CoreModuleEntitlementResolver,
        private readonly SubscriptionEntitlementGate $entitlementGate = new SubscriptionEntitlementGate,
        private readonly LrFinancialImmutabilityService $financialImmutability = new LrFinancialImmutabilityService,
        private readonly OperationalAccountingPoster $accounting = new OperationalAccountingPoster,
        private readonly BiltyGstPayableBy $gstPayableBy = new BiltyGstPayableBy(new EffectiveGstConfigurationResolver),
        private readonly BranchOperationalDependencyInspector $operationalDependencies = new BranchOperationalDependencyInspector,
    ) {}

    private function dependencyGuard(): CompositeLrDependencyGuard
    {
        return $this->dependencyGuard ?? app(CompositeLrDependencyGuard::class);
    }

    /**
     * @param  list<string>|null  $workflowContexts
     * @return LengthAwarePaginator<int, LorryReceipt>
     */
    public function search(
        Company $company,
        Branch $branch,
        ?string $query = null,
        ?string $status = null,
        ?string $workflowContext = null,
        ?string $ownership = null,
        bool $awaitingTrip = false,
        bool $hasTrip = false,
        bool $withoutLorryHire = false,
        int $perPage = 15,
        ?string $fromDate = null,
        ?string $toDate = null,
        ?string $consignorPartyId = null,
        ?string $consigneePartyId = null,
        ?array $workflowContexts = null,
        ?string $freightPaymentTerm = null,
        ?string $lrNumber = null,
        ?string $customerPartyId = null,
        ?string $transporterPartyId = null,
        ?string $vehicleId = null,
        string $sortBy = 'lr_date',
        string $sortDir = 'desc',
    ): LengthAwarePaginator {
        $this->ensureTenantMatches($company, $branch);

        $builder = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->with([
                'goodsRows',
                'ewayBills',
                'additionalCharges',
                'consignor',
                'consignee',
                'billingCustomer',
                'fromStation',
                'toStation',
                'vehicle',
                'driver',
                'trip',
                'linkedTrip',
                'brokerInvoiceLines.brokerInvoice',
                'lorryHire',
                'linkedBiltyMembership.group',
            ]);

        $q = trim((string) $query);
        if ($q !== '') {
            CaseInsensitiveLike::whereAnyContains($builder, ['lr_number', 'from_text', 'to_text'], $q);
        }

        $lrNumberFilter = trim((string) $lrNumber);
        if ($lrNumberFilter !== '') {
            CaseInsensitiveLike::whereAnyContains($builder, ['lr_number'], $lrNumberFilter);
        }

        if ($fromDate !== null && trim($fromDate) !== '') {
            $builder->whereDate('lr_date', '>=', trim($fromDate));
        }

        if ($toDate !== null && trim($toDate) !== '') {
            $builder->whereDate('lr_date', '<=', trim($toDate));
        }

        if ($customerPartyId !== null && trim($customerPartyId) !== '') {
            $builder->where('billing_customer_party_id', trim($customerPartyId));
        }

        if ($transporterPartyId !== null && trim($transporterPartyId) !== '') {
            $transporterId = trim($transporterPartyId);
            $builder->where(function ($sub) use ($transporterId): void {
                $sub->where('intended_payee_party_id', $transporterId)
                    ->orWhereHas('lorryHire', fn ($hire) => $hire
                        ->where('transporter_party_id', $transporterId)
                        ->whereNull('deleted_at'));
            });
        }

        if ($vehicleId !== null && trim($vehicleId) !== '') {
            $builder->where('vehicle_id', trim($vehicleId));
        }

        if ($consignorPartyId !== null && trim($consignorPartyId) !== '') {
            $builder->where('consignor_party_id', trim($consignorPartyId));
        }

        if ($consigneePartyId !== null && trim($consigneePartyId) !== '') {
            $builder->where('consignee_party_id', trim($consigneePartyId));
        }

        if ($status !== null && $status !== '') {
            $statusEnum = LrStatus::tryFrom($status);
            if ($statusEnum === null) {
                throw ValidationException::withMessages(['status' => 'Invalid LR status filter.']);
            }
            $builder->where('status', $statusEnum->value);
        }

        if ($workflowContext !== null && $workflowContext !== '') {
            $contextEnum = LrWorkflowContext::tryFrom($workflowContext);
            if ($contextEnum === null) {
                throw ValidationException::withMessages(['workflow_context' => 'Invalid workflow context filter.']);
            }
            $builder->where('workflow_context', $contextEnum->value);
        } elseif ($workflowContexts !== null && $workflowContexts !== []) {
            $builder->whereIn('workflow_context', $workflowContexts);
        }

        if ($freightPaymentTerm !== null && trim($freightPaymentTerm) !== '') {
            $termEnum = PartloadFreightPaymentTerm::tryFrom(trim($freightPaymentTerm));
            if ($termEnum === null) {
                throw ValidationException::withMessages(['freight_payment_term' => 'Invalid payment term filter.']);
            }
            $builder->where('freight_payment_term', $termEnum->value);
        }

        $ownershipKey = strtolower(trim((string) $ownership));
        if ($ownershipKey === 'own') {
            $builder->where('workflow_context', LrWorkflowContext::OwnFleet->value);
        } elseif ($ownershipKey === 'market') {
            $builder->where('workflow_context', LrWorkflowContext::Broker->value);
        }

        if ($awaitingTrip) {
            $builder->where('workflow_context', LrWorkflowContext::OwnFleet->value)
                ->where('status', LrStatus::Pending->value)
                ->whereDoesntHave('trip', fn ($query) => $query->whereNull('deleted_at'))
                ->whereDoesntHave('linkedTrip', fn ($query) => $query->whereNull('deleted_at'));
        }

        if ($hasTrip) {
            $builder->where('workflow_context', LrWorkflowContext::OwnFleet->value)
                ->where(function ($query): void {
                    $query->whereHas('trip', fn ($trip) => $trip->whereNull('deleted_at'))
                        ->orWhereHas('linkedTrip', fn ($trip) => $trip->whereNull('deleted_at'));
                });
        }

        if ($withoutLorryHire) {
            $builder
                ->where('workflow_context', LrWorkflowContext::Broker->value)
                ->where('status', LrStatus::Pending->value)
                ->whereDoesntHave('lorryHire', fn ($query) => $query->whereNull('deleted_at'));
        }

        $direction = strtolower($sortDir) === 'asc' ? 'asc' : 'desc';

        match ($sortBy) {
            'lr_number' => $builder->orderBy('lr_number', $direction)
                ->orderByDesc('lr_date')
                ->orderByDesc('created_at'),
            'customer_name' => $builder->orderBy(
                Party::query()
                    ->select('name')
                    ->whereColumn('parties.id', 'lorry_receipts.billing_customer_party_id')
                    ->limit(1),
                $direction,
            )->orderByDesc('lr_date')->orderByDesc('created_at'),
            'consignor_name' => $builder->orderBy(
                Party::query()
                    ->select('name')
                    ->whereColumn('parties.id', 'lorry_receipts.consignor_party_id')
                    ->limit(1),
                $direction,
            )->orderByDesc('lr_date')->orderByDesc('created_at'),
            'consignee_name' => $builder->orderBy(
                Party::query()
                    ->select('name')
                    ->whereColumn('parties.id', 'lorry_receipts.consignee_party_id')
                    ->limit(1),
                $direction,
            )->orderByDesc('lr_date')->orderByDesc('created_at'),
            'vehicle_registration' => $builder->orderBy(
                Vehicle::query()
                    ->select('registration_number')
                    ->whereColumn('vehicles.id', 'lorry_receipts.vehicle_id')
                    ->limit(1),
                $direction,
            )->orderByDesc('lr_date')->orderByDesc('created_at'),
            'charged_weight_total' => $builder->orderBy(
                LrGoodsRow::query()
                    ->selectRaw('COALESCE(SUM(charged_weight), 0)')
                    ->whereColumn('lr_goods_rows.lorry_receipt_id', 'lorry_receipts.id')
                    ->whereNull('lr_goods_rows.deleted_at'),
                $direction,
            )->orderByDesc('lr_date')->orderByDesc('created_at'),
            'freight_rate' => $builder->orderBy(
                LrGoodsRow::query()
                    ->select('freight_rate')
                    ->whereColumn('lr_goods_rows.lorry_receipt_id', 'lorry_receipts.id')
                    ->whereNull('lr_goods_rows.deleted_at')
                    ->orderBy('position')
                    ->limit(1),
                $direction,
            )->orderByDesc('lr_date')->orderByDesc('created_at'),
            'freight_total' => $builder->orderBy('freight_total', $direction)
                ->orderByDesc('lr_date')
                ->orderByDesc('created_at'),
            default => $builder->orderBy('lr_date', $direction)
                ->orderByDesc('created_at'),
        };

        return $builder->paginate(min(100, max(1, $perPage)));
    }

    /**
     * @param  list<string>|null  $workflowContexts
     * @return array{
     *     customers: list<array{value: string, label: string}>,
     *     transporters: list<array{value: string, label: string}>,
     *     vehicles: list<array{value: string, label: string}>
     * }
     */
    public function registerFilterOptions(Company $company, Branch $branch, ?array $workflowContexts = null): array
    {
        $this->ensureTenantMatches($company, $branch);

        $base = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at');

        if ($workflowContexts !== null && $workflowContexts !== []) {
            $base->whereIn('workflow_context', $workflowContexts);
        }

        $customerIds = (clone $base)
            ->whereNotNull('billing_customer_party_id')
            ->distinct()
            ->pluck('billing_customer_party_id');

        $payeeIds = (clone $base)
            ->whereNotNull('intended_payee_party_id')
            ->distinct()
            ->pluck('intended_payee_party_id');

        $hireTransporterIds = LorryHire::query()
            ->whereIn('lorry_receipt_id', (clone $base)->select('id'))
            ->whereNotNull('transporter_party_id')
            ->whereNull('deleted_at')
            ->distinct()
            ->pluck('transporter_party_id');

        $transporterIds = $payeeIds->merge($hireTransporterIds)->unique()->values();

        $vehicleIds = (clone $base)
            ->whereNotNull('vehicle_id')
            ->distinct()
            ->pluck('vehicle_id');

        $customers = Party::query()
            ->whereIn('id', $customerIds)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Party $party): array => [
                'value' => $party->id,
                'label' => (string) $party->name,
            ])
            ->values()
            ->all();

        $transporters = Party::query()
            ->whereIn('id', $transporterIds)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Party $party): array => [
                'value' => $party->id,
                'label' => (string) $party->name,
            ])
            ->values()
            ->all();

        $vehicles = Vehicle::query()
            ->whereIn('id', $vehicleIds)
            ->orderBy('registration_number')
            ->get(['id', 'registration_number'])
            ->map(fn (Vehicle $vehicle): array => [
                'value' => $vehicle->id,
                'label' => (string) $vehicle->registration_number,
            ])
            ->values()
            ->all();

        return [
            'customers' => array_values($customers),
            'transporters' => array_values($transporters),
            'vehicles' => array_values($vehicles),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function create(Company $company, Branch $branch, User $actor, array $payload): LorryReceipt
    {
        if ($branch->company_id !== $company->id) {
            throw new LorryReceiptDomainException('Branch does not belong to company.');
        }

        $this->ensureTenantMatches($company, $branch);
        $this->assertLifecycleAllowsMutation($company);
        $this->assertBranchAcceptsNewOperations($branch);

        $normalized = $this->normalizePayload($company, $branch, $payload, forUpdate: false, lockedContext: null);
        $this->assertContextEntitled($company, $normalized['workflow_context']);

        if ($normalized['workflow_context'] === LrWorkflowContext::OwnFleet && $normalized['vehicle_id'] !== null) {
            $selectedVehicle = Vehicle::query()
                ->where('company_id', $company->id)
                ->whereKey($normalized['vehicle_id'])
                ->whereNull('deleted_at')
                ->first();
            if ($selectedVehicle !== null) {
                app(VehicleDocumentComplianceService::class)->assertOperationalCompliance(
                    $company,
                    $branch,
                    $selectedVehicle,
                    $actor,
                    $payload,
                );
            }
        }

        $lorryReceipt = $this->auditedTransaction->run(function () use ($company, $branch, $actor, $normalized): LorryReceipt {
            return $this->withTenant($company, $branch, function () use ($company, $branch, $actor, $normalized): LorryReceipt {
                $this->assertBranchAcceptsNewOperations($branch);
                [$lrNumber, $allocation] = $this->allocateNumber($company, $branch, $normalized);

                $lr = new LorryReceipt;
                $lr->forceFill([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $branch->id,
                    'workflow_context' => $normalized['workflow_context'],
                    'lr_number' => $lrNumber,
                    'lr_date' => $normalized['lr_date'],
                    'from_text' => $normalized['from_text'],
                    'to_text' => $normalized['to_text'],
                    'from_station_id' => $normalized['from_station_id'],
                    'to_station_id' => $normalized['to_station_id'],
                    'consignor_party_id' => $normalized['consignor_party_id'],
                    'consignee_party_id' => $normalized['consignee_party_id'],
                    'vehicle_id' => $normalized['vehicle_id'],
                    'driver_party_id' => $normalized['driver_party_id'],
                    'intended_payee_type' => $normalized['intended_payee_type'],
                    'intended_payee_party_id' => $normalized['intended_payee_party_id'],
                    'billing_customer_party_id' => $normalized['billing_customer_party_id'],
                    'status' => LrStatus::Pending,
                    'goods_value' => $normalized['goods_value'],
                    'external_gr_number' => filled($normalized['external_gr_number']) ? $normalized['external_gr_number'] : $lrNumber,
                    'client_invoice_number' => $normalized['client_invoice_number'],
                    'client_reference_number' => $normalized['client_reference_number'],
                    'lc_number' => $normalized['lc_number'],
                    'lc_date' => $normalized['lc_date'],
                    'seal_number' => $normalized['seal_number'],
                    'reference_by' => $normalized['reference_by'],
                    'reference_by_party_id' => $normalized['reference_by_party_id'],
                    'freight_total' => $normalized['freight_total'],
                    'additional_charges_total' => $normalized['additional_charges_total'],
                    'freight_payment_term' => $normalized['freight_payment_term'],
                    'cartage_type' => $normalized['cartage_type'],
                    'cartage_account_id' => $normalized['cartage_account_id'],
                    'gst_liability_by' => $normalized['gst_liability_by'],
                    'gst_payable_by_selection' => $normalized['gst_payable_by_selection'],
                    'gst_payable_by_party_id' => $normalized['gst_payable_by_party_id'],
                    'gst_payable_by_party_name' => $normalized['gst_payable_by_party_name'],
                    'gst_payable_by_tax_liability' => $normalized['gst_payable_by_tax_liability'],
                    'less_advance_received' => $normalized['less_advance_received'],
                    'advance_payment_mode' => $normalized['advance_payment_mode'],
                    'created_by_user_id' => $actor->id,
                ]);
                $lr->save();

                $allocation->forceFill([
                    'allocated_to_id' => $lr->id,
                    'allocated_to_type' => LorryReceipt::class,
                ])->save();

                $this->persistGoodsRows($lr, $normalized['goods']);
                $this->persistEwayBills($lr, $normalized['eway_bills']);
                $this->persistAdditionalCharges($lr, $normalized['additional_charges']);

                $this->audit->write(
                    AuditAction::Created,
                    LorryReceipt::class,
                    $lr->id,
                    remark: null,
                    before: null,
                    after: [
                        'id' => $lr->id,
                        'lr_number' => $lr->lr_number,
                        'workflow_context' => $lr->workflow_context->value,
                        'status' => LrStatus::Pending->value,
                        'freight_total' => $lr->freight_total,
                        'client_reference_number' => $lr->client_reference_number,
                        'lc_number' => $lr->lc_number,
                        'lc_date' => $lr->lc_date?->toDateString(),
                        'seal_number' => $lr->seal_number,
                        'gst_payable_by_selection' => $lr->gst_payable_by_selection,
                        'gst_payable_by_party_id' => $lr->gst_payable_by_party_id,
                        'gst_payable_by_party_name' => $lr->gst_payable_by_party_name,
                        'gst_payable_by_tax_liability' => $lr->gst_payable_by_tax_liability,
                        'goods_hsn_codes' => $lr->goodsRows()->orderBy('position')->pluck('hsn_code')->all(),
                    ],
                );

                $fresh = $lr->fresh(['goodsRows', 'ewayBills', 'additionalCharges']) ?? $lr;
                $this->accounting->postPartloadPaidBooking($fresh, $actor);

                return $fresh;
            });
        });

        app(OperationalNotificationBridge::class)->biltyCreated(
            $company,
            $branch,
            $lorryReceipt,
            $actor,
        );

        return $lorryReceipt;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function update(LorryReceipt $lorryReceipt, User $actor, array $payload): LorryReceipt
    {
        $company = Company::query()->whereKey($lorryReceipt->company_id)->firstOrFail();
        $branch = Branch::query()->whereKey($lorryReceipt->branch_id)->firstOrFail();

        $this->ensureTenantMatches($company, $branch);
        $this->assertBelongsToBranch($lorryReceipt, $company, $branch);

        if ($lorryReceipt->status === LrStatus::Invoiced) {
            throw ValidationException::withMessages([
                'status' => 'Invoiced Bilties cannot be edited. Cancel the customer invoice to release the Bilty first.',
            ]);
        }

        if ($lorryReceipt->status !== LrStatus::Pending) {
            throw new LorryReceiptDomainException('Only pending Lorry Receipts can be edited.');
        }

        $this->assertLifecycleAllowsMutation($company);

        $lockedContext = $lorryReceipt->workflow_context;
        $this->assertContextEntitled($company, $lockedContext);
        if (array_key_exists('workflow_context', $payload)) {
            $requested = trim((string) $payload['workflow_context']);
            if ($requested !== '' && $requested !== $lockedContext->value) {
                throw ValidationException::withMessages([
                    'workflow_context' => 'Workflow context cannot be changed after create.',
                ]);
            }
        }

        $payload['workflow_context'] = $lockedContext->value;
        $payload['vehicle_id'] = $lorryReceipt->vehicle_id;
        $normalized = $this->normalizePayload($company, $branch, $payload, forUpdate: true, lockedContext: $lockedContext);
        $this->financialImmutability->assertFinancialMutationAllowed($lorryReceipt, $normalized);

        $wasPaid = $lorryReceipt->freight_payment_term === PartloadFreightPaymentTerm::Paid;
        $oldFreight = (string) $lorryReceipt->freight_total;
        $oldCharges = (string) $lorryReceipt->additional_charges_total;
        $oldDate = $lorryReceipt->lr_date?->toDateString();

        return $this->auditedTransaction->run(function () use (
            $company,
            $branch,
            $lorryReceipt,
            $actor,
            $normalized,
            $lockedContext,
            $wasPaid,
            $oldFreight,
            $oldCharges,
            $oldDate,
        ): LorryReceipt {
            return $this->withTenant($company, $branch, function () use (
                $company,
                $branch,
                $lorryReceipt,
                $actor,
                $normalized,
                $lockedContext,
                $wasPaid,
                $oldFreight,
                $oldCharges,
                $oldDate,
            ): LorryReceipt {
                $before = [
                    'lr_number' => $lorryReceipt->lr_number,
                    'status' => $lorryReceipt->status->value,
                    'freight_total' => $lorryReceipt->freight_total,
                    'client_reference_number' => $lorryReceipt->client_reference_number,
                    'lc_number' => $lorryReceipt->lc_number,
                    'lc_date' => $lorryReceipt->lc_date?->toDateString(),
                    'seal_number' => $lorryReceipt->seal_number,
                    'gst_payable_by_selection' => $lorryReceipt->gst_payable_by_selection,
                    'gst_payable_by_party_id' => $lorryReceipt->gst_payable_by_party_id,
                    'gst_payable_by_party_name' => $lorryReceipt->gst_payable_by_party_name,
                    'gst_payable_by_tax_liability' => $lorryReceipt->gst_payable_by_tax_liability,
                    'goods_hsn_codes' => $lorryReceipt->goodsRows()->orderBy('position')->pluck('hsn_code')->all(),
                ];

                $lorryReceipt->forceFill([
                    'workflow_context' => $normalized['workflow_context'],
                    'lr_date' => $normalized['lr_date'],
                    'from_text' => $normalized['from_text'],
                    'to_text' => $normalized['to_text'],
                    'from_station_id' => $normalized['from_station_id'],
                    'to_station_id' => $normalized['to_station_id'],
                    'consignor_party_id' => $normalized['consignor_party_id'],
                    'consignee_party_id' => $normalized['consignee_party_id'],
                    // vehicle_id / workflow_context remain immutable after create
                    'driver_party_id' => $normalized['driver_party_id'],
                    'billing_customer_party_id' => $normalized['billing_customer_party_id'],
                    'intended_payee_type' => $normalized['intended_payee_type'],
                    'intended_payee_party_id' => $normalized['intended_payee_party_id'],
                    'goods_value' => $normalized['goods_value'],
                    'external_gr_number' => filled($normalized['external_gr_number']) ? $normalized['external_gr_number'] : $lorryReceipt->lr_number,
                    'client_invoice_number' => $normalized['client_invoice_number'],
                    'client_reference_number' => $normalized['client_reference_number'],
                    'lc_number' => $normalized['lc_number'],
                    'lc_date' => $normalized['lc_date'],
                    'seal_number' => $normalized['seal_number'],
                    'reference_by' => $normalized['reference_by'],
                    'reference_by_party_id' => $normalized['reference_by_party_id'],
                    'freight_total' => $normalized['freight_total'],
                    'additional_charges_total' => $normalized['additional_charges_total'],
                    'freight_payment_term' => $normalized['freight_payment_term'],
                    'cartage_type' => $normalized['cartage_type'],
                    'cartage_account_id' => $normalized['cartage_account_id'],
                    'gst_liability_by' => $normalized['gst_liability_by'],
                    'gst_payable_by_selection' => $normalized['gst_payable_by_selection'],
                    'gst_payable_by_party_id' => $normalized['gst_payable_by_party_id'],
                    'gst_payable_by_party_name' => $normalized['gst_payable_by_party_name'],
                    'gst_payable_by_tax_liability' => $normalized['gst_payable_by_tax_liability'],
                    'less_advance_received' => $normalized['less_advance_received'],
                    'advance_payment_mode' => $normalized['advance_payment_mode'],
                ])->save();

                $this->replaceGoodsRows($lorryReceipt, $normalized['goods']);
                $this->replaceEwayBills($lorryReceipt, $normalized['eway_bills']);
                $this->replaceAdditionalCharges($lorryReceipt, $normalized['additional_charges']);

                $this->audit->write(
                    AuditAction::Updated,
                    LorryReceipt::class,
                    $lorryReceipt->id,
                    remark: 'Lorry Receipt updated',
                    before: $before,
                    after: [
                        'lr_number' => $lorryReceipt->lr_number,
                        'status' => $lorryReceipt->status->value,
                        'freight_total' => $lorryReceipt->freight_total,
                        'client_reference_number' => $lorryReceipt->client_reference_number,
                        'lc_number' => $lorryReceipt->lc_number,
                        'lc_date' => $lorryReceipt->lc_date?->toDateString(),
                        'seal_number' => $lorryReceipt->seal_number,
                        'gst_payable_by_selection' => $lorryReceipt->gst_payable_by_selection,
                        'gst_payable_by_party_id' => $lorryReceipt->gst_payable_by_party_id,
                        'gst_payable_by_party_name' => $lorryReceipt->gst_payable_by_party_name,
                        'gst_payable_by_tax_liability' => $lorryReceipt->gst_payable_by_tax_liability,
                        'goods_hsn_codes' => $lorryReceipt->goodsRows()->orderBy('position')->pluck('hsn_code')->all(),
                    ],
                );

                $fresh = $lorryReceipt->fresh(['goodsRows', 'ewayBills', 'additionalCharges']) ?? $lorryReceipt;

                if ($lockedContext === LrWorkflowContext::Partload) {
                    $nowPaid = $fresh->freight_payment_term === PartloadFreightPaymentTerm::Paid;
                    $financialChanged = ($wasPaid !== $nowPaid)
                        || ($nowPaid && (
                            $oldFreight !== (string) $fresh->freight_total
                            || $oldCharges !== (string) $fresh->additional_charges_total
                            || $oldDate !== $fresh->lr_date?->toDateString()
                        ));

                    if ($financialChanged) {
                        if ($wasPaid) {
                            $this->accounting->postPartloadPaidBookingCancelled(
                                $fresh,
                                $actor,
                                'Updated Partload Bilty '.$fresh->lr_number,
                            );
                        }
                        if ($nowPaid) {
                            $this->accounting->postPartloadPaidBooking($fresh, $actor);
                        }
                    }
                }

                app(OperationalNotificationBridge::class)->biltyUpdated($company, $branch, $fresh, $actor);

                return $fresh;
            });
        });
    }

    public function cancel(LorryReceipt $lorryReceipt, User $actor, string $remark): LorryReceipt
    {
        $company = Company::query()->whereKey($lorryReceipt->company_id)->firstOrFail();
        $branch = Branch::query()->whereKey($lorryReceipt->branch_id)->firstOrFail();

        $this->ensureTenantMatches($company, $branch);
        $this->assertBelongsToBranch($lorryReceipt, $company, $branch);

        $remark = trim($remark);
        if ($remark === '') {
            throw ValidationException::withMessages(['remark' => 'A cancellation remark is required.']);
        }

        if ($lorryReceipt->status === LrStatus::Cancelled) {
            throw new LorryReceiptConflictException('Lorry Receipt is already cancelled.');
        }

        if ($lorryReceipt->status === LrStatus::Delivered || $lorryReceipt->delivered_at !== null) {
            throw new LorryReceiptDomainException('Delivered Lorry Receipts cannot be cancelled.');
        }

        $blockers = $this->dependencyGuard()->blockersForCancel($lorryReceipt);
        if ($blockers !== []) {
            throw new LorryReceiptConflictException(
                'Lorry Receipt cannot be cancelled: '.$blockers[0]->message
            );
        }

        return $this->auditedTransaction->run(function () use ($company, $branch, $lorryReceipt, $actor, $remark): LorryReceipt {
            return $this->withTenant($company, $branch, function () use ($company, $branch, $lorryReceipt, $actor, $remark): LorryReceipt {
                $before = ['status' => $lorryReceipt->status->value];

                $lorryReceipt->forceFill([
                    'status' => LrStatus::Cancelled,
                    'cancelled_at' => now(),
                    'cancellation_remark' => $remark,
                ])->save();

                $this->audit->write(
                    AuditAction::Cancelled,
                    LorryReceipt::class,
                    $lorryReceipt->id,
                    remark: $remark,
                    before: $before,
                    after: ['status' => LrStatus::Cancelled->value],
                    cancellationReason: $remark,
                    cancellationAt: $lorryReceipt->cancelled_at,
                );

                $fresh = $lorryReceipt->fresh() ?? $lorryReceipt;
                $this->accounting->postPartloadPaidBookingCancelled($fresh, $actor, $remark);
                app(OperationalNotificationBridge::class)->biltyCancelled($company, $branch, $fresh, $remark, $actor);

                return $fresh;
            });
        });
    }

    public function softDelete(LorryReceipt $lorryReceipt, User $actor, ?string $remark = null): void
    {
        $company = Company::query()->whereKey($lorryReceipt->company_id)->firstOrFail();
        $branch = Branch::query()->whereKey($lorryReceipt->branch_id)->firstOrFail();

        $this->ensureTenantMatches($company, $branch);
        $this->assertBelongsToBranch($lorryReceipt, $company, $branch);

        if ($lorryReceipt->status !== LrStatus::Pending) {
            throw new LorryReceiptDomainException('Only pending Lorry Receipts can be soft-deleted.');
        }

        $deletionRemark = trim((string) $remark);
        if ($deletionRemark === '') {
            throw ValidationException::withMessages([
                'remark' => 'A deletion remark is required.',
            ]);
        }

        $blockers = $this->dependencyGuard()->blockersForSoftDelete($lorryReceipt);
        if ($blockers !== []) {
            throw new LorryReceiptConflictException(
                'Lorry Receipt cannot be deleted: '.$blockers[0]->message
            );
        }

        $this->auditedTransaction->run(function () use ($company, $branch, $lorryReceipt, $actor, $deletionRemark): void {
            $this->withTenant($company, $branch, function () use ($lorryReceipt, $actor, $deletionRemark): void {
                $groupIds = LinkedBiltyGroupMember::query()
                    ->where('company_id', $lorryReceipt->company_id)
                    ->where('lorry_receipt_id', $lorryReceipt->id)
                    ->whereNull('deleted_at')
                    ->pluck('linked_bilty_group_id')
                    ->unique()
                    ->values();

                $targetReceipts = collect([$lorryReceipt]);

                $ownFleetTrip = $lorryReceipt->workflow_context === LrWorkflowContext::OwnFleet
                    ? Trip::query()
                        ->where('company_id', $lorryReceipt->company_id)
                        ->where(function ($q) use ($lorryReceipt): void {
                            $q->where('lorry_receipt_id', $lorryReceipt->id);
                            if ($lorryReceipt->trip_id !== null) {
                                $q->orWhere('id', $lorryReceipt->trip_id);
                            }
                        })
                        ->where('status', TripStatus::Pending->value)
                        ->whereNull('deleted_at')
                        ->whereDoesntHave('expenses', fn ($q) => $q->whereNull('deleted_at'))
                        ->first()
                    : null;

                if ($ownFleetTrip !== null) {
                    $tripSiblings = LorryReceipt::query()
                        ->where('company_id', $lorryReceipt->company_id)
                        ->where('trip_id', $ownFleetTrip->id)
                        ->whereKeyNot($lorryReceipt->id)
                        ->whereNull('deleted_at')
                        ->get();
                    $targetReceipts = $targetReceipts->merge($tripSiblings);

                    TripRouteLeg::query()->where('trip_id', $ownFleetTrip->id)->whereNull('deleted_at')->each(fn ($row) => $row->delete());
                    TripDropPickupAllocation::query()->where('trip_id', $ownFleetTrip->id)->whereNull('deleted_at')->each(fn ($row) => $row->delete());
                    TripDrop::query()->where('trip_id', $ownFleetTrip->id)->whereNull('deleted_at')->each(fn ($row) => $row->delete());
                    TripPickup::query()->where('trip_id', $ownFleetTrip->id)->whereNull('deleted_at')->each(fn ($row) => $row->delete());
                    $ownFleetTrip->delete();
                }

                if ($groupIds->isNotEmpty()) {
                    $memberReceiptIds = LinkedBiltyGroupMember::query()
                        ->where('company_id', $lorryReceipt->company_id)
                        ->whereIn('linked_bilty_group_id', $groupIds)
                        ->whereNull('deleted_at')
                        ->pluck('lorry_receipt_id')
                        ->unique();

                    $siblings = LorryReceipt::query()
                        ->where('company_id', $lorryReceipt->company_id)
                        ->whereIn('id', $memberReceiptIds)
                        ->whereKeyNot($lorryReceipt->id)
                        ->whereNull('deleted_at')
                        ->get();

                    $targetReceipts = $targetReceipts->merge($siblings);

                    LinkedBiltyGroupMember::query()
                        ->where('company_id', $lorryReceipt->company_id)
                        ->whereIn('linked_bilty_group_id', $groupIds)
                        ->whereNull('deleted_at')
                        ->each(fn (LinkedBiltyGroupMember $member) => $member->delete());

                    LinkedBiltyGroup::query()
                        ->where('company_id', $lorryReceipt->company_id)
                        ->whereIn('id', $groupIds)
                        ->whereNull('deleted_at')
                        ->each(fn (LinkedBiltyGroup $group) => $group->delete());
                }

                foreach ($targetReceipts as $receipt) {
                    $before = [
                        'lr_number' => $receipt->lr_number,
                        'status' => $receipt->status->value,
                    ];

                    LorryHire::query()
                        ->where('company_id', $receipt->company_id)
                        ->where('lorry_receipt_id', $receipt->id)
                        ->where('status', LorryHireStatus::Cancelled->value)
                        ->whereNull('deleted_at')
                        ->each(fn (LorryHire $hire) => $hire->delete());

                    Trip::query()
                        ->where('company_id', $receipt->company_id)
                        ->where('lorry_receipt_id', $receipt->id)
                        ->where('status', TripStatus::Pending->value)
                        ->whereNull('deleted_at')
                        ->whereDoesntHave('expenses')
                        ->each(function (Trip $trip): void {
                            $trip->delete();
                        });

                    $receipt->goodsRows()->each(fn (LrGoodsRow $row) => $row->delete());
                    $receipt->ewayBills()->each(fn (LrEwayBill $row) => $row->delete());
                    $receipt->additionalCharges()->each(fn (LrAdditionalCharge $row) => $row->delete());
                    $receipt->delete();

                    // Release the Bilty number for reuse while preserving soft-deleted allocation history.
                    $this->numbers->releaseForAllocatedDocument(LorryReceipt::class, $receipt->id);

                    if ($receipt->workflow_context === LrWorkflowContext::Partload) {
                        $this->accounting->postPartloadPaidBookingCancelled(
                            $receipt,
                            $actor,
                            'Deleted Partload Bilty '.$receipt->lr_number.': '.$deletionRemark,
                        );
                    }

                    $this->audit->write(
                        AuditAction::Deleted,
                        LorryReceipt::class,
                        $receipt->id,
                        remark: $deletionRemark,
                        before: $before,
                        after: null,
                    );
                }
            });
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizePayload(
        Company $company,
        Branch $branch,
        array $payload,
        bool $forUpdate = false,
        ?LrWorkflowContext $lockedContext = null,
    ): array {
        $context = $lockedContext;
        if ($context === null) {
            $contextValue = (string) ($payload['workflow_context'] ?? '');
            $context = LrWorkflowContext::tryFrom($contextValue);
        }

        if ($context === null) {
            throw ValidationException::withMessages([
                'workflow_context' => 'Workflow context must be broker, own_fleet, or partload.',
            ]);
        }

        $fromText = $this->optionalString($payload['from_text'] ?? null);
        $toText = $this->optionalString($payload['to_text'] ?? null);
        $fromStationId = $this->optionalUuid($payload['from_station_id'] ?? null);
        $toStationId = $this->optionalUuid($payload['to_station_id'] ?? null);
        $consignorId = $this->optionalUuid($payload['consignor_party_id'] ?? null);
        $consigneeId = $this->optionalUuid($payload['consignee_party_id'] ?? null);
        $vehicleId = $this->optionalUuid($payload['vehicle_id'] ?? null);
        $driverPartyId = $this->optionalUuid($payload['driver_party_id'] ?? null);
        $billingCustomerId = $this->optionalUuid($payload['billing_customer_party_id'] ?? null);
        $intendedPayeeType = $this->normalizeIntendedPayeeType($payload['intended_payee_type'] ?? null);
        $intendedPayeePartyId = $this->optionalUuid($payload['intended_payee_party_id'] ?? null);
        if ($context !== LrWorkflowContext::Broker) {
            $intendedPayeeType = null;
            $intendedPayeePartyId = null;
        } else {
            $this->assertIntendedPayee($company, $vehicleId, $intendedPayeeType, $intendedPayeePartyId);
        }

        $driverPartyId = $this->assertOptionalLrDriver($company, $branch, $context, $driverPartyId);

        [
            $fromText,
            $toText,
            $fromStationId,
            $toStationId,
            $consignorId,
            $consigneeId,
        ] = $this->enforceContextFieldShape(
            $context,
            $fromText,
            $toText,
            $fromStationId,
            $toStationId,
            $consignorId,
            $consigneeId,
        );

        if ($context === LrWorkflowContext::Broker) {
            [$derivedFrom, $derivedTo] = $this->deriveBrokerRouteFromParties($consignorId, $consigneeId);
            // Authoritative Broker route: Consignor/Consignee location (do not leave blank).
            if ($derivedFrom !== null) {
                $fromText = $derivedFrom;
            }
            if ($derivedTo !== null) {
                $toText = $derivedTo;
            }
        }

        $this->assertVehicleForContext($company, $context, $vehicleId, $forUpdate);
        $this->assertBillingCustomer($company, $branch, $billingCustomerId, context: $context);

        $this->assertWorkflowContextFields(
            $company,
            $branch,
            $context,
            $fromText,
            $toText,
            $fromStationId,
            $toStationId,
            $consignorId,
            $consigneeId,
        );

        $goods = $this->normalizeGoodsRows(
            $company,
            $payload['goods'] ?? null,
            requireGoodsType: $context === LrWorkflowContext::Broker,
            workflow: $context,
        );
        $ewayBills = $this->normalizeEwayBills($payload['eway_bills'] ?? []);
        $charges = $this->normalizeAdditionalCharges($payload['additional_charges'] ?? []);

        $freightTotal = '0.00';
        $goodsValueSum = '0.00';
        $hasGoodsValue = false;
        foreach ($goods as $row) {
            $freightTotal = bcadd($freightTotal, $row['freight_amount'], 2);
            if ($row['goods_value'] !== null) {
                $goodsValueSum = bcadd($goodsValueSum, $row['goods_value'], 2);
                $hasGoodsValue = true;
            }
        }

        $chargesTotal = '0.00';
        foreach ($charges as $charge) {
            $chargesTotal = bcadd($chargesTotal, $charge['amount'], 2);
        }

        $freightPaymentTerm = $this->normalizeFreightPaymentTerm($payload['freight_payment_term'] ?? null, $context);
        $advanceAndGst = $this->normalizeAdvanceAndGstLiability($payload);
        $freightTotal = DecimalMoney::normalize($freightTotal, 2);
        $chargesTotal = DecimalMoney::normalize($chargesTotal, 2);
        $this->assertFocBookingChargesAreZero(
            $freightPaymentTerm,
            $freightTotal,
            $chargesTotal,
            $advanceAndGst['less_advance_received'],
        );

        $goodsValueOverride = array_key_exists('goods_value', $payload)
            ? $this->optionalMoney($payload['goods_value'], 'goods_value')
            : null;

        $resolvedGoodsValue = $goodsValueOverride;
        if ($resolvedGoodsValue === null && $hasGoodsValue) {
            $resolvedGoodsValue = $goodsValueSum;
        }

        // Server infers allocation mode from the optional Bilty number field.
        // Do not trust a client-supplied number_mode for public create forms.
        $manualNumber = null;
        $numberMode = 'auto';

        if ($forUpdate) {
            $numberMode = 'auto';
        } else {
            $candidate = trim((string) ($payload['lr_number'] ?? $payload['manual_number'] ?? ''));
            if ($candidate !== '') {
                $numberMode = 'manual';
                $manualNumber = $candidate;
            }
        }

        $referenceByPartyId = $this->optionalUuid($payload['reference_by_party_id'] ?? null);
        $referenceByText = $this->optionalTrimmedString($payload['reference_by'] ?? null, 255);
        if ($referenceByPartyId !== null) {
            $referenceParty = Party::query()
                ->visibleInBranch($company->id, $branch->id)
                ->whereKey($referenceByPartyId)
                ->whereNull('deleted_at')
                ->first();
            if ($referenceParty === null) {
                throw ValidationException::withMessages([
                    'reference_by_party_id' => 'Selected Reference By party is not available in this branch.',
                ]);
            }
            // Prefer Party Master name for display; preserve free-text only when no party is linked.
            $referenceByText = $referenceParty->name;
        }

        return [
            'workflow_context' => $context,
            'number_mode' => $numberMode,
            'manual_number' => $manualNumber,
            'lr_date' => $this->normalizeDate($payload['lr_date'] ?? null, 'lr_date')
                ?? CompanyBusinessClock::today($company),
            'from_text' => $fromText,
            'to_text' => $toText,
            'from_station_id' => $fromStationId,
            'to_station_id' => $toStationId,
            'consignor_party_id' => $consignorId,
            'consignee_party_id' => $consigneeId,
            'vehicle_id' => $vehicleId,
            'driver_party_id' => $driverPartyId,
            'intended_payee_type' => $intendedPayeeType,
            'intended_payee_party_id' => $intendedPayeePartyId,
            'billing_customer_party_id' => $billingCustomerId,
            'goods' => $goods,
            'eway_bills' => $ewayBills,
            'additional_charges' => $charges,
            'freight_total' => $freightTotal,
            'additional_charges_total' => $chargesTotal,
            'freight_payment_term' => $freightPaymentTerm,
            'cartage_type' => $this->normalizeCartageType($payload['cartage_type'] ?? null, $charges),
            'cartage_account_id' => $this->normalizeCartageAccountId($payload['cartage_account_id'] ?? null, $payload['cartage_type'] ?? null, $charges),
            ...$advanceAndGst,
            ...$this->normalizeGstPayableBy(
                $company,
                $branch,
                $payload,
                $consignorId,
                $consigneeId,
                $billingCustomerId,
            ),
            'goods_value' => $resolvedGoodsValue,
            'external_gr_number' => $this->optionalTrimmedString($payload['external_gr_number'] ?? null, 100),
            'client_invoice_number' => $this->optionalTrimmedString($payload['client_invoice_number'] ?? null, 100),
            'client_reference_number' => $this->optionalClientReferenceNumber($payload['client_reference_number'] ?? null),
            'lc_number' => $this->optionalTrimmedString($payload['lc_number'] ?? null, 100),
            'lc_date' => $this->normalizeDate($payload['lc_date'] ?? null, 'lc_date'),
            'seal_number' => $this->optionalTrimmedString($payload['seal_number'] ?? null, 100),
            'reference_by' => $referenceByText,
            'reference_by_party_id' => $referenceByPartyId,
        ];
    }

    private function assertVehicleForContext(
        Company $company,
        LrWorkflowContext $context,
        ?string $vehicleId,
        bool $forUpdate,
    ): void {
        if ($context === LrWorkflowContext::Partload) {
            if ($vehicleId !== null && ! $forUpdate) {
                throw ValidationException::withMessages([
                    'vehicle_id' => 'Vehicle is not used for Partload LRs.',
                ]);
            }

            return;
        }

        // Broker / OwnFleet require a vehicle on create. Updates keep the persisted vehicle.
        if ($forUpdate) {
            return;
        }

        if ($vehicleId === null) {
            throw ValidationException::withMessages([
                'vehicle_id' => 'Vehicle is required for Broker and OwnFleet LRs.',
            ]);
        }

        $exists = Vehicle::query()
            ->where('company_id', $company->id)
            ->whereKey($vehicleId)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([
                'vehicle_id' => 'Selected vehicle is invalid for this company.',
            ]);
        }
    }

    /**
     * Billing party visible in the Branch; `$field` keys the validation error.
     *
     * Billing Customer parties must have an active Customer role in the active branch.
     */
    public function assertBillingCustomer(
        Company $company,
        Branch $branch,
        ?string $partyId,
        string $field = 'billing_customer_party_id',
        ?LrWorkflowContext $context = null,
    ): void {
        if ($partyId === null || $partyId === '') {
            throw ValidationException::withMessages([
                $field => 'Billing Customer is required.',
            ]);
        }

        $party = Party::query()
            ->visibleInBranch($company->id, $branch->id)
            ->whereKey($partyId)
            ->whereNull('deleted_at')
            ->first();

        if ($party === null) {
            throw ValidationException::withMessages([
                $field => 'Billing Customer must belong to this company and be visible in the active branch.',
            ]);
        }

        $hasRole = PartyRole::query()
            ->where('company_id', $company->id)
            ->where('party_id', $party->id)
            ->where('role', PartyRoleType::Customer->value)
            ->whereNull('deleted_at')
            ->whereNull('deactivated_at')
            ->exists();

        if (! $hasRole) {
            throw ValidationException::withMessages([
                $field => 'Billing Customer must have an active Customer role.',
            ]);
        }
    }

    /**
     * Broker From/To are derived from Consignor/Consignee location (city[, state]).
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function deriveBrokerRouteFromParties(?string $consignorId, ?string $consigneeId): array
    {
        $fromText = null;
        $toText = null;

        if ($consignorId !== null) {
            $consignor = Party::query()->whereKey($consignorId)->first();
            $fromText = $this->partyLocationLabel($consignor);
        }

        if ($consigneeId !== null) {
            $consignee = Party::query()->whereKey($consigneeId)->first();
            $toText = $this->partyLocationLabel($consignee);
        }

        return [$fromText, $toText];
    }

    private function partyLocationLabel(?Party $party): ?string
    {
        if ($party === null) {
            return null;
        }

        $city = trim((string) ($party->city ?? ''));
        $state = trim((string) ($party->state ?? ''));

        if ($city !== '' && $state !== '') {
            return "{$city}, {$state}";
        }

        if ($city !== '') {
            return $city;
        }

        if ($state !== '') {
            return $state;
        }

        return null;
    }

    private function normalizeIntendedPayeeType(mixed $value): ?string
    {
        $type = strtolower(trim((string) $value));
        if ($type === '') {
            return null;
        }
        if (! in_array($type, ['owner', 'agency'], true)) {
            throw ValidationException::withMessages([
                'intended_payee_type' => 'Pay To must be Truck Owner or Agency.',
            ]);
        }

        return $type;
    }

    /**
     * Broker market Bilties require explicit Pay To + Payee (inherited by Lorry Hire).
     * Own / non-market vehicles must not carry Pay To.
     */
    private function assertIntendedPayee(
        Company $company,
        ?string $vehicleId,
        ?string $payeeType,
        ?string $payeePartyId,
    ): void {
        $vehicle = null;
        if ($vehicleId !== null && $vehicleId !== '') {
            $vehicle = Vehicle::query()
                ->where('company_id', $company->id)
                ->whereKey($vehicleId)
                ->whereNull('deleted_at')
                ->first();
        }

        $isMarket = $vehicle !== null && $vehicle->ownership === VehicleOwnership::Market;

        if (! $isMarket) {
            if ($payeeType !== null || $payeePartyId !== null) {
                throw ValidationException::withMessages([
                    'intended_payee_type' => 'Pay To applies only to market vehicles.',
                ]);
            }

            return;
        }

        $ownerId = $vehicle->owner_party_id;
        if ($payeeType !== 'agency' && ($ownerId === null || $ownerId === '')) {
            throw ValidationException::withMessages([
                'intended_payee_party_id' => 'This market vehicle has no Truck Owner. Select the Agency to pay, or add the Truck Owner on the vehicle master.',
            ]);
        }

        if ($payeeType === null || $payeePartyId === null) {
            throw ValidationException::withMessages([
                'intended_payee_party_id' => 'Pay To and Payee are required for Broker market Bilties.',
            ]);
        }

        if ($payeeType === 'owner') {
            if ($ownerId !== $payeePartyId) {
                throw ValidationException::withMessages([
                    'intended_payee_party_id' => 'Truck Owner payee must match the vehicle’s registered owner.',
                ]);
            }
        }

        $party = Party::query()
            ->where('company_id', $company->id)
            ->whereKey($payeePartyId)
            ->whereNull('deleted_at')
            ->first();

        if ($party === null) {
            throw ValidationException::withMessages([
                'intended_payee_party_id' => 'Selected Payee is invalid for this company.',
            ]);
        }

        $requiredRole = $payeeType === 'owner' ? PartyRoleType::TruckOwner : PartyRoleType::Transporter;
        $hasRequiredRole = PartyRole::query()
            ->where('company_id', $company->id)
            ->where('party_id', $party->id)
            ->where('role', $requiredRole->value)
            ->whereNull('deleted_at')
            ->whereNull('deactivated_at')
            ->exists();

        if (! $hasRequiredRole) {
            throw ValidationException::withMessages([
                'intended_payee_party_id' => 'Selected Payee must have an active '.$requiredRole->label().' role.',
            ]);
        }
    }

    private function assertOptionalLrDriver(
        Company $company,
        Branch $branch,
        LrWorkflowContext $context,
        ?string $driverPartyId,
    ): ?string {
        if ($context === LrWorkflowContext::Partload) {
            if ($driverPartyId !== null) {
                throw ValidationException::withMessages([
                    'driver_party_id' => 'Driver is not used for Partload LRs.',
                ]);
            }

            return null;
        }

        if ($driverPartyId === null) {
            return null;
        }

        $party = Party::query()
            ->visibleInBranch($company->id, $branch->id)
            ->whereKey($driverPartyId)
            ->whereNull('deleted_at')
            ->first();

        if ($party === null) {
            throw ValidationException::withMessages([
                'driver_party_id' => 'Selected Driver is not available in this branch.',
            ]);
        }

        $role = PartyRole::query()
            ->where('company_id', $company->id)
            ->where('party_id', $party->id)
            ->where('role', PartyRoleType::Driver->value)
            ->whereNull('deleted_at')
            ->whereNull('deactivated_at')
            ->first();

        if ($role === null) {
            throw ValidationException::withMessages([
                'driver_party_id' => 'Selected party must have an active Driver role.',
            ]);
        }

        if ($context === LrWorkflowContext::Broker) {
            $driverType = is_array($role->role_attributes)
                ? (string) ($role->role_attributes['driver_type'] ?? '')
                : '';

            if ($driverType !== DriverType::Temporary->value) {
                throw ValidationException::withMessages([
                    'driver_party_id' => 'Broker Bilty accepts Temporary drivers only.',
                ]);
            }
        }

        return $party->id;
    }

    /**
     * Reject fields that do not belong to the resolved workflow context and clear
     * hidden counterparts to null for persistence.
     *
     * @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string, 4: ?string, 5: ?string}
     */
    private function enforceContextFieldShape(
        LrWorkflowContext $context,
        ?string $fromText,
        ?string $toText,
        ?string $fromStationId,
        ?string $toStationId,
        ?string $consignorId,
        ?string $consigneeId,
    ): array {
        $errors = [];

        if ($context !== LrWorkflowContext::Broker) {
            if ($fromText !== null) {
                $errors['from_text'] = 'From text is not used for OwnFleet/Partload LRs.';
            }
            if ($toText !== null) {
                $errors['to_text'] = 'To text is not used for OwnFleet/Partload LRs.';
            }
            $fromText = null;
            $toText = null;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$fromText, $toText, $fromStationId, $toStationId, $consignorId, $consigneeId];
    }

    private function assertLifecycleAllowsMutation(Company $company): void
    {
        if (! $this->entitlementGate->allowsBranchMutation($company)) {
            $decision = $this->entitlementGate->evaluate($company);
            throw new LorryReceiptAuthorizationException(
                $decision['restriction_reason'] ?? 'Branch mutations are not permitted for the current subscription lifecycle status.'
            );
        }
    }

    private function assertBranchAcceptsNewOperations(Branch $branch): void
    {
        try {
            $this->operationalDependencies->lockAndAssertAcceptsNewOperations($branch);
        } catch (CompanyDomainException $e) {
            throw ValidationException::withMessages([
                'branch' => $e->getMessage(),
            ]);
        }
    }

    private function assertContextEntitled(Company $company, LrWorkflowContext $context): void
    {
        if (! $this->entitlements->isEntitled($company, $context)) {
            throw new LorryReceiptAuthorizationException(
                'Workflow context is not entitled by the company subscription.'
            );
        }
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @return array{0: string, 1: DocumentNumberAllocation}
     */
    private function allocateNumber(Company $company, Branch $branch, array $normalized): array
    {
        $scopeType = $this->visibility->isShared($company)
            ? DocumentNumberScopeType::Company
            : DocumentNumberScopeType::Branch;
        $scopeBranchId = $branch->id;
        $documentDate = isset($normalized['lr_date']) ? (string) $normalized['lr_date'] : null;

        try {
            if ($normalized['number_mode'] === 'manual') {
                $allocation = $this->numbers->allocateManual(
                    companyId: $company->id,
                    documentType: DocumentNumberType::LorryReceipt,
                    scopeType: $scopeType,
                    number: (string) $normalized['manual_number'],
                    branchId: $scopeBranchId,
                );

                return [(string) $normalized['manual_number'], $allocation];
            }

            $result = $this->numbers->allocateNext(
                companyId: $company->id,
                documentType: DocumentNumberType::LorryReceipt,
                scopeType: $scopeType,
                branchId: $scopeBranchId,
                documentDate: $documentDate,
            );

            return [$result['number'], $result['allocation']];
        } catch (DocumentNumberConflictException $e) {
            throw new LorryReceiptConflictException($e->getMessage(), previous: $e);
        }
    }

    private function assertWorkflowContextFields(
        Company $company,
        Branch $branch,
        LrWorkflowContext $context,
        ?string $fromText,
        ?string $toText,
        ?string $fromStationId,
        ?string $toStationId,
        ?string $consignorId,
        ?string $consigneeId,
    ): void {
        if ($fromStationId !== null) {
            $this->assertStation($company, $fromStationId, 'from_station_id');
        }
        if ($toStationId !== null) {
            $this->assertStation($company, $toStationId, 'to_station_id');
        }
        if ($consignorId !== null) {
            $this->assertCustomerParty($company, $branch, $consignorId, 'consignor_party_id');
        }
        if ($consigneeId !== null) {
            $this->assertCustomerParty($company, $branch, $consigneeId, 'consignee_party_id');
        }

        match ($context) {
            LrWorkflowContext::Broker => $this->assertBrokerFields($consignorId, $consigneeId),
            LrWorkflowContext::OwnFleet => $this->assertOwnFleetFields($fromStationId, $toStationId),
            LrWorkflowContext::Partload => $this->assertPartloadFields(
                $fromStationId,
                $toStationId,
                $consignorId,
                $consigneeId,
            ),
        };
    }

    private function assertBrokerFields(?string $consignorId, ?string $consigneeId): void
    {
        $errors = [];
        if ($consignorId === null) {
            $errors['consignor_party_id'] = 'Consignor is required for Broker LRs.';
        }
        if ($consigneeId === null) {
            $errors['consignee_party_id'] = 'Consignee is required for Broker LRs.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function assertOwnFleetFields(?string $fromStationId, ?string $toStationId): void
    {
        $errors = [];
        if ($fromStationId === null) {
            $errors['from_station_id'] = 'From station is required for OwnFleet LRs.';
        }
        if ($toStationId === null) {
            $errors['to_station_id'] = 'To station is required for OwnFleet LRs.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function assertPartloadFields(
        ?string $fromStationId,
        ?string $toStationId,
        ?string $consignorId,
        ?string $consigneeId,
    ): void {
        $errors = [];
        if ($fromStationId === null) {
            $errors['from_station_id'] = 'From station is required for Partload LRs.';
        }
        if ($toStationId === null) {
            $errors['to_station_id'] = 'To station is required for Partload LRs.';
        }
        if ($consignorId === null) {
            $errors['consignor_party_id'] = 'Consignor is required for Partload LRs.';
        }
        if ($consigneeId === null) {
            $errors['consignee_party_id'] = 'Consignee is required for Partload LRs.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeGoodsRows(
        Company $company,
        mixed $rows,
        bool $requireGoodsType = false,
        ?LrWorkflowContext $workflow = null,
    ): array {
        if (! is_array($rows) || $rows === []) {
            throw ValidationException::withMessages(['goods' => 'At least one goods row is required.']);
        }

        $normalized = [];
        foreach (array_values($rows) as $index => $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages(["goods.{$index}" => 'Goods row must be an object.']);
            }

            $rateTypeValue = (string) ($row['freight_rate_type'] ?? '');
            $rateType = FreightRateType::tryFrom($rateTypeValue);
            if ($rateType === null) {
                throw ValidationException::withMessages([
                    "goods.{$index}.freight_rate_type" => 'Invalid freight rate type.',
                ]);
            }

            $goodsTypeId = $this->optionalUuid($row['goods_type_id'] ?? null);
            if ($requireGoodsType && $goodsTypeId === null) {
                throw ValidationException::withMessages([
                    "goods.{$index}.goods_type_id" => 'Select a Goods Type for every goods row.',
                ]);
            }
            $packageTypeId = $this->optionalUuid($row['package_type_id'] ?? null);
            if ($goodsTypeId !== null) {
                $this->assertCatalogueItem($company, $goodsTypeId, OwnerCatalogueType::GoodsType, "goods.{$index}.goods_type_id");
            }
            if ($packageTypeId !== null) {
                $this->assertCatalogueItem($company, $packageTypeId, OwnerCatalogueType::PackageType, "goods.{$index}.package_type_id");
            }

            $packageCount = $this->optionalPositiveInteger(
                $row['package_count'] ?? null,
                "goods.{$index}.package_count",
            );
            if ($rateType === FreightRateType::PerPackageUnit && $packageCount === null) {
                throw ValidationException::withMessages([
                    "goods.{$index}.package_count" => 'Enter the No. of Units — it is required when the Rate Type is Per Unit.',
                ]);
            }
            $actualWeight = $this->optionalDecimal($row['actual_weight'] ?? null, "goods.{$index}.actual_weight", 3);
            $chargedWeight = $this->optionalDecimal($row['charged_weight'] ?? null, "goods.{$index}.charged_weight", 3);
            $rate = $this->requireDecimal($row['freight_rate'] ?? null, "goods.{$index}.freight_rate", 4);
            $existingSemantics = null;
            if (isset($row['id']) && is_string($row['id']) && $row['id'] !== '') {
                $existing = LrGoodsRow::query()->whereKey($row['id'])->first();
                $existingSemantics = $existing?->rate_semantics;
            }
            $semantics = $this->resolveRateSemantics(
                $row['rate_semantics'] ?? null,
                $existingSemantics,
                $workflow,
            );

            try {
                $freightAmount = $this->freight->compute(
                    $rateType,
                    $rate,
                    $packageCount,
                    $actualWeight,
                    $chargedWeight,
                    $semantics,
                );
            } catch (LorryReceiptDomainException $e) {
                throw ValidationException::withMessages([
                    "goods.{$index}.freight_rate" => $e->getMessage(),
                ]);
            }

            $normalized[] = [
                'id' => isset($row['id']) && is_string($row['id']) && $row['id'] !== '' ? $row['id'] : null,
                'goods_type_id' => $goodsTypeId,
                'package_type_id' => $packageTypeId,
                'goods_description' => $this->optionalString($row['goods_description'] ?? null),
                'package_count' => $packageCount,
                'actual_weight' => $actualWeight,
                'charged_weight' => $chargedWeight,
                'freight_rate_type' => $rateType,
                'rate_semantics' => $semantics,
                'freight_rate' => $rate,
                'freight_amount' => $freightAmount,
                'goods_value' => $this->optionalMoney($row['goods_value'] ?? null, "goods.{$index}.goods_value"),
            ];
        }

        return $normalized;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeEwayBills(mixed $rows): array
    {
        if ($rows === null || $rows === '') {
            return [];
        }

        if (! is_array($rows)) {
            throw ValidationException::withMessages(['eway_bills' => 'E-way bills must be an array.']);
        }

        $normalized = [];
        foreach (array_values($rows) as $index => $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages(["eway_bills.{$index}" => 'E-way bill must be an object.']);
            }

            $number = trim((string) ($row['ewb_number'] ?? ''));
            if ($number === '') {
                throw ValidationException::withMessages(["eway_bills.{$index}.ewb_number" => 'EWB number is required.']);
            }

            $validUntil = $this->normalizeDate($row['valid_until'] ?? null, "eway_bills.{$index}.valid_until");
            if ($validUntil === null) {
                throw ValidationException::withMessages(["eway_bills.{$index}.valid_until" => 'Valid until is required.']);
            }

            $normalized[] = [
                'ewb_number' => $number,
                'ewb_date' => $this->normalizeDate($row['ewb_date'] ?? null, "eway_bills.{$index}.ewb_date"),
                'valid_until' => $validUntil,
            ];
        }

        return $normalized;
    }

    /**
     * @return list<array{description: string, amount: numeric-string}>
     */
    private function normalizeAdditionalCharges(mixed $rows): array
    {
        if ($rows === null || $rows === '') {
            return [];
        }

        if (! is_array($rows)) {
            throw ValidationException::withMessages(['additional_charges' => 'Additional charges must be an array.']);
        }

        $normalized = [];
        foreach (array_values($rows) as $index => $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages(["additional_charges.{$index}" => 'Charge must be an object.']);
            }

            $description = trim((string) ($row['description'] ?? ''));
            if ($description === '') {
                throw ValidationException::withMessages([
                    "additional_charges.{$index}.description" => 'Charge description is required.',
                ]);
            }

            $amount = $this->requireDecimal($row['amount'] ?? null, "additional_charges.{$index}.amount", 2);
            if (bccomp($amount, '0', 2) <= 0) {
                throw ValidationException::withMessages([
                    "additional_charges.{$index}.amount" => 'Charge amount must be greater than zero.',
                ]);
            }

            $normalized[] = [
                'description' => $description,
                'amount' => $amount,
            ];
        }

        return $normalized;
    }

    /**
     * @param  list<array<string, mixed>>  $goods
     * @param  Collection<string, LrGoodsRow>|null  $previousRows
     */
    private function persistGoodsRows(LorryReceipt $lr, array $goods, ?Collection $previousRows = null): void
    {
        foreach ($goods as $index => $row) {
            LrGoodsRow::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $lr->company_id,
                'lorry_receipt_id' => $lr->id,
                'position' => $index + 1,
                'goods_type_id' => $row['goods_type_id'],
                'package_type_id' => $row['package_type_id'],
                'goods_description' => $row['goods_description'],
                'hsn_code' => $this->snapshotGoodsHsn($row, $previousRows, $index),
                'package_count' => $row['package_count'],
                'actual_weight' => $row['actual_weight'],
                'charged_weight' => $row['charged_weight'],
                'freight_rate_type' => $row['freight_rate_type'],
                'rate_semantics' => $row['rate_semantics'] instanceof FreightRateSemantics
                    ? $row['rate_semantics']->value
                    : (string) $row['rate_semantics'],
                'freight_rate' => $row['freight_rate'],
                'freight_amount' => $row['freight_amount'],
                'goods_value' => $row['goods_value'],
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $goods
     */
    private function replaceGoodsRows(LorryReceipt $lr, array $goods): void
    {
        $previousRows = $lr->goodsRows()->get()->keyBy('id');
        $lr->goodsRows()->each(fn (LrGoodsRow $row) => $row->delete());
        $this->persistGoodsRows($lr, $goods, $previousRows);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  Collection<string, LrGoodsRow>|null  $previousRows
     */
    private function snapshotGoodsHsn(array $row, ?Collection $previousRows, int $index): ?string
    {
        $rowId = isset($row['id']) && is_string($row['id']) ? $row['id'] : null;
        $goodsTypeId = isset($row['goods_type_id']) ? (string) $row['goods_type_id'] : null;

        if ($previousRows !== null) {
            $previous = $rowId !== null ? $previousRows->get($rowId) : null;
            if (! $previous instanceof LrGoodsRow) {
                $previous = $previousRows->first(
                    fn (LrGoodsRow $candidate): bool => (int) $candidate->position === $index + 1,
                );
            }
            if ($previous instanceof LrGoodsRow
                && (string) ($previous->goods_type_id ?? '') === (string) ($goodsTypeId ?? '')) {
                return $previous->hsn_code;
            }
        }

        if ($goodsTypeId === null || $goodsTypeId === '') {
            return null;
        }

        $hsn = OwnerCatalogueItem::query()->whereKey($goodsTypeId)->value('hsn_code');

        return filled($hsn) ? (string) $hsn : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     gst_payable_by_selection: string|null,
     *     gst_payable_by_party_id: string|null,
     *     gst_payable_by_party_name: string|null,
     *     gst_payable_by_tax_liability: string|null
     * }
     */
    private function normalizeGstPayableBy(
        Company $company,
        Branch $branch,
        array $payload,
        ?string $consignorId,
        ?string $consigneeId,
        ?string $billingCustomerId,
    ): array {
        $rawSelection = strtolower(trim((string) ($payload['gst_payable_by_selection'] ?? '')));
        $selection = $rawSelection === ''
            ? GstPayableBySelection::Automatic
            : GstPayableBySelection::tryFrom($rawSelection);

        if ($selection === null) {
            throw ValidationException::withMessages([
                'gst_payable_by_selection' => 'Select a valid GST Payable By option.',
            ]);
        }

        $otherPartyId = $this->optionalUuid($payload['gst_payable_by_party_id'] ?? null);
        if ($selection === GstPayableBySelection::Other) {
            if ($otherPartyId === null) {
                throw ValidationException::withMessages([
                    'gst_payable_by_party_id' => 'Select a Party for GST Payable By Other.',
                ]);
            }
            $visible = Party::query()
                ->visibleInBranch($company->id, $branch->id)
                ->whereKey($otherPartyId)
                ->whereNull('deleted_at')
                ->exists();
            if (! $visible) {
                throw ValidationException::withMessages([
                    'gst_payable_by_party_id' => 'GST Payable By party must belong to this company and be visible in the active branch.',
                ]);
            }
        } else {
            $otherPartyId = null;
        }

        if ($selection === GstPayableBySelection::Consignor && $consignorId === null) {
            throw ValidationException::withMessages([
                'gst_payable_by_selection' => 'Select a Consignor before assigning GST Payable By to Consignor.',
            ]);
        }
        if ($selection === GstPayableBySelection::Consignee && $consigneeId === null) {
            throw ValidationException::withMessages([
                'gst_payable_by_selection' => 'Select a Consignee before assigning GST Payable By to Consignee.',
            ]);
        }

        return $this->gstPayableBy->snapshotForSave(
            $company,
            $branch,
            $selection->value,
            $otherPartyId,
            $consignorId,
            $consigneeId,
            $billingCustomerId,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $bills
     */
    private function persistEwayBills(LorryReceipt $lr, array $bills): void
    {
        foreach ($bills as $bill) {
            LrEwayBill::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $lr->company_id,
                'lorry_receipt_id' => $lr->id,
                'ewb_number' => $bill['ewb_number'],
                'ewb_date' => $bill['ewb_date'],
                'valid_until' => $bill['valid_until'],
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $bills
     */
    private function replaceEwayBills(LorryReceipt $lr, array $bills): void
    {
        $lr->ewayBills()->each(fn (LrEwayBill $row) => $row->delete());
        $this->persistEwayBills($lr, $bills);
    }

    /**
     * @param  list<array{description: string, amount: numeric-string}>  $charges
     */
    private function persistAdditionalCharges(LorryReceipt $lr, array $charges): void
    {
        foreach ($charges as $charge) {
            LrAdditionalCharge::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $lr->company_id,
                'lorry_receipt_id' => $lr->id,
                'description' => $charge['description'],
                'amount' => $charge['amount'],
            ]);
        }
    }

    /**
     * @param  list<array{description: string, amount: numeric-string}>  $charges
     */
    private function replaceAdditionalCharges(LorryReceipt $lr, array $charges): void
    {
        $lr->additionalCharges()->each(fn (LrAdditionalCharge $row) => $row->delete());
        $this->persistAdditionalCharges($lr, $charges);
    }

    private function assertStation(Company $company, string $stationId, string $field): void
    {
        $exists = Station::query()
            ->whereKey($stationId)
            ->where('owner_user_id', $company->owner_user_id)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([$field => 'Station is invalid for this company.']);
        }
    }

    private function assertCustomerParty(Company $company, Branch $branch, string $partyId, string $field): void
    {
        $party = Party::query()
            ->visibleInBranch($company->id, $branch->id)
            ->whereKey($partyId)
            ->whereNull('deleted_at')
            ->first();

        if ($party === null) {
            throw ValidationException::withMessages([$field => 'Party is invalid for this company.']);
        }

        $hasRole = PartyRole::query()
            ->where('company_id', $company->id)
            ->where('party_id', $party->id)
            ->where('role', PartyRoleType::Customer->value)
            ->whereNull('deleted_at')
            ->whereNull('deactivated_at')
            ->exists();

        if (! $hasRole) {
            throw ValidationException::withMessages([$field => 'Party must have an active Customer role.']);
        }
    }

    private function assertCatalogueItem(
        Company $company,
        string $itemId,
        OwnerCatalogueType $type,
        string $field,
    ): void {
        $exists = OwnerCatalogueItem::query()
            ->whereKey($itemId)
            ->where('owner_user_id', $company->owner_user_id)
            ->where('catalogue_type', $type->value)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([$field => 'Catalogue item is invalid.']);
        }
    }

    private function assertBelongsToBranch(LorryReceipt $lr, Company $company, Branch $branch): void
    {
        if ($lr->company_id !== $company->id || $lr->branch_id !== $branch->id) {
            throw new LorryReceiptAuthorizationException('Lorry Receipt does not belong to this branch.');
        }
    }

    private function optionalString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function optionalUuid(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $id = trim((string) $value);

        return $id === '' ? null : $id;
    }

    private function normalizeDate(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->toDateString();
        } catch (\Throwable) {
            throw ValidationException::withMessages([$field => 'Date format is invalid.']);
        }
    }

    private function optionalDecimal(mixed $value, string $field, int $scale): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->requireDecimal($value, $field, $scale);
    }

    /**
     * Positive whole-number package / unit counts (PO: integer units only).
     *
     * @return numeric-string|null
     */
    private function optionalPositiveInteger(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $trimmed = trim((string) $value);
        // Accept integer strings and whole-number decimals from allocation math (e.g. "12.000").
        if (preg_match('/^\d+$/', $trimmed) === 1) {
            $normalized = $trimmed;
        } elseif (preg_match('/^\d+\.0+$/', $trimmed) === 1) {
            $normalized = (string) (int) $trimmed;
        } else {
            throw ValidationException::withMessages([
                $field => 'Number of Units must be a positive whole number.',
            ]);
        }

        if ((int) $normalized < 1) {
            throw ValidationException::withMessages([
                $field => 'Number of Units must be a positive whole number.',
            ]);
        }

        return number_format((int) $normalized, 0, '.', '');
    }

    private function resolveRateSemantics(
        mixed $value,
        ?FreightRateSemantics $existing = null,
        ?LrWorkflowContext $workflow = null,
    ): FreightRateSemantics {
        if ($value instanceof FreightRateSemantics) {
            return $value;
        }

        $raw = is_string($value) ? trim($value) : '';
        if ($raw !== '') {
            $parsed = FreightRateSemantics::tryFrom($raw);
            if ($parsed !== null) {
                // Partload is KG-native (legacy Actual Wt(Kg)); allow explicit weight_kg.
                if (
                    $workflow === LrWorkflowContext::Partload
                    && $parsed === FreightRateSemantics::WeightKg
                ) {
                    return $parsed;
                }

                // Broker / OwnFleet: editing must not silently switch historical weight_kg → weight_mt.
                if ($existing !== null && $existing !== $parsed) {
                    return $existing;
                }

                return $parsed;
            }
        }

        if ($existing !== null) {
            return $existing;
        }

        // Partload defaults to KG rates; Broker / OwnFleet keep MT-based new-row default.
        if ($workflow === LrWorkflowContext::Partload) {
            return FreightRateSemantics::WeightKg;
        }

        return FreightRateSemantics::forNewRows();
    }

    /**
     * @return numeric-string
     */
    private function requireDecimal(mixed $value, string $field, int $scale): string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            throw ValidationException::withMessages([$field => 'Must be a number.']);
        }

        if ((float) $value < 0) {
            throw ValidationException::withMessages([$field => 'Must be nonnegative.']);
        }

        return number_format((float) $value, $scale, '.', '');
    }

    private function optionalMoney(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->requireDecimal($value, $field, 2);
    }

    private function optionalTrimmedString(mixed $value, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, $maxLength);
    }

    private function optionalClientReferenceNumber(mixed $value): ?string
    {
        $normalized = $this->optionalTrimmedString($value, 100);
        if ($normalized === null) {
            return null;
        }

        if (preg_match('/^[A-Za-z0-9\/\-]+$/', $normalized) !== 1) {
            throw ValidationException::withMessages([
                'client_reference_number' => 'Client Reference Number may contain letters, numbers, hyphens, and slashes only.',
            ]);
        }

        return $normalized;
    }

    private function normalizeFreightPaymentTerm(mixed $value, LrWorkflowContext $context): ?string
    {
        if ($context !== LrWorkflowContext::Partload) {
            return null;
        }

        if ($value === null || $value === '') {
            return PartloadFreightPaymentTerm::ToPay->value;
        }

        $term = PartloadFreightPaymentTerm::tryFrom((string) $value);
        if ($term === null) {
            throw ValidationException::withMessages([
                'freight_payment_term' => 'Freight payment term must be Paid, To Pay, TBB, or FOC.',
            ]);
        }

        return $term->value;
    }

    /**
     * PRD §14: an FOC booking carries zero freight, additional charges, and advance.
     *
     * @param  numeric-string  $freightTotal
     * @param  numeric-string  $additionalChargesTotal
     * @param  numeric-string  $lessAdvanceReceived
     */
    private function assertFocBookingChargesAreZero(
        ?string $freightPaymentTerm,
        string $freightTotal,
        string $additionalChargesTotal,
        string $lessAdvanceReceived,
    ): void {
        if ($freightPaymentTerm !== PartloadFreightPaymentTerm::Foc->value) {
            return;
        }

        $messages = [];

        if (bccomp($freightTotal, '0.00', 2) !== 0) {
            $messages['freight_total'] = 'FOC bookings must have zero freight.';
        }

        if (bccomp($additionalChargesTotal, '0.00', 2) !== 0) {
            $messages['additional_charges'] = 'FOC bookings must have zero additional charges.';
        }

        if (bccomp($lessAdvanceReceived, '0.00', 2) !== 0) {
            $messages['less_advance_received'] = 'FOC bookings must have zero advance.';
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     gst_liability_by: ?string,
     *     less_advance_received: numeric-string,
     *     advance_payment_mode: ?string
     * }
     */
    private function normalizeAdvanceAndGstLiability(array $payload): array
    {
        $gstLiability = $this->optionalTrimmedString($payload['gst_liability_by'] ?? null, 32);

        $rawAdvance = $payload['less_advance_received'] ?? 0;
        if ($rawAdvance === '') {
            $rawAdvance = 0;
        }
        if (! is_numeric($rawAdvance) || (float) $rawAdvance < 0) {
            throw ValidationException::withMessages([
                'less_advance_received' => 'Less advance received must be zero or a positive amount.',
            ]);
        }

        $advanceAmount = DecimalMoney::normalize($rawAdvance, 2);
        $rawMode = $this->optionalTrimmedString($payload['advance_payment_mode'] ?? null, 16);
        $normalizedMode = $rawMode !== null ? strtolower($rawMode) : null;

        if (bccomp($advanceAmount, '0.00', 2) === 1) {
            if ($normalizedMode === null || ! in_array($normalizedMode, ['cash', 'bank'], true)) {
                throw ValidationException::withMessages([
                    'advance_payment_mode' => 'Advance payment mode (Cash or Bank) is required when advance received is greater than zero.',
                ]);
            }
        } elseif ($normalizedMode !== null && ! in_array($normalizedMode, ['cash', 'bank'], true)) {
            throw ValidationException::withMessages([
                'advance_payment_mode' => 'Advance payment mode must be Cash or Bank.',
            ]);
        }

        return [
            'gst_liability_by' => $gstLiability,
            'less_advance_received' => $advanceAmount,
            'advance_payment_mode' => $normalizedMode,
        ];
    }

    /**
     * @param  list<array{description: string, amount: numeric-string}>  $charges
     * @return numeric-string
     */
    private function cartageAmountFromCharges(array $charges): string
    {
        $total = '0.00';
        foreach ($charges as $charge) {
            if (strtolower(trim($charge['description'])) === 'cartage') {
                $total = bcadd($total, DecimalMoney::normalize($charge['amount'], 2), 2);
            }
        }

        return $total;
    }

    /**
     * @param  list<array{description: string, amount: numeric-string}>  $charges
     */
    private function normalizeCartageType(mixed $rawType, array $charges): ?string
    {
        if (bccomp($this->cartageAmountFromCharges($charges), '0.00', 2) !== 1) {
            return null;
        }

        $type = is_string($rawType) ? ucfirst(strtolower(trim($rawType))) : null;
        if ($type === null || ! in_array($type, ['Cash', 'Due'], true)) {
            throw ValidationException::withMessages([
                'cartage_type' => 'Please select whether cartage is Cash or Due.',
            ]);
        }

        return $type;
    }

    /**
     * @param  list<array{description: string, amount: numeric-string}>  $charges
     */
    private function normalizeCartageAccountId(mixed $rawAccountId, mixed $rawType, array $charges): ?string
    {
        $type = $this->normalizeCartageType($rawType, $charges);
        if ($type === null) {
            return null;
        }

        $accountId = $this->optionalUuid($rawAccountId);
        if ($type === 'Due' && $accountId === null) {
            throw ValidationException::withMessages([
                'cartage_account_id' => 'Please select an account for due cartage.',
            ]);
        }

        return $type === 'Due' ? $accountId : null;
    }

    private function ensureTenantMatches(Company $company, Branch $branch): void
    {
        $tenant = TenantContextHolder::require();
        if ($tenant->companyId !== $company->id) {
            throw new LorryReceiptAuthorizationException('Tenant company context mismatch.');
        }

        if ($tenant->branchId !== null && $tenant->branchId !== $branch->id) {
            throw new LorryReceiptAuthorizationException('Tenant branch context mismatch.');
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
