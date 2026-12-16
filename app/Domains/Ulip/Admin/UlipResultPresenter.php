<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Admin;

use App\Domains\Ulip\DTOs\UlipResult;
use Illuminate\Support\Carbon;

final class UlipResultPresenter
{
    /**
     * @return array<string, mixed>
     */
    public function present(UlipResult $result, ?Carbon $retrievedAt = null): array
    {
        $retrievedAt ??= now();

        return [
            'status' => $result->status->value,
            'api_code' => $result->apiCode,
            'message' => $result->message,
            'retrieved_at' => $retrievedAt->toIso8601String(),
            'execution_id' => $result->executionId,
            'data' => $this->sanitizeData($result->data),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $data
     * @return array<string, mixed>|null
     */
    private function sanitizeData(?array $data): ?array
    {
        if ($data === null) {
            return null;
        }

        if (isset($data['company']) && is_array($data['company'])) {
            $data['company'] = $this->mapCompanyRow($data['company']);
        }

        if (isset($data['directors']) && is_array($data['directors'])) {
            $directors = [];
            foreach ($data['directors'] as $row) {
                if (is_array($row)) {
                    $directors[] = $this->mapDirectorRow($row);
                }
            }
            $data['directors'] = $directors;
        }

        if (isset($data['director']) && is_array($data['director'])) {
            $data['director'] = $this->mapDirectorRow($data['director']);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function mapCompanyRow(array $row): array
    {
        return [
            'cin' => $row['CIN'] ?? $row['cin'] ?? null,
            'company_name' => $row['COMPANY_NAME'] ?? $row['company_name'] ?? null,
            'company_status' => $row['COMPANY_STATUS'] ?? $row['company_status'] ?? null,
            'date_of_incorporation' => $row['DATE_OF_INCORPORATION'] ?? null,
            'state' => $row['REGISTERED_STATE'] ?? $row['STATE'] ?? $row['state'] ?? null,
            'city' => $row['REGISTERED_CITY'] ?? $row['CITY'] ?? $row['city'] ?? null,
            'fin_year' => $row['FIN_YEAR'] ?? null,
            'turnover' => $row['TURNOVER'] ?? null,
            'networth' => $row['NETWORTH'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function mapDirectorRow(array $row): array
    {
        return [
            'din' => $row['DIN'] ?? $row['din'] ?? null,
            'first_name' => $row['FIRST_NAME'] ?? null,
            'last_name' => $row['LAST_NAME'] ?? null,
            'designation' => $row['DESIGNATION'] ?? null,
            'date_of_appointment' => $row['DATE_OF_APPOINTMENT'] ?? null,
        ];
    }
}
