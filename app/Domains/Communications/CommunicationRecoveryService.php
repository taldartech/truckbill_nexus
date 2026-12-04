<?php

declare(strict_types=1);

namespace App\Domains\Communications;

use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Jobs\ProcessCommunicationDeliveryJob;
use App\Models\CommunicationDeliveryAttempt;
use App\Models\CommunicationDeliveryRequest;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Recovers stale Processing deliveries and performs authorized manual reconciliation
 * with strict state checks and idempotent credit settlement.
 */
final class CommunicationRecoveryService
{
    public function __construct(
        private readonly CommunicationCreditService $credits = new CommunicationCreditService,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    public function recoverStaleProcessing(?int $staleMinutes = null): int
    {
        $minutes = max(1, $staleMinutes ?? (int) config('communications.delivery.stale_processing_minutes', 5));
        $cutoff = now()->subMinutes($minutes);

        $stale = CommunicationDeliveryRequest::query()
            ->with('company')
            ->where('status', CommunicationDeliveryStatus::Processing->value)
            ->where(function ($query) use ($cutoff): void {
                $query->where('processing_started_at', '<=', $cutoff)
                    ->orWhere(function ($legacy) use ($cutoff): void {
                        $legacy->whereNull('processing_started_at')
                            ->where('updated_at', '<=', $cutoff);
                    });
            })
            ->get();

        $recoveredCount = 0;

        foreach ($stale as $request) {
            DB::transaction(function () use ($request, &$recoveredCount): void {
                $locked = CommunicationDeliveryRequest::query()
                    ->whereKey($request->id)
                    ->where('status', CommunicationDeliveryStatus::Processing->value)
                    ->lockForUpdate()
                    ->first();

                if ($locked === null) {
                    return;
                }

                $acceptedAttempt = CommunicationDeliveryAttempt::query()
                    ->where('delivery_request_id', $locked->id)
                    ->whereIn('status', [
                        CommunicationDeliveryStatus::Accepted->value,
                        CommunicationDeliveryStatus::Sent->value,
                        CommunicationDeliveryStatus::Delivered->value,
                        CommunicationDeliveryStatus::Read->value,
                    ])
                    ->orderByDesc('attempt_number')
                    ->first();

                $channel = CommunicationChannel::from($locked->channel);
                $creditMicros = $locked->credit_micros > 0
                    ? $locked->credit_micros
                    : (int) (($locked->payload ?? [])['_credit_micros'] ?? 0);

                if ($acceptedAttempt !== null) {
                    $status = CommunicationDeliveryStatus::from($acceptedAttempt->status);
                    $locked->update([
                        'status' => $status->value,
                        'execution_token' => null,
                        'provider_key' => $acceptedAttempt->provider_key ?? $locked->provider_key,
                        'provider_account_ref' => $acceptedAttempt->provider_account_ref ?? $locked->provider_account_ref,
                        'credit_state' => $creditMicros > 0 ? 'consumed' : $locked->credit_state,
                        'completed_at' => $status->isTerminal() ? now() : null,
                    ]);

                    if ($creditMicros > 0 && $request->company !== null) {
                        $this->credits->markReservationConsumed(
                            $request->company,
                            $channel,
                            'communication_delivery',
                            $locked->id,
                        );
                    }
                } else {
                    $locked->update([
                        'status' => CommunicationDeliveryStatus::ReconciliationRequired->value,
                        'execution_token' => null,
                        'last_error_code' => 'stale_processing_timeout',
                        'last_error_message' => 'Worker timed out while processing delivery; requires reconciliation before retry.',
                        'credit_state' => $creditMicros > 0 ? 'reconciliation_pending' : $locked->credit_state,
                    ]);
                }

                $recoveredCount++;
            });
        }

        return $recoveredCount;
    }

    public function manualReconcile(
        CommunicationDeliveryRequest $request,
        CommunicationDeliveryStatus $resolution,
        User $actor,
        string $remark,
    ): CommunicationDeliveryRequest {
        if (! in_array($request->status, [
            CommunicationDeliveryStatus::ReconciliationRequired->value,
            CommunicationDeliveryStatus::Failed->value,
            CommunicationDeliveryStatus::Accepted->value,
        ], true)) {
            throw new InvalidArgumentException('Only reconciliation_required, accepted, or failed deliveries can be manually reconciled.');
        }

        if (! in_array($resolution, [
            CommunicationDeliveryStatus::Delivered,
            CommunicationDeliveryStatus::Sent,
            CommunicationDeliveryStatus::Failed,
            CommunicationDeliveryStatus::Cancelled,
            CommunicationDeliveryStatus::Queued,
        ], true)) {
            throw new InvalidArgumentException('Unsupported manual reconciliation target status: '.$resolution->value);
        }

        if ($resolution === CommunicationDeliveryStatus::Queued) {
            $hasAccepted = CommunicationDeliveryAttempt::query()
                ->where('delivery_request_id', $request->id)
                ->whereIn('status', [
                    CommunicationDeliveryStatus::Accepted->value,
                    CommunicationDeliveryStatus::Sent->value,
                    CommunicationDeliveryStatus::Delivered->value,
                    CommunicationDeliveryStatus::Read->value,
                ])
                ->exists();

            if ($hasAccepted) {
                throw new InvalidArgumentException('Cannot re-queue a delivery that was already accepted by the provider.');
            }
        }

        return DB::transaction(function () use ($request, $resolution, $actor, $remark): CommunicationDeliveryRequest {
            $locked = CommunicationDeliveryRequest::query()
                ->with('company')
                ->whereKey($request->id)
                ->lockForUpdate()
                ->firstOrFail();

            $before = [
                'status' => $locked->status,
                'credit_state' => $locked->credit_state,
            ];

            $channel = CommunicationChannel::from($locked->channel);
            $creditMicros = $locked->credit_micros > 0
                ? $locked->credit_micros
                : (int) (($locked->payload ?? [])['_credit_micros'] ?? 0);

            if ($resolution === CommunicationDeliveryStatus::Queued) {
                $locked->update([
                    'status' => CommunicationDeliveryStatus::Queued->value,
                    'execution_token' => null,
                    'next_retry_at' => now(),
                    'last_error_code' => null,
                    'last_error_message' => null,
                    'max_attempts' => max($locked->max_attempts, $locked->attempt_count + 1),
                ]);

                DB::afterCommit(static fn () => ProcessCommunicationDeliveryJob::dispatch($locked->id));
            } elseif (in_array($resolution, [CommunicationDeliveryStatus::Delivered, CommunicationDeliveryStatus::Sent], true)) {
                $locked->update([
                    'status' => $resolution->value,
                    'execution_token' => null,
                    'credit_state' => $creditMicros > 0 ? 'consumed' : $locked->credit_state,
                    'completed_at' => now(),
                ]);

                if ($creditMicros > 0 && $locked->company !== null) {
                    $this->credits->markReservationConsumed(
                        $locked->company,
                        $channel,
                        'communication_delivery',
                        $locked->id,
                        $actor,
                    );
                }
            } else {
                $locked->update([
                    'status' => $resolution->value,
                    'execution_token' => null,
                    'credit_state' => $creditMicros > 0 ? 'released' : $locked->credit_state,
                    'completed_at' => now(),
                ]);

                if ($creditMicros > 0 && $locked->company !== null) {
                    $this->credits->releaseReservation(
                        $locked->company,
                        $channel,
                        $creditMicros,
                        'communication_delivery',
                        $locked->id,
                        $actor,
                    );
                }
            }

            $previousContext = TenantContextHolder::get();
            TenantContextHolder::set(new TenantContext(companyId: $locked->company_id, isInternal: $actor->isInternal()));

            try {
                $this->audit->write(
                    AuditAction::Updated,
                    'communication_delivery_request',
                    $locked->id,
                    remark: $remark,
                    before: $before,
                    after: [
                        'status' => $locked->status,
                        'credit_state' => $locked->credit_state,
                    ],
                );
            } finally {
                if ($previousContext !== null) {
                    TenantContextHolder::set($previousContext);
                } else {
                    TenantContextHolder::clear();
                }
            }

            return $locked->fresh() ?? $locked;
        });
    }
}
