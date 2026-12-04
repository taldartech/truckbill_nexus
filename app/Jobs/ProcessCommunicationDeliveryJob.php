<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domains\Communications\CommunicationCreditService;
use App\Domains\Communications\CommunicationProviderRegistry;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Models\CommunicationDeliveryAttempt;
use App\Models\CommunicationDeliveryRequest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ProcessCommunicationDeliveryJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $deliveryRequestId,
    ) {}

    public function handle(
        CommunicationProviderRegistry $providers,
        CommunicationCreditService $credits,
    ): void {
        $request = CommunicationDeliveryRequest::query()
            ->with('company')
            ->find($this->deliveryRequestId);

        if ($request === null) {
            return;
        }

        if ($request->status === CommunicationDeliveryStatus::Delivered->value
            || $request->status === CommunicationDeliveryStatus::Sent->value
            || $request->status === CommunicationDeliveryStatus::Failed->value) {
            return;
        }

        $channel = CommunicationChannel::from($request->channel);
        $payload = $request->payload ?? [];
        $creditMicros = (int) ($payload['_credit_micros'] ?? 0);

        $request->update(['status' => CommunicationDeliveryStatus::Processing->value]);

        $attemptNumber = ((int) $request->attempts()->max('attempt_number')) + 1;

        try {
            $result = $providers->forChannel($channel)->dispatch($request, $payload);

            CommunicationDeliveryAttempt::query()->create([
                'delivery_request_id' => $request->id,
                'attempt_number' => $attemptNumber,
                'status' => $result->status->value,
                'provider_key' => $result->providerKey,
                'provider_account_ref' => $result->providerAccountRef,
                'provider_reference' => $result->providerReference,
                'provider_response' => $result->response,
                'attempted_at' => now(),
            ]);

            $request->update([
                'status' => $result->status->value,
                'provider_key' => $result->providerKey ?? $request->provider_key,
                'provider_account_ref' => $result->providerAccountRef ?? $request->provider_account_ref,
                'completed_at' => $result->status->isTerminal() ? now() : null,
            ]);

            if ($result->status === CommunicationDeliveryStatus::Failed) {
                $this->releaseCredits($credits, $request, $channel, $creditMicros);
            } elseif ($result->status === CommunicationDeliveryStatus::Sent
                || $result->status === CommunicationDeliveryStatus::Delivered
                || $result->status === CommunicationDeliveryStatus::Accepted) {
                $credits->markReservationConsumed(
                    $request->company,
                    $channel,
                    'communication_delivery',
                    (string) $request->dedupe_key,
                );
            }
        } catch (Throwable $exception) {
            CommunicationDeliveryAttempt::query()->create([
                'delivery_request_id' => $request->id,
                'attempt_number' => $attemptNumber,
                'status' => CommunicationDeliveryStatus::ReconciliationRequired->value,
                'provider_reference' => null,
                'provider_response' => $exception->getMessage(),
                'attempted_at' => now(),
            ]);

            $request->update([
                'status' => CommunicationDeliveryStatus::ReconciliationRequired->value,
            ]);
        }
    }

    private function releaseCredits(
        CommunicationCreditService $credits,
        CommunicationDeliveryRequest $request,
        CommunicationChannel $channel,
        int $creditMicros,
    ): void {
        if ($creditMicros <= 0) {
            return;
        }

        DB::transaction(function () use ($credits, $request, $channel, $creditMicros): void {
            $credits->releaseReservation(
                $request->company,
                $channel,
                $creditMicros,
                'communication_delivery',
                (string) $request->dedupe_key,
            );
        });
    }
}
