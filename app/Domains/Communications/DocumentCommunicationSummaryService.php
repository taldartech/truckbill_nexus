<?php

declare(strict_types=1);

namespace App\Domains\Communications;

use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\WhatsApp\WhatsAppPhoneNumber;
use App\Models\Branch;
use App\Models\CommunicationDeliveryRequest;
use App\Models\CommunicationTemplate;
use App\Models\Company;
use App\Models\Party;
use App\Models\User;

/**
 * Provides sharing metadata, provider availability, eligible recipients, credits,
 * and authoritative per-document communication history for approved operational views.
 */
final class DocumentCommunicationSummaryService
{
    private const CONFIDENTIAL_SUBJECTS = [
        'accounting_voucher',
        'driver_settlement',
        'trip',
    ];

    public function __construct(
        private readonly CommunicationProviderRegistry $providers = new CommunicationProviderRegistry,
        private readonly CommunicationCreditService $credits = new CommunicationCreditService,
        private readonly CommunicationRecipientResolver $recipients = new CommunicationRecipientResolver,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
    ) {}

    /**
     * @param  list<array{role: string, label: string, party?: Party|null, name?: string|null, email?: string|null, mobile?: string|null}>  $candidateRecipients
     * @return array<string, mixed>
     */
    public function forSubject(
        User $actor,
        Company $company,
        Branch $branch,
        string $subjectType,
        string $subjectId,
        string $documentLabel,
        string $eventCode = 'document.manual_share',
        array $candidateRecipients = [],
    ): array {
        $isConfidential = in_array($subjectType, self::CONFIDENTIAL_SUBJECTS, true);
        $canRetry = (int) $actor->id === (int) $company->owner_user_id
            || $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_MANAGE_SETTINGS, $company, $branch);

        $canViewWhatsApp = (int) $actor->id === (int) $company->owner_user_id
            || $this->authorizer->allowsCustomer($actor, PermissionCodes::WHATSAPP_HISTORY, $company, $branch);

        $templates = $isConfidential
            ? collect()
            : CommunicationTemplate::query()
                ->where('is_active', true)
                ->where('approval_status', 'approved')
                ->whereIn('channel', ['email', 'sms'])
                ->whereIn('event_code', array_values(array_unique([$eventCode, 'document.manual_share'])))
                ->orderBy('language')
                ->orderBy('name')
                ->get();

        $channelAvailability = [
            'email' => $this->providers->channelAvailability(CommunicationChannel::Email),
            'sms' => $this->providers->channelAvailability(CommunicationChannel::Sms),
        ];

        $availableCredits = [
            'email' => $this->credits->availableMicros($company, CommunicationChannel::Email),
            'sms' => $this->credits->availableMicros($company, CommunicationChannel::Sms),
        ];

        $deliveries = CommunicationDeliveryRequest::query()
            ->where('company_id', $company->id)
            ->where(function ($query) use ($subjectType, $subjectId): void {
                $query->where(function ($direct) use ($subjectType, $subjectId): void {
                    $direct->where('subject_type', $subjectType)
                        ->where('subject_id', $subjectId);
                })->orWhere(function ($legacy) use ($subjectType, $subjectId): void {
                    $legacy->whereNull('subject_type')
                        ->where('recipient_snapshot->subject_type', $subjectType)
                        ->where('recipient_snapshot->subject_id', $subjectId);
                });
            })
            ->when(! $canViewWhatsApp, fn ($query) => $query->where('channel', '!=', CommunicationChannel::WhatsApp->value))
            ->with(['template:id,name,language,version', 'whatsAppTemplate:id,name,language', 'attempts' => fn ($q) => $q->orderByDesc('attempt_number')])
            ->orderByDesc('created_at')
            ->limit(25)
            ->get();

