<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Sarathi;

use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\DTOs\UlipResult;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Support\DlNumberNormalizer;
use App\Domains\Ulip\Support\SarathiDate;
use App\Domains\Ulip\UlipService;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Turns a SARATHI/01 or SARATHI/02 result into the fields Driver Master may review.
 * The raw provider body is not returned or stored here.
 */
final class SarathiLookupService
{
    public function __construct(
        private readonly UlipService $ulip,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function lookup(
        User $user,
        string $dlNumber,
        ?string $dob,
        bool $withDob,
        ?string $companyId,
        ?string $branchId,
    ): array {
        if ($withDob) {
            $normalized = DlNumberNormalizer::sarathi01Form($dlNumber);
            if ($normalized === null) {
                return [
                    'status' => 'invalid',
                    'message' => 'Enter a valid driving licence number.',
                ];
            }

            $normalizedDob = $this->normalizedDob($dob);
            if ($normalizedDob === null) {
                return [
                    'status' => 'invalid',
                    'message' => 'Enter the date of birth as YYYY-MM-DD.',
                ];
            }

            $result = $this->ulip->sarathi01(
                $this->context($user, $companyId, $branchId),
                $normalized,
                $normalizedDob,
            );
        } else {
            $normalized = DlNumberNormalizer::compact($dlNumber);
            if (! DlNumberNormalizer::isValidSarathi02($normalized)) {
                return [
                    'status' => 'invalid',
                    'message' => 'Enter a valid driving licence number.',
                ];
            }

            $result = $this->ulip->sarathi02(
                $this->context($user, $companyId, $branchId),
                $normalized,
            );
        }

        if ($result->status === UlipResultStatus::AccessDenied || $result->status === UlipResultStatus::PurposeRejected) {
            return [
                'status' => 'forbidden',
                'message' => 'Driving licence verification is not available for this account.',
            ];
        }

        if ($result->status === UlipResultStatus::ValidationRejected) {
            return [
                'status' => 'invalid',
                'message' => $this->safeFailureMessage($result->message, 'Enter a valid driving licence number.'),
            ];
        }

        if ($result->status === UlipResultStatus::NoData) {
            return [
                'status' => 'no_data',
                'message' => 'No driving licence was found for these details.',
            ];
        }

        if ($result->status !== UlipResultStatus::Success || ! is_array($result->data)) {
            return [
                'status' => 'error',
                'message' => $this->safeFailureMessage($result->message, 'Driving licence verification could not be completed.'),
            ];
        }

        $returned = DlNumberNormalizer::compact($result->data['dl_number'] ?? $normalized);
        if ($returned !== null && ! DlNumberNormalizer::sameLicence($returned, $normalized)) {
            return [
                'status' => 'error',
                'message' => 'Driving licence verification could not be completed.',
            ];
        }

        return [
            'status' => 'success',
            'message' => null,
            'licence' => $this->licence($result, $normalized, $withDob ? $this->normalizedDob($dob) : null),
        ];
    }

    private function context(User $user, ?string $companyId, ?string $branchId): UlipExecutionContext
    {
        return new UlipExecutionContext(
            user: $user,
            consumerType: UlipConsumerType::Workspace,
            purpose: 'business_sarathi_verification',
            correlationId: 'sarathi:'.Str::uuid()->toString(),
            companyId: $companyId,
            branchId: $branchId,
        );
    }

    private function normalizedDob(?string $dob): ?string
    {
        $value = trim((string) $dob);
        if ($value === '' || preg_match('/^\d{4}-(0[1-9]|1[012])-(0[1-9]|[12][0-9]|3[01])$/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    private function safeFailureMessage(?string $message, string $fallback): string
    {
        $message = trim((string) $message);
        if ($message === '' || strlen($message) > 240 || str_contains($message, 'Exception')) {
            return $fallback;
        }

        return $message;
    }

    /**
     * @return array<string, mixed>
     */
    private function licence(UlipResult $result, string $requested, ?string $requestedDob): array
    {
        $data = is_array($result->data) ? $result->data : [];
        $status = is_string($data['status'] ?? null) ? trim($data['status']) : null;
        $nonTransport = SarathiDate::isoDate($data['non_transport_valid_to'] ?? null);
        $transport = SarathiDate::isoDate($data['transport_valid_to'] ?? null);
        $validUntil = SarathiDate::later($transport, $nonTransport);
        $classes = [];
        $rawClasses = is_array($data['vehicle_classes'] ?? null) ? $data['vehicle_classes'] : [];

        foreach ($rawClasses as $class) {
            if (! is_array($class)) {
                continue;
            }

            $code = $class['code'] ?? null;
            $classes[] = [
                'code' => is_int($code) || is_numeric($code) ? (string) $code : (is_string($code) ? $code : null),
                'description' => is_string($class['description'] ?? null) ? $class['description'] : null,
            ];
        }

        $dlNumber = DlNumberNormalizer::compact($data['dl_number'] ?? null) ?? DlNumberNormalizer::compact($requested);
        $holderName = is_string($data['holder_name'] ?? null) ? trim($data['holder_name']) : null;
        $dob = SarathiDate::isoDate($data['dob'] ?? null) ?? $requestedDob;
        $warnings = [];

        if ($status !== null && $status !== '' && strcasecmp(rtrim($status, '.'), 'Active') !== 0) {
            $warnings[] = 'This licence is not active ('.$status.').';
        }

        if ($validUntil !== null && $validUntil < now()->toDateString()) {
            $warnings[] = 'This licence validity date is in the past.';
        }

        return [
            'dl_number' => $dlNumber,
            'holder_name' => $holderName !== '' ? $holderName : null,
            'dob' => $dob,
            'status' => $status,
            'status_label' => $status !== null && $status !== '' ? rtrim($status, '.') : 'Unknown status',
            'is_active' => $status !== null && strcasecmp(rtrim($status, '.'), 'Active') === 0,
            'non_transport_valid_to' => $nonTransport,
            'transport_valid_to' => $transport,
            'valid_until' => $validUntil,
            'vehicle_classes' => $classes,
            'warnings' => $warnings,
            'source' => $result->apiCode,
        ];
    }
}
