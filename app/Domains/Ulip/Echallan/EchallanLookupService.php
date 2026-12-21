<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Echallan;

use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Support\EchallanVehicleNumber;
use App\Domains\Ulip\UlipService;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Turns an ECHALLAN_01 result into the payload Truck Master may display.
 * The mapped challan list is returned to the caller and is not stored.
 */
final class EchallanLookupService
{
    public function __construct(
        private readonly UlipService $ulip,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function lookup(User $user, string $vehicleNumber, ?string $companyId, ?string $branchId): array
    {
        $normalized = EchallanVehicleNumber::normalize($vehicleNumber);
        if (! EchallanVehicleNumber::isValid($normalized)) {
            return [
                'status' => 'invalid',
                'message' => 'Enter a vehicle number with 5 to 11 letters or digits.',
            ];
        }

        $result = $this->ulip->echallan01(
            new UlipExecutionContext(
                user: $user,
                consumerType: UlipConsumerType::Workspace,
                purpose: 'business_echallan_lookup',
                correlationId: 'echallan:'.Str::uuid()->toString(),
                companyId: $companyId,
                branchId: $branchId,
            ),
            $normalized,
        );

        if ($result->status === UlipResultStatus::AccessDenied || $result->status === UlipResultStatus::PurposeRejected) {
            return [
                'status' => 'forbidden',
                'message' => 'E-Challan lookup is not available for this account.',
            ];
        }

        if ($result->status === UlipResultStatus::NoData) {
            return [
                'status' => 'no_data',
                'message' => 'No E-Challan records were found for this vehicle.',
            ];
        }

        if ($result->status !== UlipResultStatus::Success || ! is_array($result->data)) {
            return [
                'status' => 'error',
                'message' => $this->safeFailureMessage($result->message),
            ];
        }

        return [
            'status' => 'success',
            'message' => null,
            'result' => $result->data,
        ];
    }

    private function safeFailureMessage(?string $message): string
    {
        $message = trim((string) $message);
        if ($message === '' || strlen($message) > 240 || str_contains($message, 'Exception')) {
            return 'E-Challan lookup could not be completed.';
        }

        return $message;
    }
}
