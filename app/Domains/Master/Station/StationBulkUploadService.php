<?php

declare(strict_types=1);

namespace App\Domains\Master\Station;

use App\Domains\Geography\CityMasterService;
use App\Domains\Geography\GeographyLookupService;
use App\Domains\Master\Exceptions\MasterDomainException;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Support\MasterPartyLookup;
use App\Models\Branch;
use App\Models\City;
use App\Models\Company;
use App\Models\State;
use App\Models\User;
use App\Support\Import\CsvBulkUploadProcessor;
use App\Support\Import\SimpleXlsxTemplate;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class StationBulkUploadService
{
    public const TEMPLATE_HEADERS = [
        'Station Name',
        'State',
        'City',
        'Default Transporter',
        'Active',
    ];

    public function __construct(
        private readonly CsvBulkUploadProcessor $processor,
        private readonly StationService $stations,
        private readonly GeographyLookupService $geography = new GeographyLookupService,
        private readonly CityMasterService $cities = new CityMasterService,
        private readonly MasterPartyLookup $parties = new MasterPartyLookup,
    ) {}

    /**
     * @return array{
     *     required_fields: list<array{label: string, format: string}>,
     *     optional_fields: list<array{label: string, format: string}>
     * }
     */
    public function fieldGuide(): array
    {
        return [
            'required_fields' => [
                ['label' => 'Station Name', 'format' => 'Station name'],
                ['label' => 'State', 'format' => 'Excel dropdown of existing states; name or code also accepted'],
                ['label' => 'City', 'format' => 'Existing city under the State; missing cities are created automatically'],
            ],
            'optional_fields' => [
                ['label' => 'Default Transporter', 'format' => 'Excel dropdown of existing Transporters; name, mobile, or id also accepted'],
                ['label' => 'Active', 'format' => 'Yes / No (blank = Yes)'],
            ],
        ];
    }

    public function downloadTemplate(Company $company, Branch $branch): Response
    {
        $bytes = (new SimpleXlsxTemplate)->build(
            dataSheetName: 'Stations',
            headers: self::TEMPLATE_HEADERS,
            requiredHeaders: ['Station Name', 'State', 'City'],
            instructions: [
                'Station Master Bulk Upload — Instructions',
                '',
                '1. Pink headers are mandatory. Blue headers are optional.',
                '2. State must already exist in State Master. Use the Excel dropdown, or enter the state name or code (e.g. Maharashtra or MH).',
                '3. If City already exists under that State, it is reused. If it does not exist, the City is created under that State.',
                '4. Default Transporter is optional. Use the Excel dropdown, or enter an existing Transporter name, mobile, or id.',
                '5. Active accepts Yes or No. Leave blank to create an Active station.',
                '6. Upload this .xlsx file in TruckBill, or Save As CSV (UTF-8) and upload the CSV.',
            ],
            dropdowns: [
                [
                    'header' => 'State',
                    'values' => $this->stateNames(),
                ],
                [
                    'header' => 'Default Transporter',
                    'values' => $this->parties->dropdownLabels($company, $branch, PartyRoleType::Transporter),
                ],
            ],
        );

        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="stations_bulk_upload_template.xlsx"',
            'Content-Length' => (string) strlen($bytes),
        ]);
    }

    /**
     * @return array{
     *     success: bool,
     *     successful: int,
     *     failed: int,
     *     summary: array{total: int, successful: int, failed: int, skipped: int},
     *     errors: list<array{row: int, field: string, value: string, message: string}>,
     *     message: string
     * }
     */
    public function processUpload(
        User $actor,
        Company $company,
        Branch $branch,
        UploadedFile $file,
    ): array {
        $statesByName = [];
        $statesByCode = [];
        foreach (State::query()->where('is_active', true)->get(['id', 'name', 'code']) as $state) {
            $statesByName[mb_strtolower(trim($state->name), 'UTF-8')] = $state;
            if (filled($state->code)) {
                $statesByCode[mb_strtolower(trim((string) $state->code), 'UTF-8')] = $state;
            }
        }

        /** @var array<string, array<string, City>> $citiesCache */
        $citiesCache = [];

        $rowValidator = function (array &$rowData, int $rowNumber) use (
            $statesByName,
            $statesByCode,
            &$citiesCache,
            $company,
            $branch,
        ): array {
            $errors = [];
            $stateRaw = trim((string) ($rowData['state'] ?? ''));
            $cityRaw = trim((string) ($rowData['city'] ?? ''));
            $resolvedState = null;

            if ($stateRaw !== '') {
                $stateLower = mb_strtolower($stateRaw, 'UTF-8');
                $resolvedState = $statesByName[$stateLower] ?? $statesByCode[$stateLower] ?? null;
                if ($resolvedState === null) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'State',
                        'value' => $stateRaw,
                        'message' => sprintf('State "%s" was not found in state records.', $stateRaw),
                    ];
                }
            }

            if ($cityRaw !== '' && $resolvedState instanceof State) {
                $cityLower = mb_strtolower($cityRaw, 'UTF-8');
                if (! isset($citiesCache[$resolvedState->id])) {
                    $citiesCache[$resolvedState->id] = [];
                }

                $existingCity = $citiesCache[$resolvedState->id][$cityLower] ?? null;
                if (! $existingCity instanceof City) {
                    $cityId = $this->geography->findActiveCityIdByName($resolvedState->id, $cityRaw);
                    $existingCity = $cityId !== null
                        ? City::query()->whereKey($cityId)->first()
                        : null;
                }

                if (! $existingCity instanceof City && mb_strlen($cityRaw) > 120) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'City',
                        'value' => $cityRaw,
                        'message' => 'City name must be 120 characters or fewer.',
                    ];
                }

                if ($existingCity instanceof City) {
                    $citiesCache[$resolvedState->id][$cityLower] = $existingCity;
                    try {
                        $resolved = $this->geography->resolveAddressFields($resolvedState->id, $existingCity->id);
                        $rowData['state_id'] = $resolved['state_id'];
                        $rowData['city_id'] = $resolved['city_id'];
                        $rowData['state'] = $resolved['state'];
                        $rowData['city'] = $resolved['city'];
                    } catch (ValidationException $exception) {
                        $message = collect($exception->errors())->flatten()->first();
                        $errors[] = [
                            'row' => $rowNumber,
                            'field' => 'City',
                            'value' => $cityRaw,
                            'message' => is_string($message) ? $message : 'City must belong to the selected State.',
                        ];
                    }
                } elseif (mb_strlen($cityRaw) <= 120) {
                    $rowData['state_id'] = $resolvedState->id;
                    $rowData['state'] = $resolvedState->name;
                    $rowData['city'] = $cityRaw;
                    $rowData['city_name_to_create'] = $cityRaw;
                }
            }

            $transporterRaw = trim((string) ($rowData['default_transporter'] ?? ''));
            if ($transporterRaw !== '') {
                $lookup = $this->parties->find(
                    $company,
                    $branch,
                    PartyRoleType::Transporter,
                    $transporterRaw,
                    'Transporter',
                );
                if ($lookup['error'] !== null) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'Default Transporter',
                        'value' => $transporterRaw,
                        'message' => $lookup['error'],
                    ];
                } elseif ($lookup['party'] !== null) {
                    $rowData['default_transporter_party_id'] = $lookup['party']->id;
                }
            }

            $activeRaw = trim((string) ($rowData['active'] ?? ''));
            if ($activeRaw !== '') {
                $parsed = $this->parseYesNo($activeRaw);
                if ($parsed === null) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'Active',
                        'value' => $activeRaw,
                        'message' => 'Active must be Yes or No.',
                    ];
                } else {
                    $rowData['is_active'] = $parsed;
                }
            } else {
                $rowData['is_active'] = true;
            }

            return $errors;
        };

        $saveHandler = function (array $data, int $rowNumber) use ($actor, $company, $branch): void {
            try {
                $cityId = $data['city_id'] ?? null;
                $cityNameToCreate = trim((string) ($data['city_name_to_create'] ?? ''));
                if (($cityId === null || $cityId === '') && $cityNameToCreate !== '' && filled($data['state_id'] ?? null)) {
                    $state = State::query()->whereKey($data['state_id'])->first();
                    if (! $state instanceof State) {
                        throw new RuntimeException('State is not available for city creation.');
                    }
                    $city = $this->cities->resolveOrCreateForState(
                        $state,
                        $cityNameToCreate,
                        $actor,
                        'Station bulk upload',
                    );
                    $cityId = $city->id;
                    $data['city'] = $city->name;
                }

                $station = $this->stations->create(
                    $actor,
                    $company,
                    [
                        'name' => trim((string) $data['name']),
                        'state_id' => $data['state_id'] ?? null,
                        'city_id' => $cityId,
                        'state' => $data['state'] ?? null,
                        'city' => $data['city'] ?? null,
                        'is_active' => (bool) ($data['is_active'] ?? true),
                    ],
                    'Bulk upload row '.$rowNumber,
                );

                if (filled($data['default_transporter_party_id'] ?? null)) {
                    $party = $this->parties->find(
                        $company,
                        $branch,
                        PartyRoleType::Transporter,
                        (string) $data['default_transporter_party_id'],
                        'Transporter',
                    )['party'];
                    if ($party !== null) {
                        $this->stations->setDefaultTransporter(
                            $actor,
                            $station,
                            $company,
                            null,
                            $party,
                            'Bulk upload row '.$rowNumber.' default transporter',
                        );
                    }
                }
            } catch (ValidationException $e) {
                $first = collect($e->errors())->flatten()->first() ?? 'Validation failed.';
                throw new RuntimeException((string) $first);
            } catch (MasterDomainException $e) {
                throw new RuntimeException($e->getMessage());
            }
        };

        $result = $this->processor->process(
            file: $file,
            columnSpecs: $this->columnSpecs(),
            saveHandler: $saveHandler,
            rowValidator: $rowValidator,
        );

        return [
            'success' => $result['success'],
            'successful' => $result['summary']['successful'],
            'failed' => $result['summary']['failed'],
            'summary' => $result['summary'],
            'errors' => $result['errors'],
            'message' => $result['message'],
        ];
    }

    /**
     * @return list<string>
     */
    private function stateNames(): array
    {
        $names = [];
        foreach ($this->geography->allActiveStates() as $state) {
            $name = trim((string) $state->name);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    private function parseYesNo(string $raw): ?bool
    {
        return match (strtolower($raw)) {
            'yes', 'y', '1', 'true', 'active' => true,
            'no', 'n', '0', 'false', 'inactive' => false,
            default => null,
        };
    }

    /**
     * @return array<string, array{
     *     label: string,
     *     required?: bool,
     *     aliases?: list<string>,
     *     rules?: list<string|ValidationRule>|string
     * }>
     */
    private function columnSpecs(): array
    {
        return [
            'name' => [
                'label' => 'Station Name',
                'required' => true,
                'aliases' => ['name', 'station', 'station_name'],
                'rules' => ['required', 'string', 'max:255'],
            ],
            'state' => [
                'label' => 'State',
                'required' => true,
                'aliases' => ['state', 'state_name', 'state_code'],
                'rules' => ['required', 'string', 'max:120'],
            ],
            'city' => [
                'label' => 'City',
                'required' => true,
                'aliases' => ['city', 'city_name'],
                'rules' => ['required', 'string', 'max:120'],
            ],
            'default_transporter' => [
                'label' => 'Default Transporter',
                'required' => false,
                'aliases' => ['default_transporter', 'transporter', 'default_transporter_party'],
                'rules' => ['nullable', 'string', 'max:255'],
            ],
            'active' => [
                'label' => 'Active',
                'required' => false,
                'aliases' => ['active', 'is_active', 'status'],
                'rules' => ['nullable', 'string', 'max:20'],
            ],
        ];
    }
}
