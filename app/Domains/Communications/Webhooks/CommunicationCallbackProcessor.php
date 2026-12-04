<?php

declare(strict_types=1);

namespace App\Domains\Communications\Webhooks;

use App\Domains\Communications\CommunicationCreditService;
use App\Domains\Communications\CommunicationDeliveryStateMachine;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Models\CommunicationDeliveryAttempt;
use App\Models\CommunicationDeliveryRequest;
use App\Models\CommunicationWebhookReceipt;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Applies authenticated communication callbacks with strict provider/account/company isolation,
 * replay protection, monotonic delivery transitions, and idempotent credit reconciliation.
 */
final class CommunicationCallbackProcessor
{
    public function __construct(
        private readonly CommunicationDeliveryStateMachine $stateMachine = new CommunicationDeliveryStateMachine,
        private readonly CommunicationCreditService $credits = new CommunicationCreditService,
    ) {}

    /**
     * @param  array{
     *     provider_key: string,
     *     events: non-empty-list<array{
     *         provider_event_id: string,
     *         provider_reference: string,
     *         provider_account_ref: ?string,
     *         claimed_company_id: ?string,
     *         status: CommunicationDeliveryStatus,
     *         reported_status: string,
     *         event_timestamp: CarbonImmutable,
     *     }>,
     *     payload_hash: string,
     *     raw_payload: array<string, mixed>,
     * }  $authenticated
     * @return array{http_status: int, body: array<string, mixed>}
     */
    public function process(array $authenticated): array
    {
        $providerKey = $authenticated['provider_key'];
        $payloadHash = $authenticated['payload_hash'];
        $rawPayload = $authenticated['raw_payload'];

        $matchedCount = 0;
        $duplicateCount = 0;
        $ignoredCount = 0;

        foreach ($authenticated['events'] as $event) {
            $result = DB::transaction(function () use ($providerKey, $payloadHash, $rawPayload, $event): array {
                $existingReceipt = CommunicationWebhookReceipt::query()
                    ->where('provider_key', $providerKey)
                    ->where('provider_event_id', $event['provider_event_id'])
                    ->lockForUpdate()
                    ->first();

                if ($existingReceipt !== null) {
                    return [
                        'http_status' => 200,
                        'outcome' => 'duplicate',
                        'matched' => $existingReceipt->delivery_request_id !== null,
                    ];
                }

                $attemptQuery = CommunicationDeliveryAttempt::query()
                    ->where('provider_key', $providerKey)
                    ->where('provider_reference', $event['provider_reference']);

                if ($event['provider_account_ref'] !== null && $event['provider_account_ref'] !== '') {
                    $attemptQuery->where('provider_account_ref', $event['provider_account_ref']);
                }

                $attempt = $attemptQuery
                    ->orderByDesc('attempt_number')
                    ->lockForUpdate()
                    ->first();

                if ($attempt === null) {
                    CommunicationWebhookReceipt::query()->create([
                        'id' => (string) Str::uuid(),
                        'provider_key' => $providerKey,
                        'provider_account_ref' => $event['provider_account_ref'],
                        'provider_event_id' => $event['provider_event_id'],
                        'provider_reference' => $event['provider_reference'],
                        'delivery_request_id' => null,
                        'company_id' => null,
                        'signature_status' => 'verified',
                        'processing_status' => 'unmatched',
                        'reported_status' => $event['reported_status'],
                        'event_timestamp' => $event['event_timestamp'],
                        'payload_hash' => $payloadHash,
                        'payload' => $rawPayload,
                        'rejection_reason' => 'No matching delivery attempt for provider/account/reference.',
                        'received_at' => now(),
                    ]);

                    Log::warning('communication.callback.unmatched', [
                        'provider_key' => $providerKey,
                        'provider_account_ref' => $event['provider_account_ref'],
                        'provider_reference' => $event['provider_reference'],
                    ]);

                    return [
                        'http_status' => 200,
                        'outcome' => 'unmatched',
                        'matched' => false,
                    ];
                }

                /** @var CommunicationDeliveryRequest|null $delivery */
                $delivery = CommunicationDeliveryRequest::query()
                    ->with('company')
                    ->whereKey($attempt->delivery_request_id)
                    ->lockForUpdate()
                    ->first();

                if ($delivery === null) {
                    return [
                        'http_status' => 200,
                        'outcome' => 'unmatched',
                        'matched' => false,
                    ];
                }

                if ($delivery->provider_key !== null && $delivery->provider_key !== $providerKey) {
                    return $this->rejectMismatch(
                        $providerKey,
                        $event,
                        $delivery,
                        $payloadHash,
                        $rawPayload,
                        'Cross-provider delivery mismatch.',
                    );
                }

                if (
                    $delivery->provider_account_ref !== null
                    && $event['provider_account_ref'] !== null
                    && $delivery->provider_account_ref !== $event['provider_account_ref']
                ) {
                    return $this->rejectMismatch(
                        $providerKey,
                        $event,
                        $delivery,
                        $payloadHash,
                        $rawPayload,
                        'Cross-account provider reference mismatch.',
                    );
                }

                if ($event['claimed_company_id'] !== null && $event['claimed_company_id'] !== $delivery->company_id) {
                    return $this->rejectMismatch(
                        $providerKey,
                        $event,
                        $delivery,
                        $payloadHash,
                        $rawPayload,
                        'Payload company_id does not match delivery company ownership.',
                    );
                }

                $currentStatus = CommunicationDeliveryStatus::from($delivery->status);
                $transition = $this->stateMachine->classifyCallbackTransition($currentStatus, $event['status']);

                if ($transition === 'invalid') {
                    CommunicationWebhookReceipt::query()->create([
                        'id' => (string) Str::uuid(),
                        'provider_key' => $providerKey,
                        'provider_account_ref' => $event['provider_account_ref'],
                        'provider_event_id' => $event['provider_event_id'],
                        'provider_reference' => $event['provider_reference'],
                        'delivery_request_id' => $delivery->id,
                        'company_id' => $delivery->company_id,
                        'signature_status' => 'verified',
                        'processing_status' => 'rejected',
                        'reported_status' => $event['reported_status'],
                        'event_timestamp' => $event['event_timestamp'],
                        'payload_hash' => $payloadHash,
                        'payload' => $rawPayload,
                        'rejection_reason' => 'Disallowed state transition '.$currentStatus->value.' -> '.$event['status']->value,
                        'received_at' => now(),
                    ]);

                    return [
                        'http_status' => 422,
                        'outcome' => 'invalid_transition',
                        'matched' => true,
                        'reason' => 'Invalid delivery state transition from '.$currentStatus->value.' to '.$event['status']->value,
                    ];
                }

                if ($transition === 'idempotent_ignore') {
                    CommunicationWebhookReceipt::query()->create([
                        'id' => (string) Str::uuid(),
                        'provider_key' => $providerKey,
                        'provider_account_ref' => $event['provider_account_ref'],
                        'provider_event_id' => $event['provider_event_id'],
                        'provider_reference' => $event['provider_reference'],
                        'delivery_request_id' => $delivery->id,
                        'company_id' => $delivery->company_id,
                        'signature_status' => 'verified',
                        'processing_status' => 'ignored',
                        'reported_status' => $event['reported_status'],
                        'event_timestamp' => $event['event_timestamp'],
                        'payload_hash' => $payloadHash,
                        'payload' => $rawPayload,
                        'rejection_reason' => 'Out-of-order or duplicate milestone ('.$currentStatus->value.' >= '.$event['status']->value.').',
                        'received_at' => now(),
                    ]);

                    return [
                        'http_status' => 200,
                        'outcome' => 'ignored',
                        'matched' => true,
                    ];
                }

                $nextCreditState = $delivery->credit_state;
                $creditMicros = $delivery->credit_micros > 0
                    ? $delivery->credit_micros
                    : (int) (($delivery->payload ?? [])['_credit_micros'] ?? 0);

                if ($creditMicros > 0) {
                    if (in_array($event['status'], [CommunicationDeliveryStatus::Failed, CommunicationDeliveryStatus::Cancelled], true)) {
                        $nextCreditState = 'released';
                    } elseif (in_array($event['status'], [
                        CommunicationDeliveryStatus::Sent,
                        CommunicationDeliveryStatus::Delivered,
                        CommunicationDeliveryStatus::Read,
                    ], true)) {
                        $nextCreditState = 'consumed';
                    }
                }

                $delivery->update([
                    'status' => $event['status']->value,
                    'execution_token' => null,
                    'credit_state' => $nextCreditState,
                    'completed_at' => $event['status']->isTerminal()
                        ? ($delivery->completed_at ?? $event['event_timestamp'])
                        : $delivery->completed_at,
                ]);

                $attempt->update([
                    'status' => $event['status']->value,
                    'provider_response' => trim(($attempt->provider_response ?? '')."\ncallback:".$event['reported_status']),
                ]);

                $this->reconcileCredits($delivery, $event['status']);

                CommunicationWebhookReceipt::query()->create([
                    'id' => (string) Str::uuid(),
                    'provider_key' => $providerKey,
                    'provider_account_ref' => $event['provider_account_ref'],
                    'provider_event_id' => $event['provider_event_id'],
                    'provider_reference' => $event['provider_reference'],
                    'delivery_request_id' => $delivery->id,
                    'company_id' => $delivery->company_id,
                    'signature_status' => 'verified',
                    'processing_status' => 'processed',
                    'reported_status' => $event['reported_status'],
                    'event_timestamp' => $event['event_timestamp'],
                    'payload_hash' => $payloadHash,
                    'payload' => $rawPayload,
                    'received_at' => now(),
                ]);

                return [
                    'http_status' => 200,
                    'outcome' => 'processed',
                    'matched' => true,
                ];
            });

            if ($result['http_status'] !== 200) {
                return [
                    'http_status' => $result['http_status'],
                    'body' => [
                        'accepted' => false,
                        'reason' => $result['reason'] ?? 'Callback rejected.',
                    ],
                ];
            }

            if ($result['matched']) {
                $matchedCount++;
            }
            if ($result['outcome'] === 'duplicate') {
                $duplicateCount++;
            }
            if ($result['outcome'] === 'ignored') {
                $ignoredCount++;
            }
        }

        return [
            'http_status' => 200,
            'body' => [
                'accepted' => true,
                'matched' => $matchedCount > 0,
                'duplicate' => $duplicateCount > 0 && $matchedCount === $duplicateCount,
                'ignored' => $ignoredCount > 0,
            ],
        ];
    }

