<?php

declare(strict_types=1);

namespace App\Domains\Communications;

use App\Domains\Communications\Enums\CommunicationChannel;
use App\Models\CommunicationConsent;
use App\Models\CommunicationEvent;
use App\Models\Company;

final class CommunicationConsentService
{
    public function allowsExternalDelivery(
        Company $company,
        CommunicationChannel $channel,
        string $subjectType,
        string $subjectId,
        string $eventCode,
    ): bool {
        if (! $channel->isChargeable()) {
            return true;
        }

        // Meta requires the recipient's opt-in for every WhatsApp message, including mandatory notices.
        if ($channel !== CommunicationChannel::WhatsApp) {
            $event = CommunicationEvent::query()->where('code', $eventCode)->first();
            if ($event?->mandatory) {
                return true;
            }
        }

        $consent = CommunicationConsent::query()
            ->where('company_id', $company->id)
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->where('channel', $channel->value)
            ->first();

        if ($consent === null) {
            return false;
        }

        if ($consent->status !== 'granted') {
            return false;
        }

        return $consent->revoked_at === null;
    }
}
