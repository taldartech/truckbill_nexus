<?php

declare(strict_types=1);

namespace App\Domains\Communications;

use App\Domains\Communications\Contracts\CommunicationProviderResult;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\WhatsApp\WhatsAppDeliveryGate;
use App\Jobs\ProcessCommunicationDeliveryJob;
use App\Models\CommunicationDeliveryAttempt;
use App\Models\CommunicationDeliveryRequest;
use App\Models\CommunicationEvent;
use App\Models\Company;
use App\Models\NotificationPreference;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Concurrency-safe communication delivery execution service.
 * Uses single-row atomic token claiming, avoids holding DB locks across network I/O,
 * revalidates consent/entitlement/preferences immediately before external dispatch,
 * and enforces exact credit settlement and safe retry vs reconciliation policies.
 */
final class CommunicationDeliveryExecutor
{
    public function execute(
        string $deliveryRequestId,
        CommunicationProviderRegistry $providers,
        CommunicationCreditService $credits,
        ?CommunicationConsentService $consent = null,
        ?SubscriptionEntitlementGate $entitlementGate = null,
    ): void {
        $consentService = $consent ?? app(CommunicationConsentService::class);
        $gate = $entitlementGate ?? app(SubscriptionEntitlementGate::class);
        $token = Str::uuid()->toString();

        $claimedRows = CommunicationDeliveryRequest::query()
            ->whereKey($deliveryRequestId)
            ->whereIn('status', [
                CommunicationDeliveryStatus::Pending->value,
                CommunicationDeliveryStatus::Queued->value,
            ])
            ->where(function ($query): void {
                $query->whereNull('next_retry_at')
                    ->orWhere('next_retry_at', '<=', now());
            })
            ->update([
                'status' => CommunicationDeliveryStatus::Processing->value,
                'execution_token' => $token,
                'processing_started_at' => now(),
                'updated_at' => now(),
            ]);

        if ($claimedRows !== 1) {
            return;
        }

        $request = CommunicationDeliveryRequest::query()
            ->with('company')
            ->find($deliveryRequestId);

        if ($request === null || $request->execution_token !== $token) {
            return;
        }

        $channel = CommunicationChannel::from($request->channel);
        $payload = is_array($request->payload) ? $request->payload : [];
        $creditMicros = $request->credit_micros > 0
            ? $request->credit_micros
            : (int) ($payload['_credit_micros'] ?? 0);

        // Guard against duplicate execution if a prior accepted/sent/ambiguous attempt already exists.
        $blockingAttempt = CommunicationDeliveryAttempt::query()
            ->where('delivery_request_id', $request->id)
            ->whereIn('status', [
                CommunicationDeliveryStatus::Accepted->value,
                CommunicationDeliveryStatus::Sent->value,
                CommunicationDeliveryStatus::Delivered->value,
                CommunicationDeliveryStatus::Read->value,
                CommunicationDeliveryStatus::ReconciliationRequired->value,
            ])
            ->orderByDesc('attempt_number')
            ->first();

        if ($blockingAttempt !== null) {
            $this->syncFromBlockingAttempt($request, $blockingAttempt, $channel, $creditMicros, $credits, $token);

            return;
        }

        // Dispatch-time revalidation (never hold a DB transaction lock across external HTTP/mail calls).
        $guardFailure = $this->revalidateBeforeDispatch($request, $channel, $payload, $providers, $consentService, $gate);
        if ($guardFailure !== null) {
            $this->finalizePreDispatchCancellation(
                $request,
                $channel,
                $creditMicros,
                $credits,
                $token,
                $guardFailure['status'],
                $guardFailure['code'],
                $guardFailure['message'],
            );

            return;
        }

        $attemptNumber = $this->reserveAttemptNumber($request->id);
        $idempotencyKey = $request->id.':'.$attemptNumber;
        $providerPayload = array_merge($payload, ['_idempotency_key' => $idempotencyKey]);

        try {
            $result = $providers->forChannel($channel)->dispatch($request, $providerPayload);
        } catch (Throwable $exception) {
            $this->recordAmbiguousFailure(
                $request,
                $attemptNumber,
                $idempotencyKey,
                $token,
                'provider_exception',
                $exception->getMessage(),
            );

            return;
        }

        $this->persistOutcome(
            $request,
            $channel,
            $attemptNumber,
            $idempotencyKey,
            $creditMicros,
            $credits,
            $token,
            $result,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: CommunicationDeliveryStatus, code: string, message: string}|null
     */
    private function revalidateBeforeDispatch(
        CommunicationDeliveryRequest $request,
        CommunicationChannel $channel,
        array $payload,
        CommunicationProviderRegistry $providers,
        CommunicationConsentService $consent,
        SubscriptionEntitlementGate $gate,
    ): ?array {
        $company = $request->company;
        if (! $company instanceof Company || $company->deactivated_at !== null || $company->trashed()) {
            return [
                'status' => CommunicationDeliveryStatus::Cancelled,
                'code' => 'company_inactive',
                'message' => 'Company is inactive or deactivated at dispatch time.',
            ];
        }

        $event = CommunicationEvent::query()->where('code', $request->event_code)->first();
        $isMandatory = $event !== null && $event->mandatory;

        if (! $isMandatory) {
            if ($channel->isChargeable() && ! $gate->allowsCreditConsumption($company)) {
                return [
                    'status' => CommunicationDeliveryStatus::Cancelled,
                    'code' => 'subscription_ineligible',
                    'message' => 'Subscription entitlement no longer allows chargeable communication dispatch.',
                ];
            }

            $snapshot = is_array($request->recipient_snapshot) ? $request->recipient_snapshot : [];
            $sentBy = $snapshot['sent_by'] ?? null;
            if (is_int($sentBy) || (is_string($sentBy) && ctype_digit($sentBy))) {
                $optedOut = NotificationPreference::query()
                    ->where('company_id', $company->id)
                    ->where('user_id', (int) $sentBy)
                    ->where('event_code', $request->event_code)
                    ->where('channel', $channel->value)
                    ->where('enabled', false)
                    ->exists();

                if ($optedOut) {
                    return [
                        'status' => CommunicationDeliveryStatus::Cancelled,
                        'code' => 'preference_disabled',
                        'message' => 'Communication preference was disabled before dispatch.',
                    ];
                }
            }
        }

        if ($channel->isChargeable()) {
            $snapshot = is_array($request->recipient_snapshot) ? $request->recipient_snapshot : [];
            $subjectType = (string) ($snapshot['consent_subject_type'] ?? $snapshot['subject_type'] ?? 'unknown');
            $subjectId = (string) ($snapshot['consent_subject_id'] ?? $snapshot['subject_id'] ?? '');

            if (! $consent->allowsExternalDelivery($company, $channel, $subjectType, $subjectId, $request->event_code)) {
                return [
                    'status' => CommunicationDeliveryStatus::Cancelled,
                    'code' => 'consent_withdrawn',
                    'message' => 'Recipient consent was missing or withdrawn before dispatch.',
                ];
            }
        }

        if ($channel === CommunicationChannel::WhatsApp) {
            $blocked = app(WhatsAppDeliveryGate::class)->dispatchBlockReason($request);
            if ($blocked !== null) {
                return ['status' => CommunicationDeliveryStatus::Cancelled, ...$blocked];
            }
        }

        if (! $this->hasValidRecipientDestination($channel, $payload)) {
            return [
                'status' => CommunicationDeliveryStatus::Failed,
                'code' => 'invalid_recipient',
                'message' => 'Missing or invalid destination address for channel '.$channel->value.'.',
            ];
        }

        $availability = $providers->channelAvailability($channel);
        if (! $availability['available']) {
            return [
                'status' => CommunicationDeliveryStatus::Failed,
                'code' => 'channel_unavailable',
                'message' => $availability['reason'] ?? 'Communication channel is unavailable at dispatch time.',
            ];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function hasValidRecipientDestination(CommunicationChannel $channel, array $payload): bool
    {
        return match ($channel) {
            CommunicationChannel::Email => filter_var((string) ($payload['to_email'] ?? ''), FILTER_VALIDATE_EMAIL) !== false,
            CommunicationChannel::Sms => strlen(preg_replace('/\D+/', '', (string) ($payload['to_mobile'] ?? '')) ?? '') >= 10,
            CommunicationChannel::WhatsApp => strlen(preg_replace('/\D+/', '', (string) ($payload['to_whatsapp'] ?? $payload['to_mobile'] ?? '')) ?? '') >= 10,
            CommunicationChannel::InApp => true,
        };
    }

    private function reserveAttemptNumber(string $deliveryRequestId): int
    {
        return (int) DB::transaction(function () use ($deliveryRequestId): int {
            CommunicationDeliveryRequest::query()
                ->whereKey($deliveryRequestId)
                ->lockForUpdate()
                ->first();

            $latest = CommunicationDeliveryAttempt::query()
                ->where('delivery_request_id', $deliveryRequestId)
                ->orderByDesc('attempt_number')
                ->value('attempt_number');

            return ((int) ($latest ?? 0)) + 1;
        });
    }

    private function finalizePreDispatchCancellation(
        CommunicationDeliveryRequest $request,
        CommunicationChannel $channel,
        int $creditMicros,
        CommunicationCreditService $credits,
        string $token,
        CommunicationDeliveryStatus $status,
        string $code,
        string $message,
    ): void {
        DB::transaction(function () use (
            $request,
            $channel,
            $creditMicros,
            $credits,
            $token,
            $status,
            $code,
            $message,
        ): void {
            $updated = CommunicationDeliveryRequest::query()
                ->whereKey($request->id)
                ->where('execution_token', $token)
                ->update([
                    'status' => $status->value,
                    'execution_token' => null,
                    'last_error_code' => $code,
                    'last_error_message' => mb_substr($message, 0, 512),
                    'is_transient_failure' => false,
                    'credit_state' => $creditMicros > 0 ? 'released' : $request->credit_state,
                    'completed_at' => now(),
                    'updated_at' => now(),
                ]);

            if ($updated !== 1 || $creditMicros <= 0 || $request->company === null) {
                return;
            }

            $credits->releaseReservation(
                $request->company,
                $channel,
                $creditMicros,
                'communication_delivery',
                $request->id,
            );
        });
    }

    private function syncFromBlockingAttempt(
        CommunicationDeliveryRequest $request,
        CommunicationDeliveryAttempt $attempt,
        CommunicationChannel $channel,
        int $creditMicros,
        CommunicationCreditService $credits,
        string $token,
    ): void {
        $targetStatus = CommunicationDeliveryStatus::from($attempt->status);
        $isAmbiguous = $targetStatus === CommunicationDeliveryStatus::ReconciliationRequired;

        DB::transaction(function () use ($request, $attempt, $channel, $creditMicros, $credits, $token, $targetStatus, $isAmbiguous): void {
            CommunicationDeliveryRequest::query()
                ->whereKey($request->id)
                ->where('execution_token', $token)
                ->update([
                    'status' => $targetStatus->value,
                    'execution_token' => null,
                    'provider_key' => $attempt->provider_key ?? $request->provider_key,
                    'provider_account_ref' => $attempt->provider_account_ref ?? $request->provider_account_ref,
                    'credit_state' => $isAmbiguous ? 'reconciliation_pending' : ($creditMicros > 0 ? 'consumed' : $request->credit_state),
                    'completed_at' => $targetStatus->isTerminal() ? now() : null,
                    'updated_at' => now(),
                ]);

            if (! $isAmbiguous && $creditMicros > 0 && $request->company !== null) {
                $credits->markReservationConsumed($request->company, $channel, 'communication_delivery', $request->id);
            }
        });
    }

    private function persistOutcome(
        CommunicationDeliveryRequest $request,
        CommunicationChannel $channel,
        int $attemptNumber,
        string $idempotencyKey,
        int $creditMicros,
        CommunicationCreditService $credits,
        string $token,
        CommunicationProviderResult $result,
    ): void {
        try {
            DB::transaction(function () use (
                $request,
                $channel,
                $attemptNumber,
                $idempotencyKey,
                $creditMicros,
                $credits,
                $token,
                $result,
            ): void {
                // Ambiguous provider outcome must NEVER blindly release credits or retry automatically.
                if ($result->ambiguousOutcome || $result->status === CommunicationDeliveryStatus::ReconciliationRequired) {
                    $this->createAttemptSafely($request->id, $attemptNumber, $idempotencyKey, [
                        'status' => CommunicationDeliveryStatus::ReconciliationRequired->value,
                        'provider_key' => $result->providerKey,
                        'provider_account_ref' => $result->providerAccountRef,
                        'provider_reference' => $result->providerReference,
                        'provider_response' => $result->response,
                        'error_code' => $result->errorCode ?? 'ambiguous_outcome',
                        'is_transient' => $result->transientFailure,
                        'attempted_at' => now(),
                    ]);

                    CommunicationDeliveryRequest::query()
                        ->whereKey($request->id)
                        ->where('execution_token', $token)
                        ->update([
                            'status' => CommunicationDeliveryStatus::ReconciliationRequired->value,
                            'execution_token' => null,
                            'attempt_count' => $attemptNumber,
                            'provider_key' => $result->providerKey ?? $request->provider_key,
                            'provider_account_ref' => $result->providerAccountRef ?? $request->provider_account_ref,
                            'last_error_code' => $result->errorCode ?? 'ambiguous_outcome',
                            'last_error_message' => $result->response !== null ? mb_substr($result->response, 0, 512) : null,
                            'is_transient_failure' => $result->transientFailure,
                            'credit_state' => $creditMicros > 0 ? 'reconciliation_pending' : $request->credit_state,
                            'updated_at' => now(),
                        ]);

                    return;
                }

                // Transient non-ambiguous failure (e.g. 429): retry with backoff while preserving credit reservation.
                if ($result->transientFailure && $result->status === CommunicationDeliveryStatus::Failed) {
                    $maxAttempts = max(1, $request->max_attempts);
                    if ($attemptNumber < $maxAttempts) {
                        $backoff = $this->backoffSeconds($attemptNumber);
                        $nextRetryAt = now()->addSeconds($backoff);

                        $this->createAttemptSafely($request->id, $attemptNumber, $idempotencyKey, [
                            'status' => CommunicationDeliveryStatus::Failed->value,
                            'provider_key' => $result->providerKey,
                            'provider_account_ref' => $result->providerAccountRef,
                            'provider_reference' => $result->providerReference,
                            'provider_response' => $result->response,
                            'error_code' => $result->errorCode ?? 'transient_failure',
                            'is_transient' => true,
                            'attempted_at' => now(),
                        ]);

                        $updated = CommunicationDeliveryRequest::query()
                            ->whereKey($request->id)
                            ->where('execution_token', $token)
                            ->update([
                                'status' => CommunicationDeliveryStatus::Queued->value,
                                'execution_token' => null,
                                'attempt_count' => $attemptNumber,
                                'next_retry_at' => $nextRetryAt,
                                'last_error_code' => $result->errorCode ?? 'transient_failure',
                                'last_error_message' => $result->response !== null ? mb_substr($result->response, 0, 512) : null,
                                'is_transient_failure' => true,
                                'updated_at' => now(),
                            ]);

                        if ($updated === 1) {
                            DB::afterCommit(static fn () => ProcessCommunicationDeliveryJob::dispatch($request->id)->delay($nextRetryAt));
                        }

                        return;
                    }
                }

                // Terminal success, accepted, or final failure.
                $this->createAttemptSafely($request->id, $attemptNumber, $idempotencyKey, [
                    'status' => $result->status->value,
                    'provider_key' => $result->providerKey,
                    'provider_account_ref' => $result->providerAccountRef,
                    'provider_reference' => $result->providerReference,
                    'provider_response' => $result->response,
                    'error_code' => $result->errorCode,
                    'is_transient' => $result->transientFailure,
                    'attempted_at' => now(),
                ]);

                $nextCreditState = match (true) {
                    $creditMicros <= 0 => $request->credit_state,
                    $result->status === CommunicationDeliveryStatus::Failed => 'released',
                    default => 'consumed',
                };

                $updated = CommunicationDeliveryRequest::query()
                    ->whereKey($request->id)
                    ->where('execution_token', $token)
                    ->update([
                        'status' => $result->status->value,
                        'execution_token' => null,
                        'attempt_count' => $attemptNumber,
                        'provider_key' => $result->providerKey ?? $request->provider_key,
                        'provider_account_ref' => $result->providerAccountRef ?? $request->provider_account_ref,
                        'last_error_code' => $result->errorCode,
                        'last_error_message' => $result->status === CommunicationDeliveryStatus::Failed && $result->response !== null
                            ? mb_substr($result->response, 0, 512)
                            : null,
                        'is_transient_failure' => $result->transientFailure,
                        'credit_state' => $nextCreditState,
                        'completed_at' => $result->status->isTerminal() ? now() : null,
                        'updated_at' => now(),
                    ]);

                if ($updated !== 1 || $creditMicros <= 0 || $request->company === null) {
                    return;
                }

                if ($result->status === CommunicationDeliveryStatus::Failed) {
                    $credits->releaseReservation(
                        $request->company,
                        $channel,
                        $creditMicros,
                        'communication_delivery',
                        $request->id,
                    );
                } elseif (in_array($result->status, [
                    CommunicationDeliveryStatus::Accepted,
                    CommunicationDeliveryStatus::Sent,
                    CommunicationDeliveryStatus::Delivered,
                    CommunicationDeliveryStatus::Read,
                ], true)) {
                    $credits->markReservationConsumed(
                        $request->company,
                        $channel,
                        'communication_delivery',
                        $request->id,
                    );
                }
            });
        } catch (Throwable $persistenceError) {
            Log::critical('communication.delivery.persistence_failed_after_provider_call', [
                'delivery_request_id' => $request->id,
                'provider_key' => $result->providerKey,
                'provider_reference' => $result->providerReference,
                'provider_status' => $result->status->value,
                'error' => $persistenceError->getMessage(),
            ]);

            $this->fallbackMarkReconciliationRequired($request, $token, $result->providerReference, $persistenceError->getMessage());
        }
    }

    private function recordAmbiguousFailure(
        CommunicationDeliveryRequest $request,
        int $attemptNumber,
        string $idempotencyKey,
        string $token,
        string $errorCode,
        string $message,
    ): void {
        try {
            DB::transaction(function () use ($request, $attemptNumber, $idempotencyKey, $token, $errorCode, $message): void {
                $this->createAttemptSafely($request->id, $attemptNumber, $idempotencyKey, [
                    'status' => CommunicationDeliveryStatus::ReconciliationRequired->value,
                    'provider_key' => $request->provider_key,
                    'provider_account_ref' => $request->provider_account_ref,
                    'provider_reference' => null,
                    'provider_response' => $message,
                    'error_code' => $errorCode,
                    'is_transient' => true,
                    'attempted_at' => now(),
                ]);

                CommunicationDeliveryRequest::query()
                    ->whereKey($request->id)
                    ->where('execution_token', $token)
                    ->update([
                        'status' => CommunicationDeliveryStatus::ReconciliationRequired->value,
                        'execution_token' => null,
                        'attempt_count' => $attemptNumber,
                        'last_error_code' => $errorCode,
                        'last_error_message' => mb_substr($message, 0, 512),
                        'is_transient_failure' => true,
                        'credit_state' => $request->credit_micros > 0 ? 'reconciliation_pending' : $request->credit_state,
                        'updated_at' => now(),
                    ]);
            });
        } catch (Throwable $fallbackError) {
            $this->fallbackMarkReconciliationRequired($request, $token, null, $fallbackError->getMessage());
        }
    }

    private function fallbackMarkReconciliationRequired(
        CommunicationDeliveryRequest $request,
        string $token,
        ?string $providerReference,
        string $message,
    ): void {
        try {
            CommunicationDeliveryRequest::query()
                ->whereKey($request->id)
                ->where('execution_token', $token)
                ->update([
                    'status' => CommunicationDeliveryStatus::ReconciliationRequired->value,
                    'execution_token' => null,
                    'last_error_code' => 'persistence_failure',
                    'last_error_message' => mb_substr(($providerReference !== null ? "ref={$providerReference}: " : '').$message, 0, 512),
                    'credit_state' => $request->credit_micros > 0 ? 'reconciliation_pending' : $request->credit_state,
                    'updated_at' => now(),
                ]);
        } catch (Throwable) {
            // DB unavailable; stale-processing recovery command handles orphaned rows cleanly.
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createAttemptSafely(
        string $deliveryRequestId,
        int $attemptNumber,
        string $idempotencyKey,
        array $attributes,
    ): void {
        try {
            CommunicationDeliveryAttempt::query()->create(array_merge($attributes, [
                'delivery_request_id' => $deliveryRequestId,
                'attempt_number' => $attemptNumber,
                'idempotency_key' => $idempotencyKey,
            ]));
        } catch (QueryException) {
            // Unique (delivery_request_id, attempt_number) guards against duplicate attempt insertion.
        }
    }

    private function backoffSeconds(int $attemptNumber): int
    {
        /** @var list<int> $schedule */
        $schedule = config('communications.delivery.retry_backoff_seconds', [30, 120, 300]);
        $index = max(0, min($attemptNumber - 1, count($schedule) - 1));

        return max(5, (int) ($schedule[$index] ?? 60));
    }
}
