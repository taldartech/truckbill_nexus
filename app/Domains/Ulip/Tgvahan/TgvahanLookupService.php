<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Tgvahan;

use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Support\TgvahanResponseSupport;
use App\Domains\Ulip\Support\VahanVehicleNumber;
use App\Domains\Ulip\UlipService;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Support\Str;

/**
 * Turns a TGVAHAN/01 result into the Truck Create and Vehicle Document fields that match the official RC payload.
 * Owner PII and the raw provider body are not returned or stored here.
 */
final class TgvahanLookupService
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

        if (! TgvahanResponseSupport::isTelanganaVehicle($normalized)) {
            return [
                'status' => 'invalid',
                'message' => 'Telangana VAHAN lookup is only available for vehicle numbers starting with TG.',
            ];
        }

        if ($vehicle !== null && VahanVehicleNumber::normalize($vehicle->registration_number) !== $normalized) {
            return [
                'status' => 'invalid',
                'message' => 'Telangana VAHAN lookup is only available for this truck.',
            ];
        }

        $result = $this->ulip->tgvahan01(
            new UlipExecutionContext(
                user: $user,
                consumerType: UlipConsumerType::Workspace,
                purpose: 'business_tgvahan_lookup',
                correlationId: 'tgvahan:'.Str::uuid()->toString(),
                companyId: $companyId,
                branchId: $branchId,
            ),
            $normalized,
        );

        if ($result->status === UlipResultStatus::AccessDenied || $result->status === UlipResultStatus::PurposeRejected) {
            return [
                'status' => 'forbidden',
                'message' => 'Telangana VAHAN lookup is not available for this account.',
            ];
        }

        if ($result->status === UlipResultStatus::NoData) {
            return [
                'status' => 'no_data',
                'message' => 'No Telangana VAHAN vehicle details were found for this vehicle number.',
            ];
        }

        if ($result->status !== UlipResultStatus::Success || ! is_array($result->data)) {
            return [
                'status' => 'error',
                'message' => $this->safeFailureMessage($result->message),
            ];
        }

        $returned = VahanVehicleNumber::normalize($result->data['vehicle_number'] ?? $result->data['Regn_No'] ?? '');
        if ($returned !== '' && $returned !== $normalized) {
            return [
                'status' => 'error',
                'message' => 'Telangana VAHAN lookup could not be completed.',
            ];
        }

        return [
            'status' => 'success',
            'message' => null,
            'suggestion' => $this->suggestion($result->data, $normalized),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function suggestion(array $data, string $vehicleNumber): array
    {
        $registrationDate = TgvahanResponseSupport::toIsoDate($data['RegistrationDate'] ?? null);
        $manufactureYear = TgvahanResponseSupport::manufactureYear($data['Make_Yr'] ?? null);
        $issuePlace = is_string($data['IssuePlace'] ?? null) ? $data['IssuePlace'] : null;
        $regnNo = is_string($data['Regn_No'] ?? null) && $data['Regn_No'] !== ''
            ? $data['Regn_No']
            : $vehicleNumber;

        return [
            'vehicle_number' => $vehicleNumber,
            'truck' => [
                'registration_number' => $regnNo,
                'registration_date' => $registrationDate,
                'vehicle_type' => is_string($data['Vehicle_Classdesc'] ?? null) ? $data['Vehicle_Classdesc'] : null,
                'make' => is_string($data['Maker_Name'] ?? null) ? $data['Maker_Name'] : null,
                'model' => is_string($data['Model_Desc'] ?? null) ? $data['Model_Desc'] : null,
                'manufacture_year' => $manufactureYear !== null ? (string) $manufactureYear : null,
                'chassis_number' => is_string($data['Chassis_No'] ?? null) ? $data['Chassis_No'] : null,
                'engine_number' => is_string($data['Engine_No'] ?? null) ? $data['Engine_No'] : null,
            ],
            'documents' => $this->documents($data, $regnNo, $issuePlace, $registrationDate),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, array<string, string|null>>
     */
    private function documents(
        array $data,
        string $regnNo,
        ?string $issuePlace,
        ?string $registrationDate,
    ): array {
        $pucFrom = TgvahanResponseSupport::toIsoDate($data['PUCCVALIDFROM'] ?? null);
        $documents = [
            'registration_certificate' => $this->documentFields(
                documentNumber: $regnNo,
                issuingAuthority: $issuePlace,
                issueDate: $registrationDate,
                effectiveDate: $registrationDate,
                expiryDate: null,
            ),
            'insurance' => $this->documentFields(
                documentNumber: is_string($data['Insurance_No'] ?? null) ? $data['Insurance_No'] : null,
                issuingAuthority: is_string($data['Insurance_CmpyName'] ?? null) ? $data['Insurance_CmpyName'] : null,
                issueDate: null,
                effectiveDate: null,
                expiryDate: TgvahanResponseSupport::toIsoDate($data['Insurance_Validity'] ?? null),
            ),
            'fitness_certificate' => $this->documentFields(
                documentNumber: null,
                issuingAuthority: $issuePlace,
                issueDate: null,
                effectiveDate: null,
                expiryDate: TgvahanResponseSupport::toIsoDate($data['FC_Validity'] ?? null),
            ),
            'puc' => $this->documentFields(
                documentNumber: null,
                issuingAuthority: null,
                issueDate: $pucFrom,
                effectiveDate: $pucFrom,
                expiryDate: TgvahanResponseSupport::toIsoDate($data['PUCCVALIDTO'] ?? null),
            ),
            'road_tax' => $this->documentFields(
                documentNumber: null,
                issuingAuthority: $issuePlace,
                issueDate: null,
                effectiveDate: null,
                expiryDate: TgvahanResponseSupport::toIsoDate($data['Tax_Validity'] ?? null),
            ),
        ];

        $permit = $this->permitDocument($data, $issuePlace);
        if ($permit !== null) {
            $documents[$permit['code']] = $permit['fields'];
        }

        return $documents;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{code: string, fields: array<string, string|null>}|null
     */
    private function permitDocument(array $data, ?string $issuePlace): ?array
    {
        $permitType = strtoupper(trim((string) ($data['PERMIT_TYPE'] ?? '')));
        $code = $permitType === 'NP' ? 'national_permit' : null;
        if ($code === null) {
            return null;
        }

        $issuedBy = is_string($data['rc_np_issued_by'] ?? null) ? $data['rc_np_issued_by'] : null;
        $expiry = TgvahanResponseSupport::toIsoDate($data['Permit_Validity'] ?? null)
            ?? TgvahanResponseSupport::toIsoDate($data['rc_np_upto'] ?? null);

        return [
            'code' => $code,
            'fields' => $this->documentFields(
                documentNumber: is_string($data['PERMITNO'] ?? null) ? $data['PERMITNO'] : null,
                issuingAuthority: $issuedBy ?? $issuePlace,
                issueDate: null,
                effectiveDate: null,
                expiryDate: $expiry,
            ),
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
            return 'Telangana VAHAN lookup could not be completed.';
        }

        return $message;
    }
}
