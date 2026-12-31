<?php

declare(strict_types=1);

namespace App\Domains\Communications;

use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use App\Domains\WhatsApp\WhatsAppDeliveryGate;
use App\Domains\WhatsApp\WhatsAppPhoneNumber;
use App\Domains\WhatsApp\WhatsAppTemplateService;
use App\Jobs\ProcessCommunicationDeliveryJob;
use App\Models\Branch;
use App\Models\CommunicationDeliveryRequest;
use App\Models\CommunicationEvent;
use App\Models\CommunicationTemplate;
use App\Models\Company;
use App\Models\CompanyCommunicationPreference;
use App\Models\NotificationPreference;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CommunicationDispatchService
{
    public function __construct(
        private readonly CommunicationCreditService $credits = new CommunicationCreditService,
        private readonly CommunicationConsentService $consent = new CommunicationConsentService,
        private readonly CommunicationProviderRegistry $providers = new CommunicationProviderRegistry,
        private readonly ?SubscriptionEntitlementGate $entitlementGate = null,
        private readonly CommunicationTemplateRenderer $renderer = new CommunicationTemplateRenderer,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $recipientSnapshot
     */
    public function queue(
        Company $company,
        string $eventCode,
        CommunicationChannel $channel,
        array $payload,
        array $recipientSnapshot,
        ?string $templateId = null,
        ?string $dedupeKey = null,
        int $creditMicros = 1,
        ?User $actor = null,
        ?Branch $branch = null,
        ?\DateTimeInterface $sendAt = null,
    ): CommunicationDeliveryRequest {
        $normalizedDedupe = $dedupeKey ?? Str::uuid()->toString();

        $existing = CommunicationDeliveryRequest::query()
            ->where('company_id', $company->id)
            ->where('dedupe_key', $normalizedDedupe)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $event = CommunicationEvent::query()->where('code', $eventCode)->first();
        $isMandatory = $event !== null && $event->mandatory;
        $resolvedBranchId = $branch !== null
            ? $branch->id
            : (filled($payload['attachment_branch_id'] ?? null) ? (string) $payload['attachment_branch_id'] : null);

        if (! $isMandatory) {
            if ($company->deactivated_at !== null || $company->trashed()) {
                throw new CommunicationConsentException('Company is deactivated and cannot queue external communications.');
            }

            $gate = $this->entitlementGate ?? app(SubscriptionEntitlementGate::class);
            if ($channel->isChargeable() && ! $gate->allowsCreditConsumption($company)) {
                throw new CommunicationConsentException('Company subscription status does not permit external communications.');
            }

            $policyDisabled = $this->isCompanyPolicyDisabled($company, $resolvedBranchId, $eventCode, $channel);
            if ($policyDisabled) {
                throw new CommunicationConsentException('Company communication policy for this event and channel is disabled.');
            }

            if ($actor !== null) {
                $optedOut = NotificationPreference::query()
                    ->where('company_id', $company->id)
                    ->where('user_id', $actor->id)
                    ->where('event_code', $eventCode)
                    ->where('channel', $channel->value)
                    ->where('enabled', false)
                    ->exists();

                if ($optedOut) {
                    throw new CommunicationConsentException('Communication preference for this event and channel is disabled.');
                }
            }
        }

        $subjectType = (string) ($recipientSnapshot['consent_subject_type'] ?? $recipientSnapshot['subject_type'] ?? 'unknown');
        $subjectId = (string) ($recipientSnapshot['consent_subject_id'] ?? $recipientSnapshot['subject_id'] ?? '');
        $documentSubjectType = (string) ($payload['attachment_subject_type'] ?? $recipientSnapshot['document_subject_type'] ?? $recipientSnapshot['subject_type'] ?? 'unknown');
        $documentSubjectId = (string) ($payload['attachment_subject_id'] ?? $recipientSnapshot['document_subject_id'] ?? $recipientSnapshot['subject_id'] ?? '');

        if ($channel->isChargeable() && ! $this->consent->allowsExternalDelivery(
            $company,
            $channel,
            $subjectType,
            $subjectId,
            $eventCode,
        )) {
            throw new CommunicationConsentException('Recipient consent is required for this channel.');
        }

        $availability = $this->providers->channelAvailability($channel);
        if (! $availability['available']) {
            throw new CommunicationProviderUnavailableException(
                $availability['reason'] ?? 'Communication channel is unavailable in this environment.',
            );
        }

        $whatsApp = $channel === CommunicationChannel::WhatsApp
            ? $this->prepareWhatsApp($company, $branch, $eventCode, $payload, $recipientSnapshot, $actor)
            : null;
        if ($whatsApp !== null) {
            $payload = $whatsApp['payload'];
        }

        $template = null;
        if ($whatsApp === null && $templateId !== null && $templateId !== '') {
            $template = CommunicationTemplate::query()->whereKey($templateId)->first();
            if ($template === null || ! $template->is_active || $template->approval_status !== 'approved' || $template->channel !== $channel->value) {
                throw new CommunicationConsentException('Selected communication template is inactive, unapproved, or incompatible with this channel.');
            }
        }

        $templateVariables = is_array($payload['template_variables'] ?? null) ? $payload['template_variables'] : [];
        $rendered = $this->renderer->render(
            template: $template,
            variables: array_merge([
                'company_name' => $company->name,
                'branch_name' => $branch !== null ? $branch->name : '',
                'document_label' => is_string($payload['subject'] ?? null) ? $payload['subject'] : '',
                'message_preview' => is_string($payload['body'] ?? null) ? $payload['body'] : '',
                'recipient_name' => is_string($recipientSnapshot['recipient_name'] ?? null) ? $recipientSnapshot['recipient_name'] : 'Customer',
            ], $templateVariables),
            fallbackSubject: is_string($payload['subject'] ?? null) ? $payload['subject'] : null,
            fallbackBody: (string) ($payload['body'] ?? ''),
        );

        $effectivePayload = $payload;
        if ($template !== null) {
            if ($rendered['subject'] !== null && $rendered['subject'] !== '') {
                $effectivePayload['subject'] = $rendered['subject'];
            }
            if ($rendered['body'] !== '') {
                $effectivePayload['body'] = $rendered['body'];
            }
            $effectivePayload['template_name'] = $template->name;
            $effectivePayload['template_version'] = $template->version;
        }

        $maxAttempts = max(1, (int) config('communications.delivery.max_attempts', 3));

        try {
            return DB::transaction(function () use (
                $company,
                $resolvedBranchId,
                $eventCode,
                $channel,
                $effectivePayload,
                $recipientSnapshot,
                $template,
                $rendered,
                $documentSubjectType,
                $documentSubjectId,
                $normalizedDedupe,
                $creditMicros,
                $actor,
                $availability,
                $maxAttempts,
                $whatsApp,
                $sendAt,
            ): CommunicationDeliveryRequest {
                $lockedExisting = CommunicationDeliveryRequest::query()
                    ->where('company_id', $company->id)
                    ->where('dedupe_key', $normalizedDedupe)
                    ->first();

                if ($lockedExisting !== null) {
                    return $lockedExisting;
                }

                $requestId = Str::uuid()->toString();
                $reservation = ['reservation_id' => Str::uuid()->toString(), 'reserved_micros' => 0];

                if ($channel->isChargeable() && $creditMicros > 0) {
                    $reservation = $this->credits->reserve(
                        $company,
                        $channel,
                        $creditMicros,
                        'communication_delivery',
                        $requestId,
                        $actor,
                    );
                }

                $creditState = $reservation['reserved_micros'] > 0 ? 'reserved' : 'none';

                $request = CommunicationDeliveryRequest::query()->create([
                    'id' => $requestId,
                    'company_id' => $company->id,
                    'branch_id' => $resolvedBranchId,
                    'event_code' => $eventCode,
                    'channel' => $channel->value,
                    'provider_key' => $availability['provider_key'],
                    'template_id' => $template?->id,
                    'template_version' => $rendered['template_version'],
                    'rendered_subject' => $rendered['subject'],
                    'rendered_body' => $rendered['body'],
                    'subject_type' => $documentSubjectType !== 'unknown' ? $documentSubjectType : null,
                    'subject_id' => $documentSubjectId !== '' ? $documentSubjectId : null,
                    'status' => CommunicationDeliveryStatus::Queued->value,
                    'max_attempts' => $maxAttempts,
                    'credit_micros' => $reservation['reserved_micros'],
                    'credit_state' => $creditState,
                    'dedupe_key' => $normalizedDedupe,
                    'payload' => array_merge($effectivePayload, [
                        '_credit_micros' => $reservation['reserved_micros'],
                        '_reservation_id' => $reservation['reservation_id'],
                    ]),
                    'recipient_snapshot' => $recipientSnapshot,
                    'queued_at' => now(),
                    'initiated_by_user_id' => $actor?->id,
                    ...($whatsApp['attributes'] ?? []),
                ]);

                DB::afterCommit(fn () => ProcessCommunicationDeliveryJob::dispatch($request->id)->delay($sendAt));

                return $request;
            });
        } catch (QueryException $exception) {
            // Concurrent duplicate dedupe_key submission: return the committed winner idempotently.
            $winner = CommunicationDeliveryRequest::query()
                ->where('company_id', $company->id)
                ->where('dedupe_key', $normalizedDedupe)
                ->first();

            if ($winner !== null) {
                return $winner;
            }

            throw $exception;
        }
    }

    /**
     * WhatsApp always sends an approved Meta template, so the stored text is the
     * template filled with this message's values rather than the caller's wording.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $recipientSnapshot
     * @return array{payload: array<string, mixed>, attributes: array<string, string>}
     */
    private function prepareWhatsApp(
        Company $company,
        ?Branch $branch,
        string $eventCode,
        array $payload,
        array $recipientSnapshot,
        ?User $actor,
    ): array {
        $contact = $payload['to_whatsapp'] ?? $payload['to_mobile'] ?? null;
        $language = is_string($payload['language'] ?? null) ? $payload['language'] : WhatsAppTemplateService::DEFAULT_LANGUAGE;

        $blocked = app(WhatsAppDeliveryGate::class)->blockReason($company, $branch, $eventCode, $contact, $actor, $language);
        if ($blocked !== null) {
            throw new CommunicationConsentException($blocked['message']);
        }

        $purpose = WhatsAppMessagePurpose::forEvent($eventCode);
        $recipient = WhatsAppPhoneNumber::normalize($contact);
        $templates = app(WhatsAppTemplateService::class);
        $template = $purpose !== null ? $templates->resolve($purpose, $language) : null;
        if ($purpose === null || $recipient === null || $template === null) {
            throw new CommunicationConsentException('This WhatsApp message is no longer available.');
        }

        $values = array_merge([
            'company_name' => $company->name,
            'document_label' => $payload['subject'] ?? null,
            'recipient_name' => $recipientSnapshot['recipient_name'] ?? 'Customer',
        ], is_array($payload['template_variables'] ?? null) ? $payload['template_variables'] : []);

        return [
            'payload' => [
                ...$payload,
                'to_whatsapp' => '+'.$recipient,
                'body' => $templates->preview($purpose, $template, $values),
                'template_variables' => array_intersect_key($values, array_flip($purpose->variables())),
            ],
            'attributes' => [
                'whatsapp_template_id' => $template->id,
                'message_category' => $template->category,
                'recipient_hash' => WhatsAppPhoneNumber::hash($recipient),
            ],
        ];
    }

    private function isCompanyPolicyDisabled(
        Company $company,
        ?string $branchId,
        string $eventCode,
        CommunicationChannel $channel,
    ): bool {
        $branchScope = $branchId !== null ? CompanyCommunicationPreference::scopeKeyFor($branchId) : null;
        $companyScope = CompanyCommunicationPreference::scopeKeyFor(null);

        $rows = CompanyCommunicationPreference::query()
            ->where('company_id', $company->id)
            ->where('event_code', $eventCode)
            ->where('channel', $channel->value)
            ->whereIn('branch_scope_key', array_values(array_filter([$branchScope, $companyScope])))
            ->get()
            ->keyBy('branch_scope_key');

        $effective = ($branchScope !== null ? $rows->get($branchScope) : null) ?? $rows->get($companyScope);

        return $effective !== null && ! $effective->enabled;
    }
}
