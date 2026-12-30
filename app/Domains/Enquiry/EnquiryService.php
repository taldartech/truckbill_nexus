<?php

namespace App\Domains\Enquiry;

use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\Company\BranchOperationalDependencyInspector;
use App\Domains\Company\Exceptions\CompanyDomainException;
use App\Domains\Enquiry\Enums\EnquirySource;
use App\Domains\Enquiry\Enums\EnquiryStatus;
use App\Domains\Enquiry\Exceptions\EnquiryAuthorizationException;
use App\Domains\Enquiry\Exceptions\EnquiryConflictException;
use App\Domains\Enquiry\Exceptions\EnquiryDomainException;
use App\Domains\Enquiry\Support\EnquiryIntakeSupport;
use App\Domains\Enquiry\Support\EnquiryPayloadFingerprint;
use App\Domains\Numbering\DocumentNumberAllocator;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Enquiry;
use App\Models\EnquiryExternalReference;
use App\Models\EnquiryGoodsRow;
use App\Models\EnquiryStatusHistory;
use App\Models\User;
use App\Rules\IndianMobileNumber;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Outbox\OutboxWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use App\Support\Weight\OperationalWeight;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Shared enquiry create/update orchestration for manual Branch and website intake.
 */
final class EnquiryService
{
    public function __construct(
        private readonly DocumentNumberAllocator $numbers = new DocumentNumberAllocator,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly OutboxWriter $outbox = new OutboxWriter,
        private readonly EnquiryIntakeSupport $intake = new EnquiryIntakeSupport,
        private readonly CompanyCapabilityResolver $capabilities = new CompanyCapabilityResolver,
        private readonly BranchOperationalDependencyInspector $operationalDependencies = new BranchOperationalDependencyInspector,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function createManual(Company $company, Branch $branch, User $actor, array $payload): Enquiry
    {
        if ($branch->company_id !== $company->id) {
            throw new EnquiryDomainException('Branch does not belong to company.');
        }

        $this->ensureTenantMatches($company, $branch);

        $normalized = $this->normalizeManualPayload($company, $payload);

        return $this->persistNewEnquiry(
            company: $company,
            branch: $branch,
            source: EnquirySource::Manual,
            actorUserId: $actor->id,
            normalized: $normalized,
            externalReference: null,
            fingerprint: null,
            correlationId: null,
        );
    }

    /**
     * Website intake: company from credential; branch always null; no Party auto-create.
     *
     * @param  array<string, mixed>  $payload
     * @return array{enquiry: Enquiry, created: bool}
     */
    public function createFromWebsite(
        Company $company,
        array $payload,
        ?string $correlationId = null,
        ?Branch $branch = null,
    ): array {
        if (! $this->capabilities->allowsRead($company, CompanyCapabilities::ENQUIRIES)) {
            throw new EnquiryAuthorizationException('Enquiries capability is not enabled for this company.');
        }

        if ($branch !== null && $branch->company_id !== $company->id) {
            throw new EnquiryDomainException('Receiving branch does not belong to company.');
        }

        $this->ensureTenantMatches($company, $branch);

        $normalized = $this->normalizeWebsitePayload($company, $payload, $branch);
        $externalReference = $normalized['external_reference'];
        $fingerprint = EnquiryPayloadFingerprint::hash($normalized);

        $existing = EnquiryExternalReference::query()
            ->where('company_id', $company->id)
            ->where('external_reference', $externalReference)
            ->first();

        if ($existing !== null) {
            if ($existing->request_fingerprint !== null
                && ! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                throw new EnquiryConflictException(
                    'External reference already exists for this company with a different payload.'
                );
            }

            /** @var Enquiry $enquiry */
            $enquiry = Enquiry::query()
                ->where('company_id', $company->id)
                ->whereKey($existing->enquiry_id)
                ->firstOrFail();

            return ['enquiry' => $enquiry, 'created' => false];
        }

        try {
            $enquiry = AuditWriter::usingSystemActor('enquiry-website-webhook', function () use (
                $company,
                $branch,
                $normalized,
                $externalReference,
                $fingerprint,
                $correlationId,
            ): Enquiry {
                return $this->persistNewEnquiry(
                    company: $company,
                    branch: $branch,
                    source: EnquirySource::Website,
                    actorUserId: null,
                    normalized: $normalized,
                    externalReference: $externalReference,
                    fingerprint: $fingerprint,
                    correlationId: $correlationId,
                );
            });
        } catch (UniqueConstraintViolationException $e) {
            $raced = EnquiryExternalReference::query()
                ->where('company_id', $company->id)
                ->where('external_reference', $externalReference)
                ->first();

            if ($raced === null) {
                throw $e;
            }

            if ($raced->request_fingerprint !== null
                && ! hash_equals((string) $raced->request_fingerprint, $fingerprint)) {
                throw new EnquiryConflictException(
                    'External reference already exists for this company with a different payload.',
                    previous: $e,
                );
            }

            /** @var Enquiry $enquiry */
            $enquiry = Enquiry::query()
                ->where('company_id', $company->id)
                ->whereKey($raced->enquiry_id)
                ->firstOrFail();

            return ['enquiry' => $enquiry, 'created' => false];
        }

        return ['enquiry' => $enquiry, 'created' => true];
    }

    /**
     * Narrow manual edit: header fields + goods replacement. No assignment/quotation/conversion.
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateManual(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        User $actor,
        array $payload,
        string $remark,
    ): Enquiry {
        if ($enquiry->company_id !== $company->id) {
            throw new EnquiryAuthorizationException('Enquiry does not belong to this company.');
        }

        if ($enquiry->branch_id !== $branch->id) {
            throw new EnquiryAuthorizationException('Enquiry does not belong to this branch.');
        }

        $this->ensureTenantMatches($company, $branch);

        $remark = trim($remark);
        if ($remark === '') {
            throw ValidationException::withMessages(['remark' => 'A remark is required for enquiry edits.']);
        }

        if (in_array($enquiry->status, [
            EnquiryStatus::Converted,
            EnquiryStatus::Rejected,
            EnquiryStatus::Cancelled,
        ], true)) {
            throw new EnquiryDomainException('Enquiry cannot be edited in its current status.');
        }

        $enquiry->loadMissing('goodsRows');

        $fromState = $payload['from_state_id'] ?? $enquiry->from_state_id;
        $fromCity = $payload['from_city_id'] ?? $enquiry->from_city_id;
        $toState = $payload['to_state_id'] ?? $enquiry->to_state_id;
        $toCity = $payload['to_city_id'] ?? $enquiry->to_city_id;

        if (($fromState === null || $fromCity === null || $toState === null || $toCity === null)
            && filled($enquiry->pickup_location)
            && filled($enquiry->delivery_location)
            && ! array_key_exists('from_state_id', $payload)
            && ! array_key_exists('to_state_id', $payload)) {
            $routePayload = [
                'party_name' => $payload['party_name'] ?? $enquiry->party_name,
                'customer_party_id' => $payload['customer_party_id'] ?? $enquiry->customer_party_id,
                'consignor_party_id' => $payload['consignor_party_id'] ?? $enquiry->consignor_party_id,
                'consignee_party_id' => $payload['consignee_party_id'] ?? $enquiry->consignee_party_id,
                'from_state_id' => $fromState,
                'from_city_id' => $fromCity,
                'to_state_id' => $toState,
                'to_city_id' => $toCity,
                'pickup_location' => $enquiry->pickup_location,
                'delivery_location' => $enquiry->delivery_location,
                'from_state' => $enquiry->pickup_location,
                'to_state' => $enquiry->delivery_location,
            ];
            $route = $this->intake->resolveWebsiteRoute($company, $routePayload);
            $customerId = isset($routePayload['customer_party_id']) && filled($routePayload['customer_party_id'])
                ? $this->intake->assertCustomerParty($company, (string) $routePayload['customer_party_id'])->id
                : null;
            $vehicle = $this->intake->resolveVehicleType($company, [
                'vehicle_type_id' => $payload['vehicle_type_id'] ?? $enquiry->vehicle_type_id,
            ], required: $enquiry->vehicle_type_id !== null);
            $goodsInput = array_key_exists('weight_mt', $payload) || array_key_exists('goods_type_id', $payload) || array_key_exists('goods', $payload)
                ? $this->intake->normalizeManualGoods($company, array_merge([
                    'goods_type_id' => $enquiry->goodsRows->first()?->goods_type_id,
                    'weight_mt' => $enquiry->goodsRows->first()?->actual_weight !== null
                        ? OperationalWeight::kgToMt((string) $enquiry->goodsRows->first()->actual_weight)
                        : null,
                ], $payload))
                : $enquiry->goodsRows->map(fn (EnquiryGoodsRow $row): array => [
                    'goods_type_id' => $row->goods_type_id,
                    'package_type_id' => $row->package_type_id,
                    'goods_description' => $row->goods_description,
                    'package_count' => $row->package_count,
                    'actual_weight' => $row->actual_weight,
                    'charged_weight' => $row->charged_weight,
                ])->all();
            $normalized = [
                'enquiry_date' => $this->normalizeDate($payload['enquiry_date'] ?? $this->dateToString($enquiry->enquiry_date), 'enquiry_date')
                    ?? CompanyBusinessClock::today($company),
                'party_name' => $routePayload['party_name'] ?? null,
                'customer_party_id' => $customerId,
                'consignor_party_id' => $enquiry->consignor_party_id,
                'consignee_party_id' => $enquiry->consignee_party_id,
                'from_state_id' => $route['from_state_id'],
                'from_city_id' => $route['from_city_id'],
                'to_state_id' => $route['to_state_id'],
                'to_city_id' => $route['to_city_id'],
                'pickup_location' => $route['pickup_location'],
                'delivery_location' => $route['delivery_location'],
                'vehicle_type_id' => $vehicle['vehicle_type_id'],
                'vehicle_quantity' => $this->normalizeVehicleQuantity($payload, defaultWhenMissing: $enquiry->vehicle_quantity),
                'expected_loading_date' => $this->normalizeDate(
                    $payload['pickup_date'] ?? $payload['expected_loading_date'] ?? $this->dateToString($enquiry->expected_loading_date),
                    'expected_loading_date',
                ),
                'instructions' => $this->optionalString($payload['remarks'] ?? $payload['notes'] ?? $payload['instructions'] ?? $enquiry->instructions),
                'special_requirements' => $this->optionalString($payload['special_requirements'] ?? $enquiry->special_requirements),
                'pending_master_resolution' => $enquiry->pending_master_resolution,
                'goods' => $goodsInput,
            ];
        } else {
            $normalized = $this->normalizeManualPayload($company, array_merge([
                'party_name' => $enquiry->party_name,
                'customer_party_id' => $enquiry->customer_party_id,
                'consignor_party_id' => $enquiry->consignor_party_id,
                'consignee_party_id' => $enquiry->consignee_party_id,
                'from_state_id' => $enquiry->from_state_id,
                'from_city_id' => $enquiry->from_city_id,
                'to_state_id' => $enquiry->to_state_id,
                'to_city_id' => $enquiry->to_city_id,
                'pickup_location' => $enquiry->pickup_location,
                'delivery_location' => $enquiry->delivery_location,
                'vehicle_type_id' => $enquiry->vehicle_type_id,
                'vehicle_quantity' => $enquiry->vehicle_quantity,
                'expected_loading_date' => $this->dateToString($enquiry->expected_loading_date),
                'instructions' => $enquiry->instructions,
                'special_requirements' => $enquiry->special_requirements,
                'enquiry_date' => $this->dateToString($enquiry->enquiry_date),
                'goods_type_id' => $enquiry->goodsRows->first()?->goods_type_id,
                'weight_mt' => $enquiry->goodsRows->first()?->actual_weight !== null
                    ? OperationalWeight::kgToMt((string) $enquiry->goodsRows->first()->actual_weight)
                    : null,
            ], $payload));
        }

        return $this->auditedTransaction->run(function () use ($company, $branch, $enquiry, $normalized, $remark): Enquiry {
            return $this->withTenant($company, $branch, function () use ($enquiry, $normalized, $remark): Enquiry {
                $before = $enquiry->fresh(['goodsRows'])?->toArray();

                $enquiry->forceFill([
                    'enquiry_date' => $normalized['enquiry_date'],
                    'party_name' => $normalized['party_name'],
                    'customer_party_id' => $normalized['customer_party_id'],
                    'consignor_party_id' => $normalized['consignor_party_id'],
                    'consignee_party_id' => $normalized['consignee_party_id'],
                    'from_state_id' => $normalized['from_state_id'],
                    'from_city_id' => $normalized['from_city_id'],
                    'to_state_id' => $normalized['to_state_id'],
                    'to_city_id' => $normalized['to_city_id'],
                    'pickup_location' => $normalized['pickup_location'],
                    'delivery_location' => $normalized['delivery_location'],
                    'vehicle_type_id' => $normalized['vehicle_type_id'],
                    'vehicle_quantity' => $normalized['vehicle_quantity'],
                    'expected_loading_date' => $normalized['expected_loading_date'],
                    'instructions' => $normalized['instructions'],
                    'special_requirements' => $normalized['special_requirements'],
                    'pending_master_resolution' => $normalized['pending_master_resolution'],
                ])->save();

                // Soft-delete prior goods rows (DEC-003). Active uniqueness is enforced by a
                // partial unique index on (enquiry_id, position) WHERE deleted_at IS NULL.
                EnquiryGoodsRow::query()
                    ->where('enquiry_id', $enquiry->id)
                    ->where('company_id', $enquiry->company_id)
                    ->delete();

                $this->persistGoodsRows($enquiry, $normalized['goods']);

                $fresh = $enquiry->fresh(['goodsRows']);

                $this->audit->write(
                    AuditAction::Updated,
                    Enquiry::class,
                    $enquiry->id,
                    remark: $remark,
                    before: $before,
                    after: $fresh?->toArray(),
                );

                return $fresh;
            });
        });
    }

    public function linkCustomer(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        User $actor,
        string $customerPartyId,
        ?string $remark = null,
    ): Enquiry {
        if ($enquiry->company_id !== $company->id) {
            throw new EnquiryAuthorizationException('Enquiry does not belong to this company.');
        }

        if ($enquiry->branch_id !== null && $enquiry->branch_id !== $branch->id) {
            throw new EnquiryAuthorizationException('Enquiry does not belong to this branch.');
        }

        $this->ensureTenantMatches($company, $branch);

        if ($enquiry->status->isClosed()) {
            throw new EnquiryDomainException('Closed enquiries cannot link a customer.');
        }

        $customer = $this->intake->assertCustomerParty($company, $customerPartyId, 'customer_party_id');

        return $this->auditedTransaction->run(function () use ($company, $branch, $enquiry, $actor, $customer, $remark): Enquiry {
            return $this->withTenant($company, $branch, function () use ($enquiry, $actor, $customer, $remark): Enquiry {
                $before = $enquiry->toArray();

                $bookingDetails = is_array($enquiry->booking_details) ? $enquiry->booking_details : [];
                $bookingDetails['billing_customer_party_id'] = $customer->id;

                $enquiry->forceFill([
                    'customer_party_id' => $customer->id,
                    'booking_details' => $bookingDetails,
                ])->save();

                $fresh = $enquiry->fresh(['goodsRows', 'customerParty']);

                $this->audit->write(
                    AuditAction::Updated,
                    Enquiry::class,
                    $enquiry->id,
                    remark: trim((string) ($remark ?? 'Customer Master linked to enquiry')) ?: 'Customer Master linked to enquiry',
                    before: $before,
                    after: ['customer_party_id' => $customer->id, 'actor_user_id' => $actor->id],
                );

                return $fresh;
            });
        });
    }

    public function changeStatus(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        User $actor,
        EnquiryStatus $targetStatus,
        string $remark,
    ): Enquiry {
        if ($enquiry->company_id !== $company->id) {
            throw new EnquiryAuthorizationException('Enquiry does not belong to this company.');
        }

        if ($enquiry->branch_id !== null && $enquiry->branch_id !== $branch->id) {
            throw new EnquiryAuthorizationException('Enquiry does not belong to this branch.');
        }

        $this->ensureTenantMatches($company, $branch);

        $remark = trim($remark);
        if ($remark === '') {
            throw ValidationException::withMessages(['remark' => 'A remark is required for status changes.']);
        }

        if ($enquiry->status === EnquiryStatus::Converted) {
            throw new EnquiryDomainException('Converted enquiries cannot change status.');
        }

        $allowedTargets = [
            EnquiryStatus::OnHold,
            EnquiryStatus::Cancelled,
            EnquiryStatus::Rejected,
            EnquiryStatus::New, // Reopen from OnHold -> auto-resolved lifecycle status
        ];

        if (! in_array($targetStatus, $allowedTargets, true)) {
            throw ValidationException::withMessages(['status' => 'Status cannot be manually forced to '.$targetStatus->label().'.']);
        }

        if ($targetStatus === EnquiryStatus::New && $enquiry->status !== EnquiryStatus::OnHold) {
            throw ValidationException::withMessages(['status' => 'Only On Hold enquiries can be reopened.']);
        }

        if ($enquiry->status->isClosed()) {
            throw new EnquiryDomainException('Closed enquiries cannot be updated.');
        }

        return $this->auditedTransaction->run(function () use ($company, $branch, $enquiry, $actor, $targetStatus, $remark): Enquiry {
            return $this->withTenant($company, $branch, function () use ($company, $branch, $enquiry, $actor, $targetStatus, $remark): Enquiry {
                /** @var Enquiry $locked */
                $locked = Enquiry::query()
                    ->whereKey($enquiry->id)
                    ->with(['quotations', 'communicationLinks', 'conversion'])
                    ->lockForUpdate()
                    ->firstOrFail();

                $fromStatus = $locked->status;
                $resolvedTarget = $targetStatus === EnquiryStatus::New
                    ? $this->resolveAutomaticLifecycleStatus($locked)
                    : $targetStatus;

                $locked->forceFill(['status' => $resolvedTarget])->save();

                EnquiryStatusHistory::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'enquiry_id' => $locked->id,
                    'from_status' => $fromStatus,
                    'to_status' => $resolvedTarget,
                    'actor_user_id' => $actor->id,
                    'remark' => $remark,
                    'changed_at' => now(),
                ]);

                $this->audit->write(
                    AuditAction::Updated,
                    Enquiry::class,
                    $locked->id,
                    remark: $remark,
                    before: ['status' => $fromStatus->value],
                    after: ['status' => $resolvedTarget->value],
                );

                if (in_array($resolvedTarget, [EnquiryStatus::Cancelled, EnquiryStatus::Rejected], true)) {
                    app(OperationalNotificationBridge::class)->enquiryClosed(
                        $company,
                        $branch,
                        $locked,
                        $resolvedTarget->label(),
                        $actor,
                    );
                }

                return $locked->fresh(['statusHistories', 'goodsRows']) ?? $locked;
            });
        });
    }

    public function resolveAutomaticLifecycleStatus(Enquiry $enquiry): EnquiryStatus
    {
        $enquiry->loadMissing(['conversion', 'quotations', 'communicationLinks']);

        if ($enquiry->conversion !== null || $enquiry->converted_at !== null) {
            return EnquiryStatus::Converted;
        }

        $hasFinalized = $enquiry->quotations->contains(
            fn ($q): bool => $q->deleted_at === null && $q->selection_status->value === 'preferred',
        );

        if ($hasFinalized) {
            return $enquiry->pending_details_requested_at !== null
                ? EnquiryStatus::BookingDetailsPending
                : EnquiryStatus::Selected;
        }

        if ($enquiry->quotations->whereNull('deleted_at')->isNotEmpty()) {
            return EnquiryStatus::QuotationsReceived;
        }

        if ($enquiry->communicationLinks->where('request_kind', 'quotation_request')->isNotEmpty()) {
            return EnquiryStatus::QuotationRequested;
        }

        return EnquiryStatus::New;
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    private function persistNewEnquiry(
        Company $company,
        ?Branch $branch,
        EnquirySource $source,
        ?int $actorUserId,
        array $normalized,
        ?string $externalReference,
        ?string $fingerprint,
        ?string $correlationId,
    ): Enquiry {
        return $this->auditedTransaction->run(function () use (
            $company,
            $branch,
            $source,
            $actorUserId,
            $normalized,
            $externalReference,
            $fingerprint,
            $correlationId,
        ): Enquiry {
            return $this->withTenant($company, $branch, function () use (
                $company,
                $branch,
                $source,
                $actorUserId,
                $normalized,
                $externalReference,
                $fingerprint,
                $correlationId,
            ): Enquiry {
                if ($branch !== null) {
                    try {
                        $this->operationalDependencies->lockAndAssertAcceptsNewOperations($branch);
                    } catch (CompanyDomainException $e) {
                        throw new EnquiryDomainException($e->getMessage(), previous: $e);
                    }
                }

                $allocation = $this->numbers->allocateNext(
                    companyId: $company->id,
                    documentType: DocumentNumberType::Enquiry,
                    scopeType: DocumentNumberScopeType::Company,
                    branchId: $branch?->id,
                    documentDate: isset($normalized['enquiry_date']) ? (string) $normalized['enquiry_date'] : null,
                );

                $enquiry = new Enquiry;
                $enquiry->forceFill([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $branch?->id,
                    'source' => $source,
                    'enquiry_number' => $allocation['number'],
                    'enquiry_date' => $normalized['enquiry_date'],
                    'party_name' => $normalized['party_name'] ?? null,
                    'customer_party_id' => $normalized['customer_party_id'] ?? null,
                    'consignor_party_id' => $normalized['consignor_party_id'] ?? null,
                    'consignee_party_id' => $normalized['consignee_party_id'] ?? null,
                    'from_state_id' => $normalized['from_state_id'] ?? null,
                    'from_city_id' => $normalized['from_city_id'] ?? null,
                    'to_state_id' => $normalized['to_state_id'] ?? null,
                    'to_city_id' => $normalized['to_city_id'] ?? null,
                    'external_customer_name' => $normalized['external_customer_name'] ?? null,
                    'external_customer_phone' => $normalized['external_customer_phone'] ?? null,
                    'external_customer_email' => $normalized['external_customer_email'] ?? null,
                    'external_business_name' => $normalized['external_business_name'] ?? null,
                    'external_contact_person_name' => $normalized['external_contact_person_name'] ?? null,
                    'pickup_location' => $normalized['pickup_location'],
                    'delivery_location' => $normalized['delivery_location'],
                    'vehicle_type_id' => $normalized['vehicle_type_id'],
                    'vehicle_quantity' => $normalized['vehicle_quantity'],
                    'expected_loading_date' => $normalized['expected_loading_date'],
                    'instructions' => $normalized['instructions'],
                    'special_requirements' => $normalized['special_requirements'] ?? null,
                    'pending_master_resolution' => $normalized['pending_master_resolution'] ?? null,
                    'assigned_user_id' => null,
                    'status' => EnquiryStatus::New,
                    'created_by_user_id' => $actorUserId,
                    'external_reference' => $externalReference,
                ]);
                $enquiry->save();

                $allocation['allocation']->forceFill([
                    'allocated_to_id' => $enquiry->id,
                    'allocated_to_type' => Enquiry::class,
                ])->save();

                $this->persistGoodsRows($enquiry, $normalized['goods']);

                EnquiryStatusHistory::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'enquiry_id' => $enquiry->id,
                    'from_status' => null,
                    'to_status' => EnquiryStatus::New,
                    'actor_user_id' => $actorUserId,
                    'remark' => 'Initial status',
                    'changed_at' => now(),
                ]);

                if ($externalReference !== null) {
                    EnquiryExternalReference::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'external_reference' => $externalReference,
                        'enquiry_id' => $enquiry->id,
                        'source' => $source->value,
                        'request_fingerprint' => $fingerprint,
                    ]);
                }

                $this->audit->write(
                    AuditAction::Created,
                    Enquiry::class,
                    $enquiry->id,
                    remark: $source === EnquirySource::Website
                        ? 'Website enquiry created'
                        : 'Manual enquiry created',
                    before: null,
                    after: [
                        'id' => $enquiry->id,
                        'enquiry_number' => $enquiry->enquiry_number,
                        'source' => $source->value,
                        'status' => EnquiryStatus::New->value,
                        'branch_id' => $branch?->id,
                        'external_reference' => $externalReference,
                    ],
                    correlationId: $correlationId,
                );

                $this->outbox->enqueue(
                    eventType: 'enquiry.created',
                    payload: [
                        'enquiry_id' => $enquiry->id,
                        'enquiry_number' => $enquiry->enquiry_number,
                        'source' => $source->value,
                        'status' => EnquiryStatus::New->value,
                        'branch_id' => $branch?->id,
                        'has_external_reference' => $externalReference !== null,
                    ],
                    correlationId: $correlationId,
                );

                $fresh = $enquiry->fresh(['goodsRows', 'statusHistories']) ?? $enquiry;
                $actor = $actorUserId !== null ? User::query()->find($actorUserId) : null;
                app(OperationalNotificationBridge::class)->enquiryCreated($company, $branch, $fresh, $actor);

                return $fresh;
            });
        });
    }

    /**
     * @param  list<array<string, mixed>>  $goods
     */
    private function persistGoodsRows(Enquiry $enquiry, array $goods): void
    {
        foreach ($goods as $index => $row) {
            EnquiryGoodsRow::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $enquiry->company_id,
                'enquiry_id' => $enquiry->id,
                'position' => $index + 1,
                'goods_type_id' => $row['goods_type_id'] ?? null,
                'package_type_id' => $row['package_type_id'] ?? null,
                'goods_description' => $row['goods_description'] ?? null,
                'package_count' => $row['package_count'] ?? null,
                'actual_weight' => $row['actual_weight'] ?? null,
                'charged_weight' => $row['charged_weight'] ?? null,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizeManualPayload(Company $company, array $payload): array
    {
        $route = $this->intake->resolveManualRouteAndParties($company, $payload);
        $vehicle = $this->intake->resolveVehicleType($company, $payload, required: true);
        $goods = $this->intake->normalizeManualGoods($company, $payload);

        $pickupDate = $this->normalizeDate(
            $payload['pickup_date'] ?? $payload['expected_loading_date'] ?? null,
            'expected_loading_date',
        );

        return [
            'enquiry_date' => $this->normalizeDate($payload['enquiry_date'] ?? null, 'enquiry_date')
                ?? CompanyBusinessClock::today($company),
            'party_name' => $route['party_name'],
            'customer_party_id' => $route['customer_party_id'],
            'consignor_party_id' => $route['consignor_party_id'],
            'consignee_party_id' => $route['consignee_party_id'],
            'from_state_id' => $route['from_state_id'],
            'from_city_id' => $route['from_city_id'],
            'to_state_id' => $route['to_state_id'],
            'to_city_id' => $route['to_city_id'],
            'external_customer_name' => null,
            'external_customer_phone' => null,
            'external_customer_email' => null,
            'external_business_name' => null,
            'external_contact_person_name' => null,
            'pickup_location' => $route['pickup_location'],
            'delivery_location' => $route['delivery_location'],
            'vehicle_type_id' => $vehicle['vehicle_type_id'],
            'vehicle_quantity' => $this->normalizeVehicleQuantity($payload, defaultWhenMissing: 1),
            'expected_loading_date' => $pickupDate,
            'instructions' => $this->optionalString($payload['remarks'] ?? $payload['notes'] ?? $payload['instructions'] ?? null),
            'special_requirements' => $this->optionalString($payload['special_requirements'] ?? null),
            'pending_master_resolution' => $vehicle['pending'] === [] ? null : $vehicle['pending'],
            'goods' => $goods,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizeWebsitePayload(Company $company, array $payload, ?Branch $branch = null): array
    {
        $externalReference = trim((string) ($payload['external_reference'] ?? ''));
        if ($externalReference === '') {
            throw ValidationException::withMessages(['external_reference' => 'External reference is required.']);
        }

        if (strlen($externalReference) > 128) {
            throw ValidationException::withMessages(['external_reference' => 'External reference is too long.']);
        }

        $vehicle = $this->intake->resolveVehicleType($company, $payload, required: false);
        $goodsPayload = $this->intake->resolveWebsiteGoods($company, $payload);
        $route = $this->intake->resolveWebsiteRoute($company, $payload);

        $pending = array_merge($vehicle['pending'], $goodsPayload['pending'], $route['pending']);
        $pending = $pending === [] ? null : $pending;

        $businessName = $this->optionalString($payload['business_name'] ?? null)
            ?? $this->optionalString($payload['customer_name'] ?? null);
        if ($businessName === null) {
            throw ValidationException::withMessages(['business_name' => 'Business or customer name is required.']);
        }

        $mobile = $this->optionalMobile($payload['contact_number'] ?? $payload['customer_phone'] ?? null);
        $email = $this->optionalEmail($payload['email'] ?? $payload['customer_email'] ?? null);
        $resolvedCustomerId = $this->intake->resolveExistingCustomerMaster(
            $company,
            $branch,
            $mobile,
            $email,
            $businessName,
        );

        return [
            'external_reference' => $externalReference,
            'enquiry_date' => CompanyBusinessClock::today($company),
            'party_name' => null,
            'customer_party_id' => $resolvedCustomerId,
            'consignor_party_id' => null,
            'consignee_party_id' => null,
            'from_state_id' => $route['from_state_id'],
            'from_city_id' => $route['from_city_id'],
            'to_state_id' => $route['to_state_id'],
            'to_city_id' => $route['to_city_id'],
            'external_customer_name' => $businessName,
            'external_customer_phone' => $mobile,
            'external_customer_email' => $email,
            'external_business_name' => $this->optionalString($payload['business_name'] ?? null) ?? $businessName,
            'external_contact_person_name' => $this->optionalString($payload['contact_person_name'] ?? null),
            'pickup_location' => $route['pickup_location'] ?? '',
            'delivery_location' => $route['delivery_location'] ?? '',
            'vehicle_type_id' => $vehicle['vehicle_type_id'],
            'vehicle_quantity' => $this->normalizeVehicleQuantity($payload, defaultWhenMissing: 1),
            'expected_loading_date' => $this->normalizeDate(
                $payload['pickup_date'] ?? $payload['expected_loading_date'] ?? null,
                'expected_loading_date',
            ),
            'instructions' => $this->optionalString($payload['remarks'] ?? $payload['notes'] ?? $payload['instructions'] ?? null),
            'special_requirements' => $this->optionalString($payload['special_requirements'] ?? null),
            'pending_master_resolution' => $pending,
            'goods' => $goodsPayload['goods'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function normalizeVehicleQuantity(array $payload, int $defaultWhenMissing = 1): int
    {
        if (array_key_exists('vehicle_types', $payload) && is_array($payload['vehicle_types'])) {
            throw ValidationException::withMessages(['vehicle_type' => 'Exactly one vehicle type is required; arrays are not accepted.']);
        }

        if (! array_key_exists('vehicle_quantity', $payload) || $payload['vehicle_quantity'] === null || $payload['vehicle_quantity'] === '') {
            return max(1, $defaultWhenMissing);
        }

        $quantity = $payload['vehicle_quantity'];
        if (! is_numeric($quantity) || (int) $quantity != $quantity) {
            throw ValidationException::withMessages(['vehicle_quantity' => 'Vehicle quantity must be an integer.']);
        }

        $quantity = (int) $quantity;
        if ($quantity < 1) {
            throw ValidationException::withMessages(['vehicle_quantity' => 'Vehicle quantity must be at least 1.']);
        }

        return $quantity;
    }

    private function optionalString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function optionalMobile(mixed $value): ?string
    {
        $raw = $this->optionalString($value);
        if ($raw === null) {
            return null;
        }

        $mobile = IndianMobileNumber::normalizeExternal($raw);
        if (! IndianMobileNumber::isValid($mobile)) {
            throw ValidationException::withMessages(['contact_number' => IndianMobileNumber::MESSAGE]);
        }

        return $mobile;
    }

    private function optionalEmail(mixed $value): ?string
    {
        $email = $this->optionalString($value);
        if ($email === null) {
            return null;
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['customer_email' => 'Customer email is invalid.']);
        }

        return $email;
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

    private function dateToString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return Carbon::parse((string) $value)->toDateString();
    }

    private function ensureTenantMatches(Company $company, ?Branch $branch): void
    {
        $tenant = TenantContextHolder::require();
        if ($tenant->companyId !== $company->id) {
            throw new EnquiryAuthorizationException('Tenant company context mismatch.');
        }

        if ($branch !== null && $tenant->branchId !== null && $tenant->branchId !== $branch->id) {
            throw new EnquiryAuthorizationException('Tenant branch context mismatch.');
        }
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function withTenant(Company $company, ?Branch $branch, callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::inject(new TenantContext(
            companyId: $company->id,
            branchId: $branch?->id,
            ownerId: (string) $company->owner_user_id,
            isInternal: false,
            isOwnerScope: $branch === null,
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
