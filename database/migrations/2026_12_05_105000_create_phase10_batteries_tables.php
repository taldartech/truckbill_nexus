<?php

use App\Support\Database\SoftDeleteUniqueIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('batteries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('internal_number', 64);
            $table->string('serial_number', 120);
            $table->string('serial_normalized', 120);
            $table->string('barcode_qr_code', 120)->nullable();
            $table->foreignUuid('spare_part_id')->nullable()->constrained('spare_parts')->nullOnDelete();
            $table->foreignUuid('store_id')->nullable()->constrained('fleet_stores')->nullOnDelete();
            $table->foreignUuid('current_vehicle_id')->nullable()->constrained('vehicles')->nullOnDelete();
            $table->string('current_position_key', 32)->nullable();
            $table->string('brand', 100);
            $table->string('model', 100)->nullable();
            $table->string('battery_type', 64)->default('Lead-Acid Flooded');
            $table->string('voltage', 24)->default('12V');
            $table->string('capacity_ah', 24)->default('150Ah');
            $table->date('manufacturing_date')->nullable();
            $table->date('purchase_date')->nullable();
            $table->foreignUuid('supplier_party_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->foreignUuid('inventory_purchase_id')->nullable()->constrained('inventory_purchases')->nullOnDelete();
            $table->decimal('purchase_cost', 14, 2)->default(0);
            $table->decimal('repair_cost_total', 14, 2)->default(0);
            $table->decimal('disposal_recovery', 14, 2)->default(0);
            $table->date('warranty_start_date')->nullable();
            $table->date('warranty_expiry_date')->nullable();
            $table->unsignedInteger('expected_life_months')->nullable();
            $table->decimal('expected_life_km', 12, 1)->nullable();
            $table->string('initial_condition', 64)->default('New');
            $table->string('current_condition', 64)->default('New');
            $table->string('status', 32)->default('in_stock');
            $table->decimal('cumulative_km', 12, 1)->default(0);
            $table->unsignedInteger('cumulative_installed_days')->default(0);
            $table->date('last_inspection_date')->nullable();
            $table->date('next_inspection_date')->nullable();
            $table->foreignUuid('replaced_from_battery_id')->nullable();
            $table->date('disposed_at')->nullable();
            $table->string('disposal_type', 32)->nullable();
            $table->string('disposal_reason', 120)->nullable();
            $table->foreignUuid('disposal_buyer_party_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->text('disposal_notes')->nullable();
            $table->text('remarks')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'status', 'store_id'], 'bat_co_status_store_idx');
            $table->index(['company_id', 'current_vehicle_id'], 'bat_co_vehicle_idx');
            $table->index(['company_id', 'warranty_expiry_date'], 'bat_co_warranty_idx');
        });

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'batteries',
            'batteries_internal_number_unique',
            ['company_id', 'internal_number'],
        );

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'batteries',
            'batteries_serial_unique',
            ['company_id', 'serial_normalized'],
        );

        Schema::create('battery_fitments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignUuid('battery_id')->constrained('batteries')->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->constrained('vehicles')->cascadeOnDelete();
            $table->string('position_key', 32);
            $table->string('position_label', 64);
            $table->date('installed_at');
            $table->decimal('install_odometer_km', 12, 1)->default(0);
            $table->string('install_condition', 64)->default('New');
            $table->uuid('install_job_card_id')->nullable();
            $table->text('install_remarks')->nullable();
            $table->date('removed_at')->nullable();
            $table->decimal('removal_odometer_km', 12, 1)->nullable();
            $table->string('removal_reason', 120)->nullable();
            $table->string('removal_condition', 64)->nullable();
            $table->string('next_destination', 48)->nullable();
            $table->uuid('removal_job_card_id')->nullable();
            $table->foreignUuid('replaced_by_battery_id')->nullable()->constrained('batteries')->nullOnDelete();
            $table->decimal('distance_run_km', 12, 1)->default(0);
            $table->unsignedInteger('installed_days')->default(0);
            $table->text('removal_remarks')->nullable();
            $table->foreignId('installed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('removed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'vehicle_id', 'removed_at'], 'bat_fit_co_veh_active_idx');
            $table->index(['company_id', 'battery_id', 'installed_at'], 'bat_fit_co_bat_hist_idx');
        });

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'battery_fitments',
            'bat_fitments_active_battery_unique',
            ['company_id', 'battery_id'],
            'removed_at IS NULL',
        );

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'battery_fitments',
            'bat_fitments_active_pos_unique',
            ['company_id', 'vehicle_id', 'position_key'],
            'removed_at IS NULL',
        );

        Schema::create('battery_inspections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignUuid('battery_id')->constrained('batteries')->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->nullable()->constrained('vehicles')->nullOnDelete();
            $table->date('inspection_date');
            $table->decimal('odometer_km', 12, 1)->nullable();
            $table->decimal('voltage_reading', 6, 2)->nullable();
            $table->string('battery_condition', 64);
            $table->string('charging_condition', 64)->nullable();
            $table->text('observed_issues')->nullable();
            $table->string('recommended_action', 160)->nullable();
            $table->date('next_inspection_date')->nullable();
            $table->foreignId('inspected_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'battery_id', 'inspection_date'], 'bat_insp_co_bat_date_idx');
        });

        Schema::create('battery_repairs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignUuid('battery_id')->constrained('batteries')->cascadeOnDelete();
            $table->string('repair_type', 48); // charging | repair | electrolyte | terminal
            $table->date('repair_date');
            $table->foreignUuid('vendor_party_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->decimal('cost', 14, 2)->default(0);
            $table->foreignUuid('return_store_id')->nullable()->constrained('fleet_stores')->nullOnDelete();
            $table->string('status', 32)->default('completed');
            $table->text('description');
            $table->text('remarks')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'battery_id', 'repair_date'], 'bat_rep_co_bat_date_idx');
        });

        Schema::create('battery_warranty_claims', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignUuid('battery_id')->constrained('batteries')->cascadeOnDelete();
            $table->foreignUuid('vendor_party_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->string('claim_number', 64);
            $table->date('claim_date');
            $table->string('claim_reason', 250);
            $table->string('status', 32)->default('submitted'); // submitted | approved_credit | replacement_issued | rejected
            $table->decimal('claimed_amount', 14, 2)->default(0);
            $table->decimal('approved_credit_amount', 14, 2)->default(0);
            $table->foreignUuid('replacement_battery_id')->nullable()->constrained('batteries')->nullOnDelete();
            $table->date('resolved_date')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'battery_id', 'status'], 'bat_wc_co_bat_status_idx');
        });

        Schema::create('battery_lifecycle_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignUuid('battery_id')->constrained('batteries')->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->nullable()->constrained('vehicles')->nullOnDelete();
            $table->string('event_type', 48);
            $table->date('event_date');
            $table->decimal('odometer_km', 12, 1)->nullable();
            $table->string('from_position_key', 64)->nullable();
            $table->string('to_position_key', 64)->nullable();
            $table->decimal('amount', 14, 2)->nullable();
            $table->foreignUuid('vendor_party_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->string('source_type', 120)->nullable();
            $table->uuid('source_id')->nullable();
            $table->text('remarks')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'battery_id', 'event_date'], 'bat_evt_co_bat_date_idx');
            $table->index(['company_id', 'vehicle_id', 'event_date'], 'bat_evt_co_veh_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('battery_lifecycle_events');
        Schema::dropIfExists('battery_warranty_claims');
        Schema::dropIfExists('battery_repairs');
        Schema::dropIfExists('battery_inspections');
        Schema::dropIfExists('battery_fitments');
        Schema::dropIfExists('batteries');
    }
};
