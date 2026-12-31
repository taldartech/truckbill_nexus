<?php

namespace App\Domains\Enquiry;

use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Communications\CommunicationConsentService;
use App\Domains\Communications\CommunicationCreditService;
use App\Domains\Communications\CommunicationDispatchService;
use App\Domains\Communications\CommunicationProviderRegistry;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Consignment\Enums\FreightRateSemantics;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Freight\FreightCalculator;
use App\Domains\Enquiry\Enums\EnquiryStatus;
use App\Domains\Enquiry\Enums\QuotationSelectionStatus;
use App\Domains\Enquiry\Exceptions\EnquiryAuthorizationException;
use App\Domains\Enquiry\Exceptions\EnquiryConflictException;
use App\Domains\Enquiry\Exceptions\EnquiryDomainException;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\DriverType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\WhatsApp\WhatsAppDeliveryGate;
use App\Models\Branch;
use App\Models\CommunicationTemplate;
use App\Models\Company;
use App\Models\Enquiry;
use App\Models\EnquiryCommunicationLink;
use App\Models\EnquiryGoodsRow;
use App\Models\EnquiryQuotation;
use App\Models\EnquiryStatusHistory;
use App\Models\OwnerCatalogueItem;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Money\DecimalMoney;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Prefills, validates readiness, calculates financial summaries, and requests missing
 * transporter booking details after transporter finalization.
 */
final class EnquiryBookingDetailsService
{
    public const EVENT_PENDING_DETAILS_REQUESTED = 'enquiry.booking_details_requested';

    /** @var array<string, string> */
    public const TRANSPORTER_REQUESTABLE_FIELD_LABELS = [
        'truck_number' => 'Truck Number / Registration',
        'driver_name' => 'Driver Name',
        'driver_mobile' => 'Driver Mobile Number',
        'vehicle_rc' => 'Vehicle Registration (RC) Details',
        'reporting_eta' => 'Expected Vehicle Reporting Date & Time',
        'supporting_documents' => 'Applicable Driver / Vehicle Documents',
    ];

    public function __construct(
        private readonly FreightCalculator $freightCalculator = new FreightCalculator,
        private readonly LorryHireCalculationService $hireCalculations = new LorryHireCalculationService,
        private readonly LorryHireService $lorryHires = new LorryHireService,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly CommunicationDispatchService $dispatch = new CommunicationDispatchService,
        private readonly CommunicationConsentService $consent = new CommunicationConsentService,
        private readonly CommunicationCreditService $credits = new CommunicationCreditService,
        private readonly CommunicationProviderRegistry $providers = new CommunicationProviderRegistry,
        private readonly SubscriptionEntitlementGate $entitlementGate = new SubscriptionEntitlementGate,
    ) {}

    /**
     * Build prefilled booking details, readiness evaluation, and financial summary.
     * Returns null when no transporter has been finalized yet.
     *
     * @return array<string, mixed>|null
     */
    public function present(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        User $actor,
        bool $maySeeFreight,
    ): ?array {
        $this->assertEnquiryVisible($company, $branch, $enquiry);
        $enquiry->loadMissing([
            'customerParty',
            'consignorParty',
            'consigneeParty',
            'vehicleType',
            'goodsRows.goodsType',
            'goodsRows.packageType',
            'quotations.transporter',
        ]);

        $finalized = $this->finalizedQuotation($enquiry);
        if ($finalized === null) {
            return null;
        }

        $requireLorryHire = $this->requiresLorryHireAddon($company);
        $prefilled = $this->mergePrefilledDraft($company, $branch, $enquiry, $finalized);
        $readiness = $this->evaluateReadiness($company, $branch, $enquiry, $finalized, $prefilled, $requireLorryHire);
        $financialSummary = $this->computeFinancialSummary(
            company: $company,
            branch: $branch,
            actor: $actor,
            finalized: $finalized,
            draft: $prefilled,
            maySeeFreight: $maySeeFreight,
        );

        $tdsPercent = $financialSummary['tds_percent'] ?? null;
        if ($tdsPercent === null && $finalized->transporter !== null) {
            $tdsPreview = $this->lorryHires->tdsPreviewForPayee($finalized->transporter);
            $tdsPercent = $tdsPreview !== null
                ? DecimalMoney::normalize($tdsPreview['applicable_percent'], 3)
                : '0.000';
        }

        return [
            'visible' => true,
            'finalized_quotation_id' => $finalized->id,
            'finalized_quotation' => [
                'id' => $finalized->id,
                'transporter_party_id' => $finalized->transporter_party_id,
                'transporter_name' => $finalized->transporter->name ?? 'Transporter',
                'quoted_freight' => $maySeeFreight ? $finalized->quoted_freight : null,
                'agreed_freight' => $maySeeFreight ? ($finalized->agreed_freight ?? $finalized->quoted_freight) : null,
                'rate_basis' => (string) ($finalized->rate_basis ?? 'fixed_amount'),
                'rate_semantics' => $finalized->rate_semantics,
                'expected_delivery_duration' => $finalized->expected_delivery_duration,
            ],
            'finalized_transporter' => [
                'id' => $finalized->transporter_party_id,
                'name' => $finalized->transporter->name ?? 'Transporter',
                'mobile' => $finalized->transporter?->contact_number,
                'email' => $finalized->transporter?->email,
            ],
            'payee' => [
                'type' => 'agency',
                'party_id' => $finalized->transporter_party_id,
                'name' => $finalized->transporter->name ?? 'Transporter',
                'intended_payee_type' => 'agency',
                'intended_payee_party_id' => $finalized->transporter_party_id,
                'payee_name' => $finalized->transporter->name ?? 'Transporter',
            ],
            'tds_preview' => [
                'tds_percent' => $tdsPercent ?? '0.000',
                'basis' => 'pan',
                'exemption_applied' => false,
            ],
            'draft' => $this->redactDraftForViewer($prefilled, $maySeeFreight),
            'readiness' => $readiness,
            'financial_summary' => $financialSummary,
            'requires_lorry_hire' => $requireLorryHire,
            'pending_details_requested_at' => $enquiry->pending_details_requested_at?->toIso8601String(),
            'requestable_fields' => collect(self::TRANSPORTER_REQUESTABLE_FIELD_LABELS)
                ->map(fn (string $label, string $key): array => ['key' => $key, 'label' => $label])
                ->values()
                ->all(),
        ];
    }

    public function requiresLorryHireAddon(Company $company): bool
    {
        return app(CompanyCapabilityResolver::class)->allowsMutate($company, CompanyCapabilities::BROKER_LORRY_HIRE);
    }

    /**
     * Save operator-completed booking details and update readiness / lifecycle status.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function saveDraft(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        User $actor,
        array $payload,
        bool $maySeeFreight = true,
    ): array {
        $this->assertMutableEnquiry($company, $branch, $enquiry);

        $enquiry->loadMissing(['goodsRows', 'quotations.transporter', 'customerParty', 'consignorParty', 'consigneeParty']);
        $finalized = $this->finalizedQuotation($enquiry);
        if ($finalized === null) {
            throw new EnquiryConflictException('Finalize a transporter before entering booking details.');
        }

        $sanitized = $this->sanitizeIncomingDraft($company, $branch, $enquiry, $finalized, $actor, $payload, $maySeeFreight);
        $readiness = $this->evaluateReadiness($company, $branch, $enquiry, $finalized, $sanitized);

        $this->auditedTransaction->run(function () use ($company, $branch, $enquiry, $actor, $sanitized, $readiness): void {
            $this->withTenant($company, $branch, function () use ($company, $enquiry, $actor, $sanitized, $readiness): void {
                /** @var Enquiry $locked */
                $locked = Enquiry::query()->whereKey($enquiry->id)->lockForUpdate()->firstOrFail();
                $before = $locked->booking_details;
                $fromStatus = $locked->status;

