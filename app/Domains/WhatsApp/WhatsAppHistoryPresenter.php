<?php

declare(strict_types=1);

namespace App\Domains\WhatsApp;

use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use App\Models\CommunicationDeliveryRequest;

/**
 * One presentation of a sent message for the internal, owner and document screens.
 * Phone numbers are always masked.
 */
final class WhatsAppHistoryPresenter
{
    /**
     * @return array<string, mixed>
     */
    public function present(CommunicationDeliveryRequest $message): array
    {
        $snapshot = $message->recipient_snapshot ?? [];
        $payload = $message->payload ?? [];
        $status = CommunicationDeliveryStatus::from($message->status);

        return [
            'id' => $message->id,
            'message' => WhatsAppMessagePurpose::forEvent($message->event_code)?->label() ?? $message->event_code,
            'reference' => $payload['subject'] ?? null,
            'recipient_name' => $snapshot['recipient_name'] ?? null,
            'recipient_phone' => WhatsAppPhoneNumber::mask($payload['to_whatsapp'] ?? null),
            'branch_name' => $message->branch?->name,
            'sent_by' => $message->initiatedBy !== null ? $message->initiatedBy->name : 'Automatic',
            'status' => $this->label($status),
            'problem' => $message->last_error_message,
            'meta_message_id' => $message->attempts->sortByDesc('attempt_number')->first()?->provider_reference,
            'created_at' => $message->created_at?->toIso8601String(),
            'delivered_at' => $message->delivered_at?->toIso8601String(),
            'read_at' => $message->read_at?->toIso8601String(),
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function statusOptions(): array
    {
        return array_map(fn (CommunicationDeliveryStatus $status): array => [
            'value' => $status->value,
            'label' => $this->label($status),
        ], CommunicationDeliveryStatus::cases());
    }

    private function label(CommunicationDeliveryStatus $status): string
    {
        return $status === CommunicationDeliveryStatus::ReconciliationRequired
            ? 'Uncertain'
            : $status->label();
    }
}
