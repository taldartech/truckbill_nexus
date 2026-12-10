<?php

namespace App\Domains\Consignment;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Models\BrokerInvoiceLine;
use App\Models\DriverAdvanceEntry;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\Trip;
use Illuminate\Validation\ValidationException;

/**
 * Freezes LR financial fields when downstream Trip / Hire / Invoice depends on them.
 *
 * Does not invent amendment workflows — rejects mutating financial snapshots.
 * Trip completion does not require LR Delivered (Rules §9); Pending LR may still
 * be locked financially once a Trip exists.
 */
final class LrFinancialImmutabilityService
{
    /**
     * @param  array<string, mixed>  $normalized
     */
    public function assertFinancialMutationAllowed(LorryReceipt $lorryReceipt, array $normalized): void
    {
        $reasons = $this->dependencyReasons($lorryReceipt);
        if ($reasons === []) {
            return;
        }

        if ($this->payeeChanged($lorryReceipt, $normalized)) {
            throw ValidationException::withMessages([
                'intended_payee_party_id' => 'Payee is locked because '.$reasons[0]
                    .' Cancel the downstream record before changing the payee.',
            ]);
        }

        if (! $this->financialFieldsChanged($lorryReceipt, $normalized)) {
            return;
        }

        throw ValidationException::withMessages([
            'freight_total' => 'Financial fields are locked because '.$reasons[0]
                .' Edit route, stations, parties, or e-way bills only — or cancel the downstream record first.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    private function payeeChanged(LorryReceipt $lorryReceipt, array $normalized): bool
    {
        return (string) ($normalized['intended_payee_type'] ?? '') !== (string) ($lorryReceipt->intended_payee_type ?? '')
            || (string) ($normalized['intended_payee_party_id'] ?? '') !== (string) ($lorryReceipt->intended_payee_party_id ?? '');
    }

    /**
     * @return list<string>
     */
    public function dependencyReasons(LorryReceipt $lorryReceipt): array
    {
        $reasons = [];

        // Under unified OwnFleet Bilty (§8, §11, §14), creating an OwnFleet Bilty atomically creates a Pending Trip.
        // Financial edits remain allowed while the Trip is still Pending with no operational/financial entries;
        // once dispatched/completed or once expenses, advances, or movement allocations exist, freeze LR financials.
        $activeTrips = Trip::query()
            ->where('company_id', $lorryReceipt->company_id)
            ->where(function ($q) use ($lorryReceipt): void {
                $q->where('lorry_receipt_id', $lorryReceipt->id);
                if ($lorryReceipt->trip_id !== null) {
                    $q->orWhere('id', $lorryReceipt->trip_id);
                }
            })
            ->whereNull('deleted_at')
            ->where('status', '!=', TripStatus::Cancelled->value)
            ->get(['id', 'status', 'trip_type']);

        $tripLocked = $activeTrips->contains(function (Trip $trip) use ($lorryReceipt): bool {
            if ($trip->status !== TripStatus::Pending) {
                return true;
            }

            if ($trip->expenses()->whereNull('deleted_at')->exists()) {
                return true;
            }

            if ($trip->trip_type !== 'multi_point' && $trip->allocations()->whereNull('deleted_at')->exists()) {
                return true;
            }

            return DriverAdvanceEntry::query()
                ->where('company_id', $lorryReceipt->company_id)
                ->where('trip_id', $trip->id)
                ->whereNull('deleted_at')
                ->exists();
        });

        if ($tripLocked) {
            $reasons[] = 'an OwnFleet Trip is dispatched or has operational/financial entries.';
        }

        $hireActive = LorryHire::query()
            ->where('company_id', $lorryReceipt->company_id)
            ->where('lorry_receipt_id', $lorryReceipt->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', LorryHireStatus::Cancelled->value)
            ->exists();

        if ($hireActive) {
            $reasons[] = 'a Broker Lorry Hire exists.';
        }

        $brokerInvoiced = BrokerInvoiceLine::query()
            ->where('lorry_receipt_id', $lorryReceipt->id)
            ->whereHas('brokerInvoice', function ($query) use ($lorryReceipt): void {
                $query->where('company_id', $lorryReceipt->company_id)
                    ->whereNull('deleted_at')
                    ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value);
            })
            ->exists();

        if ($brokerInvoiced) {
            $reasons[] = 'a Broker customer invoice includes this LR.';
        }

        return $reasons;
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    private function financialFieldsChanged(LorryReceipt $lorryReceipt, array $normalized): bool
    {
        if ((string) ($normalized['billing_customer_party_id'] ?? '') !== (string) ($lorryReceipt->billing_customer_party_id ?? '')) {
            return true;
        }

        if ($this->decimalChanged((string) $normalized['goods_value'], (string) $lorryReceipt->goods_value)) {
            return true;
        }

        if ($this->decimalChanged((string) $normalized['freight_total'], (string) $lorryReceipt->freight_total)) {
            return true;
        }

        if ($this->decimalChanged((string) $normalized['additional_charges_total'], (string) $lorryReceipt->additional_charges_total)) {
            return true;
        }

        $existingGoods = $lorryReceipt->relationLoaded('goodsRows')
            ? $lorryReceipt->goodsRows
            : $lorryReceipt->goodsRows()->orderBy('position')->get();

        $incomingGoods = $normalized['goods'] ?? [];
        if (count($incomingGoods) !== $existingGoods->count()) {
            return true;
        }

        foreach ($existingGoods->values() as $index => $row) {
            $incoming = $incomingGoods[$index] ?? null;
            if (! is_array($incoming)) {
                return true;
            }

            $incomingRateType = $incoming['freight_rate_type'] instanceof \BackedEnum
                ? $incoming['freight_rate_type']->value
                : (string) ($incoming['freight_rate_type'] ?? '');
            $existingRateType = $row->freight_rate_type->value;

            $incomingSemantics = $incoming['rate_semantics'] instanceof \BackedEnum
                ? $incoming['rate_semantics']->value
                : (string) ($incoming['rate_semantics'] ?? '');
            $existingSemantics = $row->rate_semantics->value;

            if (
                (string) ($incoming['goods_description'] ?? '') !== (string) $row->goods_description
                || $this->decimalChanged((string) ($incoming['freight_amount'] ?? '0'), (string) $row->freight_amount)
                || (string) ($incoming['charged_weight'] ?? '') !== (string) ($row->charged_weight ?? '')
                || (string) ($incoming['actual_weight'] ?? '') !== (string) ($row->actual_weight ?? '')
                || (string) ($incoming['package_count'] ?? '') !== (string) ($row->package_count ?? '')
                || (string) ($incoming['freight_rate'] ?? '') !== (string) ($row->freight_rate ?? '')
                || $incomingRateType !== $existingRateType
                || ($incomingSemantics !== '' && $incomingSemantics !== $existingSemantics)
            ) {
                return true;
            }
        }

        return false;
    }

    private function decimalChanged(string $left, string $right): bool
    {
        if (! is_numeric($left) || ! is_numeric($right)) {
            return $left !== $right;
        }

        return bccomp($left, $right, 2) !== 0;
    }
}
