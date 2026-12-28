<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Access;

use App\Domains\Ulip\Enums\UlipImplementationStatus;
use App\Models\Ulip\UlipApi;

/**
 * Single source of truth for ULIP module and feature visibility.
 * UI and route guards both consult this — do not read ULIP_ENABLED elsewhere.
 */
final class UlipFeatureAvailability
{
    public const FEATURE_GSTIN_LOOKUP = 'gstin_lookup';

    public const FEATURE_EWAYBILL_LOOKUP = 'ewaybill_lookup';

    public const FEATURE_SARATHI_LOOKUP = 'sarathi_lookup';

    public const FEATURE_SARATHI_NUMBER_LOOKUP = 'sarathi_number_lookup';

    public const FEATURE_SARATHI_DOB_LOOKUP = 'sarathi_dob_lookup';

    public const FEATURE_TGSARATHI_LOOKUP = 'tgsarathi_lookup';

    public const FEATURE_UDYAM_LOOKUP = 'udyam_lookup';

    public const FEATURE_ECHALLAN_LOOKUP = 'echallan_lookup';

    public const FEATURE_MCA = 'mca';

    public const FEATURE_VAHAN_LOOKUP = 'vahan_lookup';

    public const FEATURE_VAHAN_CHASSIS_LOOKUP = 'vahan_chassis_lookup';

    public const FEATURE_TGVAHAN_LOOKUP = 'tgvahan_lookup';

    public const FEATURE_FASTAG_CROSSINGS = 'fastag_crossings';

    public const FEATURE_FASTAG_DETAILS = 'fastag_details';

    public const FEATURE_TOLL_RATES = 'toll_rates';

    /**
     * Stable UI feature keys mapped to catalogue API codes.
     * Future ULIP surfaces add a key here and reuse the shared Inertia payload.
     *
     * @var array<string, list<string>>
     */
    private const FEATURE_APIS = [
        self::FEATURE_GSTIN_LOOKUP => ['GST_01'],
        self::FEATURE_EWAYBILL_LOOKUP => ['EWAYBILL_01'],
        self::FEATURE_SARATHI_LOOKUP => ['SARATHI_01', 'SARATHI_02', 'TGSARATHI_01'],
        self::FEATURE_SARATHI_NUMBER_LOOKUP => ['SARATHI_02'],
        self::FEATURE_SARATHI_DOB_LOOKUP => ['SARATHI_01'],
        self::FEATURE_TGSARATHI_LOOKUP => ['TGSARATHI_01'],
        self::FEATURE_UDYAM_LOOKUP => ['UDYAM_01'],
        self::FEATURE_ECHALLAN_LOOKUP => ['ECHALLAN_01'],
        self::FEATURE_MCA => ['MCA_03', 'MCA_04', 'MCA_05'],
        self::FEATURE_VAHAN_LOOKUP => ['VAHAN_04'],
        self::FEATURE_VAHAN_CHASSIS_LOOKUP => ['VAHAN_05'],
        self::FEATURE_TGVAHAN_LOOKUP => ['TGVAHAN_01'],
        self::FEATURE_FASTAG_CROSSINGS => ['FASTAG_01'],
        self::FEATURE_FASTAG_DETAILS => ['FASTAG_02'],
        self::FEATURE_TOLL_RATES => ['TOLL_01'],
    ];

    /** @var array<string, bool>|null */
    private ?array $enabledApis = null;

    public function moduleEnabled(): bool
    {
        return (bool) config('ulip.enabled', false);
    }

    public function apiAvailable(string $apiCode): bool
    {
        if (! $this->moduleEnabled()) {
            return false;
        }

        return $this->enabledApiMap()[$apiCode] ?? false;
    }

    public function featureAvailable(string $feature): bool
    {
        if (! $this->moduleEnabled()) {
            return false;
        }

        $codes = self::FEATURE_APIS[$feature] ?? null;
        if ($codes === null) {
            return false;
        }

        foreach ($codes as $code) {
            if ($this->apiAvailable($code)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Payload shared on every Inertia response.
     *
     * @return array{enabled: bool, features: array<string, bool>}
     */
    public function share(): array
    {
        $features = [];
        foreach (array_keys(self::FEATURE_APIS) as $feature) {
            $features[$feature] = $this->featureAvailable($feature);
        }

        return [
            'enabled' => $this->moduleEnabled(),
            'features' => $features,
        ];
    }

    public function ensureModuleEnabled(): void
    {
        if (! $this->moduleEnabled()) {
            abort(404);
        }
    }

    public function ensureFeature(string $feature): void
    {
        $this->ensureModuleEnabled();

        if (! $this->featureAvailable($feature)) {
            abort(404);
        }
    }

    /**
     * @return array<string, bool>
     */
    private function enabledApiMap(): array
    {
        if ($this->enabledApis !== null) {
            return $this->enabledApis;
        }

        $codes = array_values(array_unique(array_merge(...array_values(self::FEATURE_APIS))));

        $rows = UlipApi::query()
            ->whereIn('code', $codes)
            ->where('is_enabled', true)
            ->where('implementation_status', UlipImplementationStatus::Implemented)
            ->pluck('code')
            ->all();

        $map = [];
        foreach ($codes as $code) {
            $map[$code] = in_array($code, $rows, true);
        }

        return $this->enabledApis = $map;
    }
}
