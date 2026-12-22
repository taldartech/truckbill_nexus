<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Vahan;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentService;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentTypeService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Ulip\Access\UlipFeatureAvailability;
use App\Domains\Ulip\Tgvahan\TgvahanLookupService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocumentType;
use Illuminate\Validation\ValidationException;

/**
 * After an Own truck is saved, map a VAHAN/04 lookup onto existing Vehicle Documents.
 * The raw provider payload is not stored.
 */
final class VahanVehicleDocumentRegistrar
{
    /** @var list<string> */
    private const SUPPORTED_CODES = [
        'registration_certificate',
        'insurance',
        'fitness_certificate',
        'puc',
        'road_tax',
        'national_permit',
    ];

    public function __construct(
        private readonly VahanLookupService $lookup,
        private readonly TgvahanLookupService $tgvahanLookup,
        private readonly VehicleDocumentService $documents,
        private readonly VehicleDocumentTypeService $types,
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly CompanyCapabilityResolver $capabilities,
        private readonly UlipFeatureAvailability $features,
    ) {}

    /**
     * @param  list<string>  $selectedCodes
     * @return array{created: int, warning: string|null}
     */
    public function registerForVehicle(
        User $actor,
        Company $company,
        Branch $branch,
        Vehicle $vehicle,
        array $selectedCodes,
        string $source = 'vahan',
    ): array {
        $selected = array_values(array_intersect(self::SUPPORTED_CODES, $selectedCodes));
        if ($selected === []) {
            return ['created' => 0, 'warning' => null];
        }

        if ($vehicle->ownership !== VehicleOwnership::Own) {
            return ['created' => 0, 'warning' => null];
        }

        if (! $this->canManageDocuments($actor, $company, $branch)) {
            return [
                'created' => 0,
                'warning' => 'Vehicle documents were not created because this account cannot manage Vehicle Documents.',
            ];
        }

        $fromTgvahan = $source === 'tgvahan';
        $fromVahanChassis = $source === 'vahan05';
        $feature = match (true) {
            $fromTgvahan => UlipFeatureAvailability::FEATURE_TGVAHAN_LOOKUP,
            $fromVahanChassis => UlipFeatureAvailability::FEATURE_VAHAN_CHASSIS_LOOKUP,
            default => UlipFeatureAvailability::FEATURE_VAHAN_LOOKUP,
        };
        $sourceLabel = $fromTgvahan ? 'Telangana VAHAN' : 'VAHAN';

        if (! $this->features->featureAvailable($feature)) {
            return [
                'created' => 0,
                'warning' => 'Vehicle documents were not created because '.$sourceLabel.' lookup is not available.',
            ];
        }

        if ($fromVahanChassis) {
            $chassis = trim((string) $vehicle->chassis_number);
            $engine = trim((string) $vehicle->engine_number);
            if ($chassis === '' || $engine === '') {
                return [
                    'created' => 0,
                    'warning' => 'Vehicle documents were not created because chassis number and engine number are required.',
                ];
            }

            $result = $this->lookup->lookupByChassisAndEngine(
                $actor,
                $chassis,
                $engine,
                $company->id,
                $branch->id,
                $vehicle,
            );
        } else {
            $lookup = $fromTgvahan ? $this->tgvahanLookup : $this->lookup;
            $result = $lookup->lookup(
                $actor,
                $vehicle->registration_number,
                $company->id,
                $branch->id,
                $vehicle,
            );
        }

        $status = (string) ($result['status'] ?? '');
        if ($status !== 'success' || ! is_array($result['suggestion'] ?? null)) {
            $message = trim((string) ($result['message'] ?? ''));

            return [
                'created' => 0,
                'warning' => $message !== ''
                    ? $message
                    : 'Vehicle documents could not be fetched from '.$sourceLabel.'.',
            ];
        }

        $documents = $result['suggestion']['documents'] ?? null;
        if (! is_array($documents)) {
            return [
                'created' => 0,
                'warning' => 'Vehicle documents could not be fetched from '.$sourceLabel.'.',
            ];
        }

        $this->types->ensureDefaults($company);

        $created = 0;
        $failed = 0;

        foreach ($selected as $code) {
            $fields = $documents[$code] ?? null;
            if (! is_array($fields) || ! $this->hasEnoughData($code, $fields)) {
                continue;
            }

            $type = $this->activeType($company, $code);
            if ($type === null) {
                continue;
            }

            try {
                $this->documents->register($actor, $company, $branch, [
                    'vehicle_id' => $vehicle->id,
                    'vehicle_document_type_id' => $type->id,
                    'document_number' => $fields['document_number'] ?? null,
                    'issuing_authority' => $fields['issuing_authority'] ?? null,
                    'issue_date' => $fields['issue_date'] ?? null,
                    'effective_date' => $fields['effective_date'] ?? null,
                    'expiry_date' => $fields['expiry_date'] ?? null,
                ]);
                $created++;
            } catch (ValidationException) {
                $failed++;
            }
        }

        if ($created === 0) {
            return [
                'created' => 0,
                'warning' => $failed > 0
                    ? 'Vehicle documents from '.$sourceLabel.' could not be saved. Open Vehicle Documents to add them.'
                    : $sourceLabel.' did not return enough details to create Vehicle Documents.',
            ];
        }

        if ($failed > 0) {
            return [
                'created' => $created,
                'warning' => 'Some Vehicle Documents from '.$sourceLabel.' could not be saved. Open Vehicle Documents to review them.',
            ];
        }

        return ['created' => $created, 'warning' => null];
    }

    public function canManageDocuments(User $actor, Company $company, Branch $branch): bool
    {
        if (! $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS)) {
            return false;
        }

        if (! $this->access->activeMembership($actor, $company)) {
            return false;
        }

        if (! $this->access->canAccessBranch($actor, $company, $branch)) {
            return false;
        }

        return $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_DOCUMENT_MANAGE, $company, $branch);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function hasEnoughData(string $code, array $fields): bool
    {
        $number = $this->filledText($fields['document_number'] ?? null);
        $authority = $this->filledText($fields['issuing_authority'] ?? null);
        $expiry = $this->filledText($fields['expiry_date'] ?? null);

        return match ($code) {
            'registration_certificate' => $number !== null,
            'insurance' => $expiry !== null && ($number !== null || $authority !== null),
            'fitness_certificate', 'puc', 'road_tax', 'national_permit' => $expiry !== null,
            default => false,
        };
    }

    private function activeType(Company $company, string $code): ?VehicleDocumentType
    {
        return VehicleDocumentType::query()
            ->where('company_id', $company->id)
            ->where('code', $code)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->first();
    }

    private function filledText(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
