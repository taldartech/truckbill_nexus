<?php

namespace App\Domains\Enquiry;

use App\Domains\Communications\CommunicationConsentService;
use App\Domains\Communications\CommunicationCreditService;
use App\Domains\Communications\CommunicationDispatchService;
use App\Domains\Communications\CommunicationProviderRegistry;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\Consignment\Enums\FreightRateSemantics;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Enquiry\Enums\BroadcastRequestStatus;
use App\Domains\Enquiry\Enums\EnquiryStatus;
use App\Domains\Enquiry\Enums\QuotationSelectionStatus;
use App\Domains\Enquiry\Exceptions\EnquiryAuthorizationException;
use App\Domains\Enquiry\Exceptions\EnquiryConflictException;
use App\Domains\Enquiry\Exceptions\EnquiryDomainException;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\WhatsApp\WhatsAppDeliveryGate;
use App\Models\Branch;
use App\Models\CommunicationTemplate;
use App\Models\Company;
use App\Models\Enquiry;
use App\Models\EnquiryCommunicationLink;
use App\Models\EnquiryQuotation;
use App\Models\EnquiryQuotationBroadcastRequest;
use App\Models\EnquiryQuotationBroadcastTarget;
use App\Models\EnquiryQuotationRevision;
use App\Models\EnquiryQuotationSelectionHistory;
use App\Models\EnquiryStatusHistory;
use App\Models\OwnerCatalogueItem;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Money\DecimalMoney;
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
 * Quotation requests via Phase 9 communications, manual quotation entry/revisions,
 * transporter finalization with negotiated freight, and pre-conversion transporter changes.
 */
final class EnquiryQuotationService
{
    public const EVENT_QUOTATION_REQUESTED = 'enquiry.quotation_requested';

    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly OutboxWriter $outbox = new OutboxWriter,
        private readonly CommunicationDispatchService $dispatch = new CommunicationDispatchService,
        private readonly CommunicationConsentService $consent = new CommunicationConsentService,
        private readonly CommunicationCreditService $credits = new CommunicationCreditService,
        private readonly CommunicationProviderRegistry $providers = new CommunicationProviderRegistry,
        private readonly CompanyCapabilityResolver $capabilities = new CompanyCapabilityResolver,
        private readonly SubscriptionEntitlementGate $entitlementGate = new SubscriptionEntitlementGate,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function create(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        User $actor,
        array $payload,
    ): EnquiryQuotation {
        $this->assertMutableEnquiry($company, $branch, $enquiry);

        $normalized = $this->normalizeQuotationPayload($company, $branch, $enquiry, $payload, forUpdate: false);

        $wasRequested = EnquiryCommunicationLink::query()
            ->where('company_id', $company->id)
            ->where('enquiry_id', $enquiry->id)
            ->where('transporter_party_id', $normalized['transporter_party_id'])
            ->where('request_kind', EnquiryCommunicationLink::KIND_QUOTATION_REQUEST)
            ->exists();

        $normalized['source'] = $wasRequested ? 'requested' : 'direct_manual';

        try {
            return $this->auditedTransaction->run(function () use ($company, $branch, $enquiry, $actor, $normalized): EnquiryQuotation {
                return $this->withTenant($company, $branch, function () use ($company, $branch, $enquiry, $actor, $normalized): EnquiryQuotation {
                    $quote = EnquiryQuotation::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'enquiry_id' => $enquiry->id,
                        ...$normalized,
                        'selection_status' => QuotationSelectionStatus::Pending,
                        'revision_count' => 0,
                    ]);

                    $this->transitionToQuotationsReceived($company, $enquiry, $actor);

                    $this->audit->write(
                        AuditAction::Created,
                        EnquiryQuotation::class,
                        $quote->id,
                        remark: $normalized['source'] === 'requested'
                            ? 'Enquiry quotation recorded from transporter response'
                            : 'Enquiry quotation recorded directly without prior request',
                        before: null,
                        after: $quote->toArray(),
                    );

                    $fresh = $quote->fresh(['transporter', 'vehicleType']) ?? $quote;
                    app(OperationalNotificationBridge::class)->enquiryQuotationGenerated($company, $branch, $enquiry, $fresh, $actor);

                    return $fresh;
                });
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new EnquiryConflictException(
                'A quotation for this transporter already exists on the enquiry.',
                previous: $e,
            );
        }
    }

