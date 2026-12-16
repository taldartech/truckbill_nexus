<?php

declare(strict_types=1);

namespace Tests\Unit\Ulip;

use App\Domains\Ulip\Contracts\UlipApiAdapter;
use App\Domains\Ulip\DTOs\UlipAdapterResult;
use App\Domains\Ulip\Enums\UlipResultStatus;
use InvalidArgumentException;

/**
 * Synthetic adapter proving a new API only needs registration + adapter + tests.
 * Not registered in production UlipServiceProvider.
 */
final class SyntheticHandoverAdapter implements UlipApiAdapter
{
    public function code(): string
    {
        return 'SYNTH_01';
    }

    public function validate(array $input): array
    {
        $value = strtoupper(trim((string) ($input['ref'] ?? '')));
        if ($value === '' || strlen($value) < 3) {
            throw new InvalidArgumentException('Synthetic ref is required.');
        }

        return ['ref' => $value];
    }

    public function endpointPath(): string
    {
        return '/ulip/v1.0.0/synth/01';
    }

    public function buildPayload(array $validated): array
    {
        return ['REF' => $validated['ref']];
    }

    public function parseResponse(array $raw, int $httpStatus): UlipAdapterResult
    {
        if ($httpStatus !== 200) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Synthetic provider failed.',
                errorClassification: 'provider_http_'.$httpStatus,
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: ['ref' => $raw['REF'] ?? null, 'ok' => true],
            message: null,
        );
    }

    public function permittedResponseFields(): array
    {
        return ['REF'];
    }
}
