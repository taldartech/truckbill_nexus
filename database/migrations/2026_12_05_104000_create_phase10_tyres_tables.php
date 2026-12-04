<?php

use App\Support\Database\SoftDeleteUniqueIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fleet_asset_catalogues', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('domain', 32); // tyre | battery | maintenance
            $table->string('catalogue_type', 48); // brand | model | size | tyre_type | condition | retread_type | removal_reason | disposal_reason | ...
            $table->string('name', 120);
            $table->string('name_normalized', 120);
            $table->string('code', 48)->nullable();
            $table->json('meta')->nullable();
            $table->boolean('is_system_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'domain', 'catalogue_type', 'is_active'], 'fac_co_dom_type_act_idx');
        });

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'fleet_asset_catalogues',
            'fac_company_dom_type_name_unique',
            ['company_id', 'domain', 'catalogue_type', 'name_normalized'],
        );

        Schema::create('tyres', function (Blueprint $table) {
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
            $table->foreignUuid('current_position_id')->nullable()->constrained('owner_tyre_layout_positions')->nullOnDelete();
            $table->string('current_position_key', 40)->nullable();
            $table->string('brand', 100);
            $table->string('model', 100)->nullable();
            $table->string('size', 64);
            $table->string('tyre_type', 48)->default('Radial');
            $table->date('manufacturing_date')->nullable();
            $table->date('purchase_date')->nullable();
            $table->foreignUuid('supplier_party_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->foreignUuid('inventory_purchase_id')->nullable()->constrained('inventory_purchases')->nullOnDelete();
            $table->decimal('purchase_cost', 14, 2)->default(0);
            $table->decimal('retread_cost_total', 14, 2)->default(0);
            $table->decimal('repair_cost_total', 14, 2)->default(0);
            $table->decimal('disposal_recovery', 14, 2)->default(0);
            $table->date('warranty_expiry_date')->nullable();
            $table->decimal('warranty_km', 12, 1)->nullable();
            $table->decimal('expected_life_km', 12, 1)->nullable();
            $table->decimal('initial_tread_depth_mm', 6, 2)->nullable();
            $table->decimal('current_tread_depth_mm', 6, 2)->nullable();
            $table->string('initial_condition', 64)->default('New');
            $table->string('current_condition', 64)->default('New');
            $table->string('status', 32)->default('in_stock');
            $table->decimal('cumulative_km', 12, 1)->default(0);
            $table->unsignedSmallInteger('retread_count')->default(0);
            $table->date('disposed_at')->nullable();
            $table->string('disposal_type', 32)->nullable();
            $table->string('disposal_reason', 120)->nullable();
            $table->foreignUuid('disposal_buyer_party_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->text('disposal_notes')->nullable();
            $table->text('remarks')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'status', 'store_id'], 'tyres_co_status_store_idx');
            $table->index(['company_id', 'current_vehicle_id'], 'tyres_co_vehicle_idx');
        });

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'tyres',
            'tyres_internal_number_unique',
            ['company_id', 'internal_number'],
        );

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'tyres',
            'tyres_serial_unique',
            ['company_id', 'serial_normalized'],
        );

        Schema::create('tyre_fitments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignUuid('tyre_id')->constrained('tyres')->restrictOnDelete();
            $table->foreignUuid('vehicle_id')->constrained('vehicles')->restrictOnDelete();
            $table->foreignUuid('tyre_layout_position_id')->nullable()->constrained('owner_tyre_layout_positions')->nullOnDelete();
            $table->string('position_key', 40);
            $table->string('position_label', 120);
            $table->date('installed_at');
            $table->decimal('install_odometer_km', 12, 1);
            $table->string('install_condition', 64);
            $table->decimal('install_tread_depth_mm', 6, 2)->nullable();
            $table->uuid('install_job_card_id')->nullable();
            $table->text('install_remarks')->nullable();
            $table->date('removed_at')->nullable();
            $table->decimal('removal_odometer_km', 12, 1)->nullable();
            $table->string('removal_reason', 120)->nullable();
            $table->string('removal_condition', 64)->nullable();
            $table->decimal('removal_tread_depth_mm', 6, 2)->nullable();
            $table->string('next_destination', 48)->nullable();
            $table->uuid('removal_job_card_id')->nullable();
            $table->decimal('distance_run_km', 12, 1)->default(0);
            $table->text('removal_remarks')->nullable();
            $table->foreignId('installed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('removed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'tyre_id', 'installed_at'], 'tyre_fit_tyre_date_idx');
            $table->index(['company_id', 'vehicle_id', 'installed_at'], 'tyre_fit_veh_date_idx');
        });

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'tyre_fitments',
            'tyre_fitments_active_tyre_unique',
            ['company_id', 'tyre_id'],
            'removed_at IS NULL',
        );

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'tyre_fitments',
            'tyre_fitments_active_pos_unique',
            ['company_id', 'vehicle_id', 'position_key'],
            'removed_at IS NULL',
        );

        Schema::create('tyre_lifecycle_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignUuid('tyre_id')->constrained('tyres')->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->nullable()->constrained('vehicles')->nullOnDelete();
            $table->string('event_type', 48);
            $table->date('event_date');
            $table->decimal('odometer_km', 12, 1)->nullable();
            $table->string('from_position_key', 40)->nullable();
            $table->string('to_position_key', 40)->nullable();
            $table->decimal('amount', 14, 2)->nullable();
            $table->foreignUuid('vendor_party_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->string('source_type', 120)->nullable();
            $table->uuid('source_id')->nullable();
            $table->text('remarks')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'tyre_id', 'event_date'], 'tyre_events_co_tyre_date_idx');
            $table->index(['company_id', 'vehicle_id', 'event_date'], 'tyre_events_co_veh_date_idx');
        });

        Schema::create('tyre_retreads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignUuid('tyre_id')->constrained('tyres')->restrictOnDelete();
            $table->foreignUuid('vendor_party_id')->constrained('parties')->restrictOnDelete();
            $table->string('retread_type', 80);
            $table->date('dispatch_date');
            $table->date('expected_return_date')->nullable();
            $table->date('received_date')->nullable();
            $table->string('dispatch_condition', 64);
            $table->string('received_condition', 64)->nullable();
            $table->decimal('retread_cost', 14, 2)->default(0);
            $table->unsignedSmallInteger('warranty_months')->nullable();
            $table->decimal('warranty_km', 12, 1)->nullable();
            $table->foreignUuid('return_store_id')->nullable()->constrained('fleet_stores')->nullOnDelete();
            $table->string('status', 32)->default('dispatched');
            $table->text('remarks')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'tyre_id', 'status'], 'tyre_retreads_co_tyre_status_idx');
        });

        Schema::create('tyre_repairs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignUuid('tyre_id')->constrained('tyres')->restrictOnDelete();
            $table->string('repair_type', 48); // puncture | repair
            $table->date('repair_date');
            $table->foreignUuid('vendor_party_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->decimal('cost', 14, 2)->default(0);
            $table->foreignUuid('return_store_id')->nullable()->constrained('fleet_stores')->nullOnDelete();
            $table->string('status', 32)->default('completed'); // in_repair | completed
            $table->text('description');
            $table->text('remarks')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'tyre_id', 'repair_date'], 'tyre_repairs_co_tyre_date_idx');
        });

        Schema::create('tyre_warranty_claims', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignUuid('tyre_id')->constrained('tyres')->restrictOnDelete();
            $table->foreignUuid('vendor_party_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->string('claim_number', 64);
            $table->date('claim_date');
            $table->string('claim_reason', 240);
            $table->string('status', 32)->default('submitted'); // submitted | approved_credit | replacement_issued | rejected
            $table->decimal('claimed_amount', 14, 2)->default(0);
            $table->decimal('approved_credit_amount', 14, 2)->default(0);
            $table->foreignUuid('replacement_tyre_id')->nullable()->constrained('tyres')->nullOnDelete();
            $table->date('resolved_date')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'tyre_id', 'status'], 'tyre_wclaims_co_tyre_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tyre_warranty_claims');
        Schema::dropIfExists('tyre_repairs');
        Schema::dropIfExists('tyre_retreads');
        Schema::dropIfExists('tyre_lifecycle_events');
        SoftDeleteUniqueIndex::dropUniqueConstraintOrIndexIfExists('tyre_fitments', 'tyre_fitments_active_pos_unique');
        SoftDeleteUniqueIndex::dropUniqueConstraintOrIndexIfExists('tyre_fitments', 'tyre_fitments_active_tyre_unique');
        Schema::dropIfExists('tyre_fitments');
        SoftDeleteUniqueIndex::dropUniqueConstraintOrIndexIfExists('tyres', 'tyres_serial_unique');
        SoftDeleteUniqueIndex::dropUniqueConstraintOrIndexIfExists('tyres', 'tyres_internal_number_unique');
        Schema::dropIfExists('tyres');
        SoftDeleteUniqueIndex::dropUniqueConstraintOrIndexIfExists('fleet_asset_catalogues', 'fac_company_dom_type_name_unique');
        Schema::dropIfExists('fleet_asset_catalogues');
    }
};
