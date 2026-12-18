<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Adapters\Mca;

use App\Domains\Ulip\Contracts\UlipApiAdapter;
use App\Domains\Ulip\DTOs\UlipAdapterResult;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Support\CinNormalizer;
use App\Domains\Ulip\Support\McaResponseSupport;
use InvalidArgumentException;

final class Mca03CompanyAdapter implements UlipApiAdapter
{
    public function code(): string
    {
        return 'MCA_03';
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
        return '/ulip/v1.0.0/MCA/03';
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
                message: 'Unexpected HTTP status from MCA_03.',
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
                data: ['company' => null, 'balance_sheets' => []],
                message: 'No company data returned.',
            );
        }

        $company = null;
        $balanceSheets = [];
        foreach (McaResponseSupport::dataRows($raw) as $row) {
            if (McaResponseSupport::isBalanceSheetRow($row)) {
                $balanceSheets[] = McaResponseSupport::filterFields($row, $this->permittedResponseFields());
            } else {
                $company = McaResponseSupport::filterFields($row, $this->permittedResponseFields());
            }
        }

        if ($company === null || $company === []) {
            return new UlipAdapterResult(
                status: UlipResultStatus::NoData,
                data: ['company' => null, 'balance_sheets' => $balanceSheets],
                message: 'No company data returned.',
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: [
                'company' => $company,
                'balance_sheets' => $balanceSheets,
            ],
        );
    }

    public function permittedResponseFields(): array
    {
        return [
            'CIN',
            'COMPANY_NAME',
            'COMPANY_STATUS',
            'REGISTERED_STATE',
            'REGISTERED_CITY',
            'DATE_OF_INCORPORATION',
            'FIN_YEAR',
            'TURNOVER',
            'NETWORTH',
        ];
    }
}
