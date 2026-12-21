<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Echallan;

use App\Domains\Ulip\Support\EchallanVehicleNumber;
use App\Models\Vehicle;
use App\Models\VehicleEchallan;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Persists mapped E-Challan rows for a truck and returns the saved display payload.
 */
final class EchallanRecordService
{
    /**
     * @var list<string>
     */
    private const TEXT_FIELDS = [
        'challan_status',
        'challan_date_time',
        'challan_place',
        'state_code',
        'department',
        'owner_name',
        'name_of_violator',
        'driver_name',
        'dl_no',
        'fine_imposed',
        'amount_of_fine_imposed',
        'received_amount',
        'receipt_no',
        'remark',
        'sent_to_reg_court',
        'sent_to_virtual_court',
        'sent_to_court_on',
        'date_of_proceeding',
        'court_name',
        'court_address',
        'rto_distric_name',
        'document_impounded',
    ];

    public function comparableVehicleNumber(string $value): string
    {
        return strtoupper((string) preg_replace('/[\s-]+/', '', trim($value)));
    }

    public function vehicleMatchesNumber(Vehicle $vehicle, string $vehicleNumber): bool
    {
        $requested = $this->comparableVehicleNumber($vehicleNumber);
        $registered = $this->comparableVehicleNumber((string) $vehicle->registration_number);

        return $requested !== ''
            && $registered !== ''
            && $requested === $registered
            && EchallanVehicleNumber::isValid($requested);
    }

    /**
     * @return array<string, mixed>
     */
    public function payloadForVehicle(Vehicle $vehicle): array
    {
        $rows = VehicleEchallan::query()
            ->where('company_id', $vehicle->company_id)
            ->where('vehicle_id', $vehicle->id)
            ->orderBy('challan_date_time')
            ->orderBy('challan_no')
            ->get();

        $pending = [];
        $disposed = [];
        foreach ($rows as $row) {
            $mapped = $this->toDisplayRow($row);
            if ($row->list_bucket === VehicleEchallan::BUCKET_DISPOSED) {
                $disposed[] = $mapped;
            } else {
                $pending[] = $mapped;
            }
        }

        return [
            'vehicle_number' => $this->comparableVehicleNumber((string) $vehicle->registration_number),
            'status' => null,
            'message' => null,
            'pending_count' => count($pending),
            'disposed_count' => count($disposed),
            'pending' => $pending,
            'disposed' => $disposed,
        ];
    }

    /**
     * Insert new challans and update existing ones. Rows missing from this
     * response stay saved so a later lookup cannot wipe earlier records.
     *
     * @param  array<string, mixed>  $result
     */
    public function persistSuccessfulLookup(Vehicle $vehicle, array $result): void
    {
        $fetchedAt = now();
        $pending = is_array($result['pending'] ?? null) ? $result['pending'] : [];
        $disposed = is_array($result['disposed'] ?? null) ? $result['disposed'] : [];

        DB::transaction(function () use ($vehicle, $pending, $disposed, $fetchedAt): void {
            Vehicle::query()
                ->whereKey($vehicle->id)
                ->where('company_id', $vehicle->company_id)
                ->lockForUpdate()
                ->first();

            $this->upsertRows($vehicle, $pending, VehicleEchallan::BUCKET_PENDING, $fetchedAt);
            $this->upsertRows($vehicle, $disposed, VehicleEchallan::BUCKET_DISPOSED, $fetchedAt);
        });
    }

    /**
     * @param  array<mixed>  $rows
     */
    private function upsertRows(Vehicle $vehicle, array $rows, string $bucket, DateTimeInterface $fetchedAt): void
    {
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $challanNo = $this->text($row['challan_no'] ?? null);
            if ($challanNo === null) {
                continue;
            }

            $attributes = $this->persistableAttributes($row, $bucket, $fetchedAt);

            try {
                VehicleEchallan::query()->updateOrCreate(
                    [
                        'company_id' => $vehicle->company_id,
                        'vehicle_id' => $vehicle->id,
                        'challan_no' => $challanNo,
                    ],
                    $attributes,
                );
            } catch (UniqueConstraintViolationException) {
                VehicleEchallan::query()
                    ->where('company_id', $vehicle->company_id)
                    ->where('vehicle_id', $vehicle->id)
                    ->where('challan_no', $challanNo)
                    ->update($attributes);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function persistableAttributes(array $row, string $bucket, DateTimeInterface $fetchedAt): array
    {
        $attributes = [
            'list_bucket' => $bucket,
            'offence_details' => $this->offences($row['offence_details'] ?? []),
            'last_fetched_at' => $fetchedAt,
        ];

        foreach (self::TEXT_FIELDS as $field) {
            $attributes[$field] = $this->text($row[$field] ?? null);
        }

        return $attributes;
    }

    /**
     * @return array<string, mixed>
     */
    private function toDisplayRow(VehicleEchallan $row): array
    {
        $mapped = [
            'challan_no' => $row->challan_no,
            'offence_details' => $this->offences($row->offence_details ?? []),
        ];

        foreach (self::TEXT_FIELDS as $field) {
            $mapped[$field] = $row->{$field};
        }

        return $mapped;
    }

    /**
     * @return list<array{act: string|null, name: string|null}>
     */
    private function offences(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $offences = [];
        foreach ($raw as $offence) {
            if (! is_array($offence)) {
                continue;
            }
            $act = $this->text($offence['act'] ?? null);
            $name = $this->text($offence['name'] ?? null);
            if ($act === null && $name === null) {
                continue;
            }
            $offences[] = ['act' => $act, 'name' => $name];
        }

        return $offences;
    }

    private function text(mixed $value): ?string
    {
        if ($value === null || is_bool($value) || is_array($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
