<?php

declare(strict_types=1);

namespace App\Domains\Communications\Providers;

use App\Domains\Communications\Contracts\CommunicationProvider;
use App\Domains\Communications\Contracts\CommunicationProviderResult;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Models\CommunicationDeliveryRequest;

/**
 * Fail-closed provider used whenever a channel has no authorized, configured adapter
 * in the active runtime environment. Never claims success or sends sandbox traffic.
 */
final class UnavailableCommunicationProvider implements CommunicationProvider
{
    public function __construct(
        private readonly CommunicationChannel $channel,
        private readonly string $reason = 'Communication channel is not configured for this environment.',
    ) {}

    public function channel(): CommunicationChannel
    {
        return $this->channel;
    }

    public function reason(): string
    {
        return $this->reason;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function dispatch(CommunicationDeliveryRequest $request, array $payload): CommunicationProviderResult
    {
        return new CommunicationProviderResult(
            CommunicationDeliveryStatus::Failed,
            providerReference: null,
            response: $this->reason,
            providerKey: 'unavailable',
            providerAccountRef: null,
            errorCode: 'channel_unavailable',
            transientFailure: false,
            ambiguousOutcome: false,
        );
    }
}
