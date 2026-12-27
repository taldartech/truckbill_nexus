<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Ewaybill;

use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Support\EwbNormalizer;
use App\Domains\Ulip\UlipService;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Support\Str;

/**
 * Turns an EWAYBILL_01 result into the fields a bilty form may review.
 * The raw provider body is not returned or stored here.
 */
final class EwaybillLookupService
{
    public function __construct(
        private readonly UlipService $ulip,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function lookup(User $user, string $ewbNo, ?string $companyId, ?string $branchId): array
    {
        $normalized = EwbNormalizer::normalize($ewbNo);
        if (! EwbNormalizer::isValid($normalized)) {
            return [
                'status' => 'invalid',
                'message' => 'Enter a valid 12-digit E-Way Bill number.',
            ];
        }

        $result = $this->ulip->ewaybill01(
            new UlipExecutionContext(
                user: $user,
                consumerType: UlipConsumerType::Workspace,
                purpose: 'business_ewaybill_lookup',
                correlationId: 'ewaybill:'.Str::uuid()->toString(),
                companyId: $companyId,
                branchId: $branchId,
            ),
            $normalized,
        );

        if ($result->status === UlipResultStatus::AccessDenied || $result->status === UlipResultStatus::PurposeRejected) {
            return [
                'status' => 'forbidden',
                'message' => 'E-Way Bill lookup is not available for this account.',
            ];
        }

        if ($result->status === UlipResultStatus::NoData) {
            return [
                'status' => 'no_data',
                'message' => 'No E-Way Bill was found for this number.',
            ];
        }

        if ($result->status !== UlipResultStatus::Success || ! is_array($result->data)) {
            return [
                'status' => 'error',
                'message' => $this->safeFailureMessage($result->message),
            ];
        }

        $returned = EwbNormalizer::normalize($result->data['ewb_no'] ?? null);
        if ($returned !== $normalized) {
            return [
                'status' => 'error',
                'message' => 'E-Way Bill lookup could not be completed.',
            ];
        }

        return [
            'status' => 'success',
            'message' => null,
            'bill' => $this->bill($result->data, $normalized),
        ];
    }

    private function safeFailureMessage(?string $message): string
    {
        $message = trim((string) $message);
        if ($message === '' || strlen($message) > 240 || str_contains($message, 'Exception')) {
            return 'E-Way Bill lookup could not be completed.';
        }

        return $message;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function bill(array $data, string $ewbNo): array
    {
        $status = is_string($data['status'] ?? null) ? trim($data['status']) : null;
        $ewayBillDate = is_string($data['eway_bill_date'] ?? null) ? $data['eway_bill_date'] : null;
        $validUpto = is_string($data['valid_upto'] ?? null) ? $data['valid_upto'] : null;
        $validUntil = $this->isoDate($validUpto);
        $isActive = strtoupper((string) $status) === 'ACT';
        $isExpired = $validUntil !== null && $validUntil < now('Asia/Kolkata')->toDateString();
        $vehicles = [];
        $rawVehicles = is_array($data['vehicles'] ?? null) ? $data['vehicles'] : [];

        foreach ($rawVehicles as $vehicle) {
            if (! is_array($vehicle)) {
                continue;
            }

            $transMode = is_string($vehicle['trans_mode'] ?? null) ? $vehicle['trans_mode'] : null;
            $vehicles[] = [
                'vehicle_no' => is_string($vehicle['vehicle_no'] ?? null) ? $vehicle['vehicle_no'] : null,
                'entered_date' => is_string($vehicle['entered_date'] ?? null) ? $vehicle['entered_date'] : null,
                'trans_mode' => $transMode,
                'trans_mode_label' => $this->transModeLabel($transMode),
            ];
        }

        return [
            'ewb_no' => $ewbNo,
            'status' => $status,
            'status_label' => $this->statusLabel($status),
            'is_active' => $isActive,
            'is_expired' => $isExpired,
            'can_apply_dates' => $isActive && ! $isExpired,
            'eway_bill_date' => $ewayBillDate,
            'valid_upto' => $validUpto,
            'ewb_date' => $this->isoDate($ewayBillDate),
            'valid_until' => $validUntil,
            'from_pincode' => is_string($data['from_pincode'] ?? null) ? $data['from_pincode'] : null,
            'to_pincode' => is_string($data['to_pincode'] ?? null) ? $data['to_pincode'] : null,
            'hsn_code' => is_string($data['hsn_code'] ?? null) ? $data['hsn_code'] : null,
            'vehicles' => $vehicles,
        ];
    }

    private function statusLabel(?string $status): string
    {
        return match (strtoupper((string) $status)) {
            'ACT' => 'Active',
            'CNL' => 'Cancelled',
            'DIS' => 'Discarded',
            default => $status !== null && $status !== '' ? $status : 'Unknown status',
        };
    }

    private function transModeLabel(?string $transMode): ?string
    {
        return match (trim((string) $transMode)) {
            '1' => 'Road',
            '2' => 'Rail',
            '3' => 'Air',
            '4' => 'Ship',
            '' => null,
            default => $transMode,
        };
    }

    private function isoDate(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        foreach (['d/m/Y h:i:s A', 'd/m/Y H:i:s', 'd/m/Y'] as $format) {
            $parsed = DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($parsed instanceof DateTimeImmutable && $parsed->format($format) === $value) {
                return $parsed->format('Y-m-d');
            }
        }

        return null;
    }
}
