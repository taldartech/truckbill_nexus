<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Vahan;

use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Support\VahanChassisEngine;
use App\Domains\Ulip\Support\VahanResponseSupport;
use App\Domains\Ulip\Support\VahanVehicleNumber;
use App\Domains\Ulip\UlipService;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Support\Str;

/**
 * Turns a VAHAN/04 or VAHAN/05 result into the fields Truck Master and Vehicle Documents may review.
 * The raw provider body is not returned or stored here.
 */
final class VahanLookupService
{
    public function __construct(
        private readonly UlipService $ulip,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function lookup(
        User $user,
        string $vehicleNumber,
        ?string $companyId,
        ?string $branchId,
        ?Vehicle $vehicle = null,
    ): array {
        $normalized = VahanVehicleNumber::normalize($vehicleNumber);
        if (! VahanVehicleNumber::isValid($normalized)) {
            return [
                'status' => 'invalid',
                'message' => 'Enter a vehicle number with 5 to 11 letters or digits.',
            ];
        }

        if ($vehicle !== null && VahanVehicleNumber::normalize($vehicle->registration_number) !== $normalized) {
            return [
                'status' => 'invalid',
                'message' => 'VAHAN lookup is only available for this truck.',
            ];
        }

        $result = $this->ulip->vahan04(
            new UlipExecutionContext(
                user: $user,
                consumerType: UlipConsumerType::Workspace,
                purpose: 'business_vahan_lookup',
                correlationId: 'vahan:'.Str::uuid()->toString(),
                companyId: $companyId,
                branchId: $branchId,
            ),
            $normalized,
        );

        if ($result->status === UlipResultStatus::AccessDenied || $result->status === UlipResultStatus::PurposeRejected) {
            return [
                'status' => 'forbidden',
                'message' => 'VAHAN lookup is not available for this account.',
            ];
        }

        if ($result->status === UlipResultStatus::NoData) {
            return [
                'status' => 'no_data',
                'message' => 'No VAHAN vehicle details were found for this vehicle number.',
            ];
        }

        if ($result->status !== UlipResultStatus::Success || ! is_array($result->data)) {
            return [
                'status' => 'error',
                'message' => $this->safeFailureMessage($result->message),
            ];
        }

        $returned = VahanVehicleNumber::normalize($result->data['vehicle_number'] ?? $result->data['rcRegnNo'] ?? '');
        if ($returned !== '' && $returned !== $normalized) {
            return [
                'status' => 'error',
                'message' => 'VAHAN lookup could not be completed.',
            ];
        }

        return [
            'status' => 'success',
            'message' => null,
            'suggestion' => $this->suggestion($result->data, $normalized),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function lookupByChassisAndEngine(
        User $user,
        string $chassisNumber,
        string $engineNumber,
        ?string $companyId,
        ?string $branchId,
        ?Vehicle $vehicle = null,
    ): array {
        $chassis = VahanChassisEngine::normalize($chassisNumber);
        $engine = VahanChassisEngine::normalize($engineNumber);
        if (! VahanChassisEngine::isValidChassis($chassis) || ! VahanChassisEngine::isValidEngine($engine)) {
            return [
                'status' => 'invalid',
                'message' => 'Enter a chassis number and engine number in the official VAHAN format.',
            ];
        }

        $result = $this->ulip->vahan05(
            new UlipExecutionContext(
                user: $user,
                consumerType: UlipConsumerType::Workspace,
                purpose: 'business_vahan_lookup',
                correlationId: 'vahan05:'.Str::uuid()->toString(),
                companyId: $companyId,
                branchId: $branchId,
            ),
            $chassis,
            $engine,
        );

        if ($result->status === UlipResultStatus::AccessDenied || $result->status === UlipResultStatus::PurposeRejected) {
            return [
                'status' => 'forbidden',
                'message' => 'VAHAN lookup is not available for this account.',
            ];
        }

        if ($result->status === UlipResultStatus::NoData) {
            return [
                'status' => 'no_data',
                'message' => 'No VAHAN vehicle details were found for this chassis and engine number.',
            ];
        }

        if ($result->status !== UlipResultStatus::Success || ! is_array($result->data)) {
            return [
                'status' => 'error',
                'message' => $this->safeFailureMessage($result->message),
            ];
        }

        $returned = VahanVehicleNumber::normalize($result->data['vehicle_number'] ?? $result->data['rcRegnNo'] ?? '');
        if ($returned === '' || ! VahanVehicleNumber::isValid($returned)) {
            return [
                'status' => 'error',
                'message' => 'VAHAN lookup could not be completed.',
            ];
        }

        if ($vehicle !== null && VahanVehicleNumber::normalize($vehicle->registration_number) !== $returned) {
            return [
                'status' => 'invalid',
                'message' => 'VAHAN lookup is only available for this truck.',
            ];
        }

        return [
            'status' => 'success',
            'message' => null,
            'suggestion' => $this->suggestion($result->data, $returned),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function suggestion(array $data, string $vehicleNumber): array
    {
        $registrationDate = VahanResponseSupport::toIsoDate($data['rcRegnDt'] ?? null);
        $manufactureYear = VahanResponseSupport::manufactureYear($data['rcManuMonthYr'] ?? null);
        $registeredAt = VahanResponseSupport::text($data['rcRegisteredAt'] ?? null);
        $regnNo = VahanResponseSupport::text($data['rcRegnNo'] ?? null) ?? $vehicleNumber;

        return [
            'vehicle_number' => $vehicleNumber,
            'truck' => [
                'registration_number' => $regnNo,
                'registration_date' => $registrationDate,
                'vehicle_type' => VahanResponseSupport::text($data['rcVhClassDesc'] ?? null),
                'make' => VahanResponseSupport::text($data['rcMakerDesc'] ?? null),
                'model' => VahanResponseSupport::text($data['rcMakerModel'] ?? null),
                'manufacture_year' => $manufactureYear !== null ? (string) $manufactureYear : null,
            ],
            'documents' => [
                'registration_certificate' => $this->documentFields(
                    documentNumber: $regnNo,
                    issuingAuthority: $registeredAt,
                    issueDate: $registrationDate,
                    effectiveDate: $registrationDate,
                    expiryDate: null,
                ),
                'insurance' => $this->documentFields(
                    documentNumber: VahanResponseSupport::text($data['rcInsurancePolicyNo'] ?? null),
                    issuingAuthority: VahanResponseSupport::text($data['rcInsuranceComp'] ?? null),
                    issueDate: null,
                    effectiveDate: null,
                    expiryDate: VahanResponseSupport::toIsoDate($data['rcInsuranceUpto'] ?? null),
                ),
                'fitness_certificate' => $this->documentFields(
                    documentNumber: null,
                    issuingAuthority: $registeredAt,
                    issueDate: null,
                    effectiveDate: null,
                    expiryDate: VahanResponseSupport::toIsoDate($data['rcFitUpto'] ?? null),
                ),
                'puc' => $this->documentFields(
                    documentNumber: null,
                    issuingAuthority: null,
                    issueDate: null,
                    effectiveDate: null,
                    expiryDate: VahanResponseSupport::toIsoDate($data['rcPuccUpto'] ?? null),
                ),
                'road_tax' => $this->documentFields(
                    documentNumber: null,
                    issuingAuthority: $registeredAt,
                    issueDate: null,
                    effectiveDate: null,
                    expiryDate: VahanResponseSupport::toIsoDate($data['rcTaxUpto'] ?? null),
                ),
            ],
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private function documentFields(
        ?string $documentNumber,
        ?string $issuingAuthority,
        ?string $issueDate,
        ?string $effectiveDate,
        ?string $expiryDate,
    ): array {
        return [
            'document_number' => $documentNumber,
            'issuing_authority' => $issuingAuthority,
            'issue_date' => $issueDate,
            'effective_date' => $effectiveDate,
            'expiry_date' => $expiryDate,
        ];
    }

    private function safeFailureMessage(?string $message): string
    {
        $message = trim((string) $message);
        if ($message === '' || strlen($message) > 240 || str_contains($message, 'Exception')) {
            return 'VAHAN lookup could not be completed.';
        }

        return $message;
    }
}