        $senderIds = $deliveries
            ->map(fn (CommunicationDeliveryRequest $d): ?int => isset($d->recipient_snapshot['sent_by']) ? (int) $d->recipient_snapshot['sent_by'] : null)
            ->filter()
            ->unique()
            ->values();
        $senders = $senderIds->isNotEmpty()
            ? User::query()->whereIn('id', $senderIds)->pluck('name', 'id')
            : collect();

        $history = $deliveries->map(function (CommunicationDeliveryRequest $row) use ($senders, $canRetry): array {
            $latestAttempt = $row->attempts->first();
            $snapshot = is_array($row->recipient_snapshot) ? $row->recipient_snapshot : [];
            $sentById = isset($snapshot['sent_by']) ? (int) $snapshot['sent_by'] : null;
            $payload = is_array($row->payload) ? $row->payload : [];
            $recipient = $payload['to_email'] ?? $payload['to_mobile'] ?? (isset($payload['to_whatsapp']) ? WhatsAppPhoneNumber::mask($payload['to_whatsapp']) : null) ?? ($snapshot['recipient_contact'] ?? '—');

            // An uncertain WhatsApp message may already have arrived, so it is never offered for resending here.
            $retryableStatuses = $row->channel === CommunicationChannel::WhatsApp->value
                ? [CommunicationDeliveryStatus::Failed->value]
                : [CommunicationDeliveryStatus::Failed->value, CommunicationDeliveryStatus::ReconciliationRequired->value];
            $retryEligible = $canRetry && in_array($row->status, $retryableStatuses, true) && ! $row->attempts->contains(fn ($att): bool => in_array($att->status, [
                CommunicationDeliveryStatus::Accepted->value,
                CommunicationDeliveryStatus::Sent->value,
                CommunicationDeliveryStatus::Delivered->value,
                CommunicationDeliveryStatus::Read->value,
            ], true));

            return [
                'id' => $row->id,
                'event_code' => $row->event_code,
                'channel' => $row->channel,
                'recipient' => (string) $recipient,
                'initiated_by' => $sentById !== null ? ($senders->get($sentById) ?? 'User #'.$sentById) : 'System Automation',
                'created_at' => $row->created_at?->toIso8601String(),
                'template_name' => $row->template->name ?? $row->whatsAppTemplate->name ?? ($payload['template_name'] ?? 'Custom message'),
                'template_language' => $row->template->language ?? $row->whatsAppTemplate->language ?? 'en',
                'template_version' => $row->template_version ?? ($row->template !== null ? $row->template->version : null),
                'provider_reference' => $latestAttempt?->provider_reference,
                'status' => $row->status,
                'status_label' => CommunicationDeliveryStatus::tryFrom($row->status)?->label() ?? ucfirst($row->status),
                'failure_reason' => $row->last_error_message,
                'credit_micros' => $row->credit_micros,
                'credit_state' => $row->credit_state,
                'can_retry' => $retryEligible,
                'retry_url' => $retryEligible ? route('branch.communications.retry', ['deliveryRequest' => $row->id], false) : null,
            ];
        })->values()->all();

        return [
            'can_share' => ! $isConfidential,
            'document_label' => $documentLabel,
            'event_code' => $eventCode,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'share_url' => route('branch.communications.share', absolute: false),
            'consent_url' => route('branch.communications.consent', absolute: false),
            'channel_availability' => $channelAvailability,
            'available_credits' => $availableCredits,
            'eligible_recipients' => $isConfidential
                ? []
                : $this->recipients->formatEligibleDocumentRecipients($company, $subjectType, $subjectId, $eventCode, $candidateRecipients),
            'templates' => $templates->map(fn (CommunicationTemplate $tpl): array => [
                'id' => $tpl->id,
                'event_code' => $tpl->event_code,
                'channel' => $tpl->channel,
                'language' => $tpl->language,
                'name' => $tpl->name,
                'subject' => $tpl->subject,
                'body' => $tpl->body,
                'version' => $tpl->version,
            ])->values()->all(),
            'history' => $history,
        ];
    }
}
