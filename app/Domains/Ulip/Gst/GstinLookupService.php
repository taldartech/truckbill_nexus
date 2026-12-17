<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Gst;

use App\Domains\Geography\GeographyLookupService;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Gateway\UlipGateway;
use App\Domains\Ulip\Support\GstinNormalizer;
use App\Models\State;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Turns a GST_01 result into the fields a company, branch, or party form may review.
 * The raw provider body is not returned or stored here.
 */
final class GstinLookupService
{
    public function __construct(
        private readonly UlipGateway $gateway,
        private readonly GeographyLookupService $geography,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function lookup(User $user, string $gstin, ?string $companyId, ?string $branchId): array
    {
        try {
            $normalized = GstinNormalizer::normalize($gstin);
            if (! GstinNormalizer::isValid($normalized)) {
                throw new \InvalidArgumentException('Enter a valid 15-character GSTIN.');
            }
        } catch (\InvalidArgumentException) {
            return [
                'status' => 'invalid',
                'message' => 'Enter a valid 15-character GSTIN.',
            ];
        }

        $result = $this->gateway->execute(
            new UlipExecutionContext(
                user: $user,
                consumerType: UlipConsumerType::Workspace,
                purpose: 'business_gstin_verification',
                correlationId: 'gstin:'.Str::uuid()->toString(),
                companyId: $companyId,
                branchId: $branchId,
            ),
            'GST_01',
            ['gstin' => $normalized],
        );

        if ($result->status === UlipResultStatus::AccessDenied || $result->status === UlipResultStatus::PurposeRejected) {
            return [
                'status' => 'forbidden',
                'message' => 'GST lookup is not available for this account.',
            ];
        }

        if ($result->status === UlipResultStatus::NoData) {
            return [
                'status' => 'no_data',
                'message' => 'No GST registration was found for this GSTIN.',
            ];
        }

        if ($result->status !== UlipResultStatus::Success || ! is_array($result->data)) {
            return [
                'status' => 'error',
                'message' => $this->safeFailureMessage($result->message),
            ];
        }

        $returned = GstinNormalizer::normalize($result->data['gstin'] ?? null);
        if ($returned !== $normalized) {
            return [
                'status' => 'error',
                'message' => 'GST lookup could not be completed.',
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
            return 'GST lookup could not be completed.';
        }

        return $message;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function suggestion(array $data, string $gstin): array
    {
        $principal = is_array($data['principal'] ?? null) ? $data['principal'] : [];
        $status = is_string($data['registration_status'] ?? null) ? $data['registration_status'] : null;
        $cancelledOn = is_string($data['date_of_cancellation'] ?? null) ? trim($data['date_of_cancellation']) : '';
        $isActive = strcasecmp((string) $status, 'Active') === 0 && $cancelledOn === '';
        $warnings = [];

        if (! $isActive) {
            $warnings[] = 'This GSTIN is not active'.($status !== null && $status !== '' ? ' ('.$status.')' : '').'.';
        }

        $state = $this->stateFor($gstin, is_string($principal['state_name'] ?? null) ? $principal['state_name'] : null, $warnings);
        $cityName = is_string($principal['city'] ?? null) ? trim($principal['city']) : '';
        $cityId = null;
        if ($cityName === '') {
            $warnings[] = 'City was not returned. Select a city manually.';
        } elseif ($state !== null) {
            $cityId = $this->geography->findActiveCityIdByName($state->id, $cityName);
            if ($cityId === null) {
                $warnings[] = 'City "'.$cityName.'" is not in the city master. Select a city manually.';
            }
        }

        $places = [];
        if (is_string($principal['line'] ?? null) && $principal['line'] !== '') {
            $places[] = $this->place('principal', 'Principal place of business', $principal);
        }

        $additional = is_array($data['additional'] ?? null) ? $data['additional'] : [];
        foreach ($additional as $index => $place) {
            if (! is_array($place) || ! is_string($place['line'] ?? null) || $place['line'] === '') {
                continue;
            }
            $places[] = $this->place('additional-'.$index, 'Additional place of business', $place);
        }

        return [
            'gstin' => $gstin,
            'legal_name' => $data['legal_name'] ?? null,
            'trade_name' => $data['trade_name'] ?? null,
            'pan' => GstinNormalizer::panFromGstin($gstin),
            'gst_registration_type' => $this->registrationType(is_string($data['taxpayer_type'] ?? null) ? $data['taxpayer_type'] : null),
            'registration_status' => $status,
            'is_active' => $isActive,
            'address' => $principal['line'] ?? null,
            'state_id' => $state?->id,
            'state_name' => $state?->name,
            'city_id' => $cityId,
            'city_name' => $cityId !== null ? $cityName : null,
            'pincode' => $principal['pincode'] ?? null,
            'places' => $places,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  list<string>  $warnings
     */
    private function stateFor(string $gstin, ?string $returnedName, array &$warnings): ?State
    {
        $code = GstinNormalizer::stateCode($gstin);
        if ($code === null) {
            return null;
        }

        $state = State::query()
            ->where('country_code', 'IN')
            ->where('is_active', true)
            ->where('gst_code', $code)
            ->first();

        if ($state === null) {
            $warnings[] = 'State code '.$code.' is not in the state master. Select a state manually.';

            return null;
        }

        $returned = trim((string) $returnedName);
        if ($returned !== '' && strcasecmp($returned, $state->name) !== 0) {
            $warnings[] = 'Returned state "'.$returned.'" does not match GSTIN state code '.$code.'. Select a state manually.';

            return null;
        }

        return $state;
    }

    private function registrationType(?string $taxpayerType): ?string
    {
        $value = strtolower(trim((string) $taxpayerType));
        if ($value === 'regular') {
            return 'regular';
        }

        if ($value !== '' && str_contains($value, 'composition')) {
            return 'composition';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $place
     * @return array<string, string|null>
     */
    private function place(string $key, string $label, array $place): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'line' => is_string($place['line'] ?? null) ? $place['line'] : null,
            'city' => is_string($place['city'] ?? null) && trim($place['city']) !== '' ? trim($place['city']) : null,
            'state_name' => is_string($place['state_name'] ?? null) ? $place['state_name'] : null,
            'pincode' => is_string($place['pincode'] ?? null) ? $place['pincode'] : null,
        ];
    }
}
