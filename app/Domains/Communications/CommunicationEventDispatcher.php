<?php

declare(strict_types=1);

namespace App\Domains\Communications;

use App\Domains\Communications\Enums\CommunicationChannel;
use App\Models\CommunicationEvent;
use App\Models\Company;
use App\Models\NotificationPreference;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Central after-commit operational notification pipeline.
 */
final class CommunicationEventDispatcher
{
    public function __construct(
        private readonly InAppNotificationService $inApp = new InAppNotificationService,
        private readonly CommunicationDispatchService $dispatch = new CommunicationDispatchService,
    ) {}

    /**
     * @param  iterable<int, User>  $recipients
     * @param  array<string, mixed>  $routeParams
     */
    public function dispatchInAppAfterCommit(
        iterable $recipients,
        string $eventCode,
        string $category,
        string $title,
        string $body,
        ?Company $company = null,
        ?string $branchId = null,
        ?string $routeName = null,
        array $routeParams = [],
        ?string $dedupeKey = null,
        ?string $sourceType = null,
        ?string $sourceId = null,
    ): void {
        $recipientList = [];
        foreach ($recipients as $user) {
            if ($user->isActive()) {
                $recipientList[(int) $user->id] = $user;
            }
        }

        if ($recipientList === []) {
            return;
        }

        DB::afterCommit(function () use (
            $recipientList,
            $eventCode,
            $category,
            $title,
            $body,
            $company,
            $branchId,
            $routeName,
            $routeParams,
            $dedupeKey,
            $sourceType,
            $sourceId,
        ): void {
            try {
                $event = CommunicationEvent::query()->where('code', $eventCode)->first();
                $isMandatory = CommunicationEventCatalog::isMandatory($eventCode)
                    || ($event !== null && $event->mandatory);

                foreach ($recipientList as $recipient) {
                    if (! $isMandatory && $company !== null) {
                        $optedOut = NotificationPreference::query()
                            ->where('user_id', $recipient->id)
                            ->where('company_id', $company->id)
                            ->where('event_code', $eventCode)
                            ->where('channel', CommunicationChannel::InApp->value)
                            ->where('enabled', false)
                            ->exists();

                        if ($optedOut) {
                            continue;
                        }
                    }

                    $this->inApp->notify(
                        $recipient,
                        $eventCode,
                        $category,
                        $title,
                        $body,
                        $company?->id,
                        $branchId,
                        sourceType: $sourceType,
                        sourceId: $sourceId,
                        routeName: $routeName,
                        routeParams: $routeParams,
                        dedupeKey: $dedupeKey !== null ? $dedupeKey.':'.$recipient->id : null,
                    );
                }
            } catch (Throwable $e) {
                Log::warning('communications.in_app_dispatch_failed', [
                    'event_code' => $eventCode,
                    'company_id' => $company?->id,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $recipientSnapshot
     */
    public function dispatchChargeableAfterCommit(
        Company $company,
        string $eventCode,
        CommunicationChannel $channel,
        array $payload,
        array $recipientSnapshot,
        ?string $dedupeKey = null,
        int $creditMicros = 1,
        ?User $actor = null,
    ): void {
        DB::afterCommit(function () use (
            $company,
            $eventCode,
            $channel,
            $payload,
            $recipientSnapshot,
            $dedupeKey,
            $creditMicros,
            $actor,
        ): void {
            try {
                $this->dispatch->queue(
                    $company,
                    $eventCode,
                    $channel,
                    $payload,
                    $recipientSnapshot,
                    dedupeKey: $dedupeKey,
                    creditMicros: $creditMicros,
                    actor: $actor,
                );
            } catch (Throwable $e) {
                Log::info('communications.auto_channel_skipped', [
                    'event_code' => $eventCode,
                    'channel' => $channel->value,
                    'company_id' => $company->id,
                    'reason' => $e->getMessage(),
                ]);
            }
        });
    }
}
