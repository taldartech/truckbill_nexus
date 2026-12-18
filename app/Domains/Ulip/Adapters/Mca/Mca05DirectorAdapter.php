<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Adapters\Mca;

use App\Domains\Ulip\Contracts\UlipApiAdapter;
use App\Domains\Ulip\DTOs\UlipAdapterResult;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Support\DinNormalizer;
use App\Domains\Ulip\Support\McaResponseSupport;
use InvalidArgumentException;

final class Mca05DirectorAdapter implements UlipApiAdapter
{
    public function code(): string
    {
        return 'MCA_05';
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validate(array $input): array
    {
        $din = DinNormalizer::normalize($input['din'] ?? $input['DIN'] ?? null);
        if ($din === null) {
            throw new InvalidArgumentException('Invalid DIN.');
        }

        return ['din' => $din];
    }

    public function endpointPath(): string
    {
        return '/ulip/v1.0.0/MCA/05';
    }

    public function buildPayload(array $validated): array
    {
        return ['DIN' => $validated['din']];
    }

    public function parseResponse(array $raw, int $httpStatus): UlipAdapterResult
    {
        if (! $httpStatus || $httpStatus < 200 || $httpStatus >= 300) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Unexpected HTTP status from MCA_05.',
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
                data: ['director' => null],
                message: 'No director data returned.',
            );
        }

        $rows = McaResponseSupport::dataRows($raw);
        $row = $rows[0] ?? [];
        $director = McaResponseSupport::filterFields($row, $this->permittedResponseFields());

        if ($director === []) {
            return new UlipAdapterResult(
                status: UlipResultStatus::NoData,
                data: ['director' => null],
                message: 'No director data returned.',
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: ['director' => $director],
        );
    }

    public function permittedResponseFields(): array
    {
        return [
            'DIN',
            'FIRST_NAME',
            'MIDDLE_NAME',
            'LAST_NAME',
            'DIN_STATUS',
        ];
    }
}
