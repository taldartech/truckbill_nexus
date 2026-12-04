<?php

declare(strict_types=1);

namespace App\Domains\Communications;

use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationCreditEntryType;
use App\Models\CommunicationCreditLedgerEntry;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CommunicationCreditService
{
    public function availableMicros(Company $company, CommunicationChannel $channel): int
    {
        $totals = CommunicationCreditLedgerEntry::query()
            ->where('company_id', $company->id)
            ->where('channel', $channel->value)
            ->selectRaw('SUM(amount_micros) as total')
            ->value('total');

        return (int) ($totals ?? 0);
    }

    public function record(
        Company $company,
        CommunicationChannel $channel,
        CommunicationCreditEntryType $entryType,
        int $amountMicros,
        ?string $referenceType = null,
        ?string $referenceId = null,
        ?string $remark = null,
        ?User $actor = null,
        ?string $settlementKey = null,
    ): CommunicationCreditLedgerEntry {
        return CommunicationCreditLedgerEntry::query()->create([
            'company_id' => $company->id,
            'channel' => $channel->value,
            'entry_type' => $entryType->value,
            'amount_micros' => $amountMicros,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'remark' => $remark,
            'settlement_key' => $settlementKey,
            'actor_user_id' => $actor?->id,
        ]);
    }

    /**
     * @return array{reservation_id: string, reserved_micros: int}
     */
    public function reserve(
        Company $company,
        CommunicationChannel $channel,
        int $requiredMicros,
        string $referenceType,
        string $referenceId,
        ?User $actor = null,
    ): array {
        if ($requiredMicros <= 0) {
            return ['reservation_id' => Str::uuid()->toString(), 'reserved_micros' => 0];
        }

        $settlementKey = $this->settlementKey('reserve', $referenceType, $referenceId);

        return DB::transaction(function () use (
            $company,
            $channel,
            $requiredMicros,
            $referenceType,
            $referenceId,
            $actor,
            $settlementKey,
        ): array {
            // Serialize per-company ledger mutations so concurrent workers cannot overspend.
            Company::query()->whereKey($company->id)->lockForUpdate()->first();

            $existing = CommunicationCreditLedgerEntry::query()
                ->where('settlement_key', $settlementKey)
                ->first();

            if ($existing !== null) {
                $existingId = str_starts_with((string) $existing->remark, 'credit_reservation:')
                    ? substr((string) $existing->remark, strlen('credit_reservation:'))
                    : $existing->id;

                return [
                    'reservation_id' => $existingId,
                    'reserved_micros' => abs((int) $existing->amount_micros),
                ];
            }

            $available = $this->availableMicros($company, $channel);

            if ($available < $requiredMicros) {
                throw new CommunicationCreditException('Insufficient communication credits.');
            }

            $reservationId = Str::uuid()->toString();

            try {
                $this->record(
                    $company,
                    $channel,
                    CommunicationCreditEntryType::Reserved,
                    -$requiredMicros,
                    $referenceType,
                    $referenceId,
                    'credit_reservation:'.$reservationId,
                    $actor,
                    settlementKey: $settlementKey,
                );
            } catch (QueryException) {
                throw new CommunicationCreditException('Unable to reserve communication credits.');
            }

            return ['reservation_id' => $reservationId, 'reserved_micros' => $requiredMicros];
        });
    }

    public function markReservationConsumed(
        Company $company,
        CommunicationChannel $channel,
        string $referenceType,
        string $referenceId,
        ?User $actor = null,
    ): void {
        $consumeKey = $this->settlementKey('consume', $referenceType, $referenceId);
        $releaseKey = $this->settlementKey('release', $referenceType, $referenceId);

        DB::transaction(function () use (
            $company,
            $channel,
            $referenceType,
            $referenceId,
            $actor,
            $consumeKey,
            $releaseKey,
        ): void {
            Company::query()->whereKey($company->id)->lockForUpdate()->first();

            $alreadySettled = CommunicationCreditLedgerEntry::query()
                ->whereIn('settlement_key', [$consumeKey, $releaseKey])
                ->exists();

            if ($alreadySettled) {
                return;
            }

            try {
                $this->record(
                    $company,
                    $channel,
                    CommunicationCreditEntryType::Consumed,
                    0,
                    $referenceType,
                    $referenceId,
                    'reservation_consumed',
                    $actor,
                    settlementKey: $consumeKey,
                );

                $threshold = max(0, (int) config('communications.credit_low_threshold_micros', 5));
                if ($channel->isChargeable() && $threshold > 0) {
                    $remaining = $this->availableMicros($company, $channel);
                    if ($remaining <= $threshold) {
                        DB::afterCommit(function () use ($company, $channel, $remaining, $threshold): void {
                            app(OperationalNotificationBridge::class)->creditThresholdReached(
                                $company,
                                $channel,
                                $remaining,
                                $threshold,
                            );
                        });
                    }
                }
            } catch (QueryException) {
                // Concurrent settlement already recorded this exact key.
            }
        });
    }

    public function releaseReservation(
        Company $company,
        CommunicationChannel $channel,
        int $reservedMicros,
        string $referenceType,
        string $referenceId,
        ?User $actor = null,
    ): void {
        if ($reservedMicros <= 0) {
            return;
        }

        $consumeKey = $this->settlementKey('consume', $referenceType, $referenceId);
        $releaseKey = $this->settlementKey('release', $referenceType, $referenceId);
        $reserveKey = $this->settlementKey('reserve', $referenceType, $referenceId);

        DB::transaction(function () use (
            $company,
            $channel,
            $reservedMicros,
            $referenceType,
            $referenceId,
            $actor,
            $consumeKey,
            $releaseKey,
            $reserveKey,
        ): void {
            Company::query()->whereKey($company->id)->lockForUpdate()->first();

            $alreadySettled = CommunicationCreditLedgerEntry::query()
                ->whereIn('settlement_key', [$consumeKey, $releaseKey])
                ->exists();

            if ($alreadySettled) {
                return;
            }

            $reservedEntry = CommunicationCreditLedgerEntry::query()
                ->where('settlement_key', $reserveKey)
                ->first();

            $refundMicros = $reservedEntry !== null
                ? abs((int) $reservedEntry->amount_micros)
                : $reservedMicros;

            try {
                $this->record(
                    $company,
                    $channel,
                    CommunicationCreditEntryType::Released,
                    $refundMicros,
                    $referenceType,
                    $referenceId,
                    'reservation_released',
                    $actor,
                    settlementKey: $releaseKey,
                );
            } catch (QueryException) {
                // Concurrent settlement already recorded this exact key.
            }
        });
    }

    private function settlementKey(string $phase, string $referenceType, string $referenceId): string
    {
        return substr($phase.':'.$referenceType.':'.$referenceId, 0, 128);
    }
}
