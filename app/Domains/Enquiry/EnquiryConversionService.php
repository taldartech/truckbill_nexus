<?php

namespace App\Domains\Enquiry;

use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\Consignment\Enums\FreightRateSemantics;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Enquiry\Enums\EnquiryStatus;
use App\Domains\Enquiry\Enums\QuotationSelectionStatus;
use App\Domains\Enquiry\Exceptions\EnquiryAuthorizationException;
use App\Domains\Enquiry\Exceptions\EnquiryConflictException;
use App\Domains\Enquiry\Exceptions\EnquiryDomainException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Enquiry;
use App\Models\EnquiryConversion;
use App\Models\EnquiryConversionLorryReceipt;
use App\Models\EnquiryQuotation;
use App\Models\EnquiryStatusHistory;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Money\DecimalMoney;
use App\Support\Outbox\OutboxWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Enquiry-to-Operations conversion.
 *
 * - Broker with Lorry Hire/Voucher add-on (ADR-016): atomically creates Bilty + Lorry Hire together
 *   using finalized Transporter Agency payee and separate Customer vs Transporter freight.
 * - Broker without that add-on: creates entitled Bilty only (no Hire / hire financials).
 * - Multi-vehicle Broker Option C allocation: pairs each created Broker Bilty with its Lorry Hire when entitled.
 * - OwnFleet / Partload workflows: preserved cleanly without forcing Lorry Hires.
 */
final class EnquiryConversionService
{
    public function __construct(
        private readonly LorryReceiptService $lorryReceipts,
        private readonly LorryHireService $lorryHires = new LorryHireService,
        private readonly ?EnquiryBookingDetailsService $bookingDetails = null,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly CoreModuleEntitlementResolver $entitlements = new CoreModuleEntitlementResolver,
        private readonly SubscriptionEntitlementGate $entitlementGate = new SubscriptionEntitlementGate,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly OutboxWriter $outbox = new OutboxWriter,
    ) {}

