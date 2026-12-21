<?php

declare(strict_types=1);

namespace App\Domains\Master\Party;

use App\Domains\Company\CompanyProfileValidator;
use App\Domains\Company\MasterDataVisibilityResolver;
use App\Domains\Geography\CityMasterService;
use App\Domains\Geography\GeographyLookupService;
use App\Domains\Master\Party\Enums\DriverType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\Exceptions\PartyDomainException;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Branch;
use App\Models\City;
use App\Models\Company;
use App\Models\Party;
use App\Models\State;
use App\Models\User;
use App\Rules\IndianMobileNumber;
use App\Support\Import\CsvBulkUploadProcessor;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class PartyBulkUploadService
{
    public const TEMPLATE_HEADERS = [
        'Party Name',
        'Short Name',
        'Roles',
        'Contact Person',
        'Address',
        'State',
        'City',
        'Mobile',
        'Email',
        'PAN Number',
        'GST Number',
        'GST Applicable',
        'Driver Type',
        'License Number',
        'License Expiry',
        'Joining Date',
        'Aadhaar',
        'Driver PAN',
        'Emergency Contact Name',
        'Emergency Contact Mobile',
        'Monthly Payment Base',
        'PAN Active',
        'Declaration Given',
        'Goods Vehicles Count',
        'TDS Percentage',
        'TDS Adjustment Remark',
        'Bank Name',
        'Account Holder Name',
        'Account Number',
        'IFSC Code',
        'Bank Short Name',
        'Beneficiary ID',
        'Group',
        'Bilty Charge',
        'Surcharge',
        'Handling Charge',
    ];

    public function __construct(
        private readonly CsvBulkUploadProcessor $processor,
        private readonly PartyService $parties,
        private readonly GeographyLookupService $geography,
        private readonly CityMasterService $cities = new CityMasterService,
        private readonly DriverTypePolicy $driverTypes = new DriverTypePolicy,
    ) {}

    /**
     * Template always includes every role column so one file can mix role combinations.
     * Required highlighting follows UI-selected default roles (guidance only);
     * import validates mandatory fields from each row's Roles cell (or UI defaults when blank).
     *
     * @param  list<string>  $selectedRoles
     * @return array{
     *     headers: list<string>,
     *     header_roles: array<string, string>,
     *     required_labels: list<string>,
     *     required_fields: list<array{label: string, format: string, role: string}>,
     *     optional_fields: list<array{label: string, format: string, role: string}>
     * }
     */
    /**
     * UI/help schema. Party Name is always mandatory.
     * State / City and other role-specific fields are listed as per-row rules.
     *
     * @param  list<string>  $selectedRoles
     * @return array{
     *     headers: list<string>,
     *     header_roles: array<string, string>,
     *     required_labels: list<string>,
     *     required_fields: list<array{label: string, format: string, role: string}>,
     *     role_mandatory_fields: list<array{label: string, format: string, role: string}>,
     *     optional_fields: list<array{label: string, format: string, role: string}>
     * }
     */
    public function buildRoleSchema(array $selectedRoles): array
    {
        $roles = array_values(array_unique(array_filter($selectedRoles)));
        $needsDriver = in_array(PartyRoleType::Driver->value, $roles, true);
        $needsTransporter = in_array(PartyRoleType::Transporter->value, $roles, true)
            || in_array(PartyRoleType::TruckOwner->value, $roles, true);
        $needsVendor = in_array(PartyRoleType::GeneralVendor->value, $roles, true)
            || in_array(PartyRoleType::PumpVendor->value, $roles, true);
        $needsCustomerFamily = in_array(PartyRoleType::Customer->value, $roles, true);
        $needsBank = $needsTransporter || $needsDriver || $needsVendor;

        $headers = PartyBulkUploadMandatoryFields::headersForSelectedRoles($roles);

        $headerRoles = [
            'Party Name' => 'Common',
            'Short Name' => 'Common',
            'Roles' => 'Common',
            'Address' => 'Common',
            'State' => 'Common',
            'City' => 'Common',
            'Mobile' => 'Common',
            'Email' => 'Common',
            'PAN Number' => 'Transporter',
            'GST Number' => 'Common',
            'GST Applicable' => 'Common',
            'Driver Type' => 'Driver',
            'License Number' => 'Driver',
            'License Expiry' => 'Driver',
            'Joining Date' => 'Driver',
            'Aadhaar' => 'Driver',
            'Driver PAN' => 'Driver',
            'Emergency Contact Name' => 'Driver',
            'Emergency Contact Mobile' => 'Driver',
            'Monthly Payment Base' => 'Driver',
            'PAN Active' => 'Transporter',
            'Declaration Given' => 'Transporter',
            'Goods Vehicles Count' => 'Transporter',
            'TDS Percentage' => 'Transporter',
            'TDS Adjustment Remark' => 'Transporter',
            'Bank Name' => 'Transporter',
            'Account Holder Name' => 'Transporter',
            'Account Number' => 'Transporter',
            'IFSC Code' => 'Transporter',
            'Bank Short Name' => 'Transporter',
            'Beneficiary ID' => 'Transporter',
            'Contact Person' => 'Customer',
            'Group' => 'Customer',
            'Bilty Charge' => 'Customer',
            'Surcharge' => 'Customer',
            'Handling Charge' => 'Customer',
        ];

        $requiredLabels = PartyBulkUploadMandatoryFields::commonLabels();
        $required = [
            ['label' => 'Party Name', 'format' => 'Name', 'role' => 'Common'],
        ];

        $roleMandatory = [];
        if ($needsCustomerFamily || $needsDriver || $needsTransporter || $needsVendor) {
            $roleMandatory[] = [
                'label' => 'Mobile',
                'format' => '10-digit mobile',
                'role' => 'Common',
            ];
        }
        if ($needsCustomerFamily || $needsTransporter) {
            $roleMandatory[] = [
                'label' => 'State',
                'format' => 'Existing state name or code',
                'role' => 'Common',
            ];
            $roleMandatory[] = [
                'label' => 'City',
                'format' => 'Existing city under the State; missing cities are created automatically',
                'role' => 'Common',
            ];
        }
        if ($needsVendor) {
            $roleMandatory[] = [
                'label' => 'Contact Person',
                'format' => 'Contact person name',
                'role' => 'Customer',
            ];
        }
        if ($needsDriver) {
            $roleMandatory[] = ['label' => 'Driver Type', 'format' => 'permanent / temporary', 'role' => 'Driver'];
            $roleMandatory[] = ['label' => 'License Number', 'format' => 'Driving license number', 'role' => 'Driver'];
        }
        if ($needsTransporter) {
            $roleMandatory[] = ['label' => 'PAN Number', 'format' => '10-char PAN', 'role' => 'Transporter'];
            $roleMandatory[] = ['label' => 'PAN Active', 'format' => 'Yes / No', 'role' => 'Transporter'];
            $roleMandatory[] = ['label' => 'Declaration Given', 'format' => 'Yes / No', 'role' => 'Transporter'];
        }

        $optional = $this->uniqueFieldsByLabel([
            ['label' => 'Short Name', 'format' => 'Short display name', 'role' => 'Common'],
            ['label' => 'Roles', 'format' => 'Comma-separated (blank = UI selected)', 'role' => 'Common'],
            ['label' => 'Address', 'format' => 'Address text', 'role' => 'Common'],
            ...(! $needsCustomerFamily && ! $needsTransporter
                ? [
                    ['label' => 'State', 'format' => 'Existing state name/code (optional for driver / vendor)', 'role' => 'Common'],
                    ['label' => 'City', 'format' => 'Existing city name (optional for driver / vendor)', 'role' => 'Common'],
                ]
                : []),
            ['label' => 'Email', 'format' => 'Email address', 'role' => 'Common'],
            ...($needsCustomerFamily || $needsVendor
                ? [
                    ['label' => 'GST Number', 'format' => '15-char GSTIN', 'role' => 'Common'],
                    ['label' => 'GST Applicable', 'format' => 'Yes / No', 'role' => 'Common'],
                ]
                : []),
            ...(! $needsTransporter && ($needsCustomerFamily || $needsVendor)
                ? [['label' => 'PAN Number', 'format' => '10-char PAN (optional unless transporter)', 'role' => 'Common']]
                : []),
            ...($needsDriver
                ? [
                    ['label' => 'License Expiry', 'format' => 'YYYY-MM-DD', 'role' => 'Driver'],
                    ['label' => 'Joining Date', 'format' => 'YYYY-MM-DD (permanent driver)', 'role' => 'Driver'],
                    ['label' => 'Aadhaar', 'format' => 'Aadhaar number (permanent driver)', 'role' => 'Driver'],
                    ['label' => 'Driver PAN', 'format' => '10-char PAN (permanent driver)', 'role' => 'Driver'],
                    ['label' => 'Emergency Contact Name', 'format' => 'Permanent driver', 'role' => 'Driver'],
                    ['label' => 'Emergency Contact Mobile', 'format' => '10-digit mobile (permanent driver)', 'role' => 'Driver'],
                    ['label' => 'Monthly Payment Base', 'format' => 'Numeric amount (permanent driver)', 'role' => 'Driver'],
                ]
                : []),
            ...($needsTransporter
                ? [
                    ['label' => 'Goods Vehicles Count', 'format' => 'Non-negative number', 'role' => 'Transporter'],
                    ['label' => 'TDS Percentage', 'format' => 'Number 0-100', 'role' => 'Transporter'],
                    ['label' => 'TDS Adjustment Remark', 'format' => 'Required when TDS Percentage is filled', 'role' => 'Transporter'],
                ]
                : []),
            ...($needsBank
                ? [
                    ['label' => 'Bank Name', 'format' => 'Bank name', 'role' => 'Transporter'],
                    ['label' => 'Account Holder Name', 'format' => 'Account holder', 'role' => 'Transporter'],
                    ['label' => 'Account Number', 'format' => 'Account number', 'role' => 'Transporter'],
                    ['label' => 'IFSC Code', 'format' => 'e.g. HDFC0001234', 'role' => 'Transporter'],
                    ['label' => 'Bank Short Name', 'format' => 'Short bank name', 'role' => 'Transporter'],
                    ['label' => 'Beneficiary ID', 'format' => 'Beneficiary id', 'role' => 'Transporter'],
                ]
                : []),
            ...(($needsCustomerFamily || $needsTransporter) && ! $needsVendor
                ? [['label' => 'Contact Person', 'format' => 'Contact person name (optional)', 'role' => 'Customer']]
                : []),
            ...($needsCustomerFamily
                ? [['label' => 'Group', 'format' => 'Party group name (optional)', 'role' => 'Customer']]
                : []),
            ...(in_array(PartyRoleType::Customer->value, $roles, true)
                ? [
                    ['label' => 'Bilty Charge', 'format' => 'Numeric amount (optional)', 'role' => 'Customer'],
                    ['label' => 'Surcharge', 'format' => 'Numeric amount (optional)', 'role' => 'Customer'],
                    ['label' => 'Handling Charge', 'format' => 'Numeric amount (optional)', 'role' => 'Customer'],
                ]
                : []),
        ]);

        return [
            'headers' => $headers,
            'header_roles' => $headerRoles,
            'required_labels' => $requiredLabels,
            'required_fields' => $required,
            'role_mandatory_fields' => $roleMandatory,
            'optional_fields' => $optional,
        ];
    }

    /**
     * Resolve roles for one import/template row — shared by Excel CF defaults and backend import.
     *
     * @param  list<string>  $defaultRoles
     * @return list<string>
     */
    public function resolveRolesForRow(string $rawRolesCell, array $defaultRoles = []): array
    {
        $resolved = [];
        $raw = trim($rawRolesCell);
        if ($raw !== '') {
            foreach (explode(',', $raw) as $part) {
                $normalizedRole = str_replace([' ', '-'], '_', strtolower(trim($part)));
                if ($normalizedRole === '') {
                    continue;
                }
                $roleType = PartyRoleType::tryFrom($normalizedRole);
                if ($roleType === null) {
                    continue;
                }
                $resolved[] = $roleType->canonicalMasterRole()->value;
            }
        }

        if ($resolved === []) {
            $resolved = $defaultRoles !== []
                ? array_values(array_unique(array_filter(array_map(
                    static fn (string $role): ?string => PartyRoleType::canonicalizeMasterValue($role),
                    $defaultRoles,
                ))))
                : [PartyRoleType::Customer->value];
            if ($resolved === []) {
                $resolved = [PartyRoleType::Customer->value];
            }
        }

        return array_values(array_unique($resolved));
    }

    /**
     * @param  list<string>  $selectedRoles
     */
    public function downloadTemplate(array $selectedRoles = []): Response
    {
        $stateNames = [];
        foreach ($this->geography->allActiveStates() as $state) {
            $name = trim((string) $state->name);
            if ($name !== '') {
                $stateNames[] = $name;
            }
        }

        $bytes = (new PartyBulkUploadXlsxTemplate)->build($selectedRoles, $stateNames);

        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="parties_bulk_upload_template.xlsx"',
            'Content-Length' => (string) strlen($bytes),
        ]);
    }

    /**
     * @param  list<array{label: string, format: string, role: string}>  $fields
     * @return list<array{label: string, format: string, role: string}>
     */
    private function uniqueFieldsByLabel(array $fields): array
    {
        $seen = [];
        $unique = [];
        foreach ($fields as $field) {
            $label = $field['label'];
            if (isset($seen[$label])) {
                continue;
            }
            $seen[$label] = true;
            $unique[] = $field;
        }

        return $unique;
    }

    /**
     * @param  list<string>  $defaultRoles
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
        array $defaultRoles = [],
    ): array {
        $scopeBranch = app(MasterDataVisibilityResolver::class)
            ->scopeBranchForCreate($company, $branch);

        $statesByName = [];
        $statesByCode = [];
        $statesById = [];
        foreach (State::query()->where('is_active', true)->get(['id', 'name', 'code']) as $state) {
            $statesByName[mb_strtolower(trim($state->name))] = $state;
            if (filled($state->code)) {
                $statesByCode[mb_strtolower(trim($state->code))] = $state;
            }
            $statesById[$state->id] = $state;
        }

        /** @var array<string, array<string, City>> $citiesCache */
        $citiesCache = [];

        $columnSpecs = $this->columnSpecs();

        $rowValidator = function (array &$rowData, int $rowNumber) use (
            &$statesByName,
            &$statesByCode,
            &$statesById,
            &$citiesCache,
            $defaultRoles,
            $company,
        ): array {
            $errors = [];

            $rawRoles = trim((string) ($rowData['roles'] ?? ''));
            if ($rawRoles !== '') {
                foreach (explode(',', $rawRoles) as $part) {
                    $normalizedRole = str_replace([' ', '-'], '_', strtolower(trim($part)));
                    if ($normalizedRole === '') {
                        continue;
                    }
                    if (PartyRoleType::tryFrom($normalizedRole) === null) {
                        $errors[] = [
                            'row' => $rowNumber,
                            'field' => 'Roles',
                            'value' => $rawRoles,
                            'message' => sprintf('Role "%s" is invalid.', trim($part)),
                        ];
                    }
                }
            }
            $resolvedRoles = $this->resolveRolesForRow($rawRoles, $defaultRoles);
            $rowData['_resolved_roles'] = $resolvedRoles;

            $stateRaw = trim((string) ($rowData['state'] ?? ''));
            $resolvedState = null;
            if ($stateRaw !== '') {
                $stateLower = mb_strtolower($stateRaw);
                $resolvedState = $statesByName[$stateLower]
                    ?? $statesByCode[$stateLower]
                    ?? ($statesById[$stateRaw] ?? null);

                if ($resolvedState === null) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'State',
                        'value' => $stateRaw,
                        'message' => sprintf('State "%s" was not found in state records.', $stateRaw),
                    ];
                } else {
                    $rowData['state_id'] = $resolvedState->id;
                }
            }

            $cityRaw = trim((string) ($rowData['city'] ?? ''));
            $stateCityRequired = PartyBulkUploadMandatoryFields::stateCityRequired($resolvedRoles);
            if ($stateCityRequired && $stateRaw === '') {
                $errors[] = [
                    'row' => $rowNumber,
                    'field' => 'State',
                    'value' => '',
                    'message' => 'State is required for Customer / Transporter / Truck Owner roles.',
                ];
            }
            if ($stateCityRequired && $cityRaw === '') {
                $errors[] = [
                    'row' => $rowNumber,
                    'field' => 'City',
                    'value' => '',
                    'message' => 'City is required for Customer / Transporter / Truck Owner roles.',
                ];
            }
            if ($cityRaw !== '' && $stateRaw === '' && ! $stateCityRequired) {
                $errors[] = [
                    'row' => $rowNumber,
                    'field' => 'State',
                    'value' => '',
                    'message' => 'State is required when City is filled.',
                ];
            }

            if ($cityRaw !== '' && $resolvedState !== null) {
                $cityLower = mb_strtolower($cityRaw);
                if (! isset($citiesCache[$resolvedState->id])) {
                    $citiesCache[$resolvedState->id] = [];
                }

                if (isset($citiesCache[$resolvedState->id][$cityLower])) {
                    $existingCity = $citiesCache[$resolvedState->id][$cityLower];
                } else {
                    $cityId = $this->geography->findActiveCityIdByName($resolvedState->id, $cityRaw);
                    $existingCity = $cityId !== null
                        ? City::query()->whereKey($cityId)->first()
                        : null;

                    if ($existingCity !== null) {
                        $citiesCache[$resolvedState->id][$cityLower] = $existingCity;
                    }
                }

                if ($existingCity === null && mb_strlen($cityRaw) > 120) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'City',
                        'value' => $cityRaw,
                        'message' => 'City name must be 120 characters or fewer.',
                    ];
                }

                if ($existingCity instanceof City) {
                    $rowData['city_id'] = $existingCity->id;
                } elseif (mb_strlen($cityRaw) <= 120) {
                    $rowData['city_name_to_create'] = $cityRaw;
                }
            }

            if (isset($rowData['mobile']) && trim((string) $rowData['mobile']) !== '') {
                $rowData['mobile'] = IndianMobileNumber::normalizeExternal((string) $rowData['mobile']);
            }

            if (isset($rowData['email']) && trim((string) $rowData['email']) === '') {
                $rowData['email'] = null;
            }

            if (isset($rowData['gst_number']) && trim((string) $rowData['gst_number']) !== '') {
                $gstin = strtoupper(trim((string) $rowData['gst_number']));
                if (! preg_match(CompanyProfileValidator::GSTIN_PATTERN, $gstin)) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'GST Number',
                        'value' => (string) $rowData['gst_number'],
                        'message' => 'GSTIN format is invalid.',
                    ];
                }
                $rowData['gst_number'] = $gstin;
            } else {
                $rowData['gst_number'] = null;
            }

            foreach (['bilty_charge', 'surcharge', 'handling_charge'] as $chargeKey) {
                if (isset($rowData[$chargeKey])) {
                    $raw = trim((string) $rowData[$chargeKey]);
                    $rowData[$chargeKey] = $raw === '' ? null : $raw;
                } else {
                    $rowData[$chargeKey] = null;
                }
            }

            if (isset($rowData['contact_person'])) {
                $contactPerson = trim((string) $rowData['contact_person']);
                $rowData['contact_person'] = $contactPerson === '' ? null : $contactPerson;
            } else {
                $rowData['contact_person'] = null;
            }

            if (isset($rowData['pan_number']) && trim((string) $rowData['pan_number']) !== '') {
                $pan = strtoupper(trim((string) $rowData['pan_number']));
                if (! preg_match(CompanyProfileValidator::PAN_PATTERN, $pan)) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'PAN Number',
                        'value' => (string) $rowData['pan_number'],
                        'message' => 'PAN Number format is invalid (e.g. ABCDE1234F).',
                    ];
                }
                $rowData['pan_number'] = $pan;
            } else {
                $rowData['pan_number'] = null;
            }

            // Role-specific mandatory checks — same labels as Excel CF / Party Master form.
            if (PartyBulkUploadMandatoryFields::mobileRequired($resolvedRoles)
                && trim((string) ($rowData['mobile'] ?? '')) === '') {
                $errors[] = [
                    'row' => $rowNumber,
                    'field' => 'Mobile',
                    'value' => '',
                    'message' => 'Mobile is required for the roles on this row.',
                ];
            }

            if (PartyBulkUploadMandatoryFields::contactPersonRequired($resolvedRoles)
                && trim((string) ($rowData['contact_person'] ?? '')) === '') {
                $errors[] = [
                    'row' => $rowNumber,
                    'field' => 'Contact Person',
                    'value' => '',
                    'message' => 'Contact Person is required for vendor roles.',
                ];
            }

            if (in_array(PartyRoleType::Driver->value, $resolvedRoles, true)) {
                $errors = [
                    ...$errors,
                    ...$this->validateDriverRow($rowData, $rowNumber, $company),
                ];
            }

            if (PartyBulkUploadMandatoryFields::transporterPanRequired($resolvedRoles)) {
                if ($rowData['pan_number'] === null) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'PAN Number',
                        'value' => '',
                        'message' => 'PAN Number is required for Transporter / Truck Owner role.',
                    ];
                }
                $panActiveRaw = strtolower(trim((string) ($rowData['pan_active'] ?? '')));
                if (! in_array($panActiveRaw, ['yes', 'no', '1', '0', 'true', 'false'], true)) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'PAN Active',
                        'value' => (string) ($rowData['pan_active'] ?? ''),
                        'message' => 'PAN Active (Yes / No) is required for Transporter / Truck Owner role.',
                    ];
                }
                $declRaw = strtolower(trim((string) ($rowData['declaration_given'] ?? '')));
                if (! in_array($declRaw, ['yes', 'no', '1', '0', 'true', 'false'], true)) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'Declaration Given',
                        'value' => (string) ($rowData['declaration_given'] ?? ''),
                        'message' => 'Declaration Given (Yes / No) is required for Transporter / Truck Owner role.',
                    ];
                }

                $tdsRaw = trim((string) ($rowData['tds_percentage'] ?? ''));
                $remarkRaw = trim((string) ($rowData['tds_adjustment_remark'] ?? ''));
                if (PartyBulkUploadMandatoryFields::transporterTdsRemarkRequired($resolvedRoles, $tdsRaw)
                    && $remarkRaw === '') {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'TDS Adjustment Remark',
                        'value' => '',
                        'message' => 'TDS Adjustment Remark is required when TDS Percentage is filled for Transporter / Truck Owner role.',
                    ];
                }
                if ($remarkRaw !== '' && $tdsRaw === '') {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'TDS Percentage',
                        'value' => '',
                        'message' => 'TDS Percentage is required when TDS Adjustment Remark is filled.',
                    ];
                }
            }

            unset($rowData['group']);

            return $errors;
        };

        $databaseUniqueExists = function (string $field, string $value) use ($company): bool {
            if ($field !== 'mobile') {
                return false;
            }

            return Party::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->where('contact_number', $value)
                ->exists();
        };

        $saveHandler = function (array $data, int $rowNumber) use (
            $actor,
            $company,
            $scopeBranch,
            $branch,
        ): void {
            $cityId = $data['city_id'] ?? null;
            $cityNameToCreate = trim((string) ($data['city_name_to_create'] ?? ''));
            if (($cityId === null || $cityId === '') && $cityNameToCreate !== '' && filled($data['state_id'] ?? null)) {
                $state = State::query()->whereKey($data['state_id'])->first();
                if (! $state instanceof State) {
                    throw new RuntimeException('State is not available for city creation.');
                }
                try {
                    $cityId = $this->cities->resolveOrCreateForState($state, $cityNameToCreate, $actor)->id;
                } catch (ValidationException $e) {
                    $first = collect($e->errors())->flatten()->first() ?? 'City could not be saved for the selected State.';
                    throw new RuntimeException((string) $first);
                }
            }

            $attributes = [
                'name' => $data['name'],
                'short_name' => filled($data['short_name'] ?? null) ? trim((string) $data['short_name']) : null,
                'address' => $data['address'] ?? null,
                'state_id' => $data['state_id'] ?? null,
                'city_id' => $cityId,
                'contact_person' => $data['contact_person'] ?? null,
                'contact_number' => $data['mobile'] ?? null,
                'email' => $data['email'] ?? null,
                'pan' => $data['pan_number'] ?? null,
                'gstin' => $data['gst_number'] ?? null,
            ];

            $gstApplicableRaw = strtolower(trim((string) ($data['gst_applicable'] ?? '')));
            if (in_array($gstApplicableRaw, ['yes', '1', 'true'], true)) {
                $attributes['is_gst_applicable'] = true;
            } elseif (in_array($gstApplicableRaw, ['no', '0', 'false'], true)) {
                $attributes['is_gst_applicable'] = false;
            }

            foreach ([
                'bank_name' => 'bank_name',
                'bank_account_holder_name' => 'bank_account_holder_name',
                'bank_account_number' => 'bank_account_number',
                'bank_ifsc' => 'bank_ifsc',
                'bank_short_name' => 'bank_short_name',
                'bank_beneficiary_id' => 'bank_beneficiary_id',
            ] as $dataKey => $attrKey) {
                if (filled($data[$dataKey] ?? null)) {
                    $value = trim((string) $data[$dataKey]);
                    $attributes[$attrKey] = $attrKey === 'bank_ifsc' ? strtoupper($value) : $value;
                }
            }

            foreach ([
                'bilty_charge' => 'bilty_charge_type',
                'surcharge' => 'surcharge_type',
                'handling_charge' => 'handling_charge_type',
            ] as $amountKey => $typeKey) {
                if (($data[$amountKey] ?? null) !== null) {
                    $attributes[$amountKey] = $data[$amountKey];
                    $attributes[$typeKey] = 'fixed';
                }
            }

            $resolvedRoles = $data['_resolved_roles'] ?? [PartyRoleType::Customer->value];
            $roles = [];
            foreach ($resolvedRoles as $roleValue) {
                $roleAttrs = [];
                if ($roleValue === PartyRoleType::Driver->value) {
                    $roleAttrs = $this->driverRoleAttributes($data);
                }
                if ($roleValue === PartyRoleType::Transporter->value || $roleValue === PartyRoleType::TruckOwner->value) {
                    $panActiveRaw = strtolower(trim((string) ($data['pan_active'] ?? '')));
                    $declRaw = strtolower(trim((string) ($data['declaration_given'] ?? '')));
                    $roleAttrs['pan_status'] = in_array($panActiveRaw, ['yes', '1', 'true'], true) ? 'active' : 'inactive';
                    $roleAttrs['declaration'] = in_array($declRaw, ['yes', '1', 'true'], true);
                    if (filled($data['tds_percentage'] ?? null) && is_numeric($data['tds_percentage'])) {
                        $roleAttrs['tds_override'] = true;
                        $roleAttrs['tds_percentage'] = (string) $data['tds_percentage'];
                        $roleAttrs['tds_adjustment_remark'] = trim((string) ($data['tds_adjustment_remark'] ?? ''));
                    }
                    if (filled($data['goods_vehicles_count'] ?? null) && is_numeric($data['goods_vehicles_count'])) {
                        $roleAttrs['goods_vehicles_count'] = (float) $data['goods_vehicles_count'];
                    }
                }
                $roles[] = ['role' => $roleValue, 'attributes' => $roleAttrs];
            }

            try {
                $this->parties->create(
                    actor: $actor,
                    company: $company,
                    branch: $scopeBranch,
                    attributes: $attributes,
                    roles: $roles,
                    remark: 'Bulk upload row '.$rowNumber,
                    contextBranch: $branch,
                    module: SubscriptionModule::Partload,
                );
            } catch (ValidationException $e) {
                $first = collect($e->errors())->flatten()->first() ?? 'Validation failed.';
                throw new RuntimeException((string) $first);
            } catch (PartyDomainException $e) {
                throw new RuntimeException($e->getMessage());
            }
        };

        $result = $this->processor->process(
            file: $file,
            columnSpecs: $columnSpecs,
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
     * @param  array<string, mixed>  $rowData
     * @return list<array{row: int, field: string, value: string, message: string}>
     */
    private function validateDriverRow(array &$rowData, int $rowNumber, Company $company): array
    {
        $errors = [];
        $typeRaw = trim((string) ($rowData['driver_type'] ?? ''));
        $normalizedType = PartyBulkUploadMandatoryFields::normalizeDriverType($typeRaw);

        if ($typeRaw !== '' && $normalizedType === null) {
            $errors[] = [
                'row' => $rowNumber,
                'field' => 'Driver Type',
                'value' => $typeRaw,
                'message' => 'Driver Type must be permanent or temporary (market).',
            ];
        } else {
            try {
                $resolvedType = $this->driverTypes->resolve(
                    $company,
                    $normalizedType,
                )->value;
                $rowData['driver_type'] = $resolvedType;
            } catch (ValidationException $exception) {
                $message = collect($exception->errors())->flatten()->first();
                $errors[] = [
                    'row' => $rowNumber,
                    'field' => 'Driver Type',
                    'value' => $typeRaw,
                    'message' => is_string($message) ? $message : 'Driver Type is required for Driver role.',
                ];
                $rowData['driver_type'] = $normalizedType;
            }
        }

        $resolvedType = is_string($rowData['driver_type'] ?? null) ? $rowData['driver_type'] : null;

        if (PartyBulkUploadMandatoryFields::driverLicenseRequired(
            [PartyRoleType::Driver->value],
            $resolvedType,
        ) && trim((string) ($rowData['license_number'] ?? '')) === '') {
            $errors[] = [
                'row' => $rowNumber,
                'field' => 'License Number',
                'value' => '',
                'message' => 'License Number is required for Permanent Driver.',
            ];
        }

        foreach (['license_expiry' => 'License Expiry', 'joining_date' => 'Joining Date'] as $key => $label) {
            $raw = trim((string) ($rowData[$key] ?? ''));
            if ($raw === '') {
                $rowData[$key] = null;

                continue;
            }
            $normalizedDate = $this->normalizeIsoDate($raw);
            if ($normalizedDate === null) {
                $errors[] = [
                    'row' => $rowNumber,
                    'field' => $label,
                    'value' => $raw,
                    'message' => $label.' must be a date (YYYY-MM-DD).',
                ];
            } else {
                $rowData[$key] = $normalizedDate;
            }
        }

        $driverPanRaw = trim((string) ($rowData['driver_pan'] ?? ''));
        if ($driverPanRaw !== '') {
            $driverPan = strtoupper($driverPanRaw);
            if (! preg_match(CompanyProfileValidator::PAN_PATTERN, $driverPan)) {
                $errors[] = [
                    'row' => $rowNumber,
                    'field' => 'Driver PAN',
                    'value' => $driverPanRaw,
                    'message' => 'Driver PAN format is invalid (e.g. ABCDE1234F).',
                ];
            }
            $rowData['driver_pan'] = $driverPan;
        } else {
            $rowData['driver_pan'] = null;
        }

        $emergencyMobileRaw = trim((string) ($rowData['emergency_contact_mobile'] ?? ''));
        if ($emergencyMobileRaw !== '') {
            $normalizedMobile = IndianMobileNumber::normalizeExternal($emergencyMobileRaw);
            if (! IndianMobileNumber::isValid($normalizedMobile)) {
                $errors[] = [
                    'row' => $rowNumber,
                    'field' => 'Emergency Contact Mobile',
                    'value' => $emergencyMobileRaw,
                    'message' => IndianMobileNumber::MESSAGE,
                ];
            }
            $rowData['emergency_contact_mobile'] = $normalizedMobile;
        } else {
            $rowData['emergency_contact_mobile'] = null;
        }

        $paymentRaw = trim((string) ($rowData['monthly_payment_base'] ?? ''));
        if ($paymentRaw !== '' && ! is_numeric($paymentRaw)) {
            $errors[] = [
                'row' => $rowNumber,
                'field' => 'Monthly Payment Base',
                'value' => $paymentRaw,
                'message' => 'Monthly Payment Base must be a number.',
            ];
        }

        foreach (['aadhaar', 'emergency_contact_name'] as $optionalKey) {
            $value = trim((string) ($rowData[$optionalKey] ?? ''));
            $rowData[$optionalKey] = $value === '' ? null : $value;
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function driverRoleAttributes(array $data): array
    {
        $roleAttrs = [];
        $driverType = PartyBulkUploadMandatoryFields::normalizeDriverType($data['driver_type'] ?? null);
        if ($driverType !== null) {
            $roleAttrs['driver_type'] = $driverType;
        }

        $license = trim((string) ($data['license_number'] ?? ''));
        if ($license !== '') {
            $roleAttrs['license_number'] = $license;
        }
        if (filled($data['license_expiry'] ?? null)) {
            $roleAttrs['license_expiry'] = trim((string) $data['license_expiry']);
        }

        if ($driverType !== DriverType::Permanent->value) {
            return $roleAttrs;
        }

        foreach ([
            'joining_date' => 'joining_date',
            'aadhaar' => 'aadhaar',
            'driver_pan' => 'pan',
            'emergency_contact_name' => 'emergency_contact_name',
            'emergency_contact_mobile' => 'emergency_contact_mobile',
            'monthly_payment_base' => 'monthly_payment_base',
        ] as $dataKey => $attrKey) {
            if (! filled($data[$dataKey] ?? null)) {
                continue;
            }
            $roleAttrs[$attrKey] = $attrKey === 'monthly_payment_base'
                ? (string) $data[$dataKey]
                : trim((string) $data[$dataKey]);
        }

        return $roleAttrs;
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

    /**
     * @return array<string, array{
     *     label: string,
     *     required?: bool,
     *     aliases?: list<string>,
     *     rules?: list<string|ValidationRule>|string,
     *     unique?: bool
     * }>
     */
    private function columnSpecs(): array
    {
        return [
            'name' => [
                'label' => 'Party Name',
                'required' => true,
                'aliases' => ['name', 'party_name', 'party'],
                'rules' => ['required', 'string', 'max:255'],
            ],
            'short_name' => [
                'label' => 'Short Name',
                'required' => false,
                'aliases' => ['short_name', 'shortname'],
                'rules' => ['nullable', 'string', 'max:255'],
            ],
            'roles' => [
                'label' => 'Roles',
                'required' => false,
                'aliases' => ['roles', 'role', 'party_role'],
                'rules' => ['nullable', 'string', 'max:255'],
            ],
            'contact_person' => [
                'label' => 'Contact Person',
                'required' => false,
                'aliases' => ['contact_person', 'contact_person_name', 'contact_name'],
                'rules' => ['nullable', 'string', 'max:255'],
            ],
            'address' => [
                'label' => 'Address',
                'required' => false,
                'aliases' => ['address', 'party_address'],
                'rules' => ['nullable', 'string', 'max:2000'],
            ],
            'state' => [
                'label' => 'State',
                'required' => false,
                'aliases' => ['state', 'state_name', 'state_code'],
                'rules' => ['nullable', 'string', 'max:255'],
            ],
            'city' => [
                'label' => 'City',
                'required' => false,
                'aliases' => ['city', 'city_name'],
                'rules' => ['nullable', 'string', 'max:255'],
            ],
            'mobile' => [
                'label' => 'Mobile',
                'required' => false,
                'aliases' => ['mobile', 'mobile_no', 'phone', 'contact_no', 'contact_number'],
                'rules' => ['nullable', 'string', new IndianMobileNumber],
                'unique' => true,
            ],
            'email' => [
                'label' => 'Email',
                'required' => false,
                'aliases' => ['email', 'email_address'],
                'rules' => ['nullable', 'string', 'email', 'max:255'],
            ],
            'pan_number' => [
                'label' => 'PAN Number',
                'required' => false,
                'aliases' => ['pan_number', 'pan', 'pan_no'],
                'rules' => ['nullable', 'string', 'max:20'],
            ],
            'gst_number' => [
                'label' => 'GST Number',
                'required' => false,
                'aliases' => ['gst_number', 'gst_no', 'gst', 'gstin'],
                'rules' => ['nullable', 'string', 'max:20'],
            ],
            'gst_applicable' => [
                'label' => 'GST Applicable',
                'required' => false,
                'aliases' => ['gst_applicable', 'is_gst_applicable'],
                'rules' => ['nullable', 'string', 'max:20'],
            ],
            'driver_type' => [
                'label' => 'Driver Type',
                'required' => false,
                'aliases' => ['driver_type', 'driver type'],
                'rules' => ['nullable', 'string', 'max:20'],
            ],
            'license_number' => [
                'label' => 'License Number',
                'required' => false,
                'aliases' => ['license_number', 'driving_license', 'dl_no'],
                'rules' => ['nullable', 'string', 'max:100'],
            ],
            'license_expiry' => [
                'label' => 'License Expiry',
                'required' => false,
                'aliases' => ['license_expiry', 'dl_expiry'],
                'rules' => ['nullable', 'string', 'max:50'],
            ],
            'joining_date' => [
                'label' => 'Joining Date',
                'required' => false,
                'aliases' => ['joining_date', 'joining date'],
                'rules' => ['nullable', 'string', 'max:50'],
            ],
            'aadhaar' => [
                'label' => 'Aadhaar',
                'required' => false,
                'aliases' => ['aadhaar', 'aadhar', 'aadhaar_number'],
                'rules' => ['nullable', 'string', 'max:20'],
            ],
            'driver_pan' => [
                'label' => 'Driver PAN',
                'required' => false,
                'aliases' => ['driver_pan', 'driver pan'],
                'rules' => ['nullable', 'string', 'max:20'],
            ],
            'emergency_contact_name' => [
                'label' => 'Emergency Contact Name',
                'required' => false,
                'aliases' => ['emergency_contact_name', 'emergency_contact_person', 'emergency contact person'],
                'rules' => ['nullable', 'string', 'max:255'],
            ],
            'emergency_contact_mobile' => [
                'label' => 'Emergency Contact Mobile',
                'required' => false,
                'aliases' => ['emergency_contact_mobile', 'emergency_contact', 'emergency contact'],
                'rules' => ['nullable', 'string', 'max:20'],
            ],
            'monthly_payment_base' => [
                'label' => 'Monthly Payment Base',
                'required' => false,
                'aliases' => ['monthly_payment_base', 'monthly_payment', 'monthly payment'],
                'rules' => ['nullable', 'numeric', 'min:0'],
            ],
            'pan_active' => [
                'label' => 'PAN Active',
                'required' => false,
                'aliases' => ['pan_active'],
                'rules' => ['nullable', 'string', 'max:20'],
            ],
            'declaration_given' => [
                'label' => 'Declaration Given',
                'required' => false,
                'aliases' => ['declaration_given', 'tds_declaration_given'],
                'rules' => ['nullable', 'string', 'max:20'],
            ],
            'tds_percentage' => [
                'label' => 'TDS Percentage',
                'required' => false,
                'aliases' => ['tds_percentage', 'applicable_tds_rate', 'tds_rate'],
                'rules' => ['nullable', 'numeric', 'min:0', 'max:100'],
            ],
            'tds_adjustment_remark' => [
                'label' => 'TDS Adjustment Remark',
                'required' => false,
                'aliases' => ['tds_adjustment_remark', 'tds_remark', 'tds_override_remark'],
                'rules' => ['nullable', 'string', 'max:1000'],
            ],
            'goods_vehicles_count' => [
                'label' => 'Goods Vehicles Count',
                'required' => false,
                'aliases' => ['goods_vehicles_count', 'vehicle_count', 'goods_vehicles'],
                'rules' => ['nullable', 'numeric', 'min:0'],
            ],
            'bank_name' => [
                'label' => 'Bank Name',
                'required' => false,
                'aliases' => ['bank_name'],
                'rules' => ['nullable', 'string', 'max:255'],
            ],
            'bank_account_holder_name' => [
                'label' => 'Account Holder Name',
                'required' => false,
                'aliases' => ['bank_account_holder_name', 'account_holder_name', 'account_holder'],
                'rules' => ['nullable', 'string', 'max:255'],
            ],
            'bank_account_number' => [
                'label' => 'Account Number',
                'required' => false,
                'aliases' => ['bank_account_number', 'account_number'],
                'rules' => ['nullable', 'string', 'max:64'],
            ],
            'bank_ifsc' => [
                'label' => 'IFSC Code',
                'required' => false,
                'aliases' => ['bank_ifsc', 'ifsc', 'ifsc_code'],
                'rules' => ['nullable', 'string', 'max:20'],
            ],
            'bank_short_name' => [
                'label' => 'Bank Short Name',
                'required' => false,
                'aliases' => ['bank_short_name'],
                'rules' => ['nullable', 'string', 'max:100'],
            ],
            'bank_beneficiary_id' => [
                'label' => 'Beneficiary ID',
                'required' => false,
                'aliases' => ['bank_beneficiary_id', 'beneficiary_id'],
                'rules' => ['nullable', 'string', 'max:100'],
            ],
            'group' => [
                'label' => 'Group',
                'required' => false,
                'aliases' => ['group', 'group_name', 'party_group'],
                'rules' => ['nullable', 'string', 'max:255'],
            ],
            'bilty_charge' => [
                'label' => 'Bilty Charge',
                'required' => false,
                'aliases' => ['bilty_charge', 'bilty_charges', 'fixed_bilty_charge', 'default_bilty_charge'],
                'rules' => ['nullable', 'numeric', 'min:0'],
            ],
            'surcharge' => [
                'label' => 'Surcharge',
                'required' => false,
                'aliases' => ['surcharge', 'default_surcharge'],
                'rules' => ['nullable', 'numeric', 'min:0'],
            ],
            'handling_charge' => [
                'label' => 'Handling Charge',
                'required' => false,
                'aliases' => ['handling_charge', 'default_handling_charge', 'handling'],
                'rules' => ['nullable', 'numeric', 'min:0'],
            ],
        ];
    }
}
