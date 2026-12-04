<?php

declare(strict_types=1);

namespace App\Domains\Communications\Providers;

use App\Domains\Communications\Contracts\CommunicationProvider;
use App\Domains\Communications\Contracts\CommunicationProviderResult;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Models\CommunicationDeliveryRequest;
use Illuminate\Support\Str;

/**
 * Deterministic SMS adapter for non-production certification (no live DLT provider).
 */
final class SandboxSmsCommunicationProvider implements CommunicationProvider
{
    public function channel(): CommunicationChannel
    {
        return CommunicationChannel::Sms;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function dispatch(CommunicationDeliveryRequest $request, array $payload): CommunicationProviderResult
    {
        $mobile = preg_replace('/\D+/', '', (string) ($payload['to_mobile'] ?? '')) ?? '';

        if (strlen($mobile) < 10) {
            return new CommunicationProviderResult(
                CommunicationDeliveryStatus::Failed,
                response: 'Invalid mobile number.',
            );
        }

        return new CommunicationProviderResult(
            CommunicationDeliveryStatus::Accepted,
            providerReference: 'sandbox-sms:'.Str::uuid()->toString(),
            response: json_encode(['segments' => 1], JSON_THROW_ON_ERROR),
            providerKey: 'sandbox_sms',
            providerAccountRef: 'sandbox_sms',
        );
    }
}