                $updates = [
                    'booking_details' => $sanitized,
                ];

                if (filled($sanitized['billing_customer_party_id'] ?? null) && $locked->customer_party_id === null) {
                    $updates['customer_party_id'] = $sanitized['billing_customer_party_id'];
                }
                if (filled($sanitized['consignor_party_id'] ?? null) && $locked->consignor_party_id === null) {
                    $updates['consignor_party_id'] = $sanitized['consignor_party_id'];
                }
                if (filled($sanitized['consignee_party_id'] ?? null) && $locked->consignee_party_id === null) {
                    $updates['consignee_party_id'] = $sanitized['consignee_party_id'];
                }

                if (! $readiness['ready_for_conversion'] && $fromStatus === EnquiryStatus::Selected) {
                    $updates['status'] = EnquiryStatus::BookingDetailsPending;
                    EnquiryStatusHistory::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'enquiry_id' => $locked->id,
                        'from_status' => $fromStatus,
                        'to_status' => EnquiryStatus::BookingDetailsPending,
                        'actor_user_id' => $actor->id,
                        'remark' => 'Booking details saved with pending mandatory fields',
                        'changed_at' => now(),
                    ]);
                }

                $locked->forceFill($updates)->save();

                $this->audit->write(
                    AuditAction::Updated,
                    Enquiry::class,
                    $locked->id,
                    remark: 'Booking details updated',
                    before: ['booking_details' => $before],
                    after: ['booking_details' => $sanitized, 'ready_for_conversion' => $readiness['ready_for_conversion']],
                );
            });
        });

        return $this->present($company, $branch, $enquiry->fresh() ?? $enquiry, $actor, $maySeeFreight) ?? [];
    }

    /**
     * Send missing transporter-facing booking details request via Phase 9 communications.
     * Strictly omits customer freight and customer commercial terms.
     *
     * @param  array<string, mixed>  $payload
     */
    public function requestPendingDetails(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        User $actor,
        array $payload,
    ): EnquiryCommunicationLink {
        $this->assertMutableEnquiry($company, $branch, $enquiry);

        if ($company->deactivated_at !== null || $company->trashed()) {
            throw ValidationException::withMessages(['company' => 'Company is inactive and cannot send communications.']);
        }

        if (! $this->entitlementGate->allowsCreditConsumption($company)) {
            throw ValidationException::withMessages(['subscription' => 'Active subscription or trial is required to send pending details requests.']);
        }

        $enquiry->loadMissing(['quotations.transporter', 'fromCity', 'fromState', 'toCity', 'toState']);
        $finalized = $this->finalizedQuotation($enquiry);
        if ($finalized === null) {
            throw new EnquiryConflictException('Finalize a transporter before requesting pending booking details.');
        }

        $transporter = Party::query()
            ->visibleInBranch($company->id, $branch->id)
            ->whereKey($finalized->transporter_party_id)
            ->whereNull('deleted_at')
            ->first();

        if ($transporter === null) {
            throw ValidationException::withMessages(['transporter' => 'Finalized transporter is not accessible in this branch.']);
        }

        $channelRaw = (string) ($payload['channel'] ?? '');
        $channel = CommunicationChannel::tryFrom($channelRaw);
        if ($channel === null || ! in_array($channel, [
            CommunicationChannel::WhatsApp,
            CommunicationChannel::Sms,
            CommunicationChannel::Email,
        ], true)) {
            throw ValidationException::withMessages(['channel' => 'Select a valid communication channel (WhatsApp, SMS, or Email).']);
        }

        $rawFields = $payload['requested_fields'] ?? [];
        if (! is_array($rawFields) || $rawFields === []) {
            throw ValidationException::withMessages(['requested_fields' => 'Select at least one pending booking detail to request from the transporter.']);
        }

        $requestedFieldKeys = [];
        $requestedLabels = [];
        foreach (array_values(array_unique(array_map('strval', $rawFields))) as $key) {
            $clean = trim($key);
            if ($clean === '') {
                continue;
            }
            if (preg_match('/customer_freight|customer_rate|profit|billing_customer|invoice_amount/i', $clean) === 1) {
                throw ValidationException::withMessages(['requested_fields' => 'Confidential customer freight details cannot be requested from transporters.']);
            }
            $requestedFieldKeys[] = $clean;
            $requestedLabels[] = self::TRANSPORTER_REQUESTABLE_FIELD_LABELS[$clean] ?? $clean;
        }

        if ($requestedLabels === []) {
            throw ValidationException::withMessages(['requested_fields' => 'Select at least one valid detail to request.']);
        }

        $availability = $this->providers->channelAvailability($channel);
        if (! $availability['available']) {
            throw ValidationException::withMessages([
                'channel' => strtoupper($channel->value).' provider unavailable: '.($availability['reason'] ?? 'Not configured.'),
            ]);
        }

        if ($channel->isChargeable() && $this->credits->availableMicros($company, $channel) < 1) {
            throw ValidationException::withMessages([
                'channel' => 'Insufficient '.strtoupper($channel->value).' credits to send this request.',
            ]);
        }

        $destination = $channel === CommunicationChannel::Email
            ? $this->validEmail($transporter->email)
            : $this->validMobile($transporter->contact_number);

        if ($destination === null) {
            throw ValidationException::withMessages([
                'channel' => sprintf(
                    '%s does not have a valid %s contact detail.',
                    $transporter->name,
                    $channel === CommunicationChannel::Email ? 'email' : 'mobile number',
                ),
            ]);
        }

        if ($channel->isChargeable() && ! $this->consent->allowsExternalDelivery(
            $company,
            $channel,
            'party',
            $transporter->id,
            self::EVENT_PENDING_DETAILS_REQUESTED,
        )) {
            throw ValidationException::withMessages([
                'channel' => sprintf('%s has not granted %s communication consent.', $transporter->name, strtoupper($channel->value)),
            ]);
        }

        if ($channel === CommunicationChannel::WhatsApp) {
            $blocked = app(WhatsAppDeliveryGate::class)
                ->blockReason($company, $branch, self::EVENT_PENDING_DETAILS_REQUESTED, $destination, $actor);
            if ($blocked !== null) {
                throw ValidationException::withMessages(['channel' => $blocked['message']]);
            }
        }

        $route = trim(sprintf(
            '%s to %s',
            $enquiry->pickup_location ?: ($enquiry->fromCity->name ?? 'Origin'),
            $enquiry->delivery_location ?: ($enquiry->toCity->name ?? 'Destination'),
        ));

        $mayIncludeAgreedFreight = $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_VIEW_FREIGHT, $company, $branch)
            || (int) $actor->id === (int) $company->owner_user_id;

        $agreedFreightLabel = $mayIncludeAgreedFreight
            ? 'INR '.DecimalMoney::normalize((string) ($finalized->agreed_freight ?? $finalized->quoted_freight ?? '0'), 2)
            : 'As confirmed';

        $companyContact = trim(implode(' / ', array_filter([
            $branch->contact_phone ?? $company->contact_phone ?? null,
            $branch->contact_email ?? $company->contact_email ?? null,
        ])));

        $requestedSummary = implode(', ', $requestedLabels);
        $customMessage = isset($payload['message']) && trim((string) $payload['message']) !== ''
            ? trim((string) $payload['message'])
            : null;

        $templateId = null;
        if ($customMessage === null) {
            $requestedTemplate = isset($payload['template_id']) ? trim((string) $payload['template_id']) : '';
            if ($requestedTemplate !== '') {
                $validTemplate = CommunicationTemplate::query()
                    ->whereKey($requestedTemplate)
                    ->where('channel', $channel->value)
                    ->where('approval_status', 'approved')
                    ->where('is_active', true)
                    ->exists();
                $templateId = $validTemplate ? $requestedTemplate : null;
            } else {
                $templateId = CommunicationTemplate::query()
                    ->where('event_code', self::EVENT_PENDING_DETAILS_REQUESTED)
                    ->where('channel', $channel->value)
                    ->where('approval_status', 'approved')
                    ->where('is_active', true)
                    ->orderBy('language')
                    ->value('id');
            }
        }

        $enquiryLabel = $enquiry->enquiry_number ?? substr($enquiry->id, 0, 8);
        $fallbackSubject = sprintf('Booking Details Required: %s (%s)', $enquiryLabel, $route);
        $fallbackBody = $customMessage ?? sprintf(
            "%s (%s) — Enquiry %s (%s)\nAgreed Freight: %s\nPlease share pending vehicle/driver details: %s.\nContact: %s",
            $company->name,
            $branch->name,
            $enquiryLabel,
            $route,
            $agreedFreightLabel,
            $requestedSummary,
            $companyContact !== '' ? $companyContact : $company->name,
        );

        $variables = [
            'company_name' => $company->name,
            'branch_name' => $branch->name,
            'enquiry_number' => $enquiryLabel,
            'route' => $route,
            'agreed_freight' => $agreedFreightLabel,
            'requested_details' => $requestedSummary,
            'company_contact' => $companyContact !== '' ? $companyContact : $company->name,
        ];

        $commPayload = array_filter([
            'to_email' => $channel === CommunicationChannel::Email ? $destination : null,
            'to_mobile' => $channel !== CommunicationChannel::Email ? $destination : null,
            'to_whatsapp' => $channel === CommunicationChannel::WhatsApp ? $destination : null,
            'subject' => $fallbackSubject,
            'body' => $fallbackBody,
            'template_variables' => $variables,
        ], static fn (mixed $v): bool => $v !== null);

        $link = $this->auditedTransaction->run(function () use (
            $company,
            $branch,
            $enquiry,
            $transporter,
            $channel,
            $commPayload,
            $destination,
            $actor,
            $templateId,
            $requestedFieldKeys,
        ): EnquiryCommunicationLink {
            return $this->withTenant($company, $branch, function () use (
                $company,
                $branch,
                $enquiry,
                $transporter,
                $channel,
                $commPayload,
                $destination,
                $actor,
                $templateId,
                $requestedFieldKeys,
            ): EnquiryCommunicationLink {
                /** @var Enquiry $locked */
                $locked = Enquiry::query()->whereKey($enquiry->id)->lockForUpdate()->firstOrFail();

                $delivery = $this->dispatch->queue(
                    company: $company,
                    eventCode: self::EVENT_PENDING_DETAILS_REQUESTED,
                    channel: $channel,
                    payload: $commPayload,
                    recipientSnapshot: [
                        'subject_type' => 'party',
                        'subject_id' => $transporter->id,
                        'consent_subject_type' => 'party',
                        'consent_subject_id' => $transporter->id,
                        'document_subject_type' => 'enquiry',
                        'document_subject_id' => $locked->id,
                        'recipient_role' => 'transporter',
                        'recipient_name' => $transporter->name,
                        'recipient_contact' => $destination,
                        'sent_by' => $actor->id,
                    ],
                    templateId: $templateId,
                    dedupeKey: 'enq-pdet:'.$locked->id.':'.Str::uuid(),
                    creditMicros: $channel->isChargeable() ? 1 : 0,
                    actor: $actor,
                    branch: $branch,
                );

                $createdLink = EnquiryCommunicationLink::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'enquiry_id' => $locked->id,
                    'request_kind' => EnquiryCommunicationLink::KIND_PENDING_DETAILS_REQUEST,
                    'broadcast_request_id' => null,
                    'transporter_party_id' => $transporter->id,
                    'channel' => $channel->value,
                    'communication_delivery_request_id' => $delivery->id,
                    'requested_fields' => $requestedFieldKeys,
                    'message_preview' => $delivery->rendered_body ?? $commPayload['body'],
                    'actor_user_id' => $actor->id,
                    'requested_at' => now(),
                ]);

                $now = now();
                $fromStatus = $locked->status;
                $nextStatus = $fromStatus === EnquiryStatus::Selected
                    ? EnquiryStatus::BookingDetailsPending
                    : $fromStatus;

                $locked->forceFill([
                    'pending_details_requested_at' => $now,
                    'status' => $nextStatus,
                ])->save();

                if ($nextStatus !== $fromStatus) {
                    EnquiryStatusHistory::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'enquiry_id' => $locked->id,
                        'from_status' => $fromStatus,
                        'to_status' => $nextStatus,
                        'actor_user_id' => $actor->id,
                        'remark' => 'Pending booking details requested from transporter',
                        'changed_at' => $now,
                    ]);
                }

                $this->audit->write(
                    AuditAction::Created,
                    EnquiryCommunicationLink::class,
                    $createdLink->id,
                    remark: 'Pending booking details requested from transporter',
                    before: null,
                    after: [
                        'enquiry_id' => $locked->id,
                        'transporter_party_id' => $transporter->id,
                        'channel' => $channel->value,
                        'requested_fields' => $requestedFieldKeys,
                        'delivery_request_id' => $delivery->id,
                    ],
                );

                return $createdLink;
            });
        });

        return $link->fresh(['deliveryRequest.attempts', 'transporter']) ?? $link;
    }

    /**
     * Assert full booking readiness and return authoritative normalized Broker Bilty + Lorry Hire payloads.
     *
     * @param  array<string, mixed>|null  $overridePayload
     * @return array{
     *     draft: array<string, mixed>,
     *     finalized_quotation: EnquiryQuotation,
     *     lr_payload: array<string, mixed>,
     *     hire_goods_lines: list<array<string, mixed>>,
     *     tds_override_rate: ?string,
     *     tds_override_remark: ?string,
     *     lorry_hire_remarks: ?string
     * }
     */
    public function resolveValidatedBookingForConversion(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        User $actor,
        ?array $overridePayload = null,
    ): array {
        $enquiry->loadMissing([
            'customerParty',
            'consignorParty',
            'consigneeParty',
            'goodsRows.goodsType',
            'goodsRows.packageType',
            'quotations.transporter',
        ]);

        $finalized = $this->finalizedQuotation($enquiry);
        if ($finalized === null) {
            throw ValidationException::withMessages(['conversion' => 'A finalized transporter quotation is required before conversion.']);
        }

        if ($overridePayload !== null && $overridePayload !== []) {
            $maySeeFreight = $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_VIEW_FREIGHT, $company, $branch)
                || (int) $actor->id === (int) $company->owner_user_id;
            $draft = $this->sanitizeIncomingDraft($company, $branch, $enquiry, $finalized, $actor, $overridePayload, $maySeeFreight);
        } else {
            $draft = $this->mergePrefilledDraft($company, $branch, $enquiry, $finalized);
        }

        $requireLorryHire = $this->requiresLorryHireAddon($company);
        $readiness = $this->evaluateReadiness($company, $branch, $enquiry, $finalized, $draft, $requireLorryHire);
        if (! $readiness['ready_for_conversion']) {
            $actionLabel = $requireLorryHire ? 'creating Bilty & Lorry Hire' : 'creating Bilty';
            $errors = [];
            foreach ($readiness['missing_fields'] as $missing) {
                $errors[$missing['key']] = $missing['label'].' is required before '.$actionLabel.'.';
            }
            throw ValidationException::withMessages($errors);
        }

        $goodsRows = [];
        $hireGoodsLines = [];
        foreach ($draft['goods'] as $index => $row) {
            $goodsRows[] = [
                'goods_type_id' => $row['goods_type_id'],
                'package_type_id' => $row['package_type_id'] ?? null,
                'goods_description' => $row['goods_description'] ?? null,
                'package_count' => $row['package_count'] !== null && $row['package_count'] !== '' ? (string) $row['package_count'] : null,
                'actual_weight' => (string) $row['actual_weight'],
                'charged_weight' => (string) ($row['charged_weight'] ?? $row['actual_weight']),
                'freight_rate_type' => $row['freight_rate_type'],
                'rate_semantics' => $row['rate_semantics'],
                'freight_rate' => (string) $row['freight_rate'],
                'goods_value' => isset($row['goods_value']) && $row['goods_value'] !== '' ? (string) $row['goods_value'] : null,
            ];

            $hireLine = $draft['lorry_hire_goods_lines'][$index] ?? null;
            $hireGoodsLines[] = [
                'position' => $index,
                'rate_type' => is_array($hireLine) ? (string) ($hireLine['rate_type'] ?? FreightRateType::FixedAmount->value) : FreightRateType::FixedAmount->value,
                'rate' => is_array($hireLine) ? (string) ($hireLine['rate'] ?? '0.00') : '0.00',
            ];
        }

        $lrPayload = [
            'workflow_context' => 'broker',
            'lr_date' => $draft['lr_date'],
            'lr_number' => $draft['lr_number'] ?? null,
            'billing_customer_party_id' => $draft['billing_customer_party_id'],
            'consignor_party_id' => $draft['consignor_party_id'],
            'consignee_party_id' => $draft['consignee_party_id'],
            'vehicle_id' => $draft['vehicle_id'],
            'driver_party_id' => $draft['driver_party_id'] ?? null,
            'intended_payee_type' => 'agency',
            'intended_payee_party_id' => $finalized->transporter_party_id,
            'from_text' => $draft['from_text'] ?? $enquiry->pickup_location,
            'to_text' => $draft['to_text'] ?? $enquiry->delivery_location,
            'advance_amount' => $draft['advance_amount'] ?? null,
            'gst_liability' => $draft['gst_liability'] ?? null,
            'external_gr_number' => $draft['external_gr_number'] ?? null,
            'client_invoice_number' => $draft['client_invoice_number'] ?? null,
            'reference_by' => $draft['reference_by'] ?? null,
            'eway_bills' => $draft['eway_bills'] ?? [],
            'additional_charges' => $draft['additional_charges'] ?? [],
            'goods' => $goodsRows,
        ];

        return [
            'draft' => $draft,
            'finalized_quotation' => $finalized,
            'lr_payload' => $lrPayload,
            'hire_goods_lines' => $hireGoodsLines,
            'tds_override_rate' => $draft['tds_override_rate'] ?? null,
            'tds_override_remark' => $draft['tds_override_remark'] ?? null,
            'lorry_hire_remarks' => $draft['lorry_hire_remarks'] ?? $finalized->remarks,
        ];
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    public function evaluateReadiness(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        EnquiryQuotation $finalized,
        array $draft,
        ?bool $requireLorryHire = null,
    ): array {
        $requireLorryHire ??= $this->requiresLorryHireAddon($company);
        $missing = [];

        $billingCustomerId = $this->optionalUuid($draft['billing_customer_party_id'] ?? null);
        $consignorId = $this->optionalUuid($draft['consignor_party_id'] ?? null);
        $consigneeId = $this->optionalUuid($draft['consignee_party_id'] ?? null);

        if ($billingCustomerId === null || ! $this->hasVisiblePartyWithRole($company, $branch, $billingCustomerId, PartyRoleType::Customer)) {
            $missing[] = [
                'key' => 'billing_customer_party_id',
                'label' => 'Billing Customer (Customer Master)',
                'section' => 'customer_and_goods',
                'transporter_requestable' => false,
            ];
        }

        if ($consignorId === null || ! $this->hasVisiblePartyWithRole($company, $branch, $consignorId, PartyRoleType::Customer)) {
            $missing[] = [
                'key' => 'consignor_party_id',
                'label' => 'Consignor',
                'section' => 'customer_and_goods',
                'transporter_requestable' => false,
            ];
        }

        if ($consigneeId === null || ! $this->hasVisiblePartyWithRole($company, $branch, $consigneeId, PartyRoleType::Customer)) {
            $missing[] = [
                'key' => 'consignee_party_id',
                'label' => 'Consignee',
                'section' => 'customer_and_goods',
                'transporter_requestable' => false,
            ];
        }

        $goods = is_array($draft['goods'] ?? null) ? $draft['goods'] : [];
        if ($goods === []) {
            $missing[] = [
                'key' => 'goods',
                'label' => 'At least one Goods line',
                'section' => 'customer_and_goods',
                'transporter_requestable' => false,
            ];
        }

        $customerFreightTotal = '0.00';
        foreach ($goods as $idx => $row) {
            $prefix = 'goods.'.$idx;
            if (! is_array($row)) {
                continue;
            }
            if ($this->optionalUuid($row['goods_type_id'] ?? null) === null) {
                $missing[] = [
                    'key' => $prefix.'.goods_type_id',
                    'label' => 'Goods Type (Row '.($idx + 1).')',
                    'section' => 'customer_and_goods',
                    'transporter_requestable' => false,
                ];
            }
            $actual = $row['actual_weight'] ?? null;
            if ($actual === null || ! is_numeric($actual) || (float) $actual <= 0) {
                $missing[] = [
                    'key' => $prefix.'.actual_weight',
                    'label' => 'Actual Weight (Row '.($idx + 1).')',
                    'section' => 'customer_and_goods',
                    'transporter_requestable' => false,
                ];
            }
            $charged = $row['charged_weight'] ?? $actual;
            if ($charged === null || ! is_numeric($charged) || (float) $charged <= 0) {
                $missing[] = [
                    'key' => $prefix.'.charged_weight',
                    'label' => 'Charged Weight (Row '.($idx + 1).')',
                    'section' => 'customer_and_goods',
                    'transporter_requestable' => false,
                ];
            }

            $rateTypeRaw = (string) ($row['freight_rate_type'] ?? '');
            $rateType = FreightRateType::tryFrom($rateTypeRaw);
            if ($rateType === FreightRateType::PerPackageUnit) {
                $pkg = $row['package_count'] ?? null;
                if ($pkg === null || ! is_numeric($pkg) || (int) $pkg < 1) {
                    $missing[] = [
                        'key' => $prefix.'.package_count',
                        'label' => 'Units / Package Count (Row '.($idx + 1).')',
                        'section' => 'customer_and_goods',
                        'transporter_requestable' => false,
                    ];
                }
            }

            $custRate = $row['freight_rate'] ?? null;
            if ($rateType === null || $custRate === null || ! is_numeric($custRate) || bccomp(DecimalMoney::normalize((string) $custRate, 2), '0.00', 2) <= 0) {
                $missing[] = [
                    'key' => $prefix.'.freight_rate',
                    'label' => 'Customer Freight Rate (Row '.($idx + 1).')',
                    'section' => 'bilty_freight',
                    'transporter_requestable' => false,
                ];
            } elseif ($actual !== null && is_numeric($actual) && $charged !== null && is_numeric($charged)) {
                $semantics = FreightRateSemantics::tryFrom((string) ($row['rate_semantics'] ?? '')) ?? FreightRateSemantics::WeightMt;
                $lineFreight = DecimalMoney::normalize($this->freightCalculator->compute(
                    $rateType,
                    DecimalMoney::normalize((string) $custRate, 2),
                    packageCount: isset($row['package_count']) && is_numeric($row['package_count']) ? (string) (int) $row['package_count'] : null,
                    actualWeight: DecimalMoney::normalize((string) $actual, 3),
                    chargedWeight: DecimalMoney::normalize((string) $charged, 3),
                    semantics: $semantics,
                ), 2);
                $customerFreightTotal = bcadd($customerFreightTotal, $lineFreight, 2);
            }
        }

        if ($goods !== [] && bccomp($customerFreightTotal, '0.00', 2) <= 0) {
            $missing[] = [
                'key' => 'customer_freight_total',
                'label' => 'Customer Freight Amount',
                'section' => 'bilty_freight',
                'transporter_requestable' => false,
            ];
        }

        $vehicleId = $this->optionalUuid($draft['vehicle_id'] ?? null);
        if ($vehicleId === null || ! $this->isActiveMarketVehicle($company, $branch, $vehicleId)) {
            $missing[] = [
                'key' => 'vehicle_id',
                'label' => 'Market Vehicle / Truck Number',
                'section' => 'vehicle_and_driver',
                'transporter_requestable' => true,
            ];
        }

        if ($this->optionalUuid($draft['driver_party_id'] ?? null) === null) {
            // Driver is optional on Broker Bilty create; tracked as requestable pending info if absent.
            $driverSuggested = true;
        } else {
            $driverSuggested = false;
        }

        if ($requireLorryHire) {
            $hireLines = is_array($draft['lorry_hire_goods_lines'] ?? null) ? $draft['lorry_hire_goods_lines'] : [];
            $transporterFreightTotal = '0.00';
            foreach ($goods as $idx => $row) {
                $line = $hireLines[$idx] ?? null;
                $hireRateType = is_array($line) ? FreightRateType::tryFrom((string) ($line['rate_type'] ?? '')) : null;
                $hireRate = is_array($line) ? ($line['rate'] ?? null) : null;
                if ($hireRateType === null || $hireRate === null || ! is_numeric($hireRate) || bccomp(DecimalMoney::normalize((string) $hireRate, 2), '0.00', 2) < 0) {
                    $missing[] = [
                        'key' => 'lorry_hire_goods_lines.'.$idx.'.rate',
                        'label' => 'Transporter Hire Rate (Row '.($idx + 1).')',
                        'section' => 'lorry_hire_freight',
                        'transporter_requestable' => false,
                    ];

                    continue;
                }

                if (is_array($row) && is_numeric($row['actual_weight'] ?? null)) {
                    $hireFreightLine = DecimalMoney::normalize($this->hireCalculations->goodsLineFreight([
                        'rate_type' => $hireRateType,
                        'rate' => (string) $hireRate,
                        'package_count' => $row['package_count'] ?? null,
                        'actual_weight' => $row['actual_weight'],
                        'charged_weight' => $row['charged_weight'] ?? $row['actual_weight'],
                        'rate_semantics' => $row['rate_semantics'] ?? FreightRateSemantics::WeightMt->value,
                    ]), 2);
                    $transporterFreightTotal = bcadd($transporterFreightTotal, $hireFreightLine, 2);
                }
            }

            if (bccomp($transporterFreightTotal, '0.00', 2) <= 0) {
                $missing[] = [
                    'key' => 'transporter_freight_total',
                    'label' => 'Agreed Transporter Hire Freight',
                    'section' => 'lorry_hire_freight',
                    'transporter_requestable' => false,
                ];
            }

            if (! $this->hasVisiblePartyWithRole($company, $branch, $finalized->transporter_party_id, PartyRoleType::Transporter)) {
                $missing[] = [
                    'key' => 'finalized_transporter',
                    'label' => 'Active Finalized Transporter',
                    'section' => 'lorry_hire_freight',
                    'transporter_requestable' => false,
                ];
            }
        }

        $sectionKeys = $requireLorryHire
            ? ['customer_and_goods', 'vehicle_and_driver', 'bilty_freight', 'lorry_hire_freight']
            : ['customer_and_goods', 'vehicle_and_driver', 'bilty_freight'];
        $sections = [];
        foreach ($sectionKeys as $sec) {
            $secMissing = array_values(array_filter($missing, fn (array $m): bool => $m['section'] === $sec));
            $sections[$sec] = [
                'complete' => $secMissing === [],
                'status' => $secMissing === [] ? 'Complete' : 'Pending',
                'missing_count' => count($secMissing),
                'missing_labels' => array_map(fn (array $m): string => $m['label'], $secMissing),
            ];
        }

        $suggestedRequestFields = [];
        if ($vehicleId === null) {
            $suggestedRequestFields[] = 'truck_number';
            $suggestedRequestFields[] = 'vehicle_rc';
        }
        if ($driverSuggested) {
            $suggestedRequestFields[] = 'driver_name';
            $suggestedRequestFields[] = 'driver_mobile';
        }
        if ($suggestedRequestFields === []) {
            $suggestedRequestFields[] = 'reporting_eta';
        }

        return [
            'ready_for_conversion' => $missing === [],
            'sections' => $sections,
            'missing_fields' => $missing,
            'suggested_transporter_request_fields' => array_values(array_unique($suggestedRequestFields)),
        ];
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    private function computeFinancialSummary(
        Company $company,
        Branch $branch,
        User $actor,
        EnquiryQuotation $finalized,
        array $draft,
        bool $maySeeFreight,
    ): array {
        $customerFreight = '0.00';
        $goods = is_array($draft['goods'] ?? null) ? $draft['goods'] : [];
        $hireLines = is_array($draft['lorry_hire_goods_lines'] ?? null) ? $draft['lorry_hire_goods_lines'] : [];

        foreach ($goods as $row) {
            if (! is_array($row)) {
                continue;
            }
            $rateType = FreightRateType::tryFrom((string) ($row['freight_rate_type'] ?? ''));
            $rate = $row['freight_rate'] ?? null;
            $actual = $row['actual_weight'] ?? null;
            $charged = $row['charged_weight'] ?? $actual;
            if ($rateType !== null && $rate !== null && is_numeric($rate) && (float) $rate > 0
                && $actual !== null && is_numeric($actual) && (float) $actual > 0) {
                $semantics = FreightRateSemantics::tryFrom((string) ($row['rate_semantics'] ?? '')) ?? FreightRateSemantics::WeightMt;
                $customerFreightLine = DecimalMoney::normalize($this->freightCalculator->compute(
                    $rateType,
                    DecimalMoney::normalize((string) $rate, 2),
                    packageCount: isset($row['package_count']) && is_numeric($row['package_count']) ? (string) (int) $row['package_count'] : null,
                    actualWeight: DecimalMoney::normalize((string) $actual, 3),
                    chargedWeight: DecimalMoney::normalize((string) $charged, 3),
                    semantics: $semantics,
                ), 2);
                $customerFreight = bcadd($customerFreight, $customerFreightLine, 2);
            }
        }

        $additionalTotal = '0.00';
        foreach (is_array($draft['additional_charges'] ?? null) ? $draft['additional_charges'] : [] as $charge) {
            if (is_array($charge) && is_numeric($charge['amount'] ?? null)) {
                $additionalTotal = bcadd($additionalTotal, DecimalMoney::normalize((string) $charge['amount'], 2), 2);
            }
        }

        $transporterFreight = '0.00';
        foreach ($goods as $idx => $row) {
            $line = $hireLines[$idx] ?? null;
            $hireRateType = is_array($line) ? FreightRateType::tryFrom((string) ($line['rate_type'] ?? '')) : null;
            $hireRate = is_array($line) ? ($line['rate'] ?? null) : null;
            if ($hireRateType !== null && $hireRate !== null && is_numeric($hireRate) && (float) $hireRate > 0
                && is_array($row) && is_numeric($row['actual_weight'] ?? null)) {
                $hireFreightLine = DecimalMoney::normalize($this->hireCalculations->goodsLineFreight([
                    'rate_type' => $hireRateType,
                    'rate' => (string) $hireRate,
                    'package_count' => $row['package_count'] ?? null,
                    'actual_weight' => $row['actual_weight'],
                    'charged_weight' => $row['charged_weight'] ?? $row['actual_weight'],
                    'rate_semantics' => $row['rate_semantics'] ?? FreightRateSemantics::WeightMt->value,
                ]), 2);
                $transporterFreight = bcadd($transporterFreight, $hireFreightLine, 2);
            }
        }

        $tdsPercent = '0.000';
        $tdsExplanation = null;
        if ($finalized->transporter !== null) {
            $tdsPreview = $this->lorryHires->tdsPreviewForPayee($finalized->transporter);
            if ($tdsPreview !== null) {
                $tdsPercent = DecimalMoney::normalize($tdsPreview['applicable_percent'], 3);
                $tdsExplanation = $tdsPreview['explanation'];
            }
        }

        $allowOverride = $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_LORRY_HIRE_EDIT, $company, $branch)
            || (int) $actor->id === (int) $company->owner_user_id;
        if ($allowOverride && isset($draft['tds_override_rate']) && is_numeric($draft['tds_override_rate'])) {
            $tdsPercent = DecimalMoney::normalize((string) $draft['tds_override_rate'], 3);
        }

        $tdsAmount = $this->hireCalculations->tdsAmountFromFreight($transporterFreight, $tdsPercent);
        $netTransporterPayable = $this->hireCalculations->netPayable($transporterFreight, $tdsAmount, '0.00', collect());
        $totalCustomerReceivable = bcadd($customerFreight, $additionalTotal, 2);
        // Matches BrokerOperationalReportService::dispatch profit_loss = customerFreight - transporterFreight.
        $estimatedGrossProfit = bcsub($customerFreight, $transporterFreight, 2);

        if (! $maySeeFreight) {
            return [
                'visible' => false,
                'customer_freight_total' => null,
                'additional_charges_total' => null,
                'total_customer_receivable' => null,
                'transporter_freight_total' => null,
                'tds_percent' => null,
                'tds_amount' => null,
                'tds_explanation' => null,
                'net_transporter_payable' => null,
                'estimated_gross_profit' => null,
            ];
        }

        return [
            'visible' => true,
            'customer_freight_total' => $customerFreight,
            'additional_charges_total' => $additionalTotal,
            'total_customer_receivable' => $totalCustomerReceivable,
            'transporter_freight_total' => $transporterFreight,
            'tds_percent' => $tdsPercent,
            'tds_amount' => $tdsAmount,
            'tds_explanation' => $tdsExplanation,
            'net_transporter_payable' => $netTransporterPayable,
            'estimated_gross_profit' => $estimatedGrossProfit,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mergePrefilledDraft(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        EnquiryQuotation $finalized,
    ): array {
        $saved = is_array($enquiry->booking_details) ? $enquiry->booking_details : [];
        $today = CompanyBusinessClock::today($company);

        $defaultGoods = $enquiry->goodsRows->values()->map(function (EnquiryGoodsRow $row): array {
            return [
                'enquiry_goods_row_id' => $row->id,
                'goods_type_id' => $row->goods_type_id,
                'goods_type_name' => $row->goodsType?->name,
                'package_type_id' => $row->package_type_id,
                'goods_description' => $row->goods_description ?? $row->goodsType->name ?? '',
                'package_count' => $row->package_count !== null ? (string) (int) (float) $row->package_count : '',
                'actual_weight' => $row->actual_weight !== null ? DecimalMoney::normalize((string) $row->actual_weight, 3) : '',
                'charged_weight' => $row->charged_weight !== null
                    ? DecimalMoney::normalize((string) $row->charged_weight, 3)
                    : ($row->actual_weight !== null ? DecimalMoney::normalize((string) $row->actual_weight, 3) : ''),
                // Customer freight must NEVER be prefilled from transporter quotation (§37).
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'rate_semantics' => FreightRateSemantics::WeightMt->value,
                'freight_rate' => '',
                'goods_value' => '',
            ];
        })->all();

        $goods = is_array($saved['goods'] ?? null) && $saved['goods'] !== []
            ? array_values($saved['goods'])
            : $defaultGoods;

        $agreedAmount = DecimalMoney::normalize((string) ($finalized->agreed_freight ?? $finalized->quoted_freight ?? '0'), 2);
        $hireRateType = $this->mapQuotationRateBasisToFreightType($finalized->rate_basis);

        $defaultHireLines = [];
        foreach ($goods as $idx => $row) {
            $defaultRate = $hireRateType === FreightRateType::FixedAmount
                ? ($idx === 0 ? $agreedAmount : '0.00')
                : $agreedAmount;
            $defaultHireLines[] = [
                'rate_type' => $hireRateType->value,
                'rate' => $defaultRate,
            ];
        }

        $hireLines = is_array($saved['lorry_hire_goods_lines'] ?? null) && count($saved['lorry_hire_goods_lines']) === count($goods)
            ? array_values($saved['lorry_hire_goods_lines'])
            : $defaultHireLines;

        $vehicleId = $this->optionalUuid($saved['vehicle_id'] ?? null);
        $vehicleLabel = null;
        if ($vehicleId !== null) {
            $vehicle = Vehicle::query()->visibleInBranch($company->id, $branch->id)->whereKey($vehicleId)->first();
            $vehicleLabel = $vehicle?->registration_number;
        }

        $driverId = $this->optionalUuid($saved['driver_party_id'] ?? null);
        $driverLabel = null;
        if ($driverId !== null) {
            $driver = Party::query()->visibleInBranch($company->id, $branch->id)->whereKey($driverId)->first();
            $driverLabel = $driver !== null ? trim($driver->name.($driver->contact_number ? ' ('.$driver->contact_number.')' : '')) : null;
        }

        $billingCustomerId = $this->optionalUuid($saved['billing_customer_party_id'] ?? null) ?? $enquiry->customer_party_id;
        $consignorId = $this->optionalUuid($saved['consignor_party_id'] ?? null) ?? $enquiry->consignor_party_id;
        $consigneeId = $this->optionalUuid($saved['consignee_party_id'] ?? null) ?? $enquiry->consignee_party_id;

        $partyNames = Party::query()
            ->where('company_id', $company->id)
            ->whereIn('id', array_values(array_filter([$billingCustomerId, $consignorId, $consigneeId])))
            ->pluck('name', 'id');

        return [
            'lr_date' => is_string($saved['lr_date'] ?? null) && $saved['lr_date'] !== '' ? $saved['lr_date'] : $today,
            'lr_number' => $saved['lr_number'] ?? '',
            'billing_customer_party_id' => $billingCustomerId ?? '',
            'billing_customer_name' => $billingCustomerId !== null ? ($partyNames->get($billingCustomerId) ?? $enquiry->customerParty?->name) : null,
            'consignor_party_id' => $consignorId ?? '',
            'consignor_name' => $consignorId !== null ? ($partyNames->get($consignorId) ?? $enquiry->consignorParty?->name) : null,
            'consignee_party_id' => $consigneeId ?? '',
            'consignee_name' => $consigneeId !== null ? ($partyNames->get($consigneeId) ?? $enquiry->consigneeParty?->name) : null,
            'from_text' => $saved['from_text'] ?? $enquiry->pickup_location ?? '',
            'to_text' => $saved['to_text'] ?? $enquiry->delivery_location ?? '',
            'vehicle_id' => $vehicleId ?? '',
            'vehicle_label' => $vehicleLabel,
            'driver_party_id' => $driverId ?? '',
            'driver_label' => $driverLabel,
            'advance_amount' => $saved['advance_amount'] ?? '',
            'gst_liability' => $saved['gst_liability'] ?? 'consignor',
            'external_gr_number' => $saved['external_gr_number'] ?? '',
            'client_invoice_number' => $saved['client_invoice_number'] ?? '',
            'reference_by' => $saved['reference_by'] ?? '',
            'eway_bills' => is_array($saved['eway_bills'] ?? null) ? array_values($saved['eway_bills']) : [],
            'additional_charges' => is_array($saved['additional_charges'] ?? null) ? array_values($saved['additional_charges']) : [],
            'goods' => $goods,
            'lorry_hire_goods_lines' => $hireLines,
            'tds_override_rate' => $saved['tds_override_rate'] ?? '',
            'tds_override_remark' => $saved['tds_override_remark'] ?? '',
            'lorry_hire_remarks' => $saved['lorry_hire_remarks'] ?? ($finalized->remarks ?? ''),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sanitizeIncomingDraft(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        EnquiryQuotation $finalized,
        User $actor,
        array $payload,
        bool $maySeeFreight,
    ): array {
        $existing = $this->mergePrefilledDraft($company, $branch, $enquiry, $finalized);

        $billingCustomerId = $this->optionalUuid($payload['billing_customer_party_id'] ?? $existing['billing_customer_party_id']);
        if ($billingCustomerId !== null && ! $this->hasVisiblePartyWithRole($company, $branch, $billingCustomerId, PartyRoleType::Customer)) {
            throw ValidationException::withMessages(['billing_customer_party_id' => 'Selected Billing Customer must be an active Customer in this branch.']);
        }

        $consignorId = $this->optionalUuid($payload['consignor_party_id'] ?? $existing['consignor_party_id']);
        if ($consignorId !== null && ! $this->hasVisiblePartyWithRole($company, $branch, $consignorId, PartyRoleType::Customer)) {
            throw ValidationException::withMessages(['consignor_party_id' => 'Selected Consignor must have an active Customer role in this branch.']);
        }

        $consigneeId = $this->optionalUuid($payload['consignee_party_id'] ?? $existing['consignee_party_id']);
        if ($consigneeId !== null && ! $this->hasVisiblePartyWithRole($company, $branch, $consigneeId, PartyRoleType::Customer)) {
            throw ValidationException::withMessages(['consignee_party_id' => 'Selected Consignee must have an active Customer role in this branch.']);
        }

        $vehicleId = $this->optionalUuid($payload['vehicle_id'] ?? $existing['vehicle_id']);
        if ($vehicleId !== null && ! $this->isActiveMarketVehicle($company, $branch, $vehicleId)) {
            throw ValidationException::withMessages(['vehicle_id' => 'Selected Vehicle must be an active Market vehicle in this branch.']);
        }

        $driverId = $this->optionalUuid($payload['driver_party_id'] ?? $existing['driver_party_id']);
        if ($driverId !== null && ! $this->isActiveTemporaryDriver($company, $branch, $driverId)) {
            throw ValidationException::withMessages(['driver_party_id' => 'Selected Driver must be an active Temporary Driver in this branch.']);
        }

        $rawGoods = is_array($payload['goods'] ?? null) && $payload['goods'] !== []
            ? array_values($payload['goods'])
            : $existing['goods'];

        $goods = [];
        foreach ($rawGoods as $idx => $row) {
            if (! is_array($row)) {
                continue;
            }
            $prevRow = $existing['goods'][$idx] ?? [];
            $goodsTypeId = $this->optionalUuid($row['goods_type_id'] ?? ($prevRow['goods_type_id'] ?? null));
            if ($goodsTypeId !== null) {
                $validType = OwnerCatalogueItem::query()
                    ->whereKey($goodsTypeId)
                    ->where('owner_user_id', $company->owner_user_id)
                    ->where('catalogue_type', OwnerCatalogueType::GoodsType->value)
                    ->where('is_active', true)
                    ->exists();
                if (! $validType) {
                    throw ValidationException::withMessages(["goods.{$idx}.goods_type_id" => 'Goods type is invalid for this company.']);
                }
            }

            $packageTypeId = $this->optionalUuid($row['package_type_id'] ?? ($prevRow['package_type_id'] ?? null));
            if ($packageTypeId !== null) {
                $validPkg = OwnerCatalogueItem::query()
                    ->whereKey($packageTypeId)
                    ->where('owner_user_id', $company->owner_user_id)
                    ->where('catalogue_type', OwnerCatalogueType::PackageType->value)
                    ->where('is_active', true)
                    ->exists();
                if (! $validPkg) {
                    throw ValidationException::withMessages(["goods.{$idx}.package_type_id" => 'Package type is invalid for this company.']);
                }
            }

            $freightRateType = $maySeeFreight
                ? (string) ($row['freight_rate_type'] ?? ($prevRow['freight_rate_type'] ?? FreightRateType::FixedAmount->value))
                : (string) ($prevRow['freight_rate_type'] ?? FreightRateType::FixedAmount->value);
            $rateSemantics = (string) ($row['rate_semantics'] ?? ($prevRow['rate_semantics'] ?? FreightRateSemantics::WeightMt->value));
            $freightRate = $maySeeFreight
                ? (isset($row['freight_rate']) && trim((string) $row['freight_rate']) !== ''
                    ? DecimalMoney::normalize((string) $row['freight_rate'], 2)
                    : '')
                : (string) ($prevRow['freight_rate'] ?? '');

            $actual = isset($row['actual_weight']) && trim((string) $row['actual_weight']) !== ''
                ? DecimalMoney::normalize((string) $row['actual_weight'], 3)
                : '';
            $charged = isset($row['charged_weight']) && trim((string) $row['charged_weight']) !== ''
                ? DecimalMoney::normalize((string) $row['charged_weight'], 3)
                : $actual;

            $goods[] = [
                'enquiry_goods_row_id' => $row['enquiry_goods_row_id'] ?? ($prevRow['enquiry_goods_row_id'] ?? null),
                'goods_type_id' => $goodsTypeId,
                'package_type_id' => $packageTypeId,
                'goods_description' => trim((string) ($row['goods_description'] ?? '')),
                'package_count' => isset($row['package_count']) && trim((string) $row['package_count']) !== '' ? (string) (int) $row['package_count'] : '',
                'actual_weight' => $actual,
                'charged_weight' => $charged,
                'freight_rate_type' => $freightRateType,
                'rate_semantics' => $rateSemantics,
                'freight_rate' => $freightRate,
                'goods_value' => isset($row['goods_value']) && trim((string) $row['goods_value']) !== ''
                    ? DecimalMoney::normalize((string) $row['goods_value'], 2)
                    : '',
            ];
        }

        $rawHireLines = is_array($payload['lorry_hire_goods_lines'] ?? null) && $payload['lorry_hire_goods_lines'] !== []
            ? array_values($payload['lorry_hire_goods_lines'])
            : $existing['lorry_hire_goods_lines'];

        $hireLines = [];
        foreach ($goods as $idx => $ignored) {
            $line = $rawHireLines[$idx] ?? [];
            $prevLine = $existing['lorry_hire_goods_lines'][$idx] ?? [];
            $incomingRateType = is_array($line) ? ($line['rate_type'] ?? $line['freight_rate_type'] ?? null) : null;
            $incomingRate = is_array($line) ? ($line['rate'] ?? $line['freight_rate'] ?? null) : null;
            $hireLines[] = [
                'rate_type' => $maySeeFreight
                    ? (string) ($incomingRateType ?? ($prevLine['rate_type'] ?? FreightRateType::FixedAmount->value))
                    : (string) ($prevLine['rate_type'] ?? FreightRateType::FixedAmount->value),
                'rate' => $maySeeFreight
                    ? ($incomingRate !== null && trim((string) $incomingRate) !== ''
                        ? DecimalMoney::normalize((string) $incomingRate, 2)
                        : ($prevLine['rate'] ?? '0.00'))
                    : (string) ($prevLine['rate'] ?? '0.00'),
            ];
        }

        $additionalCharges = $maySeeFreight
            ? array_values(array_filter(array_map(static function (mixed $item): ?array {
                if (! is_array($item)) {
                    return null;
                }
                $desc = trim((string) ($item['description'] ?? $item['charge_type'] ?? ''));
                $amount = $item['amount'] ?? null;
                if ($desc === '' || ! is_numeric($amount) || (float) $amount <= 0) {
                    return null;
                }

                return [
                    'charge_type' => trim((string) ($item['charge_type'] ?? 'other')) ?: 'other',
                    'description' => $desc,
                    'amount' => DecimalMoney::normalize((string) $amount, 2),
                ];
            }, is_array($payload['additional_charges'] ?? null) ? $payload['additional_charges'] : $existing['additional_charges'])))
            : $existing['additional_charges'];

        $ewayBills = array_values(array_filter(array_map(static function (mixed $item): ?array {
            if (! is_array($item)) {
                return null;
            }
            $num = trim((string) ($item['ewb_number'] ?? $item['eway_bill_number'] ?? ''));
            if ($num === '') {
                return null;
            }

            return [
                'ewb_number' => $num,
                'ewb_date' => $item['ewb_date'] ?? ($item['eway_bill_date'] ?? null),
                'valid_until' => $item['valid_until'] ?? null,
            ];
        }, is_array($payload['eway_bills'] ?? null) ? $payload['eway_bills'] : $existing['eway_bills'])));

        $allowTdsOverride = $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_LORRY_HIRE_EDIT, $company, $branch)
            || (int) $actor->id === (int) $company->owner_user_id;

        $tdsOverrideRate = ($maySeeFreight && $allowTdsOverride && isset($payload['tds_override_rate']) && trim((string) $payload['tds_override_rate']) !== '')
            ? DecimalMoney::normalize((string) $payload['tds_override_rate'], 3)
            : ($existing['tds_override_rate'] ?? '');
        $tdsOverrideRemark = ($maySeeFreight && $allowTdsOverride && isset($payload['tds_override_remark']))
            ? trim((string) $payload['tds_override_remark'])
            : ($existing['tds_override_remark'] ?? '');

        return [
            'lr_date' => trim((string) ($payload['lr_date'] ?? $existing['lr_date'])),
            'lr_number' => trim((string) ($payload['lr_number'] ?? $existing['lr_number'] ?? '')),
            'billing_customer_party_id' => $billingCustomerId ?? '',
            'consignor_party_id' => $consignorId ?? '',
            'consignee_party_id' => $consigneeId ?? '',
            'from_text' => trim((string) ($payload['from_text'] ?? $existing['from_text'] ?? '')),
            'to_text' => trim((string) ($payload['to_text'] ?? $existing['to_text'] ?? '')),
            'vehicle_id' => $vehicleId ?? '',
            'driver_party_id' => $driverId ?? '',
            'advance_amount' => $maySeeFreight && isset($payload['advance_amount']) && trim((string) $payload['advance_amount']) !== ''
                ? DecimalMoney::normalize((string) $payload['advance_amount'], 2)
                : ($existing['advance_amount'] ?? ''),
            'gst_liability' => trim((string) ($payload['gst_liability'] ?? $existing['gst_liability'] ?? 'consignor')),
            'external_gr_number' => trim((string) ($payload['external_gr_number'] ?? $existing['external_gr_number'] ?? '')),
            'client_invoice_number' => trim((string) ($payload['client_invoice_number'] ?? $existing['client_invoice_number'] ?? '')),
            'reference_by' => trim((string) ($payload['reference_by'] ?? $existing['reference_by'] ?? '')),
            'eway_bills' => $ewayBills,
            'additional_charges' => $additionalCharges,
            'goods' => $goods,
            'lorry_hire_goods_lines' => $hireLines,
            'tds_override_rate' => $tdsOverrideRate,
            'tds_override_remark' => $tdsOverrideRemark,
            'lorry_hire_remarks' => trim((string) ($payload['lorry_hire_remarks'] ?? $existing['lorry_hire_remarks'] ?? '')),
        ];
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    private function redactDraftForViewer(array $draft, bool $maySeeFreight): array
    {
        if ($maySeeFreight) {
            return $draft;
        }

        $redacted = $draft;
        $redacted['advance_amount'] = null;
        $redacted['additional_charges'] = [];
        $redacted['tds_override_rate'] = null;
        $redacted['tds_override_remark'] = null;
        $redacted['goods'] = array_map(static function (array $row): array {
            $row['freight_rate'] = null;
            $row['goods_value'] = null;

            return $row;
        }, $draft['goods']);
        $redacted['lorry_hire_goods_lines'] = array_map(static function (array $row): array {
            $row['rate'] = null;

            return $row;
        }, $draft['lorry_hire_goods_lines']);

        return $redacted;
    }

    private function mapQuotationRateBasisToFreightType(?string $basis): FreightRateType
    {
        $clean = strtolower(trim((string) $basis));

        return match ($clean) {
            'per_charged_weight', 'per_mt', 'per_ton' => FreightRateType::PerChargedWeight,
            'per_actual_weight' => FreightRateType::PerActualWeight,
            'per_package_unit', 'per_unit', 'per_package' => FreightRateType::PerPackageUnit,
            default => FreightRateType::FixedAmount,
        };
    }

    private function finalizedQuotation(Enquiry $enquiry): ?EnquiryQuotation
    {
        return $enquiry->quotations
            ->first(fn (EnquiryQuotation $q): bool => $q->deleted_at === null && $q->selection_status === QuotationSelectionStatus::Preferred);
    }

    private function hasVisiblePartyWithRole(Company $company, Branch $branch, string $partyId, PartyRoleType $role): bool
    {
        $partyExists = Party::query()
            ->visibleInBranch($company->id, $branch->id)
            ->whereKey($partyId)
            ->whereNull('deleted_at')
            ->exists();

        if (! $partyExists) {
            return false;
        }

        return PartyRole::query()
            ->where('company_id', $company->id)
            ->where('party_id', $partyId)
            ->where('role', $role->value)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->exists();
    }

    private function isActiveMarketVehicle(Company $company, Branch $branch, string $vehicleId): bool
    {
        return Vehicle::query()
            ->visibleInBranch($company->id, $branch->id)
            ->whereKey($vehicleId)
            ->where('ownership', VehicleOwnership::Market->value)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();
    }

    private function isActiveTemporaryDriver(Company $company, Branch $branch, string $driverId): bool
    {
        return Party::query()
            ->visibleInBranch($company->id, $branch->id)
            ->whereKey($driverId)
            ->whereNull('deleted_at')
            ->whereHas('roles', function ($roles): void {
                $roles->where('role', PartyRoleType::Driver->value)
                    ->where('role_attributes->driver_type', DriverType::Temporary->value)
                    ->whereNull('deactivated_at')
                    ->whereNull('deleted_at');
            })
            ->exists();
    }

    private function validEmail(?string $email): ?string
    {
        $trimmed = trim((string) $email);

        return $trimmed !== '' && filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false ? $trimmed : null;
    }

    private function validMobile(?string $mobile): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $mobile) ?? '';

        return strlen($digits) >= 10 ? (string) $mobile : null;
    }

    private function optionalUuid(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $trimmed) === 1
            ? $trimmed
            : null;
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

    private function assertMutableEnquiry(Company $company, Branch $branch, Enquiry $enquiry): void
    {
        $this->assertEnquiryVisible($company, $branch, $enquiry);

        if ($enquiry->status->isClosed()) {
            throw new EnquiryDomainException('Enquiry cannot be modified in its current status.');
        }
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
