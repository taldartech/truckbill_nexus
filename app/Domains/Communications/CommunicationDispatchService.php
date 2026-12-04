<?php

declare(strict_types=1);

namespace App\Domains\Communications;

use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Jobs\ProcessCommunicationDeliveryJob;
use App\Models\CommunicationDeliveryRequest;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CommunicationDispatchService
{
    public function __construct(
        private readonly CommunicationCreditService $credits,
        private readonly CommunicationConsentService $consent,
        private readonly CommunicationProviderRegistry $providers = new CommunicationProviderRegistry,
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
    ): CommunicationDeliveryRequest {
        $normalizedDedupe = $dedupeKey ?? Str::uuid()->toString();

        $existing = CommunicationDeliveryRequest::query()
            ->where('company_id', $company->id)
            ->where('dedupe_key', $normalizedDedupe)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $subjectType = (string) ($recipientSnapshot['subject_type'] ?? 'unknown');
        $subjectId = (string) ($recipientSnapshot['subject_id'] ?? '');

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

        return DB::transaction(function () use (
            $company,
            $eventCode,
            $channel,
            $payload,
            $recipientSnapshot,
            $templateId,
            $normalizedDedupe,
            $creditMicros,
            $actor,
            $availability,
        ): CommunicationDeliveryRequest {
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

            $request = CommunicationDeliveryRequest::query()->create([
                'id' => $requestId,
                'company_id' => $company->id,
                'event_code' => $eventCode,
                'channel' => $channel->value,
                'provider_key' => $availability['provider_key'],
                'template_id' => $templateId,
                'status' => CommunicationDeliveryStatus::Queued->value,
                'dedupe_key' => $normalizedDedupe,
                'payload' => array_merge($payload, [
                    '_credit_micros' => $reservation['reserved_micros'],
                    '_reservation_id' => $reservation['reservation_id'],
                ]),
                'recipient_snapshot' => $recipientSnapshot,
                'queued_at' => now(),
            ]);

            DB::afterCommit(fn () => ProcessCommunicationDeliveryJob::dispatch($request->id));

            return $request;
        });
    }
}