    /**
     * @param  array{
     *     provider_event_id: string,
     *     provider_reference: string,
     *     provider_account_ref: ?string,
     *     claimed_company_id: ?string,
     *     status: CommunicationDeliveryStatus,
     *     reported_status: string,
     *     event_timestamp: CarbonImmutable,
     * }  $event
     * @param  array<string, mixed>  $rawPayload
     * @return array{http_status: int, outcome: string, matched: bool, reason: string}
     */
    private function rejectMismatch(
        string $providerKey,
        array $event,
        CommunicationDeliveryRequest $delivery,
        string $payloadHash,
        array $rawPayload,
        string $reason,
    ): array {
        CommunicationWebhookReceipt::query()->create([
            'id' => (string) Str::uuid(),
            'provider_key' => $providerKey,
            'provider_account_ref' => $event['provider_account_ref'],
            'provider_event_id' => $event['provider_event_id'],
            'provider_reference' => $event['provider_reference'],
            'delivery_request_id' => $delivery->id,
            'company_id' => $delivery->company_id,
            'signature_status' => 'verified',
            'processing_status' => 'rejected',
            'reported_status' => $event['reported_status'],
            'event_timestamp' => $event['event_timestamp'],
            'payload_hash' => $payloadHash,
            'payload' => $rawPayload,
            'rejection_reason' => $reason,
            'received_at' => now(),
        ]);

        return [
            'http_status' => 422,
            'outcome' => 'rejected',
            'matched' => false,
            'reason' => $reason,
        ];
    }

    private function reconcileCredits(CommunicationDeliveryRequest $delivery, CommunicationDeliveryStatus $status): void
    {
        $payload = is_array($delivery->payload) ? $delivery->payload : [];
        $creditMicros = $delivery->credit_micros > 0
            ? $delivery->credit_micros
            : (int) ($payload['_credit_micros'] ?? 0);
        if ($creditMicros <= 0 || $delivery->company === null) {
            return;
        }

        $channel = CommunicationChannel::from($delivery->channel);

        if (in_array($status, [CommunicationDeliveryStatus::Failed, CommunicationDeliveryStatus::Cancelled], true)) {
            $this->credits->releaseReservation(
                $delivery->company,
                $channel,
                $creditMicros,
                'communication_delivery',
                $delivery->id,
            );
        } elseif (in_array($status, [
            CommunicationDeliveryStatus::Sent,
            CommunicationDeliveryStatus::Delivered,
            CommunicationDeliveryStatus::Read,
        ], true)) {
            $this->credits->markReservationConsumed(
                $delivery->company,
                $channel,
                'communication_delivery',
                $delivery->id,
            );
        }
    }
}
