<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_addons', function (Blueprint $table): void {
            $table->string('addon_type', 32)->default('feature')->after('code');
            $table->string('parent_mode', 32)->default('none')->after('addon_type');
            $table->json('required_parent_modules')->nullable()->after('parent_mode');
            $table->json('required_parent_addon_codes')->nullable()->after('required_parent_modules');
            $table->string('charge_type', 32)->default('recurring')->after('billing_period');
            $table->integer('min_quantity')->default(1)->after('is_quantifiable');
            $table->integer('max_quantity')->nullable()->after('min_quantity');
            $table->integer('quantity_increment')->default(1)->after('max_quantity');
            $table->boolean('available_on_new_purchase')->default(true)->after('quantity_increment');
            $table->boolean('available_on_renewal')->default(true)->after('available_on_new_purchase');
            $table->text('description')->nullable()->after('name');
            $table->json('metadata')->nullable()->after('is_active');
        });

        $this->backfillDefaultDependencies();
    }

    public function down(): void
    {
        Schema::table('subscription_addons', function (Blueprint $table): void {
            $table->dropColumn([
                'addon_type',
                'parent_mode',
                'required_parent_modules',
                'required_parent_addon_codes',
                'charge_type',
                'min_quantity',
                'max_quantity',
                'quantity_increment',
                'available_on_new_purchase',
                'available_on_renewal',
                'description',
                'metadata',
            ]);
        });
    }

    private function backfillDefaultDependencies(): void
    {
        $mappings = [
            'lorry_hire_voucher' => ['addon_type' => 'feature', 'parent_mode' => 'single', 'modules' => ['broker'], 'charge_type' => 'recurring'],
            'invoice' => ['addon_type' => 'feature', 'parent_mode' => 'single', 'modules' => ['broker'], 'charge_type' => 'recurring'],
            'lr_credits_broker' => ['addon_type' => 'credit', 'parent_mode' => 'single', 'modules' => ['broker'], 'charge_type' => 'usage_pack'],
            'advanced_expense' => ['addon_type' => 'feature', 'parent_mode' => 'single', 'modules' => ['ownfleet'], 'charge_type' => 'recurring'],
            'vehicle_documents' => ['addon_type' => 'feature', 'parent_mode' => 'single', 'modules' => ['ownfleet'], 'charge_type' => 'recurring'],
            'tyre' => ['addon_type' => 'feature', 'parent_mode' => 'single', 'modules' => ['ownfleet'], 'charge_type' => 'recurring'],
            'battery' => ['addon_type' => 'feature', 'parent_mode' => 'single', 'modules' => ['ownfleet'], 'charge_type' => 'recurring'],
            'vehicle_maintenance' => ['addon_type' => 'feature', 'parent_mode' => 'single', 'modules' => ['ownfleet'], 'charge_type' => 'recurring'],
            'spare_parts_store' => ['addon_type' => 'feature', 'parent_mode' => 'single', 'modules' => ['ownfleet'], 'charge_type' => 'recurring'],
            'workshop_job_cards' => ['addon_type' => 'feature', 'parent_mode' => 'single', 'modules' => ['ownfleet'], 'charge_type' => 'recurring'],
            'challan_main_challan' => ['addon_type' => 'feature', 'parent_mode' => 'single', 'modules' => ['partload'], 'charge_type' => 'recurring'],
            'inward_dr' => ['addon_type' => 'feature', 'parent_mode' => 'single', 'modules' => ['partload'], 'charge_type' => 'recurring'],
            'lr_credits_partload' => ['addon_type' => 'credit', 'parent_mode' => 'single', 'modules' => ['partload'], 'charge_type' => 'usage_pack'],
            'accounting' => ['addon_type' => 'feature', 'parent_mode' => 'none', 'modules' => [], 'charge_type' => 'recurring'],
            'extra_branch' => ['addon_type' => 'capacity', 'parent_mode' => 'none', 'modules' => [], 'charge_type' => 'recurring'],
            'extra_user' => ['addon_type' => 'capacity', 'parent_mode' => 'none', 'modules' => [], 'charge_type' => 'recurring'],
            'extra_storage' => ['addon_type' => 'storage', 'parent_mode' => 'none', 'modules' => [], 'charge_type' => 'recurring'],
        ];

        foreach ($mappings as $code => $config) {
            DB::table('subscription_addons')
                ->where('code', $code)
                ->update([
                    'addon_type' => $config['addon_type'],
                    'parent_mode' => $config['parent_mode'],
                    'required_parent_modules' => json_encode($config['modules'], JSON_THROW_ON_ERROR),
                    'required_parent_addon_codes' => json_encode([], JSON_THROW_ON_ERROR),
                    'charge_type' => $config['charge_type'],
                ]);
        }
    }
};
