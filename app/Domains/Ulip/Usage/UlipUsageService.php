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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class UlipUsageService
{
    /**
     * Reserve quota for every applicable scope/period.
     *
     * Usage counters are always incremented (including unlimited scopes) so that
     * mid-period limit configuration cannot reset remaining allowance.
     *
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

                    $counterKey = $this->counterKey(
                        $environment,
                        $api->code,
                        $periodType,
                        $periodKey,
                        $scope['scope_key'],
                    );

                    try {
                        $count = $this->incrementCounterWithDurableSeed(
                            $environment,
                            $api->code,
                            $periodType,
                            $periodKey,
                            $scope['scope_key'],
                            $counterKey,
                        );
                    } catch (Throwable $e) {
                        throw new RuntimeException('ULIP quota counter unavailable; refusing execution.', 0, $e);
                    }

                    $increments[] = $counterKey;

                    if ($limit !== null && $count > $limit) {
                        $this->safeDecr($counterKey);
                        array_pop($increments);
                        throw new UlipQuotaExceededException('Quota exceeded for '.$periodType.' scope.');
                    }

                    try {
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
                    } catch (Throwable $e) {
                        $this->safeDecr($counterKey);
                        array_pop($increments);
                        throw new RuntimeException('ULIP quota reservation persistence failed; refusing execution.', 0, $e);
                    }

                    $reservationIds[] = $reservation->id;
                }
            }
        } catch (UlipQuotaExceededException $e) {
            $this->rollbackIncrements($increments);
            $this->releaseByExecutionId($context->executionId);

            throw $e;
        } catch (Throwable $e) {
            $this->rollbackIncrements($increments);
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
        DB::transaction(function () use ($executionId): void {
            $reservations = UlipQuotaReservation::query()
                ->where('execution_id', $executionId)
                ->where('status', 'reserved')
                ->lockForUpdate()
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

                $this->safeDecr($counterKey);

                $reservation->update([
                    'status' => 'released',
                    'resolved_at' => now(),
                ]);
            }
        });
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
            $this->upsertDailyUsageRow(
                usageDate: $usageDate,
                environment: $environment,
                apiCode: $apiCode,
                scope: $scope,
                status: $status,
                wasDispatched: $wasDispatched,
            );
        }
    }

    /**
     * Rebuild Redis counters for a period from durable daily usage rows.
     * Used after Redis loss or when operators introduce mid-period limits.
     */
    public function reconcileCountersFromUsage(
        UlipEnvironment $environment,
        string $apiCode,
        string $periodType,
        string $periodKey,
    ): int {
        $query = UlipApiUsageDaily::query()
            ->where('environment', $environment->value)
            ->where('api_code', $apiCode);

        if ($periodType === 'daily') {
            $query->where('usage_date', $periodKey);
        } else {
            $query->where('usage_date', 'like', $periodKey.'%');
        }

        $rows = $query->get();
        $updated = 0;

        foreach ($rows as $row) {
            $total = (int) $row->dispatched_attempts + (int) $row->uncertain_count;
            // Internal rejects do not consume provider quota; only dispatched + uncertain.
            $counterKey = $this->counterKey(
                $environment,
                $apiCode,
                $periodType,
                $periodKey,
                $row->scope_key,
            );

            Redis::set($counterKey, (string) max(0, $total));
            $ttl = $periodType === 'daily' ? 60 * 60 * 48 : 60 * 60 * 24 * 45;
            Redis::expire($counterKey, $ttl);
            $updated++;
        }

        return $updated;
    }

    /**
     * Seed a Redis counter from durable usage when a limit is first configured mid-period.
     */
    public function ensureCounterReflectsDurableUsage(
        UlipEnvironment $environment,
        string $apiCode,
        string $periodType,
        string $periodKey,
        string $scopeKey,
    ): int {
        $counterKey = $this->counterKey($environment, $apiCode, $periodType, $periodKey, $scopeKey);

        return $this->incrementCounterWithDurableSeed(
            $environment,
            $apiCode,
            $periodType,
            $periodKey,
            $scopeKey,
            $counterKey,
            increment: false,
        );
    }

    private function incrementCounterWithDurableSeed(
        UlipEnvironment $environment,
        string $apiCode,
        string $periodType,
        string $periodKey,
        string $scopeKey,
        string $counterKey,
        bool $increment = true,
    ): int {
        $ttl = $periodType === 'daily' ? 60 * 60 * 48 : 60 * 60 * 24 * 45;
        $durable = $this->durableDispatchedCount($environment, $apiCode, $periodType, $periodKey, $scopeKey);

        if ($durable > 0) {
            // Atomic seed only when the key is missing (NX) to avoid clobbering concurrent incr.
            Redis::set($counterKey, (string) $durable, 'EX', $ttl, 'NX');
        }

        if (! $increment) {
            $value = Redis::get($counterKey);

            return $value === null || $value === false ? $durable : (int) $value;
        }

        $count = (int) Redis::incr($counterKey);
        if ($count === 1 || ($durable > 0 && $count === $durable + 1)) {
            Redis::expire($counterKey, $ttl);
        }

        return $count;
    }

    /**
     * @param  array{scope_type: UlipScopeType, scope_key: string, company_id: ?string, user_id: ?int}  $scope
     */
    private function upsertDailyUsageRow(
        string $usageDate,
        UlipEnvironment $environment,
        string $apiCode,
        array $scope,
        UlipResultStatus $status,
        bool $wasDispatched,
    ): void {
        $dispatched = 0;
        $success = 0;
        $noData = 0;
        $failed = 0;
        $internalReject = 0;
        $uncertain = 0;

        if ($wasDispatched) {
            $dispatched = 1;
            if ($status->countsAsSuccessForUsage()) {
                $success = 1;
            } elseif ($status->countsAsNoDataForUsage()) {
                $noData = 1;
            } elseif ($status === UlipResultStatus::Uncertain) {
                $uncertain = 1;
            } else {
                $failed = 1;
            }
        } else {
            $internalReject = 1;
        }

        $now = now();

        DB::table('ulip_api_usage_daily')->upsert(
            [[
                'id' => (string) Str::uuid(),
                'usage_date' => $usageDate,
                'environment' => $environment->value,
                'api_code' => $apiCode,
                'scope_type' => $scope['scope_type']->value,
                'scope_key' => $scope['scope_key'],
                'company_id' => $scope['company_id'],
                'user_id' => $scope['user_id'],
                'dispatched_attempts' => $dispatched,
                'success_count' => $success,
                'no_data_count' => $noData,
                'failed_count' => $failed,
                'retry_count' => 0,
                'auth_request_count' => 0,
                'internal_reject_count' => $internalReject,
                'uncertain_count' => $uncertain,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['usage_date', 'environment', 'api_code', 'scope_key'],
            [
                'dispatched_attempts' => DB::raw('ulip_api_usage_daily.dispatched_attempts + EXCLUDED.dispatched_attempts'),
                'success_count' => DB::raw('ulip_api_usage_daily.success_count + EXCLUDED.success_count'),
                'no_data_count' => DB::raw('ulip_api_usage_daily.no_data_count + EXCLUDED.no_data_count'),
                'failed_count' => DB::raw('ulip_api_usage_daily.failed_count + EXCLUDED.failed_count'),
                'internal_reject_count' => DB::raw('ulip_api_usage_daily.internal_reject_count + EXCLUDED.internal_reject_count'),
                'uncertain_count' => DB::raw('ulip_api_usage_daily.uncertain_count + EXCLUDED.uncertain_count'),
                'scope_type' => DB::raw('EXCLUDED.scope_type'),
                'company_id' => DB::raw('EXCLUDED.company_id'),
                'user_id' => DB::raw('EXCLUDED.user_id'),
                'updated_at' => $now,
            ],
        );
    }

    /**
     * @param  list<string>  $increments
     */
    private function rollbackIncrements(array $increments): void
    {
        foreach ($increments as $key) {
            $this->safeDecr($key);
        }
    }

    private function safeDecr(string $counterKey): void
    {
        try {
            if (Redis::exists($counterKey) > 0) {
                $value = (int) Redis::decr($counterKey);
                if ($value < 0) {
                    Redis::set($counterKey, '0');
                }
            }
        } catch (Throwable $e) {
            Log::warning('ULIP quota counter decrement failed', [
                'key' => $counterKey,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function durableDispatchedCount(
        UlipEnvironment $environment,
        string $apiCode,
        string $periodType,
        string $periodKey,
        string $scopeKey,
    ): int {
        $query = UlipApiUsageDaily::query()
            ->where('environment', $environment->value)
            ->where('api_code', $apiCode)
            ->where('scope_key', $scopeKey);

        if ($periodType === 'daily') {
            $query->where('usage_date', $periodKey);
        } else {
            $query->where('usage_date', 'like', $periodKey.'%');
        }

        return (int) $query->sum(DB::raw('dispatched_attempts + uncertain_count'));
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
