<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('toll_plazas', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('toll_code', 7);
            $table->string('toll_name', 255);
            $table->string('normalized_name', 255);
            $table->string('state_name', 120)->nullable();
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->string('piu', 120)->nullable();
            $table->string('ro', 120)->nullable();
            $table->date('effective_from')->nullable();
            $table->date('revision_on')->nullable();
            $table->json('rates');
            $table->timestampTz('fetched_at');
            $table->timestamps();

            $table->unique(['company_id', 'toll_code'], 'tp_co_code_uidx');
            $table->index(['company_id', 'normalized_name'], 'tp_co_name_idx');
        });

        Schema::create('toll_plaza_mappings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('source_key', 320);
            $table->string('source_name', 255);
            $table->foreignUuid('toll_plaza_id')->constrained('toll_plazas')->cascadeOnDelete();
            $table->foreignId('confirmed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'source_key'], 'tpm_co_source_uidx');
        });

        Schema::create('trip_toll_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->constrained('vehicles')->cascadeOnDelete();
            $table->foreignUuid('trip_id')->nullable()->constrained('trips')->nullOnDelete();
            $table->string('seq_no', 128);
            $table->timestampTz('crossed_at');
            $table->string('lane_direction', 16)->nullable();
            $table->string('toll_plaza_name', 255);
            $table->string('toll_plaza_geocode', 64)->nullable();
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->string('vehicle_type', 32)->nullable();
            $table->string('vehicle_reg_no', 20);
            $table->boolean('assignment_confirmed')->default(false);

            $table->foreignUuid('toll_plaza_id')->nullable()->constrained('toll_plazas')->nullOnDelete();
            $table->json('plaza_candidate_ids')->nullable();
            $table->string('matched_toll_code', 7)->nullable();
            $table->string('matched_toll_name', 255)->nullable();
            $table->string('matched_state_name', 120)->nullable();
            $table->string('toll_category', 32)->nullable();
            $table->decimal('estimated_charge', 12, 2)->nullable();
            $table->date('rate_effective_from')->nullable();
            $table->date('rate_revision_on')->nullable();
            $table->json('rate_snapshot')->nullable();
            $table->string('rate_unavailable_reason', 160)->nullable();

            $table->foreignUuid('trip_expense_id')->nullable()->unique('ttt_expense_uidx')->constrained('trip_expenses')->nullOnDelete();
            $table->decimal('confirmed_amount', 18, 2)->nullable();
            $table->timestampTz('last_fetched_at');
            $table->timestamps();

            $table->unique(['company_id', 'vehicle_id', 'seq_no'], 'ttt_co_veh_seq_uidx');
            $table->index(['company_id', 'trip_id', 'crossed_at'], 'ttt_co_trip_time_idx');
            $table->index(['company_id', 'vehicle_id', 'crossed_at'], 'ttt_co_veh_time_idx');
        });

        Schema::table('trips', function (Blueprint $table) {
            $table->timestampTz('toll_last_fetched_at')->nullable();
            $table->boolean('toll_history_incomplete')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('trips', function (Blueprint $table) {
            $table->dropColumn(['toll_last_fetched_at', 'toll_history_incomplete']);
        });

        Schema::dropIfExists('trip_toll_transactions');
        Schema::dropIfExists('toll_plaza_mappings');
        Schema::dropIfExists('toll_plazas');
    }
};
