<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_discount_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('catalogue_version_id')
                ->constrained('subscription_catalogue_versions')
                ->cascadeOnDelete();
            $table->string('code', 80);
            $table->string('name', 120);
            $table->string('rule_type', 40); // bundle_tier|billing_period|renewal|capacity_tier|mid_term_module|custom_promotional
            $table->string('discount_method', 32)->default('percentage'); // percentage|fixed_amount|extra_months
            $table->decimal('discount_value', 12, 2)->default(0);
            $table->unsignedInteger('extra_months')->default(0);
            $table->string('stacking_policy', 32)->default('combine'); // combine|mutually_exclusive|highest_only
            $table->unsignedInteger('priority')->default(100);
            $table->boolean('is_enabled')->default(true);
            $table->boolean('allow_initial')->default(true);
            $table->boolean('allow_upgrade')->default(true);
            $table->boolean('allow_renewal')->default(true);
            $table->unsignedInteger('min_modules')->nullable();
            $table->unsignedInteger('max_modules')->nullable();
            $table->string('billing_period_code', 64)->nullable();
            $table->unsignedInteger('min_capacity_units')->nullable();
            $table->string('target_scope', 32)->default('total_period'); // all_plans|selected_modules|addons|total_period
            $table->jsonb('target_modules')->nullable();
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_until')->nullable();
            $table->timestamps();

            $table->unique(['catalogue_version_id', 'code'], 'sub_discount_rules_cat_code_uq');
            $table->index(['catalogue_version_id', 'is_enabled', 'priority'], 'sub_discount_rules_eval_idx');
        });

        Schema::create('subscription_pricing_policies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code', 32)->unique();
            $table->boolean('bundle_discount_enabled')->default(true);
            $table->boolean('period_discount_enabled')->default(true);
            $table->boolean('renewal_discount_enabled')->default(true);
            $table->boolean('mid_term_discount_enabled')->default(true);
            $table->boolean('promo_codes_enabled')->default(true);
            $table->boolean('proration_enabled')->default(true);
            $table->boolean('monetary_cap_enabled')->default(true);
            $table->decimal('monetary_cap_percent', 5, 2)->default(30);
            $table->string('stacking_mode', 24)->default('compound'); // compound|additive|highest_only
            $table->unsignedInteger('quote_expiry_minutes')->default(60);
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps();

            $table->foreign('updated_by_user_id')->references('id')->on('users')->nullOnDelete();
        });

        Schema::table('subscription_catalogue_versions', function (Blueprint $table): void {
            $table->string('status', 24)->default('published')->after('is_active');
            $table->uuid('parent_version_id')->nullable()->after('status');
            $table->timestamp('published_at')->nullable()->after('parent_version_id');
            $table->unsignedBigInteger('published_by_user_id')->nullable()->after('published_at');
            $table->text('publish_remark')->nullable()->after('published_by_user_id');

            $table->index(['status', 'is_active', 'effective_from'], 'sub_catalogue_ver_publish_idx');
        });

        Schema::create('subscription_quotes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('quote_token', 64)->unique();
            $table->foreignUuid('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->foreignUuid('catalogue_version_id')->nullable()->constrained('subscription_catalogue_versions')->nullOnDelete();
            $table->string('mode', 24);
            $table->string('billing_period_code', 64);
            $table->date('pricing_date');
            $table->string('fingerprint_hash', 64);
            $table->decimal('subtotal_amount', 12, 2);
            $table->decimal('discount_amount', 12, 2);
            $table->decimal('taxable_amount', 12, 2);
            $table->decimal('total_tax_amount', 12, 2);
            $table->decimal('grand_total', 12, 2);
            $table->jsonb('quote_payload');
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'expires_at'], 'sub_quotes_comp_exp_idx');
            $table->index(['fingerprint_hash'], 'sub_quotes_fp_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_quotes');

        Schema::table('subscription_catalogue_versions', function (Blueprint $table): void {
            $table->dropIndex('sub_catalogue_ver_publish_idx');
            $table->dropColumn([
                'status',
                'parent_version_id',
                'published_at',
                'published_by_user_id',
                'publish_remark',
            ]);
        });

        Schema::dropIfExists('subscription_pricing_policies');
        Schema::dropIfExists('subscription_discount_rules');
    }
};