    private function bookingDetails(): EnquiryBookingDetailsService
    {
        return $this->bookingDetails ?? app(EnquiryBookingDetailsService::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(Company $company, Branch $branch, Enquiry $enquiry): array
    {
        $this->assertEnquiryVisible($company, $branch, $enquiry);
        $enquiry->loadMissing(['goodsRows', 'quotations']);

        $preferred = $this->preferredQuotation($enquiry);
        $n = max(1, (int) $enquiry->vehicle_quantity);
        $suggested = $this->suggestEqualVehicleAllocations($enquiry, $n);
        $freightPerVehicle = $this->splitFreightAcrossVehicles($preferred, $n);

        return [
            'enquiry_id' => $enquiry->id,
            'vehicle_quantity' => $n,
            'status' => $enquiry->status->value,
            'eligible' => $this->eligibilityErrors($enquiry, $preferred) === [],
            'eligibility_errors' => $this->eligibilityErrors($enquiry, $preferred),
            'preferred_quotation_id' => $preferred?->id,
            'suggested_vehicles' => $suggested,
            'freight_per_vehicle' => $freightPerVehicle,
            'reconciliation_totals' => $this->reconciliationTotals($enquiry, $suggested, $freightPerVehicle),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{conversion: EnquiryConversion, lorry_receipts: list<LorryReceipt>, lorry_hires: list<LorryHire>}
     */
    public function convert(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        User $actor,
        array $payload,
    ): array {
        $this->assertEnquiryVisible($company, $branch, $enquiry);

        $idempotencyKey = isset($payload['idempotency_key'])
            ? trim((string) $payload['idempotency_key'])
            : null;
        if ($idempotencyKey === '') {
            $idempotencyKey = null;
        }

        if ($idempotencyKey !== null) {
            $existing = EnquiryConversion::query()
                ->where('company_id', $company->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing !== null) {
                if ($existing->enquiry_id !== $enquiry->id) {
                    throw new EnquiryConflictException('Idempotency key has already been used for another enquiry.');
                }

                return [
                    'conversion' => $existing->load('lorryReceiptLinks'),
                    'lorry_receipts' => $this->lrsForConversion($existing),
                    'lorry_hires' => $this->hiresForConversion($existing),
                ];
            }
        }

        $rawContext = (string) ($payload['workflow_context'] ?? LrWorkflowContext::Broker->value);
        $workflowContext = LrWorkflowContext::tryFrom($rawContext);
        if ($workflowContext === null) {
            throw ValidationException::withMessages(['workflow_context' => 'Workflow context is required.']);
        }

        $this->assertConversionPermissions($actor, $company, $branch, $workflowContext);

        $enquiry->loadMissing(['goodsRows', 'quotations.transporter']);
        $preferred = $this->preferredQuotation($enquiry);
        $errors = $this->eligibilityErrors($enquiry, $preferred, $workflowContext);
        if ($errors !== []) {
            throw ValidationException::withMessages(['conversion' => implode(' ', $errors)]);
        }

        if ($workflowContext === LrWorkflowContext::Broker) {
            if ($this->brokerLorryHireEntitled($company)) {
                return $this->convertBroker($company, $branch, $enquiry, $actor, $payload, $idempotencyKey, $preferred);
            }

            return $this->convertBrokerBiltyOnly($company, $branch, $enquiry, $actor, $payload, $idempotencyKey, $preferred);
        }

        return $this->convertNonBroker($company, $branch, $enquiry, $actor, $payload, $workflowContext, $idempotencyKey);
    }

    /**
     * Broker base-plan conversion: creates entitled Bilty only (no Lorry Hire).
     *
     * @param  array<string, mixed>  $payload
     * @return array{conversion: EnquiryConversion, lorry_receipts: list<LorryReceipt>, lorry_hires: list<LorryHire>}
     */
    private function convertBrokerBiltyOnly(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        User $actor,
        array $payload,
        ?string $idempotencyKey,
        ?EnquiryQuotation $preferred,
    ): array {
        $this->assertBrokerEntitled($company);

        if ($preferred === null) {
            throw ValidationException::withMessages(['conversion' => 'A finalized transporter quotation is required before conversion.']);
        }

        $hasVehicleAllocations = isset($payload['vehicles'])
            && is_array($payload['vehicles'])
            && (int) $enquiry->vehicle_quantity > 1;

        if ($hasVehicleAllocations) {
            return $this->convertNonBroker(
                $company,
                $branch,
                $enquiry,
                $actor,
                $payload,
                LrWorkflowContext::Broker,
                $idempotencyKey,
            );
        }

        $overrideDraft = is_array($payload['booking_details'] ?? null) ? $payload['booking_details'] : null;
        $booking = $this->bookingDetails()->resolveValidatedBookingForConversion(
            $company,
            $branch,
            $enquiry,
            $actor,
            $overrideDraft,
        );

        $remark = trim((string) ($payload['remark'] ?? 'Enquiry converted to Bilty.'));
        if ($remark === '') {
            $remark = 'Enquiry converted to Bilty.';
        }

        return $this->auditedTransaction->run(function () use (
            $company,
            $branch,
            $enquiry,
            $actor,
            $booking,
            $idempotencyKey,
            $remark,
            $overrideDraft,
        ): array {
            return $this->withTenant($company, $branch, function () use (
                $company,
                $branch,
                $enquiry,
                $actor,
                $booking,
                $idempotencyKey,
                $remark,
                $overrideDraft,
            ): array {
                /** @var Enquiry $locked */
                $locked = Enquiry::query()->whereKey($enquiry->id)->lockForUpdate()->firstOrFail();

                if ($idempotencyKey !== null) {
                    $existingByKey = EnquiryConversion::query()
                        ->where('company_id', $company->id)
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();
                    if ($existingByKey !== null) {
                        return [
                            'conversion' => $existingByKey->load('lorryReceiptLinks'),
                            'lorry_receipts' => $this->lrsForConversion($existingByKey),
                            'lorry_hires' => $this->hiresForConversion($existingByKey),
                        ];
                    }
                }

                $this->assertNotAlreadyConverted($locked);

                $finalized = $booking['finalized_quotation'];
                $conversion = EnquiryConversion::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'enquiry_id' => $locked->id,
                    'workflow_context' => LrWorkflowContext::Broker->value,
                    'finalized_quotation_id' => $finalized->id,
                    'idempotency_key' => $idempotencyKey,
                    'converted_by_user_id' => $actor->id,
                    'converted_at' => now(),
                ]);

                $lr = $this->lorryReceipts->create($company, $branch, $actor, $booking['lr_payload']);

                EnquiryConversionLorryReceipt::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'enquiry_conversion_id' => $conversion->id,
                    'lorry_receipt_id' => $lr->id,
                    'lorry_hire_id' => null,
                    'position' => 1,
                ]);

                if ($overrideDraft !== null) {
                    $locked->forceFill(['booking_details' => $booking['draft']])->save();
                }

                $this->completeConversionLifecycle(
                    company: $company,
                    branch: $branch,
                    locked: $locked,
                    conversion: $conversion,
                    actor: $actor,
                    createdLrs: [$lr],
                    createdHires: [],
                    remark: $remark,
                );

                return [
                    'conversion' => $conversion->load('lorryReceiptLinks'),
                    'lorry_receipts' => [$lr],
                    'lorry_hires' => [],
                ];
            });
        });
    }

