<?php

declare(strict_types=1);

namespace App\Domains\Master\Party;

use App\Domains\Company\CompanyProfileValidator;
use App\Domains\Company\MasterDataVisibilityResolver;
use App\Domains\Geography\GeographyLookupService;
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
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PartyBulkUploadService
{
    public const TEMPLATE_HEADERS = [
        'Party Name',
        'Address',
        'State',
        'City',
        'Mobile',
        'Email',
        'GST Number',
        'Group',
        'Bilty Charge',
    ];

    public function __construct(
        private readonly CsvBulkUploadProcessor $processor,
        private readonly PartyService $parties,
        private readonly GeographyLookupService $geography,
    ) {}

    public function downloadTemplate(): StreamedResponse
    {
        return $this->processor->downloadTemplate(self::TEMPLATE_HEADERS, 'parties_bulk_upload_template.csv');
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
        ): array {
            $errors = [];

            $stateRaw = trim((string) ($rowData['state'] ?? ''));
            if ($stateRaw === '') {
                return [[
                    'row' => $rowNumber,
                    'field' => 'State',
                    'value' => '',
                    'message' => 'State is required.',
                ]];
            }

            $stateLower = mb_strtolower($stateRaw);
            $resolvedState = $statesByName[$stateLower]
                ?? $statesByCode[$stateLower]
                ?? ($statesById[$stateRaw] ?? null);

            if ($resolvedState === null) {
                return [[
                    'row' => $rowNumber,
                    'field' => 'State',
                    'value' => $stateRaw,
                    'message' => sprintf('State "%s" was not found in state records.', $stateRaw),
                ]];
            }

            $rowData['state_id'] = $resolvedState->id;

            $cityRaw = trim((string) ($rowData['city'] ?? ''));
            if ($cityRaw === '') {
                return [[
                    'row' => $rowNumber,
                    'field' => 'City',
                    'value' => '',
                    'message' => 'City is required.',
                ]];
            }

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

            if ($existingCity === null) {
                return [[
                    'row' => $rowNumber,
                    'field' => 'City',
                    'value' => $cityRaw,
                    'message' => sprintf(
                        'City "%s" was not found in city records for state "%s".',
                        $cityRaw,
                        $resolvedState->name,
                    ),
                ]];
            }

            $rowData['city_id'] = $existingCity->id;

            if (isset($rowData['mobile']) && trim((string) $rowData['mobile']) !== '') {
                $rowData['mobile'] = IndianMobileNumber::normalizeExternal((string) $rowData['mobile']);
            }

            if (isset($rowData['email']) && trim((string) $rowData['email']) === '') {
                $rowData['email'] = null;
            }

            if (isset($rowData['gst_number']) && trim((string) $rowData['gst_number']) !== '') {
                $gstin = strtoupper(trim((string) $rowData['gst_number']));
                if (! preg_match(CompanyProfileValidator::GSTIN_PATTERN, $gstin)) {
                    return [[
                        'row' => $rowNumber,
                        'field' => 'GST Number',
                        'value' => (string) $rowData['gst_number'],
                        'message' => 'GSTIN format is invalid.',
                    ]];
                }
                $rowData['gst_number'] = $gstin;
            } else {
                $rowData['gst_number'] = null;
            }

            if (isset($rowData['bilty_charge'])) {
                $biltyChargeRaw = trim((string) $rowData['bilty_charge']);
                $rowData['bilty_charge'] = $biltyChargeRaw === '' ? null : $biltyChargeRaw;
            } else {
                $rowData['bilty_charge'] = null;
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
            $attributes = [
                'name' => $data['name'],
                'address' => $data['address'],
                'state_id' => $data['state_id'],
                'city_id' => $data['city_id'],
                'contact_number' => $data['mobile'],
                'email' => $data['email'] ?? null,
                'gstin' => $data['gst_number'] ?? null,
            ];

            if ($data['bilty_charge'] !== null) {
                $attributes['bilty_charge'] = $data['bilty_charge'];
                $attributes['bilty_charge_type'] = 'fixed';
            }

            $roles = [
                ['role' => PartyRoleType::Consignee->value, 'attributes' => []],
                ['role' => PartyRoleType::Customer->value, 'attributes' => []],
            ];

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
                throw new \RuntimeException((string) $first);
            } catch (PartyDomainException $e) {
                throw new \RuntimeException($e->getMessage());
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
            'address' => [
                'label' => 'Address',
                'required' => true,
                'aliases' => ['address', 'party_address'],
                'rules' => ['required', 'string', 'max:2000'],
            ],
            'state' => [
                'label' => 'State',
                'required' => true,
                'aliases' => ['state', 'state_name', 'state_code'],
                'rules' => ['required', 'string', 'max:255'],
            ],
            'city' => [
                'label' => 'City',
                'required' => true,
                'aliases' => ['city', 'city_name'],
                'rules' => ['required', 'string', 'max:255'],
            ],
            'mobile' => [
                'label' => 'Mobile',
                'required' => true,
                'aliases' => ['mobile', 'mobile_no', 'phone', 'contact_no', 'contact_number'],
                'rules' => ['required', 'string', new IndianMobileNumber],
                'unique' => true,
            ],
            'email' => [
                'label' => 'Email',
                'required' => false,
                'aliases' => ['email', 'email_address'],
                'rules' => ['nullable', 'string', 'email', 'max:255'],
            ],
            'gst_number' => [
                'label' => 'GST Number',
                'required' => false,
                'aliases' => ['gst_number', 'gst_no', 'gst', 'gstin'],
                'rules' => ['nullable', 'string', 'max:20'],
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
        ];
    }
}
