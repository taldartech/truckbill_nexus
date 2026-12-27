<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Sarathi;

use App\Domains\Geography\GeographyLookupService;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\DTOs\UlipResult;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Support\DlNumberNormalizer;
use App\Domains\Ulip\Support\SarathiDate;
use App\Domains\Ulip\UlipService;
use App\Models\City;
use App\Models\State;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Turns a SARATHI/01, SARATHI/02, or TGSARATHI/01 result into the fields Driver Master may review.
 * The raw provider body is not returned or stored here.
 */
final class SarathiLookupService
{
    public function __construct(
        private readonly UlipService $ulip,
        private readonly GeographyLookupService $geography,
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
        bool $telangana = false,
    ): array {
        if ($telangana) {
            $normalized = DlNumberNormalizer::tgsarathiForm($dlNumber);
            if ($normalized === null) {
                return [
                    'status' => 'invalid',
                    'message' => 'Enter a valid driving licence number.',
                ];
            }

            $result = $this->ulip->tgsarathi01(
                $this->context($user, $companyId, $branchId),
                $normalized,
            );
        } elseif ($withDob) {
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
            $normalized = DlNumberNormalizer::sarathi02Form($dlNumber);
            if ($normalized === null) {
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
            'licence' => $this->licence(
                $result,
                $normalized,
                ! $telangana && $withDob ? $this->normalizedDob($dob) : null,
            ),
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

        return SarathiDate::isIsoDate($value) ? $value : null;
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
        $address = is_string($data['address'] ?? null) ? trim($data['address']) : null;
        $mobile = $this->indianMobile($data['mobile'] ?? null);
        $warnings = [];
        $active = $this->licenceIsActive($status);
        $geography = $this->resolvedGeography($data, $warnings);

        if ($status !== null && $status !== '' && ! $active) {
            $warnings[] = 'This licence is not active ('.$status.').';
        }

        if ($validUntil !== null && $validUntil < now('Asia/Kolkata')->toDateString()) {
            $warnings[] = 'This licence validity date is in the past.';
        }

        if ($result->apiCode === 'TGSARATHI_01' && $geography['city_name'] !== null) {
            $warnings[] = 'City was taken from the returned district. Confirm the city manually.';
        }

        return [
            'dl_number' => $dlNumber,
            'holder_name' => $holderName !== '' ? $holderName : null,
            'dob' => $dob,
            'mobile' => $mobile,
            'address' => $address !== '' ? $address : null,
            'state_id' => $geography['state_id'],
            'state_name' => $geography['state_name'],
            'city_id' => $geography['city_id'],
            'city_name' => $geography['city_name'],
            'status' => $status,
            'status_label' => $status !== null && $status !== '' ? rtrim($status, '.') : 'Unknown status',
            'is_active' => $active,
            'non_transport_valid_to' => $nonTransport,
            'transport_valid_to' => $transport,
            'valid_until' => $validUntil,
            'vehicle_classes' => $classes,
            'warnings' => $warnings,
            'source' => $result->apiCode,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $warnings
     * @return array{state_id: string|null, state_name: string|null, city_id: string|null, city_name: string|null}
     */
    private function resolvedGeography(array $data, array &$warnings): array
    {
        $returnedState = $this->text($data['state_name'] ?? null);
        $returnedCode = $this->text($data['state_code'] ?? null);
        $returnedCity = $this->text($data['city_name'] ?? null);
        $stateId = $returnedState !== null ? $this->geography->findActiveStateIdByName($returnedState) : null;
        if ($stateId === null && $returnedCode !== null) {
            $stateId = $this->geography->findActiveStateIdByName($returnedCode);
        }

        $stateName = null;
        if ($stateId !== null) {
            $masterName = State::query()->whereKey($stateId)->value('name');
            $stateName = is_string($masterName) && $masterName !== '' ? $masterName : $returnedState;
        } elseif ($returnedState !== null || $returnedCode !== null) {
            $stateName = $returnedState ?? $returnedCode;
            $warnings[] = 'State "'.$stateName.'" is not in the state master. Select a state manually.';
        }

        $cityId = null;
        $cityName = $returnedCity;
        if ($returnedCity !== null && $stateId !== null) {
            $cityId = $this->geography->findActiveCityIdByName($stateId, $returnedCity);
            if ($cityId === null) {
                $warnings[] = 'City "'.$returnedCity.'" is not in the city master. Select a city manually.';
            } else {
                $masterCity = City::query()->whereKey($cityId)->value('name');
                $cityName = is_string($masterCity) && $masterCity !== '' ? $masterCity : $returnedCity;
            }
        }

        return [
            'state_id' => $stateId,
            'state_name' => $stateName,
            'city_id' => $cityId,
            'city_name' => $cityName,
        ];
    }

    private function indianMobile(mixed $value): ?string
    {
        $text = $this->text($value);
        if ($text === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $text) ?? '';
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        }

        return preg_match('/^[6-9][0-9]{9}$/', $digits) === 1 ? $digits : null;
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $text = trim($value);

        return $text === '' ? null : $text;
    }

    private function licenceIsActive(?string $status): bool
    {
        if ($status === null || $status === '') {
            return false;
        }

        $normalized = strtolower(rtrim($status, '.'));

        return $normalized === 'active' || $normalized === 'approved';
    }
}
