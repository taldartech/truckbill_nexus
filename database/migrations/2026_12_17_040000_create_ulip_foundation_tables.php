<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ulip_apis')) {
            Schema::create('ulip_apis', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('code', 32)->unique();
                $table->string('name', 160);
                $table->string('category', 64);
                $table->text('description')->nullable();
                $table->string('adapter_key', 64)->nullable();
                $table->string('upstream_path', 255)->nullable();
                $table->jsonb('supported_consumer_types')->nullable();
                $table->jsonb('approved_purposes')->nullable();
                $table->string('implementation_status', 40)->default('pending_implementation');
                $table->string('staging_verification_status', 40)->default('pending');
                $table->string('production_authorization_status', 40)->default('not_authorized');
                $table->boolean('is_enabled')->default(false);
                $table->string('data_retention_policy', 64)->default('metadata_one_year');
                $table->string('approval_reference', 160)->nullable();
                $table->unsignedInteger('default_daily_limit')->nullable();
                $table->unsignedInteger('default_monthly_limit')->nullable();
                $table->timestampTz('last_successful_at')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['category', 'is_enabled'], 'ulip_apis_category_enabled_idx');
                $table->index(['implementation_status'], 'ulip_apis_impl_status_idx');
            });
        }

        if (! Schema::hasTable('ulip_api_permissions')) {
            Schema::create('ulip_api_permissions', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('ulip_api_id');
                $table->string('scope_type', 16); // global | company | user
                $table->string('scope_key', 80); // stable unique key (avoids NULL uniqueness pitfalls)
                $table->uuid('company_id')->nullable();
                $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
                $table->boolean('is_allowed')->default(true);
                $table->jsonb('allowed_purposes')->nullable();
                $table->timestamps();

                $table->foreign('ulip_api_id')->references('id')->on('ulip_apis')->cascadeOnDelete();
                $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
                $table->unique(['ulip_api_id', 'scope_key'], 'ulip_api_permissions_scope_unique');
                $table->index(['scope_type', 'user_id'], 'ulip_api_permissions_user_idx');
                $table->index(['scope_type', 'company_id'], 'ulip_api_permissions_company_idx');
            });
        }

        if (! Schema::hasTable('ulip_api_limits')) {
            Schema::create('ulip_api_limits', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('ulip_api_id');
                $table->string('scope_type', 16); // global | company | user
                $table->string('scope_key', 80);
                $table->uuid('company_id')->nullable();
                $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
                $table->unsignedInteger('daily_limit')->nullable();
                $table->unsignedInteger('monthly_limit')->nullable();
                $table->timestamps();

                $table->foreign('ulip_api_id')->references('id')->on('ulip_apis')->cascadeOnDelete();
                $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
                $table->unique(['ulip_api_id', 'scope_key'], 'ulip_api_limits_scope_unique');
            });
        }

        if (! Schema::hasTable('ulip_api_requests')) {
            Schema::create('ulip_api_requests', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('execution_id')->unique();
                $table->uuid('attempt_id')->unique();
                $table->uuid('ulip_api_id')->nullable();
                $table->string('api_code', 32);
                $table->string('environment', 16);
                $table->string('consumer_type', 32);
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->uuid('company_id')->nullable();
                $table->uuid('branch_id')->nullable();
                $table->uuid('lead_id')->nullable();
                $table->string('operational_reference', 160)->nullable();
                $table->string('purpose', 64);
                $table->string('correlation_id', 64);
                $table->string('request_identifier_masked', 64)->nullable();
                $table->timestampTz('requested_at');
                $table->timestampTz('dispatched_at')->nullable();
                $table->timestampTz('completed_at')->nullable();
                $table->boolean('was_dispatched')->default(false);
                $table->unsignedSmallInteger('http_status')->nullable();
                $table->string('result_status', 40);
                $table->unsignedInteger('duration_ms')->nullable();
                $table->uuid('retry_of_attempt_id')->nullable();
                $table->boolean('is_authentication_call')->default(false);
                $table->string('error_classification', 64)->nullable();
                $table->text('sanitized_message')->nullable();
                $table->timestamps();

                $table->foreign('ulip_api_id')->references('id')->on('ulip_apis')->nullOnDelete();
                $table->foreign('company_id')->references('id')->on('companies')->nullOnDelete();
                $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
                $table->foreign('lead_id')->references('id')->on('crm_leads')->nullOnDelete();

                $table->index(['api_code', 'requested_at'], 'ulip_api_requests_code_time_idx');
                $table->index(['user_id', 'requested_at'], 'ulip_api_requests_user_time_idx');
                $table->index(['company_id', 'requested_at'], 'ulip_api_requests_company_time_idx');
                $table->index(['environment', 'result_status'], 'ulip_api_requests_env_status_idx');
                $table->index(['was_dispatched', 'requested_at'], 'ulip_api_requests_dispatch_time_idx');
                $table->index(['correlation_id'], 'ulip_api_requests_correlation_idx');
            });
        }

        if (! Schema::hasTable('ulip_api_usage_daily')) {
            Schema::create('ulip_api_usage_daily', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->date('usage_date');
                $table->string('environment', 16);
                $table->string('api_code', 32);
                $table->string('scope_type', 16); // global | company | user
                $table->string('scope_key', 80);
                $table->uuid('company_id')->nullable();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedInteger('dispatched_attempts')->default(0);
                $table->unsignedInteger('success_count')->default(0);
                $table->unsignedInteger('no_data_count')->default(0);
                $table->unsignedInteger('failed_count')->default(0);
                $table->unsignedInteger('retry_count')->default(0);
                $table->unsignedInteger('auth_request_count')->default(0);
                $table->unsignedInteger('internal_reject_count')->default(0);
                $table->unsignedInteger('uncertain_count')->default(0);
                $table->timestamps();

                $table->foreign('company_id')->references('id')->on('companies')->nullOnDelete();
                $table->unique(
                    ['usage_date', 'environment', 'api_code', 'scope_key'],
                    'ulip_api_usage_daily_unique',
                );
                $table->index(['api_code', 'usage_date'], 'ulip_api_usage_daily_api_date_idx');
            });
        }

        if (! Schema::hasTable('ulip_quota_reservations')) {
            Schema::create('ulip_quota_reservations', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('execution_id');
                $table->string('api_code', 32);
                $table->string('environment', 16);
                $table->string('period_type', 16); // daily | monthly
                $table->string('period_key', 32);
                $table->string('scope_type', 16);
                $table->uuid('company_id')->nullable();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('status', 16)->default('reserved'); // reserved | committed | released
                $table->timestampTz('reserved_at');
                $table->timestampTz('resolved_at')->nullable();
                $table->timestamps();

                $table->foreign('company_id')->references('id')->on('companies')->nullOnDelete();
                $table->index(['status', 'reserved_at'], 'ulip_quota_reservations_status_idx');
                $table->index(['execution_id'], 'ulip_quota_reservations_execution_idx');
                $table->index(
                    ['api_code', 'environment', 'period_type', 'period_key', 'scope_type'],
                    'ulip_quota_reservations_window_idx',
                );
            });
        }

        // Enforce minimum retention policy comment for operators (application clamps config).
        // COMMENT ON TABLE is PostgreSQL-only; MySQL table comments use ALTER TABLE ... COMMENT.
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement("COMMENT ON TABLE ulip_api_requests IS 'ULIP transaction metadata; retain ≥ 365 days per ULIP SOP'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ulip_quota_reservations');
        Schema::dropIfExists('ulip_api_usage_daily');
        Schema::dropIfExists('ulip_api_requests');
        Schema::dropIfExists('ulip_api_limits');
        Schema::dropIfExists('ulip_api_permissions');
        Schema::dropIfExists('ulip_apis');
    }
};