    /**
     * Broker combined conversion: validates full booking readiness,
     * creates Bilty + Lorry Hire atomically, links both records, and marks Enquiry Converted.
     *
     * @param  array<string, mixed>  $payload
     * @return array{conversion: EnquiryConversion, lorry_receipts: list<LorryReceipt>, lorry_hires: list<LorryHire>}
     */
    private function convertBroker(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        User $actor,
        array $payload,
        ?string $idempotencyKey,
        ?EnquiryQuotation $preferred,
    ): array {
        $this->assertBrokerEntitled($company);

        if ($preferred === null) {
            throw ValidationException::withMessages(['conversion' => 'A finalized transporter quotation is required before conversion.']);
        }

        $hasVehicleAllocations = isset($payload['vehicles'])
            && is_array($payload['vehicles'])
            && (int) $enquiry->vehicle_quantity > 1;

        if ($hasVehicleAllocations) {
            return $this->convertMultiVehicleBroker($company, $branch, $enquiry, $actor, $payload, $idempotencyKey, $preferred);
        }

        $overrideDraft = is_array($payload['booking_details'] ?? null) ? $payload['booking_details'] : null;
        $booking = $this->bookingDetails()->resolveValidatedBookingForConversion(
            $company,
            $branch,
            $enquiry,
            $actor,
            $overrideDraft,
        );

        $remark = trim((string) ($payload['remark'] ?? 'Enquiry converted to Bilty and Lorry Hire.'));
        if ($remark === '') {
            $remark = 'Enquiry converted to Bilty and Lorry Hire.';
        }

        return $this->auditedTransaction->run(function () use (
            $company,
            $branch,
            $enquiry,
            $actor,
            $booking,
            $idempotencyKey,
            $remark,
            $overrideDraft,
        ): array {
            return $this->withTenant($company, $branch, function () use (
                $company,
                $branch,
                $enquiry,
                $actor,
                $booking,
                $idempotencyKey,
                $remark,
                $overrideDraft,
            ): array {
                /** @var Enquiry $locked */
                $locked = Enquiry::query()->whereKey($enquiry->id)->lockForUpdate()->firstOrFail();

                if ($idempotencyKey !== null) {
                    $existingByKey = EnquiryConversion::query()
                        ->where('company_id', $company->id)
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();
                    if ($existingByKey !== null) {
                        return [
                            'conversion' => $existingByKey->load('lorryReceiptLinks'),
                            'lorry_receipts' => $this->lrsForConversion($existingByKey),
                            'lorry_hires' => $this->hiresForConversion($existingByKey),
                        ];
                    }
                }

                $this->assertNotAlreadyConverted($locked);

                $finalized = $booking['finalized_quotation'];
                $conversion = EnquiryConversion::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'enquiry_id' => $locked->id,
                    'workflow_context' => LrWorkflowContext::Broker->value,
                    'finalized_quotation_id' => $finalized->id,
                    'idempotency_key' => $idempotencyKey,
                    'converted_by_user_id' => $actor->id,
                    'converted_at' => now(),
                ]);

                $lr = $this->lorryReceipts->create($company, $branch, $actor, $booking['lr_payload']);
                $lr->loadMissing('goodsRows');

                $lrGoodsRows = $lr->goodsRows->sortBy('position')->values();
                $hireGoodsPayload = [];
                foreach ($booking['hire_goods_lines'] as $index => $line) {
                    $lrRow = $lrGoodsRows->get($index);
                    if ($lrRow === null) {
                        continue;
                    }
                    $hireGoodsPayload[] = [
                        'lr_goods_row_id' => $lrRow->id,
                        'rate_type' => $line['rate_type'],
                        'rate' => $line['rate'],
                    ];
                }

                $hire = $this->lorryHires->createFromLorryReceipt($lr, $actor, [
                    'goods_lines' => $hireGoodsPayload,
                    'tds_override_rate' => $booking['tds_override_rate'],
                    'tds_override_remark' => $booking['tds_override_remark'],
                    'remarks' => $booking['lorry_hire_remarks'],
                ]);

                EnquiryConversionLorryReceipt::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'enquiry_conversion_id' => $conversion->id,
                    'lorry_receipt_id' => $lr->id,
                    'lorry_hire_id' => $hire->id,
                    'position' => 1,
                ]);

                if ($overrideDraft !== null) {
                    $locked->forceFill(['booking_details' => $booking['draft']])->save();
                }

                $this->completeConversionLifecycle(
                    company: $company,
                    branch: $branch,
                    locked: $locked,
                    conversion: $conversion,
                    actor: $actor,
                    createdLrs: [$lr],
                    createdHires: [$hire],
                    remark: $remark,
                );

                return [
                    'conversion' => $conversion->load('lorryReceiptLinks'),
                    'lorry_receipts' => [$lr],
                    'lorry_hires' => [$hire],
                ];
            });
        });
    }

    /**
     * Multi-vehicle Option C Broker allocation: creates N paired Broker Bilties + N Lorry Hires atomically.
     *
     * @param  array<string, mixed>  $payload
     * @return array{conversion: EnquiryConversion, lorry_receipts: list<LorryReceipt>, lorry_hires: list<LorryHire>}
     */
    private function convertMultiVehicleBroker(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        User $actor,
        array $payload,
        ?string $idempotencyKey,
        EnquiryQuotation $preferred,
    ): array {
        $vehicles = $payload['vehicles'] ?? null;
        if (! is_array($vehicles) || count($vehicles) !== (int) $enquiry->vehicle_quantity) {
            throw ValidationException::withMessages([
                'vehicles' => 'Exactly '.$enquiry->vehicle_quantity.' arranged vehicle allocation(s) are required.',
            ]);
        }

        $this->assertAllocationsReconcile($enquiry, array_values($vehicles));

        $customerFreights = $this->resolveMultiVehicleCustomerFreights($payload, count($vehicles));
        $hireFreights = $this->splitTransporterAgreedAcrossVehicles($preferred, count($vehicles), $payload);
        $remark = trim((string) ($payload['remark'] ?? 'Enquiry converted to Bilties and Lorry Hires.'));

        return $this->auditedTransaction->run(function () use (
            $company,
            $branch,
            $enquiry,
            $actor,
            $vehicles,
            $preferred,
            $customerFreights,
            $hireFreights,
            $idempotencyKey,
            $remark,
            $payload,
        ): array {
            return $this->withTenant($company, $branch, function () use (
                $company,
                $branch,
                $enquiry,
                $actor,
                $vehicles,
                $preferred,
                $customerFreights,
                $hireFreights,
                $idempotencyKey,
                $remark,
                $payload,
            ): array {
                /** @var Enquiry $locked */
                $locked = Enquiry::query()->whereKey($enquiry->id)->lockForUpdate()->firstOrFail();
                $this->assertNotAlreadyConverted($locked);

                $conversion = EnquiryConversion::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'enquiry_id' => $locked->id,
                    'workflow_context' => LrWorkflowContext::Broker->value,
                    'finalized_quotation_id' => $preferred->id,
                    'idempotency_key' => $idempotencyKey,
                    'converted_by_user_id' => $actor->id,
                    'converted_at' => now(),
                ]);

                $lrPayloadBase = $this->baseLrPayload($locked, LrWorkflowContext::Broker, $payload, $preferred);
                $createdLrs = [];
                $createdHires = [];

                foreach (array_values($vehicles) as $index => $vehicleAlloc) {
                    $goods = $this->buildGoodsRowsForVehicle(
                        $locked,
                        $vehicleAlloc,
                        $customerFreights[$index] ?? '0.00',
                    );

                    $vehicleId = isset($vehicleAlloc['vehicle_id']) && is_string($vehicleAlloc['vehicle_id'])
                        ? $vehicleAlloc['vehicle_id']
                        : $lrPayloadBase['vehicle_id'];

                    $lr = $this->lorryReceipts->create($company, $branch, $actor, array_merge(
                        $lrPayloadBase,
                        [
                            'vehicle_id' => $vehicleId,
                            'goods' => $goods,
                        ],
                    ));
                    $lr->loadMissing('goodsRows');

                    $firstGoodsRow = $lr->goodsRows->sortBy('position')->first();
                    $hireLines = [];
                    if ($firstGoodsRow !== null) {
                        $hireLines[] = [
                            'lr_goods_row_id' => $firstGoodsRow->id,
                            'rate_type' => FreightRateType::FixedAmount->value,
                            'rate' => $hireFreights[$index] ?? '0.00',
                        ];
                    }

                    $hire = $this->lorryHires->createFromLorryReceipt($lr, $actor, [
                        'goods_lines' => $hireLines,
                        'remarks' => $preferred->remarks,
                    ]);

                    EnquiryConversionLorryReceipt::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'enquiry_conversion_id' => $conversion->id,
                        'lorry_receipt_id' => $lr->id,
                        'lorry_hire_id' => $hire->id,
                        'position' => $index + 1,
                    ]);

                    $createdLrs[] = $lr;
                    $createdHires[] = $hire;
                }

                $this->completeConversionLifecycle(
                    company: $company,
                    branch: $branch,
                    locked: $locked,
                    conversion: $conversion,
                    actor: $actor,
                    createdLrs: $createdLrs,
                    createdHires: $createdHires,
                    remark: $remark,
                );

                return [
                    'conversion' => $conversion->load('lorryReceiptLinks'),
                    'lorry_receipts' => $createdLrs,
                    'lorry_hires' => $createdHires,
                ];
            });
        });
    }

    /**
     * Preserved OwnFleet and Partload conversion path (Unified LR creation without forcing Lorry Hires).
     *
     * @param  array<string, mixed>  $payload
     * @return array{conversion: EnquiryConversion, lorry_receipts: list<LorryReceipt>, lorry_hires: list<LorryHire>}
     */
    private function convertNonBroker(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        User $actor,
        array $payload,
        LrWorkflowContext $workflowContext,
        ?string $idempotencyKey,
    ): array {
        $vehicles = $payload['vehicles'] ?? null;
        if (! is_array($vehicles) || count($vehicles) !== (int) $enquiry->vehicle_quantity) {
            throw ValidationException::withMessages([
                'vehicles' => 'Exactly '.$enquiry->vehicle_quantity.' arranged vehicle allocation(s) are required.',
            ]);
        }

        $this->assertAllocationsReconcile($enquiry, array_values($vehicles));

        $enquiry->loadMissing('quotations');
        $preferred = $this->preferredQuotation($enquiry);
        $freightPerVehicle = $this->splitFreightAcrossVehicles($preferred, count($vehicles));
        $remark = trim((string) ($payload['remark'] ?? 'Enquiry converted to Unified LR(s).'));

        return $this->auditedTransaction->run(function () use (
            $company,
            $branch,
            $enquiry,
            $actor,
            $vehicles,
            $workflowContext,
            $preferred,
            $freightPerVehicle,
            $idempotencyKey,
            $remark,
            $payload,
        ): array {
            return $this->withTenant($company, $branch, function () use (
                $company,
                $branch,
                $enquiry,
                $actor,
                $vehicles,
                $workflowContext,
                $preferred,
                $freightPerVehicle,
                $idempotencyKey,
                $remark,
                $payload,
            ): array {
                /** @var Enquiry $locked */
                $locked = Enquiry::query()->whereKey($enquiry->id)->lockForUpdate()->firstOrFail();
                $this->assertNotAlreadyConverted($locked);

                $conversion = EnquiryConversion::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'enquiry_id' => $locked->id,
                    'workflow_context' => $workflowContext->value,
                    'finalized_quotation_id' => $preferred?->id,
                    'idempotency_key' => $idempotencyKey,
                    'converted_by_user_id' => $actor->id,
                    'converted_at' => now(),
                ]);

                $lrPayloadBase = $this->baseLrPayload($locked, $workflowContext, $payload, $preferred);
                $createdLrs = [];

                foreach (array_values($vehicles) as $index => $vehicleAlloc) {
                    $goods = $this->buildGoodsRowsForVehicle(
                        $locked,
                        $vehicleAlloc,
                        $freightPerVehicle[$index] ?? '0.00',
                    );

                    $lr = $this->lorryReceipts->create($company, $branch, $actor, array_merge(
                        $lrPayloadBase,
                        ['goods' => $goods],
                    ));

                    EnquiryConversionLorryReceipt::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'enquiry_conversion_id' => $conversion->id,
                        'lorry_receipt_id' => $lr->id,
                        'lorry_hire_id' => null,
                        'position' => $index + 1,
                    ]);

                    $createdLrs[] = $lr;
                }

                $this->completeConversionLifecycle(
                    company: $company,
                    branch: $branch,
                    locked: $locked,
                    conversion: $conversion,
                    actor: $actor,
                    createdLrs: $createdLrs,
                    createdHires: [],
                    remark: $remark,
                );

                return [
                    'conversion' => $conversion->load('lorryReceiptLinks'),
                    'lorry_receipts' => $createdLrs,
                    'lorry_hires' => [],
                ];
            });
        });
    }

    /**
     * @param  list<LorryReceipt>  $createdLrs
     * @param  list<LorryHire>  $createdHires
     */
    private function completeConversionLifecycle(
        Company $company,
        Branch $branch,
        Enquiry $locked,
        EnquiryConversion $conversion,
        User $actor,
        array $createdLrs,
        array $createdHires,
        string $remark,
    ): void {
        foreach ($createdLrs as $index => $lr) {
            $this->outbox->enqueue(
                eventType: 'lr.created',
                payload: [
                    'lorry_receipt_id' => $lr->id,
                    'lr_number' => $lr->lr_number,
                    'lorry_hire_id' => $createdHires[$index]->id ?? null,
                    'hire_number' => $createdHires[$index]->hire_number ?? null,
                    'enquiry_id' => $locked->id,
                    'conversion_id' => $conversion->id,
                    'position' => $index + 1,
                ],
            );
        }

        $fromStatus = $locked->status;
        $locked->forceFill([
            'status' => EnquiryStatus::Converted,
            'converted_at' => now(),
        ])->save();

        EnquiryStatusHistory::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $company->id,
            'enquiry_id' => $locked->id,
            'from_status' => $fromStatus,
            'to_status' => EnquiryStatus::Converted,
            'actor_user_id' => $actor->id,
            'remark' => $remark,
            'changed_at' => now(),
        ]);

        $this->audit->write(
            AuditAction::Created,
            EnquiryConversion::class,
            $conversion->id,
            remark: $remark,
            before: null,
            after: [
                'enquiry_id' => $locked->id,
                'workflow_context' => $conversion->workflow_context,
                'lr_count' => count($createdLrs),
                'lorry_hire_count' => count($createdHires),
                'lr_ids' => array_map(fn (LorryReceipt $lr): string => $lr->id, $createdLrs),
                'lorry_hire_ids' => array_map(fn (LorryHire $hire): string => $hire->id, $createdHires),
            ],
        );

        $this->outbox->enqueue(
            eventType: 'enquiry.converted',
            payload: [
                'enquiry_id' => $locked->id,
                'conversion_id' => $conversion->id,
                'lr_ids' => collect($createdLrs)->pluck('id')->all(),
                'lorry_hire_ids' => collect($createdHires)->pluck('id')->all(),
                'vehicle_quantity' => $locked->vehicle_quantity,
            ],
        );

        $lrLabels = collect($createdLrs)->pluck('lr_number')->filter()->implode(', ');
        $hireLabels = collect($createdHires)->pluck('hire_number')->filter()->implode(', ');
        $docLabel = trim(implode(' & ', array_filter([
            $lrLabels !== '' ? 'Bilty '.$lrLabels : null,
            $hireLabels !== '' ? 'Lorry Hire '.$hireLabels : null,
        ]))) ?: 'Unified LR';

        DB::afterCommit(static function () use ($company, $branch, $locked, $docLabel, $actor): void {
            app(OperationalNotificationBridge::class)->enquiryConverted(
                $company,
                $branch,
                $locked,
                $docLabel,
                $actor,
            );
        });
    }

    private function assertConversionPermissions(
        User $actor,
        Company $company,
        Branch $branch,
        LrWorkflowContext $context,
    ): void {
        if ((int) $actor->id === (int) $company->owner_user_id) {
            return;
        }

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::ENQUIRY_CONVERT, $company, $branch)) {
            throw new EnquiryAuthorizationException('Not authorized to convert enquiries.');
        }

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_CREATE, $company, $branch)) {
            throw new EnquiryAuthorizationException('Not authorized to create Bilty / Lorry Receipts.');
        }

        if ($context === LrWorkflowContext::Broker
            && $this->brokerLorryHireEntitled($company)
            && ! $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_LORRY_HIRE_CREATE, $company, $branch)) {
            throw new EnquiryAuthorizationException('Not authorized to create Broker Lorry Hires.');
        }
    }

    private function assertBrokerEntitled(Company $company): void
    {
        try {
            $this->entitlementGate->assertBranchMutationAllowed($company);
        } catch (\Throwable $e) {
            throw new EnquiryAuthorizationException($e->getMessage(), previous: $e);
        }

        if (! $this->entitlements->isEntitled($company, SubscriptionModule::Broker)) {
            throw new EnquiryAuthorizationException('Broker subscription entitlement is required for Broker enquiry booking conversion.');
        }
    }

    private function brokerLorryHireEntitled(Company $company): bool
    {
        return app(CompanyCapabilityResolver::class)->allowsMutate($company, CompanyCapabilities::BROKER_LORRY_HIRE);
    }

    private function assertNotAlreadyConverted(Enquiry $locked): void
    {
        if ($locked->status === EnquiryStatus::Converted) {
            $conversion = EnquiryConversion::query()->where('enquiry_id', $locked->id)->first();
            if ($conversion !== null) {
                throw new EnquiryConflictException('Enquiry is already converted.');
            }
        }

        if (EnquiryConversion::query()->where('enquiry_id', $locked->id)->exists()) {
            throw new EnquiryConflictException('Enquiry is already converted.');
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function resolveMultiVehicleCustomerFreights(array $payload, int $n): array
    {
        $explicit = $payload['customer_freight_total'] ?? null;
        if (is_numeric($explicit) && bccomp($this->decimalMoney($explicit), '0.00', 2) > 0) {
            return $this->splitDecimalEvenly($this->decimalMoney($explicit), $n);
        }

        $vehicles = is_array($payload['vehicles'] ?? null) ? array_values($payload['vehicles']) : [];
        $parts = [];
        foreach ($vehicles as $v) {
            if (isset($v['customer_freight']) && is_numeric($v['customer_freight']) && (float) $v['customer_freight'] > 0) {
                $parts[] = $this->decimalMoney($v['customer_freight']);
            }
        }

        if (count($parts) === $n) {
            return $parts;
        }

        throw ValidationException::withMessages([
            'customer_freight_total' => 'Customer freight must be specified separately from transporter quotations.',
        ]);
    }

    /**
     * Allocate finalized transporter agreed freight across multi-vehicle conversion.
     *
     * When the quotation (or conversion payload) supplies explicit per-vehicle hire
     * amounts that reconcile to the finalized agreed total, those amounts are used.
     * Otherwise the total is split evenly — **Pending PO decision**
     * (`PO-P10-ENQ-MV-FREIGHT`): whether unequal commercial allocations are required
     * as a mandatory conversion input versus even split of a single agreed total.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function splitTransporterAgreedAcrossVehicles(EnquiryQuotation $preferred, int $n, array $payload = []): array
    {
        $agreed = $this->decimalMoney($preferred->agreed_freight ?? $preferred->quoted_freight);

        $vehicles = is_array($payload['vehicles'] ?? null) ? array_values($payload['vehicles']) : [];
        $explicit = [];
        foreach ($vehicles as $vehicleRow) {
            if (! is_array($vehicleRow)) {
                continue;
            }
            $hire = $vehicleRow['transporter_freight'] ?? $vehicleRow['hire_freight'] ?? null;
            if (is_numeric($hire) && bccomp($this->decimalMoney($hire), '0.00', 2) === 1) {
                $explicit[] = $this->decimalMoney($hire);
            }
        }

        if (count($explicit) === $n) {
            $sum = '0.00';
            foreach ($explicit as $part) {
                $sum = bcadd($sum, $part, 2);
            }
            if (bccomp($sum, $agreed, 2) === 0) {
                return $explicit;
            }

            throw ValidationException::withMessages([
                'vehicles' => "Per-vehicle transporter freight ({$sum}) must equal finalized agreed freight ({$agreed}).",
            ]);
        }

        return $this->splitDecimalEvenly($agreed, $n);
    }

    /**
     * @return list<string>
     */
    private function splitFreightAcrossVehicles(?EnquiryQuotation $preferred, int $n): array
    {
        if ($n < 1) {
            return [];
        }

        $total = $this->decimalMoney(null);
        if ($preferred !== null) {
            $total = bcadd(
                $this->decimalMoney($preferred->agreed_freight ?? $preferred->quoted_freight),
                $this->decimalMoney($preferred->extra_charges_amount),
                2,
            );
        }

        return $this->splitDecimalEvenly($total, $n);
    }

    /**
     * @return list<string>
     */
    private function splitDecimalEvenly(string $total, int $n): array
    {
        if ($n < 1) {
            return [];
        }

        $normalizedTotal = DecimalMoney::normalize($total, 2);
        if (bccomp($normalizedTotal, '0.00', 2) <= 0) {
            return array_fill(0, $n, '0.00');
        }

        $base = bcdiv($normalizedTotal, (string) $n, 2);
        $parts = array_fill(0, $n, $base);
        $allocated = bcmul($base, (string) $n, 2);
        $remainder = bcsub($normalizedTotal, $allocated, 2);
        if (bccomp($remainder, '0.00', 2) !== 0) {
            $parts[$n - 1] = bcadd($parts[$n - 1], $remainder, 2);
        }

        return array_values($parts);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function suggestEqualVehicleAllocations(Enquiry $enquiry, int $n): array
    {
        $vehicles = [];
        $goodsRows = $enquiry->goodsRows;

        for ($v = 0; $v < $n; $v++) {
            $goods = [];
            foreach ($goodsRows as $row) {
                $goods[] = [
                    'goods_row_id' => $row->id,
                    'position' => $row->position,
                    'package_count' => $this->splitDecimal($row->package_count, $n, $v),
                    'actual_weight' => $this->splitDecimal($row->actual_weight, $n, $v),
                    'charged_weight' => $this->splitDecimal($row->charged_weight, $n, $v),
                ];
            }
            $vehicles[] = ['position' => $v + 1, 'goods' => $goods];
        }

        return $vehicles;
    }

    private function splitDecimal(string|float|int|null $value, int $n, int $index): ?string
    {
        if ($value === null) {
            return null;
        }

        $total = $this->decimalQuantity($value);
        $base = bcdiv($total, (string) $n, 3);
        $allocated = bcmul($base, (string) $n, 3);
        $remainder = bcsub($total, $allocated, 3);

        if ($index === $n - 1 && bccomp($remainder, '0.000', 3) !== 0) {
            return bcadd($base, $remainder, 3);
        }

        return $base;
    }

    /**
     * @param  list<array<string, mixed>>  $vehicles
     */
    private function assertAllocationsReconcile(Enquiry $enquiry, array $vehicles): void
    {
        $expectedTotals = [];
        foreach ($enquiry->goodsRows as $row) {
            $expectedTotals[$row->id] = [
                'package_count' => $row->package_count !== null ? $this->decimalQuantity($row->package_count) : null,
                'actual_weight' => $row->actual_weight !== null ? $this->decimalQuantity($row->actual_weight) : null,
                'charged_weight' => $row->charged_weight !== null ? $this->decimalQuantity($row->charged_weight) : null,
            ];
        }

        $sums = [];
        foreach ($vehicles as $vehicle) {
            $goods = $vehicle['goods'] ?? null;
            if (! is_array($goods) || $goods === []) {
                throw ValidationException::withMessages(['vehicles' => 'Each vehicle allocation requires goods rows.']);
            }

            foreach ($goods as $row) {
                $rowId = (string) ($row['goods_row_id'] ?? '');
                if (! isset($expectedTotals[$rowId])) {
                    throw ValidationException::withMessages(['vehicles' => 'Goods allocation references an unknown enquiry goods row.']);
                }

                foreach (['package_count', 'actual_weight', 'charged_weight'] as $field) {
                    $val = $row[$field] ?? null;
                    if ($val === null || $val === '') {
                        continue;
                    }
                    if (! is_numeric($val) || (float) $val < 0) {
                        throw ValidationException::withMessages(['vehicles' => 'Allocated quantities must be nonnegative.']);
                    }
                    $sums[$rowId][$field] = bcadd(
                        $sums[$rowId][$field] ?? '0.000',
                        $this->decimalQuantity($val),
                        3,
                    );
                }
            }
        }

        foreach ($expectedTotals as $rowId => $expected) {
            foreach (['package_count', 'actual_weight', 'charged_weight'] as $field) {
                if ($expected[$field] === null) {
                    continue;
                }
                $actual = $sums[$rowId][$field] ?? '0.000';
                if (bccomp($this->decimalQuantity($actual), $expected[$field], 3) !== 0) {
                    throw ValidationException::withMessages([
                        'vehicles' => 'Goods '.$field.' allocations must reconcile to enquiry totals.',
                    ]);
                }
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $vehicles
     * @param  list<string>  $freightPerVehicle
     * @return array<string, mixed>
     */
    private function reconciliationTotals(Enquiry $enquiry, array $vehicles, array $freightPerVehicle): array
    {
        $chargedSum = '0.000';
        foreach ($vehicles as $vehicle) {
            foreach ($vehicle['goods'] as $row) {
                if ($row['charged_weight'] !== null) {
                    $chargedSum = bcadd($chargedSum, $this->decimalQuantity($row['charged_weight']), 3);
                }
            }
        }

        $freightSum = '0.00';
        foreach ($freightPerVehicle as $part) {
            $freightSum = bcadd($freightSum, $this->decimalMoney($part), 2);
        }

        return [
            'enquiry_vehicle_quantity' => $enquiry->vehicle_quantity,
            'allocated_vehicle_slots' => count($vehicles),
            'charged_weight_sum' => $chargedSum,
            'freight_sum' => $freightSum,
        ];
    }

    /**
     * @param  array<string, mixed>  $vehicleAlloc
     * @return list<array<string, mixed>>
     */
    private function buildGoodsRowsForVehicle(Enquiry $enquiry, array $vehicleAlloc, string $freightAmount): array
    {
        $goods = [];
        $goodsById = $enquiry->goodsRows->keyBy('id');

        foreach ($vehicleAlloc['goods'] as $allocIndex => $alloc) {
            $row = $goodsById->get((string) $alloc['goods_row_id']);
            if ($row === null) {
                continue;
            }

            $goods[] = [
                'goods_type_id' => $row->goods_type_id,
                'package_type_id' => $row->package_type_id,
                'goods_description' => $row->goods_description,
                'package_count' => $alloc['package_count'] ?? null,
                'actual_weight' => $alloc['actual_weight'] ?? null,
                'charged_weight' => $alloc['charged_weight'] ?? null,
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'rate_semantics' => FreightRateSemantics::forNewRows()->value,
                'freight_rate' => $allocIndex === 0 ? $freightAmount : '0',
            ];
        }

        if ($goods === []) {
            throw ValidationException::withMessages(['vehicles' => 'Each vehicle requires at least one goods allocation.']);
        }

        return $goods;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function baseLrPayload(
        Enquiry $enquiry,
        LrWorkflowContext $context,
        array $payload,
        ?EnquiryQuotation $preferred = null,
    ): array {
        $company = $enquiry->company()->first();

        $data = [
            'workflow_context' => $context->value,
            'number_mode' => 'auto',
            'lr_date' => CompanyBusinessClock::today($company),
        ];

        $customerPartyId = $payload['billing_customer_party_id'] ?? $enquiry->customer_party_id;
        $consignorPartyId = $payload['consignor_party_id'] ?? $enquiry->consignor_party_id ?? $customerPartyId;
        $consigneePartyId = $payload['consignee_party_id'] ?? $enquiry->consignee_party_id ?? $customerPartyId;

        if ($customerPartyId !== null) {
            $data['billing_customer_party_id'] = $customerPartyId;
            $data['consignor_party_id'] = $consignorPartyId;
            $data['consignee_party_id'] = $consigneePartyId;
        }

        if ($context === LrWorkflowContext::Broker) {
            $data['from_text'] = $enquiry->pickup_location;
            $data['to_text'] = $enquiry->delivery_location;
            $vehicleId = $payload['vehicle_id'] ?? null;
            if ($vehicleId === null) {
                throw ValidationException::withMessages(['vehicle_id' => 'Market vehicle is required for broker conversion.']);
            }
            $vehicle = Vehicle::query()
                ->where('company_id', $enquiry->company_id)
                ->whereKey((string) $vehicleId)
                ->whereNull('deleted_at')
                ->first();
            if ($vehicle === null) {
                throw ValidationException::withMessages(['vehicle_id' => 'Vehicle was not found.']);
            }
            $data['vehicle_id'] = $vehicle->id;

            $explicitPayeeType = is_string($payload['intended_payee_type'] ?? null)
                ? trim((string) $payload['intended_payee_type'])
                : '';

            if ($explicitPayeeType === 'owner') {
                $data['intended_payee_type'] = 'owner';
                $data['intended_payee_party_id'] = (is_string($payload['intended_payee_party_id'] ?? null) && $payload['intended_payee_party_id'] !== '')
                    ? $payload['intended_payee_party_id']
                    : $vehicle->owner_party_id;
            } else {
                // Default Broker conversion payee: Finalized Transporter as Agency Payee (§42).
                $data['intended_payee_type'] = $explicitPayeeType !== '' ? $explicitPayeeType : 'agency';
                $data['intended_payee_party_id'] = (is_string($payload['intended_payee_party_id'] ?? null) && $payload['intended_payee_party_id'] !== '')
                    ? $payload['intended_payee_party_id']
                    : $preferred?->transporter_party_id;
            }
        }

        if ($context === LrWorkflowContext::OwnFleet) {
            $vehicleId = $payload['vehicle_id'] ?? null;
            if ($vehicleId === null) {
                throw ValidationException::withMessages(['vehicle_id' => 'Own vehicle is required for OwnFleet conversion.']);
            }
            $data['vehicle_id'] = $vehicleId;
            $fromStation = $payload['from_station_id'] ?? null;
            $toStation = $payload['to_station_id'] ?? null;
            if ($fromStation === null || $toStation === null) {
                throw ValidationException::withMessages(['from_station_id' => 'Stations are required for OwnFleet conversion.']);
            }
            $data['from_station_id'] = $fromStation;
            $data['to_station_id'] = $toStation;
        }

        if ($context === LrWorkflowContext::Partload) {
            $fromStation = $payload['from_station_id'] ?? null;
            $toStation = $payload['to_station_id'] ?? null;
            if ($fromStation === null || $toStation === null) {
                throw ValidationException::withMessages(['from_station_id' => 'From and To stations are required for Partload conversion.']);
            }
            $data['from_station_id'] = $fromStation;
            $data['to_station_id'] = $toStation;
            $data['freight_payment_term'] = filled($payload['freight_payment_term'] ?? null)
                ? (string) $payload['freight_payment_term']
                : ($enquiry->customer_party_id !== null ? 'tbb' : 'to_pay');
        }

        return $data;
    }

    private function preferredQuotation(Enquiry $enquiry): ?EnquiryQuotation
    {
        return $enquiry->quotations
            ->first(fn (EnquiryQuotation $q): bool => $q->selection_status === QuotationSelectionStatus::Preferred
                && $q->deleted_at === null);
    }

    /**
     * @return list<string>
     */
    private function eligibilityErrors(
        Enquiry $enquiry,
        ?EnquiryQuotation $preferred,
        ?LrWorkflowContext $workflowContext = null,
    ): array {
        $errors = [];

        if ($enquiry->status === EnquiryStatus::Converted) {
            $errors[] = 'Enquiry is already converted.';
        }

        if (in_array($enquiry->status, [EnquiryStatus::Rejected, EnquiryStatus::Cancelled, EnquiryStatus::OnHold], true)) {
            $errors[] = 'Enquiry is not open for conversion.';
        }

        if ($enquiry->branch_id === null) {
            $errors[] = 'Enquiry must be assigned to a branch before conversion.';
        }

        $isOwnFleet = $workflowContext === LrWorkflowContext::OwnFleet;
        if (! $isOwnFleet && $preferred === null) {
            $errors[] = 'A finalized transporter quotation is required before conversion.';
        }

        if (! $isOwnFleet && ! in_array($enquiry->status, [EnquiryStatus::Selected, EnquiryStatus::BookingDetailsPending], true)) {
            $errors[] = 'A transporter must be finalized before conversion.';
        }

        return $errors;
    }

    private function assertEnquiryVisible(Company $company, Branch $branch, Enquiry $enquiry): void
    {
        if ($enquiry->company_id !== $company->id) {
            throw new EnquiryAuthorizationException('Enquiry does not belong to this company.');
        }

        if ($enquiry->branch_id !== null && $enquiry->branch_id !== $branch->id) {
            throw new EnquiryAuthorizationException('Enquiry does not belong to this branch.');
        }

        $this->ensureTenantMatches($company, $branch);
    }

    /**
     * @return list<LorryReceipt>
     */
    private function lrsForConversion(EnquiryConversion $conversion): array
    {
        $links = $conversion->lorryReceiptLinks()->orderBy('position')->get();
        $ids = $links->pluck('lorry_receipt_id')->all();

        return array_values(LorryReceipt::query()->whereIn('id', $ids)->get()->all());
    }

    /**
     * @return list<LorryHire>
     */
    private function hiresForConversion(EnquiryConversion $conversion): array
    {
        $links = $conversion->lorryReceiptLinks()->orderBy('position')->get();
        $ids = $links->pluck('lorry_hire_id')->filter()->all();
        if ($ids === []) {
            return [];
        }

        return array_values(LorryHire::query()->whereIn('id', $ids)->get()->all());
    }

    /**
     * @return numeric-string
     */
    private function decimalMoney(string|float|int|null $value): string
    {
        if ($value === null || $value === '') {
            return '0.00';
        }

        return number_format((float) $value, 2, '.', '');
    }

    /**
     * @return numeric-string
     */
    private function decimalQuantity(string|float|int|null $value): string
    {
        if ($value === null || $value === '') {
            return '0.000';
        }

        return number_format((float) $value, 3, '.', '');
    }

    private function ensureTenantMatches(Company $company, Branch $branch): void
    {
        if ($branch->company_id !== $company->id) {
            throw new EnquiryDomainException('Branch does not belong to company.');
        }

        $tenant = TenantContextHolder::require();
        if ($tenant->companyId !== $company->id
            || ($tenant->branchId !== null && $tenant->branchId !== $branch->id)) {
            throw new EnquiryAuthorizationException('Tenant context mismatch.');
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
