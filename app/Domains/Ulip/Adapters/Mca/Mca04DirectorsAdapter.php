<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Adapters\Mca;

use App\Domains\Ulip\Contracts\UlipApiAdapter;
use App\Domains\Ulip\DTOs\UlipAdapterResult;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Support\CinNormalizer;
use App\Domains\Ulip\Support\McaResponseSupport;
use InvalidArgumentException;

final class Mca04DirectorsAdapter implements UlipApiAdapter
{
    public function code(): string
    {
        return 'MCA_04';
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validate(array $input): array
    {
        $cin = CinNormalizer::normalize($input['cin'] ?? $input['CIN'] ?? null);
        if ($cin === null || strtoupper($cin) === 'INVALID' || ! CinNormalizer::isValid($cin)) {
            throw new InvalidArgumentException('Invalid CIN.');
        }

        return ['cin' => $cin];
    }

    public function endpointPath(): string
    {
        return '/ulip/v1.0.0/MCA/04';
    }

    public function buildPayload(array $validated): array
    {
        return ['CIN' => $validated['cin']];
    }

    public function parseResponse(array $raw, int $httpStatus): UlipAdapterResult
    {
        if (! $httpStatus || $httpStatus < 200 || $httpStatus >= 300) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Unexpected HTTP status from MCA_04.',
                errorClassification: 'http_'.$httpStatus,
            );
        }

        $failure = McaResponseSupport::providerFailure($raw);
        if ($failure !== null) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: $failure['message'],
                errorClassification: $failure['classification'],
            );
        }

        if (McaResponseSupport::isNoDataEnvelope($raw)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::NoData,
                data: ['directors' => []],
                message: 'No directors returned.',
            );
        }

        $deduped = [];
        $seen = [];
        foreach (McaResponseSupport::dataRows($raw) as $row) {
            $filtered = McaResponseSupport::filterFields($row, $this->permittedResponseFields());
            if ($filtered === []) {
                continue;
            }
            $signature = json_encode($filtered);
            if ($signature === false || isset($seen[$signature])) {
                continue;
            }
            $seen[$signature] = true;
            $deduped[] = $filtered;
        }

        if ($deduped === []) {
            return new UlipAdapterResult(
                status: UlipResultStatus::NoData,
                data: ['directors' => []],
                message: 'No directors returned.',
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: ['directors' => $deduped],
        );
    }

    public function permittedResponseFields(): array
    {
        return [
            'DIN',
            'FIRST_NAME',
            'MIDDLE_NAME',
            'LAST_NAME',
            'DESIGNATION',
        ];
    }
}