    /**
     * Revise a recorded quotation before finalization, retaining full revision & audit history.
     *
     * @param  array<string, mixed>  $payload
     */
    public function update(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        EnquiryQuotation $quotation,
        User $actor,
        array $payload,
        string $remark,
    ): EnquiryQuotation {
        $this->assertMutableEnquiry($company, $branch, $enquiry);

        if ($quotation->company_id !== $company->id || $quotation->enquiry_id !== $enquiry->id) {
            throw new EnquiryAuthorizationException('Quotation does not belong to this enquiry.');
        }

        if ($quotation->selection_status === QuotationSelectionStatus::Preferred) {
            throw new EnquiryConflictException(
                'Finalized quotation cannot be revised directly. Change the finalized transporter or update booking details instead.',
            );
        }

        $remark = trim($remark);
        if ($remark === '') {
            throw ValidationException::withMessages(['remark' => 'A remark is required when revising quotations.']);
        }

        $normalized = $this->normalizeQuotationPayload($company, $branch, $enquiry, $payload, forUpdate: true);

        return $this->auditedTransaction->run(function () use (
            $company,
            $branch,
            $enquiry,
            $quotation,
            $actor,
            $normalized,
            $remark,
        ): EnquiryQuotation {
            return $this->withTenant($company, $branch, function () use ($company, $enquiry, $quotation, $actor, $normalized, $remark): EnquiryQuotation {
                $before = $this->quotationSnapshot($quotation);
                $nextRevision = ((int) $quotation->revision_count) + 1;

                $quotation->forceFill([
                    ...$normalized,
                    'revision_count' => $nextRevision,
                ])->save();

                $fresh = $quotation->fresh(['transporter', 'vehicleType']) ?? $quotation;
                $after = $this->quotationSnapshot($fresh);

                EnquiryQuotationRevision::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'enquiry_id' => $enquiry->id,
                    'quotation_id' => $fresh->id,
                    'revision_number' => $nextRevision,
                    'previous_snapshot' => $before,
                    'new_snapshot' => $after,
                    'remark' => $remark,
                    'actor_user_id' => $actor->id,
                    'revised_at' => now(),
                ]);

                $this->audit->write(
                    AuditAction::Updated,
                    EnquiryQuotation::class,
                    $quotation->id,
                    remark: $remark,
                    before: $before,
                    after: $after,
                );

                return $fresh;
            });
        });
    }

    /**
     * Backward-compatible alias for finalizing a transporter quotation.
     */
    public function selectPreferred(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        EnquiryQuotation $quotation,
        User $actor,
        ?string $remark = null,
    ): Enquiry {
        return $this->finalizeTransporter(
            company: $company,
            branch: $branch,
            enquiry: $enquiry,
            quotation: $quotation,
            actor: $actor,
            agreedFreight: null,
            remark: $remark,
        );
    }

    /**
     * Confirm transporter finalization and optional negotiated freight, preserving quoted_freight history.
     */
    public function finalizeTransporter(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        EnquiryQuotation $quotation,
        User $actor,
        string|int|float|null $agreedFreight = null,
        ?string $remark = null,
    ): Enquiry {
        $this->assertMutableEnquiry($company, $branch, $enquiry);

        if ($quotation->company_id !== $company->id || $quotation->enquiry_id !== $enquiry->id) {
            throw new EnquiryAuthorizationException('Quotation does not belong to this enquiry.');
        }

        $this->assertTransporterParty($company, $branch, $quotation->transporter_party_id, 'quotation');

        $resolvedAgreed = $this->normalizeAgreedFreight($agreedFreight, $quotation);
        $cleanRemark = $this->optionalString($remark) ?? 'Transporter finalized';

        return $this->auditedTransaction->run(function () use (
            $company,
            $branch,
            $enquiry,
            $quotation,
            $actor,
            $resolvedAgreed,
            $cleanRemark,
        ): Enquiry {
            return $this->withTenant($company, $branch, function () use (
                $company,
                $enquiry,
                $quotation,
                $actor,
                $resolvedAgreed,
                $cleanRemark,
            ): Enquiry {
                /** @var Enquiry $enquiryFresh */
                $enquiryFresh = Enquiry::query()->whereKey($enquiry->id)->lockForUpdate()->firstOrFail();

                $allQuotes = EnquiryQuotation::query()
                    ->where('company_id', $company->id)
                    ->where('enquiry_id', $enquiryFresh->id)
                    ->whereNull('deleted_at')
                    ->get();

                $now = now();
                foreach ($allQuotes as $row) {
                    if ($row->id === $quotation->id) {
                        $row->forceFill([
                            'selection_status' => QuotationSelectionStatus::Preferred,
                            'agreed_freight' => $resolvedAgreed,
                            'finalized_at' => $now,
                            'finalized_by_user_id' => $actor->id,
                        ])->save();
                    } else {
                        $row->forceFill([
                            'selection_status' => QuotationSelectionStatus::NotSelected,
                            'finalized_at' => null,
                            'finalized_by_user_id' => null,
                        ])->save();
                    }
                }

                EnquiryQuotationSelectionHistory::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'enquiry_id' => $enquiryFresh->id,
                    'quotation_id' => $quotation->id,
                    'action' => 'finalized',
                    'actor_user_id' => $actor->id,
                    'remark' => $cleanRemark,
                    'selected_at' => $now,
                ]);

                $previousStatus = $enquiryFresh->status;
                if ($previousStatus !== EnquiryStatus::Selected) {
                    EnquiryStatusHistory::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'enquiry_id' => $enquiryFresh->id,
                        'from_status' => $previousStatus,
                        'to_status' => EnquiryStatus::Selected,
                        'actor_user_id' => $actor->id,
                        'remark' => $cleanRemark,
                        'changed_at' => $now,
                    ]);
                    $enquiryFresh->forceFill(['status' => EnquiryStatus::Selected])->save();
                }

                $this->audit->write(
                    AuditAction::Updated,
                    Enquiry::class,
                    $enquiryFresh->id,
                    remark: $cleanRemark,
                    before: ['status' => $previousStatus->value],
                    after: [
                        'status' => EnquiryStatus::Selected->value,
                        'finalized_quotation_id' => $quotation->id,
                        'transporter_party_id' => $quotation->transporter_party_id,
                        'quoted_freight' => $quotation->quoted_freight,
                        'agreed_freight' => $resolvedAgreed,
                    ],
                );

                return $enquiryFresh->fresh(['quotations.transporter']) ?? $enquiryFresh;
            });
        });
    }

    /**
     * Change the finalized transporter before conversion, invalidating transporter-specific booking fields.
     */
    public function changeFinalizedTransporter(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        EnquiryQuotation $newQuotation,
        User $actor,
        string $remark,
        string|int|float|null $agreedFreight = null,
    ): Enquiry {
        $this->assertMutableEnquiry($company, $branch, $enquiry);

        if ($newQuotation->company_id !== $company->id || $newQuotation->enquiry_id !== $enquiry->id) {
            throw new EnquiryAuthorizationException('Quotation does not belong to this enquiry.');
        }

        $remark = trim($remark);
        if ($remark === '') {
            throw ValidationException::withMessages(['remark' => 'A remark is required when changing the finalized transporter.']);
        }

        $this->assertTransporterParty($company, $branch, $newQuotation->transporter_party_id, 'quotation');
        $resolvedAgreed = $this->normalizeAgreedFreight($agreedFreight, $newQuotation);

        return $this->auditedTransaction->run(function () use (
            $company,
            $branch,
            $enquiry,
            $newQuotation,
            $actor,
            $resolvedAgreed,
            $remark,
        ): Enquiry {
            return $this->withTenant($company, $branch, function () use (
                $company,
                $enquiry,
                $newQuotation,
                $actor,
                $resolvedAgreed,
                $remark,
            ): Enquiry {
                /** @var Enquiry $locked */
                $locked = Enquiry::query()->whereKey($enquiry->id)->lockForUpdate()->firstOrFail();

                if ($locked->status->isClosed()) {
                    throw new EnquiryConflictException('Finalized transporter cannot be changed after enquiry closure or conversion.');
                }

                $allQuotes = EnquiryQuotation::query()
                    ->where('company_id', $company->id)
                    ->where('enquiry_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->get();

                $currentFinalized = $allQuotes->first(
                    fn (EnquiryQuotation $q): bool => $q->selection_status === QuotationSelectionStatus::Preferred,
                );

                if ($currentFinalized === null) {
                    throw new EnquiryConflictException('No transporter is currently finalized on this enquiry.');
                }

                if ($currentFinalized->id === $newQuotation->id) {
                    throw ValidationException::withMessages([
                        'quotation_id' => 'Select a different transporter quotation to change the finalized transporter.',
                    ]);
                }

                $now = now();
                foreach ($allQuotes as $row) {
                    if ($row->id === $newQuotation->id) {
                        $row->forceFill([
                            'selection_status' => QuotationSelectionStatus::Preferred,
                            'agreed_freight' => $resolvedAgreed,
                            'finalized_at' => $now,
                            'finalized_by_user_id' => $actor->id,
                        ])->save();
                    } else {
                        $row->forceFill([
                            'selection_status' => QuotationSelectionStatus::NotSelected,
                            'finalized_at' => null,
                            'finalized_by_user_id' => null,
                        ])->save();
                    }
                }

                $booking = is_array($locked->booking_details) ? $locked->booking_details : [];
                $sanitizedBooking = $this->invalidateTransporterSpecificBookingDetails($booking);
                $previousStatus = $locked->status;

                $locked->forceFill([
                    'booking_details' => $sanitizedBooking,
                    'pending_details_requested_at' => null,
                    'status' => EnquiryStatus::Selected,
                ])->save();

                EnquiryQuotationSelectionHistory::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'enquiry_id' => $locked->id,
                    'quotation_id' => $newQuotation->id,
                    'action' => 'changed',
                    'actor_user_id' => $actor->id,
                    'remark' => $remark,
                    'selected_at' => $now,
                ]);

                EnquiryStatusHistory::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'enquiry_id' => $locked->id,
                    'from_status' => $previousStatus,
                    'to_status' => EnquiryStatus::Selected,
                    'actor_user_id' => $actor->id,
                    'remark' => 'Finalized transporter changed: '.$remark,
                    'changed_at' => $now,
                ]);

                $this->audit->write(
                    AuditAction::Updated,
                    Enquiry::class,
                    $locked->id,
                    remark: $remark,
                    before: [
                        'status' => $previousStatus->value,
                        'finalized_quotation_id' => $currentFinalized->id,
                        'transporter_party_id' => $currentFinalized->transporter_party_id,
                    ],
                    after: [
                        'status' => EnquiryStatus::Selected->value,
                        'finalized_quotation_id' => $newQuotation->id,
                        'transporter_party_id' => $newQuotation->transporter_party_id,
                        'agreed_freight' => $resolvedAgreed,
                        'invalidated_transporter_booking_fields' => true,
                    ],
                );

                return $locked->fresh(['quotations.transporter']) ?? $locked;
            });
        });
    }

    /**
     * Send quotation requests via Phase 9 communications to explicitly selected transporters.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     broadcast_request: EnquiryQuotationBroadcastRequest,
     *     links: list<EnquiryCommunicationLink>
     * }
     */
    public function requestQuotations(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        User $actor,
        array $payload,
    ): array {
        $this->assertMutableEnquiry($company, $branch, $enquiry);

        if (! $this->capabilities->allowsRead($company, CompanyCapabilities::ENQUIRIES)) {
            throw new EnquiryAuthorizationException('Enquiries capability is not enabled.');
        }

        $transporterIds = $payload['transporter_party_ids'] ?? null;
        if (! is_array($transporterIds) || $transporterIds === []) {
            throw ValidationException::withMessages(['transporter_party_ids' => 'Select at least one active transporter.']);
        }

        $channels = $payload['channels'] ?? null;
        if (! is_array($channels) || $channels === []) {
            throw ValidationException::withMessages(['channels' => 'Select at least one communication channel.']);
        }

        $normalizedChannels = [];
        foreach (array_values(array_unique(array_map('strval', $channels))) as $rawChannel) {
            $channelEnum = CommunicationChannel::tryFrom($rawChannel);
            if ($channelEnum === null || ! in_array($channelEnum, [
                CommunicationChannel::WhatsApp,
                CommunicationChannel::Sms,
                CommunicationChannel::Email,
            ], true)) {
                throw ValidationException::withMessages(['channels' => 'Invalid quotation request channel: '.$rawChannel]);
            }
            $normalizedChannels[] = $channelEnum;
        }

        $idempotencyKey = isset($payload['idempotency_key']) ? trim((string) $payload['idempotency_key']) : null;
        if ($idempotencyKey === '') {
            $idempotencyKey = null;
        }

        if ($idempotencyKey !== null) {
            $existing = EnquiryQuotationBroadcastRequest::query()
                ->where('company_id', $company->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing !== null) {
                $existingLinks = EnquiryCommunicationLink::query()
                    ->where('company_id', $company->id)
                    ->where('broadcast_request_id', $existing->id)
                    ->with(['deliveryRequest', 'transporter'])
                    ->get()
                    ->all();

                return [
                    'broadcast_request' => $existing->load('targets'),
                    'links' => array_values($existingLinks),
                ];
            }
        }

        /** @var list<Party> $transporters */
        $transporters = [];
        foreach (array_values(array_unique(array_map('strval', $transporterIds))) as $partyId) {
            $transporters[] = $this->assertTransporterParty($company, $branch, $partyId, 'transporter_party_ids');
        }

        $templateIdsByChannel = is_array($payload['template_ids'] ?? null) ? $payload['template_ids'] : [];
        $singleTemplateId = $this->optionalString($payload['template_id'] ?? null);
        $customMessage = $this->optionalString($payload['message'] ?? null);

        $dispatchPlan = $this->buildQuotationDispatchPlan(
            company: $company,
            branch: $branch,
            enquiry: $enquiry,
            transporters: $transporters,
            channels: $normalizedChannels,
            actor: $actor,
            templateIdsByChannel: $templateIdsByChannel,
            singleTemplateId: $singleTemplateId,
            customMessage: $customMessage,
        );

        $batchId = (string) Str::uuid();
        $channelStrings = array_map(fn (CommunicationChannel $c): string => $c->value, $normalizedChannels);

        try {
            $created = $this->auditedTransaction->run(function () use (
                $company,
                $branch,
                $enquiry,
                $actor,
                $transporters,
                $channelStrings,
                $batchId,
                $idempotencyKey,
                $dispatchPlan,
            ): array {
                return $this->withTenant($company, $branch, function () use (
                    $company,
                    $branch,
                    $enquiry,
                    $actor,
                    $transporters,
                    $channelStrings,
                    $batchId,
                    $idempotencyKey,
                    $dispatchPlan,
                ): array {
                    $request = EnquiryQuotationBroadcastRequest::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'enquiry_id' => $enquiry->id,
                        'batch_id' => $batchId,
                        'channels' => $channelStrings,
                        'status' => BroadcastRequestStatus::Queued,
                        'correlation_id' => (string) Str::uuid(),
                        'idempotency_key' => $idempotencyKey,
                        'actor_user_id' => $actor->id,
                        'requested_at' => now(),
                    ]);

                    foreach ($transporters as $transporter) {
                        EnquiryQuotationBroadcastTarget::query()->create([
                            'id' => (string) Str::uuid(),
                            'company_id' => $company->id,
                            'broadcast_request_id' => $request->id,
                            'transporter_party_id' => $transporter->id,
                        ]);
                    }

                    $links = [];
                    foreach ($dispatchPlan as $item) {
                        $delivery = $this->dispatch->queue(
                            company: $company,
                            eventCode: self::EVENT_QUOTATION_REQUESTED,
                            channel: $item['channel'],
                            payload: $item['payload'],
                            recipientSnapshot: [
                                ...$item['recipient_snapshot'],
                                'sent_by' => $actor->id,
                            ],
                            templateId: $item['template_id'],
                            dedupeKey: 'enq-qreq:'.$request->id.':'.$item['transporter']->id.':'.$item['channel']->value,
                            creditMicros: $item['channel']->isChargeable() ? 1 : 0,
                            actor: $actor,
                            branch: $branch,
                        );

                        $links[] = EnquiryCommunicationLink::query()->create([
                            'id' => (string) Str::uuid(),
                            'company_id' => $company->id,
                            'enquiry_id' => $enquiry->id,
                            'request_kind' => EnquiryCommunicationLink::KIND_QUOTATION_REQUEST,
                            'broadcast_request_id' => $request->id,
                            'transporter_party_id' => $item['transporter']->id,
                            'channel' => $item['channel']->value,
                            'communication_delivery_request_id' => $delivery->id,
                            'message_preview' => $delivery->rendered_body ?? ($item['payload']['body'] ?? ''),
                            'actor_user_id' => $actor->id,
                            'requested_at' => now(),
                        ]);
                    }

                    $this->transitionToQuotationRequested($company, $enquiry, $actor, count($transporters));

                    $this->outbox->enqueue(
                        eventType: 'quotation.broadcast.requested',
                        payload: [
                            'broadcast_request_id' => $request->id,
                            'enquiry_id' => $enquiry->id,
                            'batch_id' => $batchId,
                            'channels' => $channelStrings,
                            'target_count' => count($transporters),
                            'delivery_request_ids' => array_map(
                                fn (EnquiryCommunicationLink $l): ?string => $l->communication_delivery_request_id,
                                $links,
                            ),
                        ],
                        correlationId: $request->correlation_id,
                    );

                    $this->audit->write(
                        AuditAction::Created,
                        EnquiryQuotationBroadcastRequest::class,
                        $request->id,
                        remark: 'Transporter quotation requests initiated via communications',
                        before: null,
                        after: [
                            'enquiry_id' => $enquiry->id,
                            'target_count' => count($transporters),
                            'channels' => $channelStrings,
                            'delivery_count' => count($links),
                        ],
                    );

                    return [
                        'broadcast_request' => $request->load('targets'),
                        'links' => $links,
                    ];
                });
            });
        } catch (UniqueConstraintViolationException $e) {
            if ($idempotencyKey !== null) {
                $existing = EnquiryQuotationBroadcastRequest::query()
                    ->where('company_id', $company->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existing !== null) {
                    $existingLinks = EnquiryCommunicationLink::query()
                        ->where('company_id', $company->id)
                        ->where('broadcast_request_id', $existing->id)
                        ->with(['deliveryRequest', 'transporter'])
                        ->get()
                        ->all();

                    return [
                        'broadcast_request' => $existing->load('targets'),
                        'links' => array_values($existingLinks),
                    ];
                }
            }

            throw $e;
        }

        // Reload after commit so synchronous queue deliveries show actual delivery status.
        $freshLinks = EnquiryCommunicationLink::query()
            ->whereIn('id', array_map(fn (EnquiryCommunicationLink $l): string => $l->id, $created['links']))
            ->with(['deliveryRequest.attempts', 'transporter'])
            ->get()
            ->all();

        return [
            'broadcast_request' => $created['broadcast_request']->fresh('targets') ?? $created['broadcast_request'],
            'links' => array_values($freshLinks),
        ];
    }

    /**
     * Backward-compatible method delegating to requestQuotations().
     *
     * @param  array<string, mixed>  $payload
     */
    public function requestBroadcast(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        User $actor,
        array $payload,
    ): EnquiryQuotationBroadcastRequest {
        return $this->requestQuotations($company, $branch, $enquiry, $actor, $payload)['broadcast_request'];
    }

    /**
     * Explicit operator-confirmed resend of an individual quotation request link.
     *
     * @param  array<string, mixed>  $payload
     */
    public function resendQuotationRequest(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        EnquiryCommunicationLink $link,
        User $actor,
        array $payload = [],
    ): EnquiryCommunicationLink {
        $this->assertMutableEnquiry($company, $branch, $enquiry);

        if ($link->company_id !== $company->id || $link->enquiry_id !== $enquiry->id) {
            throw new EnquiryAuthorizationException('Communication link does not belong to this enquiry.');
        }

        $channel = CommunicationChannel::from((string) ($payload['channel'] ?? $link->channel));
        $transporter = $this->assertTransporterParty($company, $branch, $link->transporter_party_id, 'transporter_party_id');

        $dispatchPlan = $this->buildQuotationDispatchPlan(
            company: $company,
            branch: $branch,
            enquiry: $enquiry,
            transporters: [$transporter],
            channels: [$channel],
            actor: $actor,
            templateIdsByChannel: [],
            singleTemplateId: $this->optionalString($payload['template_id'] ?? null),
            customMessage: $this->optionalString($payload['message'] ?? null),
        );

        $item = $dispatchPlan[0];

        $newLink = $this->auditedTransaction->run(function () use (
            $company,
            $branch,
            $enquiry,
            $link,
            $actor,
            $item,
            $channel,
        ): EnquiryCommunicationLink {
            return $this->withTenant($company, $branch, function () use (
                $company,
                $branch,
                $enquiry,
                $link,
                $actor,
                $item,
                $channel,
            ): EnquiryCommunicationLink {
                $delivery = $this->dispatch->queue(
                    company: $company,
                    eventCode: self::EVENT_QUOTATION_REQUESTED,
                    channel: $channel,
                    payload: $item['payload'],
                    recipientSnapshot: [
                        ...$item['recipient_snapshot'],
                        'sent_by' => $actor->id,
                    ],
                    templateId: $item['template_id'],
                    dedupeKey: 'enq-qreq-resend:'.$link->id.':'.Str::uuid(),
                    creditMicros: $channel->isChargeable() ? 1 : 0,
                    actor: $actor,
                    branch: $branch,
                );

                $resent = EnquiryCommunicationLink::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'enquiry_id' => $enquiry->id,
                    'request_kind' => $link->request_kind,
                    'broadcast_request_id' => $link->broadcast_request_id,
                    'transporter_party_id' => $item['transporter']->id,
                    'channel' => $channel->value,
                    'communication_delivery_request_id' => $delivery->id,
                    'message_preview' => $delivery->rendered_body ?? ($item['payload']['body'] ?? ''),
                    'parent_link_id' => $link->id,
                    'actor_user_id' => $actor->id,
                    'requested_at' => now(),
                ]);

                $this->audit->write(
                    AuditAction::Created,
                    EnquiryCommunicationLink::class,
                    $resent->id,
                    remark: 'Quotation request resent to transporter',
                    before: null,
                    after: [
                        'parent_link_id' => $link->id,
                        'transporter_party_id' => $item['transporter']->id,
                        'channel' => $channel->value,
                        'delivery_request_id' => $delivery->id,
                    ],
                );

                return $resent;
            });
        });

        return $newLink->fresh(['deliveryRequest.attempts', 'transporter']) ?? $newLink;
    }

    /**
     * Build sanitized transporter quotation message preview (strictly omits customer freight/profit/contact).
     *
     * @return array<string, mixed>
     */
    public function sanitizedQuotationVariables(Company $company, Branch $branch, Enquiry $enquiry): array
    {
        $enquiry->loadMissing(['fromCity', 'fromState', 'toCity', 'toState', 'vehicleType', 'goodsRows.goodsType']);

        $fromStation = $enquiry->pickup_location
            ?: trim(implode(', ', array_filter([$enquiry->fromCity?->name, $enquiry->fromState?->name])))
            ?: 'Origin TBD';
        $toStation = $enquiry->delivery_location
            ?: trim(implode(', ', array_filter([$enquiry->toCity?->name, $enquiry->toState?->name])))
            ?: 'Destination TBD';

        $goodsDesc = $enquiry->goodsRows
            ->map(fn ($row): ?string => $row->goods_description ?: $row->goodsType?->name)
            ->filter()
            ->implode(', ');
        if ($goodsDesc === '') {
            $goodsDesc = 'General Cargo';
        }

        $totalKg = '0.000';
        foreach ($enquiry->goodsRows as $row) {
            $w = $row->actual_weight ?? $row->charged_weight;
            if ($w !== null) {
                $totalKg = bcadd($totalKg, DecimalMoney::normalize((string) $w, 3), 3);
            }
        }
        $weightMt = bccomp($totalKg, '0.000', 3) > 0
            ? OperationalWeight::kgToMt($totalKg)
            : 'TBD';

        $companyContact = trim(implode(' / ', array_filter([
            $branch->contact_phone ?? $company->contact_phone ?? null,
            $branch->contact_email ?? $company->contact_email ?? null,
        ])));

        return [
            'company_name' => $company->name,
            'branch_name' => $branch->name,
            'enquiry_number' => $enquiry->enquiry_number ?? substr($enquiry->id, 0, 8),
            'from_station' => $fromStation,
            'to_station' => $toStation,
            'vehicle_type' => trim(($enquiry->vehicleType->name ?? 'Standard Truck').' x '.$enquiry->vehicle_quantity),
            'goods_description' => $goodsDesc,
            'weight_mt' => $weightMt,
            'loading_date' => $enquiry->expected_loading_date?->format('d-m-Y') ?? 'Flexible',
            'special_requirements' => $enquiry->special_requirements ?: ($enquiry->instructions ?: 'None'),
            'company_contact' => $companyContact !== '' ? $companyContact : $company->name,
        ];
    }

    /**
     * @param  list<Party>  $transporters
     * @param  list<CommunicationChannel>  $channels
     * @param  array<string, mixed>  $templateIdsByChannel
     * @return list<array{
     *     transporter: Party,
     *     channel: CommunicationChannel,
     *     template_id: ?string,
     *     payload: array<string, mixed>,
     *     recipient_snapshot: array<string, mixed>
     * }>
     */
    private function buildQuotationDispatchPlan(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        array $transporters,
        array $channels,
        User $actor,
        array $templateIdsByChannel,
        ?string $singleTemplateId,
        ?string $customMessage,
    ): array {
        if ($company->deactivated_at !== null || $company->trashed()) {
            throw ValidationException::withMessages(['company' => 'Company is inactive and cannot send communications.']);
        }

        if (! $this->entitlementGate->allowsCreditConsumption($company)) {
            throw ValidationException::withMessages(['subscription' => 'Active subscription or trial is required to send transporter quotation requests.']);
        }

        $variables = $this->sanitizedQuotationVariables($company, $branch, $enquiry);
        $fallbackSubject = sprintf(
            'Quotation Request %s: %s to %s',
            $variables['enquiry_number'],
            $variables['from_station'],
            $variables['to_station'],
        );
        $fallbackBody = $customMessage ?? sprintf(
            "%s (%s) — Enquiry %s\nRoute: %s to %s\nVehicle: %s | Goods: %s (%s MT)\nLoading: %s\nSpecial Requirements: %s\nPlease share your freight quotation. Contact: %s",
            $variables['company_name'],
            $variables['branch_name'],
            $variables['enquiry_number'],
            $variables['from_station'],
            $variables['to_station'],
            $variables['vehicle_type'],
            $variables['goods_description'],
            $variables['weight_mt'],
            $variables['loading_date'],
            $variables['special_requirements'],
            $variables['company_contact'],
        );

        $plan = [];
        $errors = [];

        foreach ($channels as $channel) {
            $availability = $this->providers->channelAvailability($channel);
            if (! $availability['available']) {
                $errors['channels'][] = strtoupper($channel->value).' provider unavailable: '.($availability['reason'] ?? 'Not configured.');

                continue;
            }

            if ($channel->isChargeable()) {
                $availableMicros = $this->credits->availableMicros($company, $channel);
                $needed = count($transporters);
                if ($availableMicros < $needed) {
                    $errors['channels'][] = sprintf(
                        'Insufficient %s credits (%d available, %d required).',
                        strtoupper($channel->value),
                        $availableMicros,
                        $needed,
                    );

                    continue;
                }
            }

            $templateId = $customMessage === null
                ? $this->resolveTemplateId($channel, $templateIdsByChannel, $singleTemplateId)
                : null;

            foreach ($transporters as $transporter) {
                $destination = $this->destinationForChannel($transporter, $channel);
                if ($destination === null) {
                    $errors['transporter_party_ids'][] = sprintf(
                        '%s does not have a valid %s contact detail.',
                        $transporter->name,
                        $channel === CommunicationChannel::Email ? 'email' : 'mobile number',
                    );

                    continue;
                }

                if ($channel->isChargeable() && ! $this->consent->allowsExternalDelivery(
                    $company,
                    $channel,
                    'party',
                    $transporter->id,
                    self::EVENT_QUOTATION_REQUESTED,
                )) {
                    $errors['transporter_party_ids'][] = sprintf(
                        '%s has not granted %s communication consent.',
                        $transporter->name,
                        strtoupper($channel->value),
                    );

                    continue;
                }

                if ($channel === CommunicationChannel::WhatsApp) {
                    $blocked = app(WhatsAppDeliveryGate::class)
                        ->blockReason($company, $branch, self::EVENT_QUOTATION_REQUESTED, $destination, $actor);
                    if ($blocked !== null) {
                        $errors['channels'][] = $transporter->name.': '.$blocked['message'];

                        continue;
                    }
                }

                $payload = array_filter([
                    'to_email' => $channel === CommunicationChannel::Email ? $destination : null,
                    'to_mobile' => $channel !== CommunicationChannel::Email ? $destination : null,
                    'to_whatsapp' => $channel === CommunicationChannel::WhatsApp ? $destination : null,
                    'subject' => $fallbackSubject,
                    'body' => $fallbackBody,
                    'template_variables' => $variables,
                ], static fn (mixed $v): bool => $v !== null);

                $plan[] = [
                    'transporter' => $transporter,
                    'channel' => $channel,
                    'template_id' => $templateId,
                    'payload' => $payload,
                    'recipient_snapshot' => [
                        'subject_type' => 'party',
                        'subject_id' => $transporter->id,
                        'consent_subject_type' => 'party',
                        'consent_subject_id' => $transporter->id,
                        'document_subject_type' => 'enquiry',
                        'document_subject_id' => $enquiry->id,
                        'recipient_role' => 'transporter',
                        'recipient_name' => $transporter->name,
                        'recipient_contact' => $destination,
                    ],
                ];
            }
        }

        if ($errors !== []) {
            $messages = [];
            foreach ($errors as $key => $list) {
                $messages[$key] = implode(' ', array_unique($list));
            }
            throw ValidationException::withMessages($messages);
        }

        return $plan;
    }

    /**
     * @param  array<string, mixed>  $templateIdsByChannel
     */
    private function resolveTemplateId(
        CommunicationChannel $channel,
        array $templateIdsByChannel,
        ?string $singleTemplateId,
    ): ?string {
        $candidate = $this->optionalString($templateIdsByChannel[$channel->value] ?? null) ?? $singleTemplateId;
        if ($candidate !== null) {
            $matchesChannel = CommunicationTemplate::query()
                ->whereKey($candidate)
                ->where('channel', $channel->value)
                ->where('approval_status', 'approved')
                ->where('is_active', true)
                ->exists();

            return $matchesChannel ? $candidate : null;
        }

        $defaultTemplate = CommunicationTemplate::query()
            ->where('event_code', self::EVENT_QUOTATION_REQUESTED)
            ->where('channel', $channel->value)
            ->where('approval_status', 'approved')
            ->where('is_active', true)
            ->orderBy('language')
            ->first();

        return $defaultTemplate?->id;
    }

    private function destinationForChannel(Party $transporter, CommunicationChannel $channel): ?string
    {
        if ($channel === CommunicationChannel::Email) {
            $email = $this->optionalString($transporter->email);

            return $email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
        }

        $digits = preg_replace('/\D+/', '', (string) ($transporter->contact_number ?? '')) ?? '';
        if (strlen($digits) < 10) {
            return null;
        }

        return (string) $transporter->contact_number;
    }

    private function transitionToQuotationRequested(Company $company, Enquiry $enquiry, User $actor, int $recipientCount): void
    {
        $enquiry->refresh();

        if (! in_array($enquiry->status, [EnquiryStatus::New, EnquiryStatus::UnderReview], true)) {
            return;
        }

        $from = $enquiry->status;
        $enquiry->forceFill(['status' => EnquiryStatus::QuotationRequested])->save();

        EnquiryStatusHistory::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $company->id,
            'enquiry_id' => $enquiry->id,
            'from_status' => $from,
            'to_status' => EnquiryStatus::QuotationRequested,
            'actor_user_id' => $actor->id,
            'remark' => sprintf('Quotation requests sent to %d transporter(s)', $recipientCount),
            'changed_at' => now(),
        ]);
    }

    private function transitionToQuotationsReceived(Company $company, Enquiry $enquiry, User $actor): void
    {
        $enquiry->refresh();

        if (in_array($enquiry->status, [
            EnquiryStatus::Converted,
            EnquiryStatus::Rejected,
            EnquiryStatus::Cancelled,
            EnquiryStatus::Selected,
            EnquiryStatus::BookingDetailsPending,
            EnquiryStatus::QuotationsReceived,
        ], true)) {
            return;
        }

        $from = $enquiry->status;
        $enquiry->forceFill(['status' => EnquiryStatus::QuotationsReceived])->save();

        EnquiryStatusHistory::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $company->id,
            'enquiry_id' => $enquiry->id,
            'from_status' => $from,
            'to_status' => EnquiryStatus::QuotationsReceived,
            'actor_user_id' => $actor->id,
            'remark' => 'Transporter quotation recorded',
            'changed_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizeQuotationPayload(
        Company $company,
        Branch $branch,
        Enquiry $enquiry,
        array $payload,
        bool $forUpdate,
    ): array {
        $transporterId = $payload['transporter_party_id'] ?? null;
        if ($transporterId === null || $transporterId === '') {
            if (! $forUpdate) {
                throw ValidationException::withMessages(['transporter_party_id' => 'Transporter is required.']);
            }
        } else {
            $this->assertTransporterParty($company, $branch, (string) $transporterId, 'transporter_party_id');
        }

        $freight = $payload['quoted_freight'] ?? null;
        if ($freight === null || ! is_numeric($freight) || bccomp(DecimalMoney::normalize((string) $freight, 2), '0.00', 2) <= 0) {
            throw ValidationException::withMessages(['quoted_freight' => 'Quoted freight must be a positive amount.']);
        }

        $advance = $payload['advance_amount'] ?? null;
        if ($advance !== null && $advance !== '' && (! is_numeric($advance) || (float) $advance < 0)) {
            throw ValidationException::withMessages(['advance_amount' => 'Advance amount must be nonnegative.']);
        }

        $extra = $payload['extra_charges_amount'] ?? null;
        if ($extra !== null && $extra !== '' && (! is_numeric($extra) || (float) $extra < 0)) {
            throw ValidationException::withMessages(['extra_charges_amount' => 'Extra charges must be nonnegative.']);
        }

        $vehicleQty = $payload['vehicle_quantity'] ?? $enquiry->vehicle_quantity;
        if (! is_numeric($vehicleQty) || (int) $vehicleQty < 1) {
            throw ValidationException::withMessages(['vehicle_quantity' => 'Vehicle quantity must be at least 1.']);
        }

        $vehicleTypeId = $this->optionalString($payload['vehicle_type_id'] ?? null);
        if ($vehicleTypeId !== null) {
            $exists = OwnerCatalogueItem::query()
                ->whereKey($vehicleTypeId)
                ->where('owner_user_id', $company->owner_user_id)
                ->where('catalogue_type', OwnerCatalogueType::TruckType->value)
                ->whereNull('deleted_at')
                ->exists();
            if (! $exists) {
                throw ValidationException::withMessages(['vehicle_type_id' => 'Selected vehicle type is invalid.']);
            }
        } elseif ($enquiry->vehicle_type_id !== null) {
            $ownedDefault = OwnerCatalogueItem::query()
                ->whereKey($enquiry->vehicle_type_id)
                ->where('owner_user_id', $company->owner_user_id)
                ->where('catalogue_type', OwnerCatalogueType::TruckType->value)
                ->whereNull('deleted_at')
                ->exists();
            $vehicleTypeId = $ownedDefault ? $enquiry->vehicle_type_id : null;
        }

        $rawRateType = $this->optionalString($payload['rate_type'] ?? $payload['rate_basis'] ?? null) ?? FreightRateType::FixedAmount->value;
        $normalizedBasis = $this->normalizeRateBasis($rawRateType);

        $rawSemantics = $this->optionalString($payload['rate_semantics'] ?? null);
        $rateSemantics = null;
        if (in_array($normalizedBasis, [FreightRateType::PerActualWeight->value, FreightRateType::PerChargedWeight->value], true)) {
            $parsed = $rawSemantics !== null ? FreightRateSemantics::tryFrom($rawSemantics) : null;
            $rateSemantics = ($parsed ?? FreightRateSemantics::WeightMt)->value;
        }

        $quotationDate = CompanyBusinessClock::today($company);
        if (! empty($payload['quotation_date'])) {
            try {
                $quotationDate = Carbon::parse((string) $payload['quotation_date'])->toDateString();
            } catch (\Throwable) {
                throw ValidationException::withMessages(['quotation_date' => 'Quotation date is invalid.']);
            }
        }

        $validUntil = null;
        if (! empty($payload['valid_until'])) {
            try {
                $validUntil = Carbon::parse((string) $payload['valid_until']);
            } catch (\Throwable) {
                throw ValidationException::withMessages(['valid_until' => 'Valid until date is invalid.']);
            }
        }

        $availability = $this->optionalString(
            $payload['expected_vehicle_availability'] ?? $payload['expected_delivery_duration'] ?? null,
        );

        $data = [
            'transporter_party_id' => $transporterId ?? null,
            'quotation_date' => $quotationDate,
            'quoted_freight' => DecimalMoney::normalize((string) $freight, 2),
            'rate_basis' => $normalizedBasis,
            'rate_semantics' => $rateSemantics,
            'vehicle_type_id' => $vehicleTypeId,
            'vehicle_quantity' => (int) $vehicleQty,
            'advance_amount' => $advance !== null && $advance !== ''
                ? DecimalMoney::normalize((string) $advance, 2)
                : null,
            'payment_terms' => $this->optionalString($payload['payment_terms'] ?? null),
            'expected_delivery_duration' => $availability,
            'valid_until' => $validUntil,
            'extra_charges_amount' => $extra !== null && $extra !== ''
                ? DecimalMoney::normalize((string) $extra, 2)
                : null,
            'extra_charges_description' => $this->optionalString($payload['extra_charges_description'] ?? null),
            'remarks' => $this->optionalString($payload['remarks'] ?? null),
        ];

        if ($forUpdate) {
            unset($data['transporter_party_id']);
        }

        return $data;
    }

    private function normalizeRateBasis(string $raw): string
    {
        $clean = strtolower(trim($raw));

        return match ($clean) {
            'fixed', 'fixed_amount', 'lump sum', 'lump_sum' => FreightRateType::FixedAmount->value,
            'per_mt', 'per_ton', 'per_charged_weight' => FreightRateType::PerChargedWeight->value,
            'per_actual_weight' => FreightRateType::PerActualWeight->value,
            'per_unit', 'per_package', 'per_package_unit' => FreightRateType::PerPackageUnit->value,
            default => $raw,
        };
    }

    /**
     * @return numeric-string
     */
    private function normalizeAgreedFreight(string|int|float|null $agreedFreight, EnquiryQuotation $quotation): string
    {
        if ($agreedFreight === null || trim((string) $agreedFreight) === '') {
            return DecimalMoney::normalize((string) $quotation->quoted_freight, 2);
        }

        if (! is_numeric($agreedFreight)) {
            throw ValidationException::withMessages(['agreed_freight' => 'Agreed transporter freight must be a valid amount.']);
        }

        $normalized = DecimalMoney::normalize((string) $agreedFreight, 2);
        if (bccomp($normalized, '0.00', 2) <= 0) {
            throw ValidationException::withMessages(['agreed_freight' => 'Agreed transporter freight must be positive.']);
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $booking
     * @return array<string, mixed>
     */
    private function invalidateTransporterSpecificBookingDetails(array $booking): array
    {
        unset(
            $booking['vehicle_id'],
            $booking['driver_party_id'],
            $booking['lorry_hire_goods_lines'],
            $booking['lorry_hire_remarks'],
            $booking['tds_override_rate'],
            $booking['tds_override_remark'],
        );

        return $booking;
    }

    /**
     * @return array<string, mixed>
     */
    private function quotationSnapshot(EnquiryQuotation $quotation): array
    {
        return [
            'quotation_date' => $quotation->quotation_date?->toDateString(),
            'quoted_freight' => $quotation->quoted_freight,
            'agreed_freight' => $quotation->agreed_freight,
            'rate_basis' => $quotation->rate_basis,
            'rate_semantics' => $quotation->rate_semantics,
            'vehicle_type_id' => $quotation->vehicle_type_id,
            'expected_delivery_duration' => $quotation->expected_delivery_duration,
            'extra_charges_amount' => $quotation->extra_charges_amount,
            'remarks' => $quotation->remarks,
        ];
    }

    private function assertTransporterParty(Company $company, Branch $branch, string $partyId, string $field): Party
    {
        /** @var Party|null $party */
        $party = Party::query()
            ->visibleInBranch($company->id, $branch->id)
            ->whereKey($partyId)
            ->whereNull('deleted_at')
            ->first();

        if ($party === null) {
            throw ValidationException::withMessages([$field => 'Transporter party was not found or is not accessible in this branch.']);
        }

        $hasRole = PartyRole::query()
            ->where('company_id', $company->id)
            ->where('party_id', $party->id)
            ->where('role', PartyRoleType::Transporter->value)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->exists();

        if (! $hasRole) {
            throw ValidationException::withMessages([$field => 'Party must have an active Transporter role.']);
        }

        return $party;
    }

    private function assertMutableEnquiry(Company $company, Branch $branch, Enquiry $enquiry): void
    {
        if ($enquiry->company_id !== $company->id) {
            throw new EnquiryAuthorizationException('Enquiry does not belong to this company.');
        }

        if ($enquiry->branch_id !== null && $enquiry->branch_id !== $branch->id) {
            throw new EnquiryAuthorizationException('Enquiry does not belong to this branch.');
        }

        if ($enquiry->status->isClosed()) {
            throw new EnquiryDomainException('Enquiry cannot be modified in its current status.');
        }

        $this->ensureTenantMatches($company, $branch);
    }

    private function optionalString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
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
