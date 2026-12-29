<?php

declare(strict_types=1);

namespace App\Domains\Master\Vehicle;

use App\Domains\Company\MasterDataVisibilityResolver;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Exceptions\MasterDomainException;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Support\MasterPartyLookup;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\OwnerCatalogueItem;
use App\Models\OwnerTyreLayout;
use App\Models\User;
use App\Models\Vehicle;
use App\Rules\IndianVehicleRegistrationRule;
use App\Support\Import\CsvBulkUploadProcessor;
use App\Support\Import\SimpleXlsxTemplate;
use App\Support\Time\CompanyBusinessClock;
use App\Support\Vehicle\IndianVehicleRegistration;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class VehicleBulkUploadService
{
    public const TEMPLATE_HEADERS = [
        'Truck Number',
        'Ownership',
        'Truck Type',
        'Tyre Layout',
        'Truck Owner',
        'Driver',
        'Registration Date',
        'Vehicle Type',
        'Make',
        'Model',
        'Manufacture Year',
        'Chassis Number',
        'Engine Number',
        'Capacity (MT)',
        'Default Mileage',
        'Fuel Tank Capacity',
        'Active',
    ];

    public function __construct(
        private readonly CsvBulkUploadProcessor $processor,
        private readonly VehicleService $vehicles,
        private readonly MasterPartyLookup $parties = new MasterPartyLookup,
        private readonly ?CompanyCapabilityResolver $capabilities = null,
    ) {}

    private function capabilities(): CompanyCapabilityResolver
    {
        return $this->capabilities ?? app(CompanyCapabilityResolver::class);
    }

    /**
     * @return array{
     *     required_fields: list<array{label: string, format: string}>,
     *     role_mandatory_fields: list<array{label: string, format: string}>,
     *     optional_fields: list<array{label: string, format: string}>
     * }
     */
    public function fieldGuide(): array
    {
        return [
            'required_fields' => [
                ['label' => 'Truck Number', 'format' => 'Indian registration, e.g. MH12AB1234'],
                ['label' => 'Ownership', 'format' => 'Excel dropdown: Own or Market'],
            ],
            'role_mandatory_fields' => [
                ['label' => 'Truck Type', 'format' => 'Excel dropdown. Required when Ownership is Own; optional for Market'],
                ['label' => 'Tyre Layout', 'format' => 'Excel dropdown. Required when Ownership is Own'],
            ],
            'optional_fields' => [
                ['label' => 'Truck Owner', 'format' => 'Market only. Existing Truck Owner name, mobile, or id'],
                ['label' => 'Driver', 'format' => 'Excel dropdown of existing Drivers; name, mobile, or id also accepted. Market vehicles require a Temporary driver'],
                ['label' => 'Registration Date', 'format' => 'YYYY-MM-DD'],
                ['label' => 'Vehicle Type', 'format' => 'Own vehicles only'],
                ['label' => 'Make', 'format' => 'Own vehicles only'],
                ['label' => 'Model', 'format' => 'Own vehicles only'],
                ['label' => 'Manufacture Year', 'format' => 'Own vehicles only, e.g. 2022'],
                ['label' => 'Chassis Number', 'format' => 'Own vehicles only'],
                ['label' => 'Engine Number', 'format' => 'Own vehicles only'],
                ['label' => 'Capacity (MT)', 'format' => 'Own vehicles only, numeric'],
                ['label' => 'Default Mileage', 'format' => 'Own vehicles only, KM/LTR'],
                ['label' => 'Fuel Tank Capacity', 'format' => 'Own vehicles only, litres'],
                ['label' => 'Active', 'format' => 'Yes / No (blank = Yes)'],
            ],
        ];
    }

    public function downloadTemplate(Company $company, Branch $branch): Response
    {
        $bytes = (new SimpleXlsxTemplate)->build(
            dataSheetName: 'Trucks',
            headers: self::TEMPLATE_HEADERS,
            requiredHeaders: ['Truck Number', 'Ownership'],
            instructions: [
                'Truck Master Bulk Upload — Instructions',
                '',
                '1. Pink headers are always mandatory. Blue headers are optional or ownership-specific.',
                '2. Ownership must be Own or Market. Use the Excel dropdown.',
                '3. Market vehicles: Truck Number is mandatory. Truck Type, Truck Owner, Driver and Registration Date are optional.',
                '4. Own vehicles: Truck Type and Tyre Layout are mandatory. Own-fleet technical columns apply only to Own rows.',
                '5. Use the Excel dropdowns for Ownership, Truck Type, Tyre Layout and Driver. Truck Type and Tyre Layout must already exist in their masters.',
                '6. Truck Owner accepts party name, mobile, or id. Driver can be chosen from the Excel dropdown, or entered as name, mobile, or id.',
                '7. Market vehicles can only be assigned a Temporary driver.',
                '8. Registration Date uses YYYY-MM-DD. Manufacture Year must be a year only, e.g. 2025.',
                '9. Active accepts Yes or No. Leave blank to create an Active truck.',
                '10. Upload this .xlsx file in TruckBill, or Save As CSV (UTF-8) and upload the CSV.',
            ],
            conditionalRules: $this->conditionalRules(),
            dropdowns: [
                ['header' => 'Ownership', 'values' => $this->ownershipLabels($company)],
                ['header' => 'Truck Type', 'values' => $this->truckTypeNames($company)],
                ['header' => 'Tyre Layout', 'values' => $this->tyreLayoutNames($company)],
                [
                    'header' => 'Driver',
                    'values' => $this->parties->dropdownLabels($company, $branch, PartyRoleType::Driver),
                ],
            ],
            columnFormats: [
                'Registration Date' => 'date',
                'Manufacture Year' => 'integer',
            ],
        );

        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="trucks_bulk_upload_template.xlsx"',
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
        $scopeBranch = app(MasterDataVisibilityResolver::class)
            ->scopeBranchForCreate($company, $branch);
        $maxYear = now(filled($company->timezone) ? (string) $company->timezone : 'Asia/Kolkata')->year;

        $truckTypes = $this->truckTypeIndex($company);
        $tyreLayouts = $this->tyreLayoutIndex($company);

        $rowValidator = function (array &$rowData, int $rowNumber) use (
            $company,
            $branch,
            $truckTypes,
            $tyreLayouts,
            $maxYear,
        ): array {
            $errors = [];
            $ownership = $this->normalizeOwnership((string) ($rowData['ownership'] ?? ''));
            if ($ownership === null && trim((string) ($rowData['ownership'] ?? '')) !== '') {
                $errors[] = [
                    'row' => $rowNumber,
                    'field' => 'Ownership',
                    'value' => (string) ($rowData['ownership'] ?? ''),
                    'message' => 'Ownership must be Own or Market.',
                ];
            } elseif ($ownership === null) {
                $errors[] = [
                    'row' => $rowNumber,
                    'field' => 'Ownership',
                    'value' => '',
                    'message' => 'Ownership (Own or Market) is required.',
                ];
            } else {
                $rowData['ownership'] = $ownership->value;
                if (! $this->capabilities()->allowsVehicleOwnership($company, $ownership)) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'Ownership',
                        'value' => $ownership->value,
                        'message' => $this->capabilities()->denyMessage(
                            $company,
                            $ownership === VehicleOwnership::Own
                                ? CompanyCapabilities::VEHICLE_OWNERSHIP_OWN
                                : CompanyCapabilities::VEHICLE_OWNERSHIP_MARKET,
                        ),
                    ];
                }
            }

            $truckTypeRaw = trim((string) ($rowData['truck_type'] ?? ''));
            if ($ownership === VehicleOwnership::Own && $truckTypeRaw === '') {
                $errors[] = [
                    'row' => $rowNumber,
                    'field' => 'Truck Type',
                    'value' => '',
                    'message' => 'Truck Type is required for Own vehicles.',
                ];
            } elseif ($truckTypeRaw !== '') {
                $resolved = $this->lookupName($truckTypes, $truckTypeRaw, 'Truck Type');
                if ($resolved['error'] !== null) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'Truck Type',
                        'value' => $truckTypeRaw,
                        'message' => $resolved['error'],
                    ];
                } else {
                    $rowData['truck_type_id'] = $resolved['id'];
                }
            }

            $tyreRaw = trim((string) ($rowData['tyre_layout'] ?? ''));
            if ($ownership === VehicleOwnership::Own && $tyreRaw === '') {
                $errors[] = [
                    'row' => $rowNumber,
                    'field' => 'Tyre Layout',
                    'value' => '',
                    'message' => 'Tyre Layout is required for Own vehicles.',
                ];
            } elseif ($ownership === VehicleOwnership::Own) {
                $resolved = $this->lookupName($tyreLayouts, $tyreRaw, 'Tyre Layout');
                if ($resolved['error'] !== null) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'Tyre Layout',
                        'value' => $tyreRaw,
                        'message' => $resolved['error'],
                    ];
                } else {
                    $rowData['tyre_layout_id'] = $resolved['id'];
                }
            }

            $ownerRaw = trim((string) ($rowData['truck_owner'] ?? ''));
            if ($ownership === VehicleOwnership::Market && $ownerRaw !== '') {
                $lookup = $this->parties->find(
                    $company,
                    $branch,
                    PartyRoleType::TruckOwner,
                    $ownerRaw,
                    'Truck Owner',
                );
                if ($lookup['error'] !== null) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'Truck Owner',
                        'value' => $ownerRaw,
                        'message' => $lookup['error'],
                    ];
                } elseif ($lookup['party'] !== null) {
                    $rowData['owner_party_id'] = $lookup['party']->id;
                }
            }

            $driverRaw = trim((string) ($rowData['driver'] ?? ''));
            if ($driverRaw !== '') {
                $lookup = $this->parties->find(
                    $company,
                    $branch,
                    PartyRoleType::Driver,
                    $driverRaw,
                    'Driver',
                );
                if ($lookup['error'] !== null) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'Driver',
                        'value' => $driverRaw,
                        'message' => $lookup['error'],
                    ];
                } elseif ($lookup['party'] !== null) {
                    $rowData['primary_driver_party_id'] = $lookup['party']->id;
                }
            }

            $dateRaw = trim((string) ($rowData['registration_date'] ?? ''));
            if ($dateRaw !== '') {
                $normalized = $this->normalizeIsoDate($dateRaw);
                if ($normalized === null) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'Registration Date',
                        'value' => $dateRaw,
                        'message' => 'Registration Date must be a date (YYYY-MM-DD).',
                    ];
                } elseif ($normalized > CompanyBusinessClock::today($company)) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'Registration Date',
                        'value' => $dateRaw,
                        'message' => 'Registration Date cannot be in the future.',
                    ];
                } else {
                    $rowData['registration_date'] = $normalized;
                }
            } else {
                $rowData['registration_date'] = null;
            }

            if ($ownership === VehicleOwnership::Own) {
                $yearRaw = trim((string) ($rowData['manufacture_year'] ?? ''));
                if ($yearRaw !== '') {
                    $year = $this->normalizeManufactureYear($yearRaw, $maxYear);
                    if ($year === null) {
                        $errors[] = [
                            'row' => $rowNumber,
                            'field' => 'Manufacture Year',
                            'value' => $yearRaw,
                            'message' => 'Manufacture Year must be between 1950 and '.$maxYear.'.',
                        ];
                    } else {
                        $rowData['manufacture_year'] = $year;
                    }
                }
                foreach ([
                    'capacity_mt' => 'Capacity (MT)',
                    'default_mileage' => 'Default Mileage',
                    'fuel_tank_capacity' => 'Fuel Tank Capacity',
                ] as $key => $label) {
                    $raw = trim((string) ($rowData[$key] ?? ''));
                    if ($raw !== '' && ! is_numeric($raw)) {
                        $errors[] = [
                            'row' => $rowNumber,
                            'field' => $label,
                            'value' => $raw,
                            'message' => $label.' must be a number.',
                        ];
                    }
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

        $databaseUniqueExists = function (string $field, string $value) use ($company): bool {
            if ($field !== 'registration_number') {
                return false;
            }

            $normalized = IndianVehicleRegistration::normalize($value);

            return Vehicle::query()
                ->where('company_id', $company->id)
                ->where('registration_number', $normalized)
                ->whereNull('deleted_at')
                ->exists();
        };

        $saveHandler = function (array $data, int $rowNumber) use (
            $actor,
            $company,
            $scopeBranch,
            $branch,
        ): void {
            $ownership = VehicleOwnership::tryFrom((string) ($data['ownership'] ?? ''));
            $attributes = [
                'registration_number' => (string) ($data['registration_number'] ?? ''),
                'ownership' => $ownership?->value,
                'truck_type_id' => $data['truck_type_id'] ?? null,
                'tyre_layout_id' => $ownership === VehicleOwnership::Own ? ($data['tyre_layout_id'] ?? null) : null,
                'owner_party_id' => $ownership === VehicleOwnership::Market ? ($data['owner_party_id'] ?? null) : null,
                'primary_driver_party_id' => $data['primary_driver_party_id'] ?? null,
                'registration_date' => $data['registration_date'] ?? null,
                'is_active' => (bool) ($data['is_active'] ?? true),
            ];

            if ($ownership === VehicleOwnership::Own) {
                $attributes['vehicle_type'] = $this->nullableString($data['vehicle_type'] ?? null);
                $attributes['make'] = $this->nullableString($data['make'] ?? null);
                $attributes['model'] = $this->nullableString($data['model'] ?? null);
                $year = trim((string) ($data['manufacture_year'] ?? ''));
                $attributes['manufacture_year'] = $year === '' ? null : (int) $year;
                $attributes['chassis_number'] = $this->nullableString($data['chassis_number'] ?? null);
                $attributes['engine_number'] = $this->nullableString($data['engine_number'] ?? null);
                $attributes['capacity_mt'] = $this->nullableNumeric($data['capacity_mt'] ?? null);
                $attributes['default_mileage_km_per_liter'] = $this->nullableNumeric($data['default_mileage'] ?? null);
                $attributes['fuel_tank_capacity_ltr'] = $this->nullableNumeric($data['fuel_tank_capacity'] ?? null);
            }

            try {
                $this->vehicles->create(
                    $actor,
                    $company,
                    $scopeBranch,
                    $attributes,
                    'Bulk upload row '.$rowNumber,
                    $branch,
                );
            } catch (ValidationException $e) {
                $first = collect($e->errors())->flatten()->first() ?? 'Validation failed.';
                throw new \RuntimeException((string) $first);
            } catch (MasterDomainException $e) {
                throw new \RuntimeException($e->getMessage());
            }
        };

        $result = $this->processor->process(
            file: $file,
            columnSpecs: $this->columnSpecs(),
            saveHandler: $saveHandler,
            rowValidator: $rowValidator,
            databaseUniqueExists: $databaseUniqueExists,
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
     * @return list<array{header: string, formula: string, required: bool}>
     */
    private function conditionalRules(): array
    {
        $own = 'OR(LOWER($B2)="own",LOWER($B2)="own vehicle")';
        $market = 'OR(LOWER($B2)="market",LOWER($B2)="market vehicle")';

        return [
            ['header' => 'Truck Type', 'formula' => 'AND('.$own.',C2="")', 'required' => true],
            ['header' => 'Tyre Layout', 'formula' => 'AND('.$own.',D2="")', 'required' => true],
            ['header' => 'Truck Type', 'formula' => 'AND('.$market.',C2="")', 'required' => false],
            ['header' => 'Truck Owner', 'formula' => $market, 'required' => false],
            ['header' => 'Driver', 'formula' => 'OR('.$own.','.$market.')', 'required' => false],
            ['header' => 'Registration Date', 'formula' => 'OR('.$own.','.$market.')', 'required' => false],
            ['header' => 'Vehicle Type', 'formula' => $own, 'required' => false],
            ['header' => 'Make', 'formula' => $own, 'required' => false],
            ['header' => 'Model', 'formula' => $own, 'required' => false],
            ['header' => 'Manufacture Year', 'formula' => $own, 'required' => false],
            ['header' => 'Chassis Number', 'formula' => $own, 'required' => false],
            ['header' => 'Engine Number', 'formula' => $own, 'required' => false],
            ['header' => 'Capacity (MT)', 'formula' => $own, 'required' => false],
            ['header' => 'Default Mileage', 'formula' => $own, 'required' => false],
            ['header' => 'Fuel Tank Capacity', 'formula' => $own, 'required' => false],
        ];
    }

    /**
     * @return list<string>
     */
    private function ownershipLabels(Company $company): array
    {
        $labels = [];
        if ($this->capabilities()->allowsVehicleOwnership($company, VehicleOwnership::Own)) {
            $labels[] = 'Own';
        }
        if ($this->capabilities()->allowsVehicleOwnership($company, VehicleOwnership::Market)) {
            $labels[] = 'Market';
        }

        return $labels;
    }

    /**
     * @return list<string>
     */
    private function truckTypeNames(Company $company): array
    {
        $names = [];
        $items = OwnerCatalogueItem::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('catalogue_type', OwnerCatalogueType::TruckType->value)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['name']);

        foreach ($items as $item) {
            $name = trim((string) $item->name);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    private function tyreLayoutNames(Company $company): array
    {
        $names = [];
        $items = OwnerTyreLayout::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('is_active', true)
            ->where('needs_axle_completion', false)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['name']);

        foreach ($items as $item) {
            $name = trim((string) $item->name);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @return array<string, list<string>>
     */
    private function truckTypeIndex(Company $company): array
    {
        $index = [];
        $items = OwnerCatalogueItem::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('catalogue_type', OwnerCatalogueType::TruckType->value)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->get(['id', 'name']);

        foreach ($items as $item) {
            $key = mb_strtolower(trim((string) $item->name), 'UTF-8');
            $index[$key][] = $item->id;
        }

        return $index;
    }

    /**
     * @return array<string, list<array{id: string, incomplete: bool}>>
     */
    private function tyreLayoutIndex(Company $company): array
    {
        $index = [];
        $items = OwnerTyreLayout::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->get(['id', 'name', 'needs_axle_completion']);

        foreach ($items as $item) {
            $key = mb_strtolower(trim((string) $item->name), 'UTF-8');
            $index[$key][] = [
                'id' => $item->id,
                'incomplete' => (bool) $item->needs_axle_completion,
            ];
        }

        return $index;
    }

    /**
     * @param  array<string, list<string>|list<array{id: string, incomplete: bool}>>  $index
     * @return array{id: ?string, error: ?string}
     */
    private function lookupName(array $index, string $raw, string $label): array
    {
        $key = mb_strtolower(trim($raw), 'UTF-8');
        $matches = $index[$key] ?? [];
        if ($matches === []) {
            return ['id' => null, 'error' => sprintf('%s "%s" was not found.', $label, $raw)];
        }
        if (count($matches) > 1) {
            return ['id' => null, 'error' => sprintf('Multiple %s records are named "%s".', $label, $raw)];
        }

        $match = $matches[0];
        if (is_array($match)) {
            if ($match['incomplete']) {
                return [
                    'id' => null,
                    'error' => 'Selected tyre layout is incomplete. Complete axle configuration before assigning it to a vehicle.',
                ];
            }

            return ['id' => $match['id'], 'error' => null];
        }

        return ['id' => $match, 'error' => null];
    }

    private function normalizeOwnership(string $raw): ?VehicleOwnership
    {
        $value = strtolower(trim($raw));
        $value = str_replace(['_', '-'], ' ', $value);

        return match ($value) {
            'own', 'own vehicle', 'ownfleet' => VehicleOwnership::Own,
            'market', 'market vehicle', 'hired' => VehicleOwnership::Market,
            default => VehicleOwnership::tryFrom(str_replace(' ', '_', $value)),
        };
    }

    private function parseYesNo(string $raw): ?bool
    {
        return match (strtolower($raw)) {
            'yes', 'y', '1', 'true', 'active' => true,
            'no', 'n', '0', 'false', 'inactive' => false,
            default => null,
        };
    }

    private function normalizeManufactureYear(string $raw, int $maxYear): ?string
    {
        if (ctype_digit($raw)) {
            $year = (int) $raw;

            return $year >= 1950 && $year <= $maxYear ? (string) $year : null;
        }

        $iso = $this->normalizeIsoDate($raw);
        if ($iso === null) {
            return null;
        }

        $serial = $this->excelSerialFromIsoDate($iso);
        if ($serial >= 1950 && $serial <= $maxYear) {
            return (string) $serial;
        }

        $year = (int) substr($iso, 0, 4);

        return $year >= 1950 && $year <= $maxYear ? (string) $year : null;
    }

    private function excelSerialFromIsoDate(string $iso): int
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $iso, new \DateTimeZone('UTC'));
        if (! $date instanceof \DateTimeImmutable) {
            return 0;
        }

        return (int) floor($date->getTimestamp() / 86400) + 25569;
    }

    private function normalizeIsoDate(string $raw): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            return $raw;
        }

        foreach (['d-m-Y', 'd/m/Y'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat('!'.$format, $raw);
            if ($parsed instanceof \DateTimeImmutable && $parsed->format($format) === $raw) {
                return $parsed->format('Y-m-d');
            }
        }

        return null;
    }

    private function nullableString(mixed $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed === '' ? null : $trimmed;
    }

    private function nullableNumeric(mixed $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @return array<string, array{
     *     label: string,
     *     required?: bool,
     *     aliases?: list<string>,
     *     rules?: list<string|ValidationRule>|string,
     *     unique?: bool,
     *     transform?: callable
     * }>
     */
    private function columnSpecs(): array
    {
        return [
            'registration_number' => [
                'label' => 'Truck Number',
                'required' => true,
                'aliases' => ['truck_number', 'registration', 'registration_number', 'vehicle_number'],
                'rules' => ['required', 'string', 'max:32', new IndianVehicleRegistrationRule],
                'unique' => true,
                'transform' => fn (string $value): string => IndianVehicleRegistration::normalize($value),
            ],
            'ownership' => [
                'label' => 'Ownership',
                'required' => true,
                'aliases' => ['ownership', 'owner_type', 'vehicle_ownership'],
                'rules' => ['required', 'string', 'max:32'],
            ],
            'truck_type' => [
                'label' => 'Truck Type',
                'required' => false,
                'aliases' => ['truck_type', 'truck_type_name'],
                'rules' => ['nullable', 'string', 'max:255'],
            ],
            'tyre_layout' => [
                'label' => 'Tyre Layout',
                'required' => false,
                'aliases' => ['tyre_layout', 'tyre_layout_name'],
                'rules' => ['nullable', 'string', 'max:255'],
            ],
            'truck_owner' => [
                'label' => 'Truck Owner',
                'required' => false,
                'aliases' => ['truck_owner', 'owner', 'vehicle_owner'],
                'rules' => ['nullable', 'string', 'max:255'],
            ],
            'driver' => [
                'label' => 'Driver',
                'required' => false,
                'aliases' => ['driver', 'primary_driver', 'driver_name'],
                'rules' => ['nullable', 'string', 'max:255'],
            ],
            'registration_date' => [
                'label' => 'Registration Date',
                'required' => false,
                'aliases' => ['registration_date', 'reg_date'],
                'rules' => ['nullable', 'string', 'max:50'],
            ],
            'vehicle_type' => [
                'label' => 'Vehicle Type',
                'required' => false,
                'aliases' => ['vehicle_type'],
                'rules' => ['nullable', 'string', 'max:100'],
            ],
            'make' => [
                'label' => 'Make',
                'required' => false,
                'aliases' => ['make'],
                'rules' => ['nullable', 'string', 'max:100'],
            ],
            'model' => [
                'label' => 'Model',
                'required' => false,
                'aliases' => ['model'],
                'rules' => ['nullable', 'string', 'max:100'],
            ],
            'manufacture_year' => [
                'label' => 'Manufacture Year',
                'required' => false,
                'aliases' => ['manufacture_year', 'year'],
                'rules' => ['nullable', 'string', 'max:10'],
            ],
            'chassis_number' => [
                'label' => 'Chassis Number',
                'required' => false,
                'aliases' => ['chassis_number', 'chassis'],
                'rules' => ['nullable', 'string', 'max:100'],
            ],
            'engine_number' => [
                'label' => 'Engine Number',
                'required' => false,
                'aliases' => ['engine_number', 'engine'],
                'rules' => ['nullable', 'string', 'max:100'],
            ],
            'capacity_mt' => [
                'label' => 'Capacity (MT)',
                'required' => false,
                'aliases' => ['capacity_mt', 'capacity'],
                'rules' => ['nullable', 'string', 'max:20'],
            ],
            'default_mileage' => [
                'label' => 'Default Mileage',
                'required' => false,
                'aliases' => ['default_mileage', 'default_mileage_km_per_liter'],
                'rules' => ['nullable', 'string', 'max:20'],
            ],
            'fuel_tank_capacity' => [
                'label' => 'Fuel Tank Capacity',
                'required' => false,
                'aliases' => ['fuel_tank_capacity', 'fuel_tank_capacity_ltr'],
                'rules' => ['nullable', 'string', 'max:20'],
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
