<?php

namespace Database\Seeders;

use App\Models\SubscriptionAddon;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionPlan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Initial configurable catalogue values from Rules §15 (not hardcoded forever).
 */
class SubscriptionCatalogueSeeder extends Seeder
{
    public function run(): void
    {
        $now = now()->subSecond();
        $baselineEffectiveFrom = CarbonImmutable::create(2026, 1, 1, 0, 0, 0, 'UTC');
        $version = SubscriptionCatalogueVersion::query()->firstOrCreate(
            ['code' => 'v2026-initial'],
            [
                'id' => (string) Str::uuid(),
                'name' => 'Initial Phase 3 catalogue',
                'effective_from' => $baselineEffectiveFrom,
                'is_active' => true,
                'status' => SubscriptionCatalogueVersion::STATUS_PUBLISHED,
            ],
        );

        $existingPlans = SubscriptionPlan::query()
            ->where('catalogue_version_id', $version->id)
            ->get(['module', 'code'])
            ->keyBy(static fn (SubscriptionPlan $p): string => $p->module.'|'.$p->code);

        $planInserts = [];
        foreach ($this->defaultPlans() as $plan) {
            if ($existingPlans->has($plan['module'].'|'.$plan['code'])) {
                continue;
            }

            $planInserts[] = [
                'id' => (string) Str::uuid(),
                'catalogue_version_id' => $version->id,
                'module' => $plan['module'],
                'code' => $plan['code'],
                'name' => $plan['name'],
                'annual_price' => $plan['annual_price'],
                'capacity_units' => $plan['capacity_units'],
                'sort_order' => $plan['sort_order'],
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($planInserts !== []) {
            DB::table('subscription_plans')->insert($planInserts);
        }

        $existingAddons = SubscriptionAddon::query()
            ->where('catalogue_version_id', $version->id)
            ->get()
            ->keyBy('code');

        $addonInserts = [];
        foreach ($this->defaultAddons() as $addon) {
            /** @var SubscriptionAddon|null $record */
            $record = $existingAddons->get($addon['code']);

            if ($record === null) {
                $addonInserts[] = [
                    'id' => (string) Str::uuid(),
                    'catalogue_version_id' => $version->id,
                    'code' => $addon['code'],
                    'addon_type' => $addon['addon_type'],
                    'parent_mode' => $addon['parent_mode'],
                    'required_parent_modules' => json_encode($addon['required_parent_modules'], JSON_THROW_ON_ERROR),
                    'required_parent_addon_codes' => json_encode([], JSON_THROW_ON_ERROR),
                    'name' => $addon['name'],
                    'annual_price' => $addon['annual_price'],
                    'billing_period' => 'yearly',
                    'charge_type' => $addon['charge_type'],
                    'unit_label' => $addon['unit_label'],
                    'is_quantifiable' => $addon['is_quantifiable'],
                    'min_quantity' => 1,
                    'max_quantity' => null,
                    'quantity_increment' => 1,
                    'available_on_new_purchase' => true,
                    'available_on_renewal' => true,
                    'storage_bytes_per_unit' => $addon['storage_bytes_per_unit'],
                    'credit_units_per_unit' => $addon['credit_units_per_unit'],
                    'sort_order' => $addon['sort_order'],
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                continue;
            }

            if ($record->required_parent_modules === null) {
                $record->forceFill([
                    'addon_type' => $addon['addon_type'],
                    'parent_mode' => $addon['parent_mode'],
                    'required_parent_modules' => $addon['required_parent_modules'],
                    'required_parent_addon_codes' => [],
                    'charge_type' => $addon['charge_type'],
                ]);
                if ($record->isDirty()) {
                    $record->save();
                }
            }
        }

        if ($addonInserts !== []) {
            DB::table('subscription_addons')->insert($addonInserts);
        }

        (new CommercialConfigurationSeeder)->run($version);
    }

    /**
     * @return list<array{module: string, code: string, name: string, annual_price: string, capacity_units: int, sort_order: int}>
     */
    private function defaultPlans(): array
    {
        return [
            ['module' => 'broker', 'code' => 'micro', 'name' => 'Broker Micro', 'annual_price' => '5000.00', 'capacity_units' => 600, 'sort_order' => 1],
            ['module' => 'broker', 'code' => 'starter', 'name' => 'Broker Starter', 'annual_price' => '9000.00', 'capacity_units' => 1200, 'sort_order' => 2],
            ['module' => 'broker', 'code' => 'growth', 'name' => 'Broker Growth', 'annual_price' => '12500.00', 'capacity_units' => 3600, 'sort_order' => 3],
            ['module' => 'broker', 'code' => 'business', 'name' => 'Broker Business', 'annual_price' => '30000.00', 'capacity_units' => 10000, 'sort_order' => 4],
            ['module' => 'ownfleet', 'code' => 'lite', 'name' => 'OwnFleet Lite', 'annual_price' => '5000.00', 'capacity_units' => 5, 'sort_order' => 1],
            ['module' => 'ownfleet', 'code' => 'starter', 'name' => 'OwnFleet Starter', 'annual_price' => '10000.00', 'capacity_units' => 15, 'sort_order' => 2],
            ['module' => 'ownfleet', 'code' => 'growth', 'name' => 'OwnFleet Growth', 'annual_price' => '20000.00', 'capacity_units' => 50, 'sort_order' => 3],
            ['module' => 'ownfleet', 'code' => 'business', 'name' => 'OwnFleet Business', 'annual_price' => '36000.00', 'capacity_units' => 100, 'sort_order' => 4],
            ['module' => 'partload', 'code' => 'starter', 'name' => 'Partload Starter', 'annual_price' => '4000.00', 'capacity_units' => 2000, 'sort_order' => 1],
            ['module' => 'partload', 'code' => 'growth', 'name' => 'Partload Growth', 'annual_price' => '9000.00', 'capacity_units' => 6000, 'sort_order' => 2],
            ['module' => 'partload', 'code' => 'business', 'name' => 'Partload Business', 'annual_price' => '25000.00', 'capacity_units' => 18000, 'sort_order' => 3],
        ];
    }

    /**
     * @return list<array{
     *     code: string,
     *     addon_type: string,
     *     parent_mode: string,
     *     required_parent_modules: list<string>,
     *     charge_type: string,
     *     name: string,
     *     annual_price: string,
     *     unit_label: string|null,
     *     is_quantifiable: bool,
     *     storage_bytes_per_unit: int,
     *     credit_units_per_unit: int,
     *     sort_order: int
     * }>
     */
    private function defaultAddons(): array
    {
        return [
            ['code' => 'lorry_hire_voucher', 'addon_type' => 'feature', 'parent_mode' => 'single', 'required_parent_modules' => ['broker'], 'charge_type' => 'recurring', 'name' => 'Lorry Hire/Voucher', 'annual_price' => '3999.00', 'unit_label' => null, 'is_quantifiable' => false, 'storage_bytes_per_unit' => 0, 'credit_units_per_unit' => 0, 'sort_order' => 10],
            ['code' => 'invoice', 'addon_type' => 'feature', 'parent_mode' => 'single', 'required_parent_modules' => ['broker'], 'charge_type' => 'recurring', 'name' => 'Invoice', 'annual_price' => '3999.00', 'unit_label' => null, 'is_quantifiable' => false, 'storage_bytes_per_unit' => 0, 'credit_units_per_unit' => 0, 'sort_order' => 20],
            ['code' => 'advanced_expense', 'addon_type' => 'feature', 'parent_mode' => 'single', 'required_parent_modules' => ['ownfleet'], 'charge_type' => 'recurring', 'name' => 'Advanced Expense', 'annual_price' => '2499.00', 'unit_label' => null, 'is_quantifiable' => false, 'storage_bytes_per_unit' => 0, 'credit_units_per_unit' => 0, 'sort_order' => 30],
            ['code' => 'vehicle_documents', 'addon_type' => 'feature', 'parent_mode' => 'single', 'required_parent_modules' => ['ownfleet'], 'charge_type' => 'recurring', 'name' => 'Vehicle Documents', 'annual_price' => '1999.00', 'unit_label' => null, 'is_quantifiable' => false, 'storage_bytes_per_unit' => 0, 'credit_units_per_unit' => 0, 'sort_order' => 40],
            ['code' => 'tyre', 'addon_type' => 'feature', 'parent_mode' => 'single', 'required_parent_modules' => ['ownfleet'], 'charge_type' => 'recurring', 'name' => 'Tyre', 'annual_price' => '3999.00', 'unit_label' => null, 'is_quantifiable' => false, 'storage_bytes_per_unit' => 0, 'credit_units_per_unit' => 0, 'sort_order' => 50],
            ['code' => 'battery', 'addon_type' => 'feature', 'parent_mode' => 'single', 'required_parent_modules' => ['ownfleet'], 'charge_type' => 'recurring', 'name' => 'Battery', 'annual_price' => '1999.00', 'unit_label' => null, 'is_quantifiable' => false, 'storage_bytes_per_unit' => 0, 'credit_units_per_unit' => 0, 'sort_order' => 60],
            ['code' => 'vehicle_maintenance', 'addon_type' => 'feature', 'parent_mode' => 'single', 'required_parent_modules' => ['ownfleet'], 'charge_type' => 'recurring', 'name' => 'Vehicle Maintenance', 'annual_price' => '2999.00', 'unit_label' => null, 'is_quantifiable' => false, 'storage_bytes_per_unit' => 0, 'credit_units_per_unit' => 0, 'sort_order' => 70],
            ['code' => 'spare_parts_store', 'addon_type' => 'feature', 'parent_mode' => 'single', 'required_parent_modules' => ['ownfleet'], 'charge_type' => 'recurring', 'name' => 'Spare Parts/Store', 'annual_price' => '3999.00', 'unit_label' => null, 'is_quantifiable' => false, 'storage_bytes_per_unit' => 0, 'credit_units_per_unit' => 0, 'sort_order' => 80],
            ['code' => 'workshop_job_cards', 'addon_type' => 'feature', 'parent_mode' => 'single', 'required_parent_modules' => ['ownfleet'], 'charge_type' => 'recurring', 'name' => 'Workshop/Job Cards', 'annual_price' => '3999.00', 'unit_label' => null, 'is_quantifiable' => false, 'storage_bytes_per_unit' => 0, 'credit_units_per_unit' => 0, 'sort_order' => 90],
            ['code' => 'challan_main_challan', 'addon_type' => 'feature', 'parent_mode' => 'single', 'required_parent_modules' => ['partload'], 'charge_type' => 'recurring', 'name' => 'Challan/Main Challan', 'annual_price' => '1999.00', 'unit_label' => null, 'is_quantifiable' => false, 'storage_bytes_per_unit' => 0, 'credit_units_per_unit' => 0, 'sort_order' => 100],
            ['code' => 'inward_dr', 'addon_type' => 'feature', 'parent_mode' => 'single', 'required_parent_modules' => ['partload'], 'charge_type' => 'recurring', 'name' => 'Inward/DR', 'annual_price' => '1999.00', 'unit_label' => null, 'is_quantifiable' => false, 'storage_bytes_per_unit' => 0, 'credit_units_per_unit' => 0, 'sort_order' => 110],
            ['code' => 'accounting', 'addon_type' => 'feature', 'parent_mode' => 'none', 'required_parent_modules' => [], 'charge_type' => 'recurring', 'name' => 'Accounting', 'annual_price' => '5999.00', 'unit_label' => null, 'is_quantifiable' => false, 'storage_bytes_per_unit' => 0, 'credit_units_per_unit' => 0, 'sort_order' => 120],
            ['code' => 'extra_branch', 'addon_type' => 'capacity', 'parent_mode' => 'none', 'required_parent_modules' => [], 'charge_type' => 'recurring', 'name' => 'Additional Branches', 'annual_price' => '6500.00', 'unit_label' => 'branch / year', 'is_quantifiable' => true, 'storage_bytes_per_unit' => 0, 'credit_units_per_unit' => 0, 'sort_order' => 130],
            ['code' => 'extra_user', 'addon_type' => 'capacity', 'parent_mode' => 'none', 'required_parent_modules' => [], 'charge_type' => 'recurring', 'name' => 'Additional Users', 'annual_price' => '500.00', 'unit_label' => 'user / year', 'is_quantifiable' => true, 'storage_bytes_per_unit' => 0, 'credit_units_per_unit' => 0, 'sort_order' => 140],
            ['code' => 'lr_credits_broker', 'addon_type' => 'credit', 'parent_mode' => 'single', 'required_parent_modules' => ['broker'], 'charge_type' => 'usage_pack', 'name' => 'Broker LR/Bilty Credits (500 pack)', 'annual_price' => '1000.00', 'unit_label' => 'pack (500 LRs)', 'is_quantifiable' => true, 'storage_bytes_per_unit' => 0, 'credit_units_per_unit' => 500, 'sort_order' => 150],
            ['code' => 'lr_credits_partload', 'addon_type' => 'credit', 'parent_mode' => 'single', 'required_parent_modules' => ['partload'], 'charge_type' => 'usage_pack', 'name' => 'Partload LR/Bilty Credits (500 pack)', 'annual_price' => '800.00', 'unit_label' => 'pack (500 LRs)', 'is_quantifiable' => true, 'storage_bytes_per_unit' => 0, 'credit_units_per_unit' => 500, 'sort_order' => 160],
            ['code' => 'extra_storage', 'addon_type' => 'storage', 'parent_mode' => 'none', 'required_parent_modules' => [], 'charge_type' => 'recurring', 'name' => 'Additional Document Storage (5 GB)', 'annual_price' => '1200.00', 'unit_label' => '5 GB / year', 'is_quantifiable' => true, 'storage_bytes_per_unit' => 5368709120, 'credit_units_per_unit' => 0, 'sort_order' => 170],
        ];
    }
}
