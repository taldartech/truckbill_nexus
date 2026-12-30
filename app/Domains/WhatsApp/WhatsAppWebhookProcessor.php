<?php

declare(strict_types=1);

namespace App\Domains\WhatsApp;

use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Communications\Providers\MetaWhatsAppCommunicationProvider;
use App\Domains\Communications\Webhooks\CommunicationCallbackProcessor;
use App\Models\CommunicationDeliveryAttempt;
use App\Models\CommunicationDeliveryRequest;
use App\Models\WhatsAppInboundMessage;
use App\Models\WhatsAppTemplate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Applies authenticated Meta events. Each event stands alone, so one bad event never
 * discards the rest of a batch, and repeated or late events are harmless.
 */
final class WhatsAppWebhookProcessor
{
    public function __construct(
        private readonly CommunicationCallbackProcessor $callbacks,
        private readonly WhatsAppOptOutService $optOuts,
    ) {}

    /**
     * @param  array<mixed>  $payload
     * @return bool False when Meta should deliver the batch again.
     */
    public function process(array $payload): bool
    {
        $complete = true;

        foreach ($this->listOfArrays($payload['entry'] ?? null) as $entry) {
            foreach ($this->listOfArrays($entry['changes'] ?? null) as $change) {
                $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                $accountId = (string) ($entry['id'] ?? '');

                $handlers = match ($change['field'] ?? null) {
                    'messages' => $this->messageHandlers($value),
                    'message_template_status_update' => [fn (): bool => $this->applyTemplateStatus($accountId, $value)],
                    'template_category_update' => [fn (): bool => $this->applyTemplateCategory($accountId, $value)],
                    default => [],
                };

                foreach ($handlers as $handler) {
                    try {
                        $complete = $handler() && $complete;
                    } catch (Throwable $exception) {
                        report($exception);
                        $complete = false;
                    }
                }
            }
        }

        return $complete;
    }

