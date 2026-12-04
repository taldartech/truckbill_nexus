<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domains\Communications\CommunicationConsentService;
use App\Domains\Communications\CommunicationCreditService;
use App\Domains\Communications\CommunicationDeliveryExecutor;
use App\Domains\Communications\CommunicationProviderRegistry;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ProcessCommunicationDeliveryJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $deliveryRequestId,
    ) {}

    public function handle(
        CommunicationProviderRegistry $providers,
        CommunicationCreditService $credits,
        ?CommunicationDeliveryExecutor $executor = null,
        ?CommunicationConsentService $consent = null,
        ?SubscriptionEntitlementGate $entitlementGate = null,
    ): void {
        ($executor ?? app(CommunicationDeliveryExecutor::class))->execute(
            $this->deliveryRequestId,
            $providers,
            $credits,
            $consent,
            $entitlementGate,
        );
    }
}
