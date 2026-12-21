<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Udyam;

use App\Domains\Geography\GeographyLookupService;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Support\UdyamNormalizer;
use App\Domains\Ulip\UlipService;
use App\Models\State;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Turns a UDYAM_01 result into the fields a company or party form may review.
 * The raw provider body is not returned or stored here.
 */
final class UdyamLookupService
{
    public function __construct(
        private readonly UlipService $ulip,
        private readonly GeographyLookupService $geography,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function lookup(User $user, string $udyamNo, ?string $companyId, ?string $branchId): array
    {
        $normalized = UdyamNormalizer::normalize($udyamNo);
        if (! UdyamNormalizer::isValid($normalized)) {
            return [
                'status' => 'invalid',
                'message' => 'Enter a valid Udyam number.',
            ];
        }

        $result = $this->ulip->udyam01(
            new UlipExecutionContext(
                user: $user,
                consumerType: UlipConsumerType::Workspace,
                purpose: 'business_udyam_verification',
                correlationId: 'udyam:'.Str::uuid()->toString(),
                companyId: $companyId,
                branchId: $branchId,
            ),
            $normalized,
        );

        if ($result->status === UlipResultStatus::AccessDenied || $result->status === UlipResultStatus::PurposeRejected) {
            return [
                'status' => 'forbidden',
                'message' => 'Udyam lookup is not available for this account.',
            ];
        }

        if ($result->status === UlipResultStatus::NoData) {
            return [
                'status' => 'no_data',
                'message' => 'No Udyam registration was found for this number.',
            ];
        }

        if ($result->status !== UlipResultStatus::Success || ! is_array($result->data)) {
            return [
                'status' => 'error',
                'message' => $this->safeFailureMessage($result->message),
            ];
        }

        $returned = UdyamNormalizer::normalize($result->data['udyam_no'] ?? null);
        if ($returned !== $normalized) {
            return [
                'status' => 'error',
                'message' => 'Udyam lookup could not be completed.',
            ];
        }

        return [
            'status' => 'success',
            'message' => null,
            'suggestion' => $this->suggestion($result->data, $normalized),
        ];
    }

    private function safeFailureMessage(?string $message): string
    {
        $message = trim((string) $message);
        if ($message === '' || strlen($message) > 240 || str_contains($message, 'Exception')) {
            return 'Udyam lookup could not be completed.';
        }

        return $message;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function suggestion(array $data, string $udyamNo): array
    {
        $warnings = [];
        $state = $this->stateFor($udyamNo, is_string($data['state'] ?? null) ? $data['state'] : null, $warnings);
        $cityName = $this->cityCandidate($data);
        $cityId = null;
        if ($cityName === '') {
            $warnings[] = 'City was not returned. Select a city manually.';
        } elseif ($state !== null) {
            $cityId = $this->geography->findActiveCityIdByName($state->id, $cityName);
            if ($cityId === null) {
                $warnings[] = 'City "'.$cityName.'" is not in the city master. Select a city manually.';
            }
        }

        return [
            'udyam_no' => $udyamNo,
            'enterprise_name' => is_string($data['enterprise_name'] ?? null) ? $data['enterprise_name'] : null,
            'owner_name' => is_string($data['owner_name'] ?? null) ? $data['owner_name'] : null,
            'organisation_type' => is_string($data['organisation_type'] ?? null) ? $data['organisation_type'] : null,
            'enterprise_type' => is_string($data['enterprise_type'] ?? null) ? $data['enterprise_type'] : null,
            'major_activity' => is_string($data['major_activity'] ?? null) ? $data['major_activity'] : null,
            'registration_date' => is_string($data['registration_date'] ?? null) ? $data['registration_date'] : null,
            'email' => is_string($data['email'] ?? null) ? $data['email'] : null,
            'address' => is_string($data['address'] ?? null) && $data['address'] !== '' ? $data['address'] : null,
            'state_id' => $state?->id,
            'state_name' => $state?->name,
            'city_id' => $cityId,
            'city_name' => $cityId !== null ? $cityName : null,
            'pincode' => is_string($data['pincode'] ?? null) ? $data['pincode'] : null,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  list<string>  $warnings
     */
    private function stateFor(string $udyamNo, ?string $returnedName, array &$warnings): ?State
    {
        $returned = trim((string) $returnedName);
        $code = UdyamNormalizer::stateCode($udyamNo);
        $state = null;

        if ($returned !== '') {
            $stateId = $this->geography->findActiveStateIdByName($returned);
            $state = $stateId !== null ? State::query()->whereKey($stateId)->first() : null;
        }

        if ($state === null && $code !== null) {
            $stateId = $this->geography->findActiveStateIdByName($code);
            $state = $stateId !== null ? State::query()->whereKey($stateId)->first() : null;
        }

        if ($state === null) {
            $warnings[] = 'State was not matched in the state master. Select a state manually.';

            return null;
        }

        if ($returned !== '' && strcasecmp($returned, $state->name) !== 0 && strcasecmp($returned, $state->code) !== 0) {
            $warnings[] = 'Returned state "'.$returned.'" does not match the Udyam number. Select a state manually.';

            return null;
        }

        if ($code !== null && strcasecmp($code, $state->code) !== 0) {
            $warnings[] = 'Returned state does not match Udyam state code '.$code.'. Select a state manually.';

            return null;
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function cityCandidate(array $data): string
    {
        $city = is_string($data['city_name'] ?? null) ? trim($data['city_name']) : '';
        if ($city !== '') {
            return $city;
        }

        return is_string($data['district_name'] ?? null) ? trim($data['district_name']) : '';
    }
}