    /**
     * @param  array<string, mixed>  $value
     * @return list<callable(): bool>
     */
    private function messageHandlers(array $value): array
    {
        $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');
        if ($phoneNumberId === '' || $phoneNumberId !== trim((string) config('whatsapp.phone_number_id'))) {
            return [];
        }

        return [
            ...array_map(
                fn (array $status): callable => fn (): bool => $this->applyStatus($phoneNumberId, $status),
                $this->listOfArrays($value['statuses'] ?? null),
            ),
            ...array_map(
                fn (array $message): callable => fn (): bool => $this->recordInbound($phoneNumberId, $message),
                $this->listOfArrays($value['messages'] ?? null),
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $status
     */
    private function applyStatus(string $phoneNumberId, array $status): bool
    {
        $messageId = (string) ($status['id'] ?? '');
        $newStatus = match ($status['status'] ?? null) {
            'sent' => CommunicationDeliveryStatus::Sent,
            'delivered' => CommunicationDeliveryStatus::Delivered,
            'read' => CommunicationDeliveryStatus::Read,
            'failed' => CommunicationDeliveryStatus::Failed,
            default => null,
        };
        if ($messageId === '' || $newStatus === null) {
            return true;
        }

        $callbackReference = (string) ($status['biz_opaque_callback_data'] ?? '');
        if (! $this->linkUnidentifiedAttempt($phoneNumberId, $messageId, $callbackReference)) {
            return false;
        }

        $occurredAt = $this->timestamp($status['timestamp'] ?? null);
        $error = $this->listOfArrays($status['errors'] ?? null)[0] ?? [];
        $summary = [
            'status' => $newStatus->value,
            'error_code' => $error['code'] ?? null,
            'pricing' => $this->pricing($status),
        ];

        $this->callbacks->process([
            'provider_key' => MetaWhatsAppCommunicationProvider::KEY,
            'events' => [[
                'provider_event_id' => 'meta:'.hash('sha256', $messageId.':'.$newStatus->value),
                'provider_reference' => $messageId,
                'provider_account_ref' => $phoneNumberId,
                'claimed_company_id' => null,
                'status' => $newStatus,
                'reported_status' => $newStatus->value,
                'event_timestamp' => $occurredAt,
            ]],
            'payload_hash' => hash('sha256', (string) json_encode($summary)),
            'raw_payload' => $summary,
        ]);

        $this->recordMilestone($messageId, $newStatus, $occurredAt, $error, $summary['pricing']);

        return true;
    }

    /**
     * A request that timed out has no Meta message ID yet. The reference sent with it
     * comes back here, which settles whether the message really went out.
     *
     * @return bool False when the send is still being recorded and Meta should retry.
     */
    private function linkUnidentifiedAttempt(string $phoneNumberId, string $messageId, string $callbackReference): bool
    {
        [$requestId, $attemptNumber] = array_pad(explode(':', $callbackReference, 2), 2, '');
        if (! Str::isUuid($requestId) || ! ctype_digit($attemptNumber)) {
            return true;
        }

        return DB::transaction(function () use ($phoneNumberId, $messageId, $callbackReference, $requestId, $attemptNumber): bool {
            $delivery = CommunicationDeliveryRequest::query()
                ->whereKey($requestId)
                ->where('channel', CommunicationChannel::WhatsApp->value)
                ->lockForUpdate()
                ->first();
            if ($delivery === null) {
                return true;
            }

            $attempt = CommunicationDeliveryAttempt::query()
                ->where('delivery_request_id', $delivery->id)
                ->where('attempt_number', (int) $attemptNumber)
                ->first();

            if ($attempt === null) {
                if ($delivery->status !== CommunicationDeliveryStatus::ReconciliationRequired->value) {
                    return $delivery->status !== CommunicationDeliveryStatus::Processing->value;
                }
                $attempt = new CommunicationDeliveryAttempt([
                    'delivery_request_id' => $delivery->id,
                    'attempt_number' => (int) $attemptNumber,
                    'idempotency_key' => $callbackReference,
                    'status' => CommunicationDeliveryStatus::ReconciliationRequired->value,
                    'attempted_at' => now(),
                ]);
            }

            if (blank($attempt->provider_reference)) {
                $attempt->fill([
                    'provider_key' => MetaWhatsAppCommunicationProvider::KEY,
                    'provider_account_ref' => $phoneNumberId,
                    'provider_reference' => $messageId,
                ])->save();
            }

            return true;
        });
    }

    /**
     * @param  array<string, mixed>  $error
     * @param  array<string, mixed>|null  $pricing
     */
    private function recordMilestone(
        string $messageId,
        CommunicationDeliveryStatus $status,
        CarbonImmutable $occurredAt,
        array $error,
        ?array $pricing,
    ): void {
        DB::transaction(function () use ($messageId, $status, $occurredAt, $error, $pricing): void {
            $delivery = $this->deliveryFor($messageId);
            if ($delivery === null) {
                return;
            }

            $column = match ($status) {
                CommunicationDeliveryStatus::Sent => 'sent_at',
                CommunicationDeliveryStatus::Delivered => 'delivered_at',
                CommunicationDeliveryStatus::Read => 'read_at',
                default => null,
            };
            if ($column !== null) {
                $delivery->{$column} ??= $occurredAt;
            }
            $delivery->provider_pricing ??= $pricing;
            $delivery->is_billable ??= $pricing['billable'] ?? null;

            if ($status === CommunicationDeliveryStatus::Failed && $delivery->status === $status->value) {
                $details = $error['error_data']['details'] ?? $error['title'] ?? 'Meta could not deliver this message.';
                $delivery->last_error_code = isset($error['code']) ? 'meta_'.$error['code'] : 'meta_failed';
                $delivery->last_error_message = mb_substr(WhatsAppPhoneNumber::redact((string) $details), 0, 512);
            }

            $delivery->save();
        });
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function recordInbound(string $phoneNumberId, array $message): bool
    {
        $messageId = (string) ($message['id'] ?? '');
        if ($messageId === '') {
            return true;
        }

        DB::transaction(function () use ($phoneNumberId, $message, $messageId): void {
            $text = $message['text']['body'] ?? $message['button']['text'] ?? $message['interactive']['button_reply']['title'] ?? null;
            $text = is_string($text) ? $text : null;
            $sender = preg_replace('/\D+/', '', (string) ($message['from'] ?? '')) ?: null;
            $repliedTo = $this->deliveryFor((string) ($message['context']['id'] ?? ''));
            $phoneHash = $sender !== null ? WhatsAppPhoneNumber::hash($sender) : $repliedTo?->recipient_hash;
            $action = $this->optOuts->actionFor($text);

            $inbound = WhatsAppInboundMessage::query()->createOrFirst(
                ['meta_message_id' => $messageId],
                [
                    'phone_number_id' => $phoneNumberId,
                    'company_id' => $repliedTo?->company_id,
                    'delivery_request_id' => $repliedTo?->id,
                    'phone_hash' => $phoneHash,
                    'sender_encrypted' => $sender,
                    'message_type' => mb_substr((string) ($message['type'] ?? 'unknown'), 0, 32),
                    'body_encrypted' => $text,
                    'action' => $action,
                    'received_at' => $this->timestamp($message['timestamp'] ?? null),
                ],
            );

            if ($inbound->wasRecentlyCreated && $action !== null && $phoneHash !== null) {
                $masked = $sender !== null
                    ? WhatsAppPhoneNumber::mask($sender)
                    : WhatsAppPhoneNumber::mask($repliedTo?->payload['to_whatsapp'] ?? null);
                $this->optOuts->record($phoneHash, $masked, $action, 'whatsapp_reply');
            }
        });

        return true;
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function applyTemplateStatus(string $accountId, array $value): bool
    {
        $event = strtoupper((string) ($value['event'] ?? ''));
        $reason = (string) ($value['reason'] ?? '');
        if ($event !== '') {
            $this->templateFor($accountId, $value)?->update([
                'status' => $event === 'REINSTATED' ? 'APPROVED' : mb_substr($event, 0, 32),
                'status_changed_at' => now(),
                'rejection_reason' => $reason !== '' && $reason !== 'NONE' ? mb_substr($reason, 0, 512) : null,
            ]);
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function applyTemplateCategory(string $accountId, array $value): bool
    {
        // Without previous_category this is advance notice of a change, not the change itself.
        $category = strtoupper((string) ($value['new_category'] ?? ''));
        if ($category !== '' && isset($value['previous_category'])) {
            $this->templateFor($accountId, $value)?->update(['category' => mb_substr($category, 0, 32)]);
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function templateFor(string $accountId, array $value): ?WhatsAppTemplate
    {
        if ($accountId !== trim((string) config('whatsapp.business_account_id'))) {
            return null;
        }

        return WhatsAppTemplate::query()
            ->where('business_account_id', $accountId)
            ->where('meta_template_id', (string) ($value['message_template_id'] ?? ''))
            ->first();
    }

    private function deliveryFor(string $messageId): ?CommunicationDeliveryRequest
    {
        if ($messageId === '') {
            return null;
        }

        $requestId = CommunicationDeliveryAttempt::query()
            ->where('provider_key', MetaWhatsAppCommunicationProvider::KEY)
            ->where('provider_reference', $messageId)
            ->value('delivery_request_id');

        return $requestId !== null
            ? CommunicationDeliveryRequest::query()->whereKey($requestId)->lockForUpdate()->first()
            : null;
    }

    /**
     * @param  array<string, mixed>  $status
     * @return array<string, mixed>|null
     */
    private function pricing(array $status): ?array
    {
        $pricing = is_array($status['pricing'] ?? null) ? $status['pricing'] : [];
        $known = array_intersect_key($pricing, array_flip(['billable', 'pricing_model', 'type', 'category']));

        if (isset($known['billable'])) {
            $known['billable'] = (bool) $known['billable'];
        }

        return $known !== [] ? $known : null;
    }

    private function timestamp(mixed $value): CarbonImmutable
    {
        return is_numeric($value)
            ? CarbonImmutable::createFromTimestamp((int) $value, (string) config('app.timezone'))
            : CarbonImmutable::now();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listOfArrays(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
