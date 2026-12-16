<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Usage;

use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipEnvironment;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Enums\UlipScopeType;
use App\Models\Ulip\UlipApi;
use App\Models\Ulip\UlipApiLimit;
use App\Models\Ulip\UlipApiUsageDaily;
use App\Models\Ulip\UlipQuotaReservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

final class UlipUsageService
{
    /**
     * @return list<string> reservation ids
     */
    public function reserve(UlipExecutionContext $context, UlipApi $api, UlipEnvironment $environment): array
    {
        $now = $this->now();
        $reservationIds = [];
        $increments = [];

        try {
            foreach ($context->quotaScopes() as $scope) {
                foreach (['daily' => $now->format('Y-m-d'), 'monthly' => $now->format('Y-m')] as $periodType => $periodKey) {
                    $limit = $this->resolveLimit($api, $scope['scope_type'], $scope['scope_key'], $periodType);
                    if ($limit === 0) {
                        throw new UlipQuotaExceededException('Quota limit is zero.');
                    }

                    if ($limit === null) {
                        continue;
                    }

                    $counterKey = $this->counterKey(
                        $environment,
                        $api->code,
                        $periodType,
                        $periodKey,
                        $scope['scope_key'],
                    );

                    $count = (int) Redis::incr($counterKey);
                    $increments[] = $counterKey;

                    if ($count > $limit) {
                        Redis::decr($counterKey);
                        array_pop($increments);
                        throw new UlipQuotaExceededException('Quota exceeded for '.$periodType.' scope.');
                    }

                    if ($count === 1) {
                        $ttl = $periodType === 'daily' ? 60 * 60 * 48 : 60 * 60 * 24 * 45;
                        Redis::expire($counterKey, $ttl);
                    }

                    $reservation = UlipQuotaReservation::query()->create([
                        'execution_id' => $context->executionId,
                        'api_code' => $api->code,
                        'environment' => $environment->value,
                        'period_type' => $periodType,
                        'period_key' => $periodKey,
                        'scope_type' => $scope['scope_type']->value,
                        'company_id' => $scope['company_id'],
                        'user_id' => $scope['user_id'],
                        'status' => 'reserved',
                        'reserved_at' => $now,
                    ]);
                    $reservationIds[] = $reservation->id;
                }
            }
        } catch (UlipQuotaExceededException $e) {
            $this->releaseByExecutionId($context->executionId);

            throw $e;
        }

        return $reservationIds;
    }

    public function commit(string $executionId): void
    {
        UlipQuotaReservation::query()
            ->where('execution_id', $executionId)
            ->where('status', 'reserved')
            ->update([
                'status' => 'committed',
                'resolved_at' => now(),
            ]);
    }

    public function releaseByExecutionId(string $executionId): void
    {
        $reservations = UlipQuotaReservation::query()
            ->where('execution_id', $executionId)
            ->where('status', 'reserved')
            ->get();

        foreach ($reservations as $reservation) {
            $scopeKey = match (UlipScopeType::from($reservation->scope_type)) {
                UlipScopeType::Global => 'global',
                UlipScopeType::Company => 'company:'.$reservation->company_id,
                UlipScopeType::User => 'user:'.$reservation->user_id,
            };

            $counterKey = $this->counterKey(
                UlipEnvironment::from($reservation->environment),
                $reservation->api_code,
                $reservation->period_type,
                $reservation->period_key,
                $scopeKey,
            );

            if (Redis::exists($counterKey) > 0) {
                Redis::decr($counterKey);
            }

            $reservation->update([
                'status' => 'released',
                'resolved_at' => now(),
            ]);
        }
    }

    public function recordDailyUsage(
        UlipExecutionContext $context,
        string $apiCode,
        UlipEnvironment $environment,
        UlipResultStatus $status,
        bool $wasDispatched,
    ): void {
        $usageDate = $this->now()->format('Y-m-d');

        foreach ($context->quotaScopes() as $scope) {
            DB::transaction(function () use ($apiCode, $environment, $status, $wasDispatched, $usageDate, $scope): void {
                $row = UlipApiUsageDaily::query()->firstOrNew([
                    'usage_date' => $usageDate,
                    'environment' => $environment->value,
                    'api_code' => $apiCode,
                    'scope_key' => $scope['scope_key'],
                ]);

                $row->scope_type = $scope['scope_type']->value;
                $row->company_id = $scope['company_id'];
                $row->user_id = $scope['user_id'];
                $row->dispatched_attempts = (int) $row->dispatched_attempts;
                $row->success_count = (int) $row->success_count;
                $row->no_data_count = (int) $row->no_data_count;
                $row->failed_count = (int) $row->failed_count;
                $row->internal_reject_count = (int) $row->internal_reject_count;
                $row->uncertain_count = (int) $row->uncertain_count;

                if ($wasDispatched) {
                    $row->dispatched_attempts++;
                    if ($status->countsAsSuccessForUsage()) {
                        $row->success_count++;
                    } elseif ($status->countsAsNoDataForUsage()) {
                        $row->no_data_count++;
                    } elseif ($status === UlipResultStatus::Uncertain) {
                        $row->uncertain_count++;
                    } else {
                        $row->failed_count++;
                    }
                } else {
                    $row->internal_reject_count++;
                }

                $row->save();
            });
        }
    }

    private function resolveLimit(UlipApi $api, UlipScopeType $scopeType, string $scopeKey, string $periodType): ?int
    {
        $row = UlipApiLimit::query()
            ->where('ulip_api_id', $api->id)
            ->where('scope_key', $scopeKey)
            ->first();

        $value = null;
        if ($row !== null) {
            $value = $periodType === 'daily' ? $row->daily_limit : $row->monthly_limit;
        } elseif ($scopeType === UlipScopeType::Global) {
            $value = $periodType === 'daily' ? $api->default_daily_limit : $api->default_monthly_limit;
        }

        return $value;
    }

    private function counterKey(
        UlipEnvironment $environment,
        string $apiCode,
        string $periodType,
        string $periodKey,
        string $scopeKey,
    ): string {
        $prefix = trim((string) config('ulip.redis_prefix', 'ulip'), ':');

        return "{$prefix}:{$environment->value}:usage:{$apiCode}:{$periodType}:{$periodKey}:{$scopeKey}";
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('ulip.quota_timezone', 'Asia/Kolkata'));
    }
}
