<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Echallan;

use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Support\EchallanVehicleNumber;
use App\Domains\Ulip\UlipService;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Support\Str;

/**
 * Turns an ECHALLAN_01 result into the payload Truck Master may display.
 * Successful lookups save mapped challan rows for the truck.
 */
final class EchallanLookupService
{
    public function __construct(
        private readonly UlipService $ulip,
        private readonly EchallanRecordService $records,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function lookup(User $user, Vehicle $vehicle, string $vehicleNumber, ?string $companyId, ?string $branchId): array
    {
        $normalized = EchallanVehicleNumber::normalize($vehicleNumber);
        $saved = $this->records->payloadForVehicle($vehicle);
        if (! EchallanVehicleNumber::isValid($normalized)) {
            return [
                'status' => 'invalid',
                'message' => 'Enter a vehicle number with 5 to 11 letters or digits.',
                'result' => $saved,
            ];
        }

        if (! $this->records->vehicleMatchesNumber($vehicle, $normalized)) {
            return [
                'status' => 'invalid',
                'message' => 'E-Challan lookup is only available for this truck.',
                'result' => $saved,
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
                'result' => $saved,
            ];
        }

        if ($result->status === UlipResultStatus::NoData) {
            return [
                'status' => 'no_data',
                'message' => 'No E-Challan records were found for this vehicle.',
                'result' => $saved,
            ];
        }

        if ($result->status !== UlipResultStatus::Success || ! is_array($result->data)) {
            return [
                'status' => 'error',
                'message' => $this->safeFailureMessage($result->message),
                'result' => $saved,
            ];
        }

        $this->records->persistSuccessfulLookup($vehicle, $result->data);

        return [
            'status' => 'success',
            'message' => null,
            'result' => $this->records->payloadForVehicle($vehicle),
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
