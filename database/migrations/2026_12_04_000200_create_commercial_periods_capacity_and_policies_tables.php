<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_billing_periods', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code', 64)->unique();
            $table->string('name', 120);
            $table->integer('duration_value')->default(1);
            $table->string('duration_unit', 16)->default('month'); // day | month | year
            $table->integer('billing_months')->default(12);
            $table->integer('duration_days')->nullable();
            $table->integer('instalment_count')->default(1);
            $table->decimal('discount_percent', 6, 2)->default('0.00');
            $table->boolean('is_active')->default(true);
            $table->boolean('allow_new_purchase')->default(true);
            $table->boolean('allow_renewal')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('subscription_plan_period_prices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('subscription_plan_id');
            $table->string('billing_period_code', 64);
            $table->decimal('price', 12, 2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['subscription_plan_id', 'billing_period_code'], 'sub_plan_period_unique');
            $table->foreign('subscription_plan_id', 'sub_plan_pp_plan_fk')
                ->references('id')
                ->on('subscription_plans')
                ->cascadeOnDelete();
        });

        Schema::create('subscription_addon_period_prices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('subscription_addon_id');
            $table->string('billing_period_code', 64);
            $table->decimal('price', 12, 2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['subscription_addon_id', 'billing_period_code'], 'sub_addon_period_unique');
            $table->foreign('subscription_addon_id', 'sub_addon_pp_addon_fk')
                ->references('id')
                ->on('subscription_addons')
                ->cascadeOnDelete();
        });

        Schema::create('subscription_included_capacity_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('catalogue_version_id');
            $table->string('code', 64);
            $table->string('name', 120);
            $table->string('resource_type', 32);
            $table->string('scope_type', 24)->default('global'); // global | module | plan
            $table->string('module', 32)->nullable();
            $table->uuid('plan_id')->nullable();
            $table->string('aggregation_strategy', 24)->default('shared'); // shared | highest | cumulative | module_specific | plan_units
            $table->boolean('is_enabled')->default(true);
            $table->boolean('is_unlimited')->default(false);
            $table->integer('included_quantity')->default(0);
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_until')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['catalogue_version_id', 'code'], 'sub_cap_rule_ver_code_unique');
            $table->foreign('catalogue_version_id', 'sub_cap_rule_cat_ver_fk')
                ->references('id')
                ->on('subscription_catalogue_versions')
                ->cascadeOnDelete();
        });

        Schema::create('subscription_lifecycle_policies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code', 64)->unique();
            $table->integer('trial_days')->default(15);
            $table->boolean('trial_enabled')->default(true);
            $table->boolean('trial_include_accounting')->default(false);
            $table->integer('paid_grace_days')->default(10);
            $table->boolean('owner_is_billable_seat')->default(false);
            $table->integer('storage_alert_percent')->default(80);
            $table->integer('storage_block_percent')->default(100);
            $table->integer('quota_alert_percent')->default(80);
            $table->integer('quota_block_percent')->default(100);
            $table->decimal('display_list_divisor', 6, 2)->default('0.75');
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_lifecycle_policies');
        Schema::dropIfExists('subscription_included_capacity_rules');
        Schema::dropIfExists('subscription_addon_period_prices');
        Schema::dropIfExists('subscription_plan_period_prices');
        Schema::dropIfExists('subscription_billing_periods');
    }
};
