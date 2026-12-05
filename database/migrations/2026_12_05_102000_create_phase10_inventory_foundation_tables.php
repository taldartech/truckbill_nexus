<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fleet_stores', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('store_code', 40);
            $table->string('name', 120);
            $table->string('location', 255)->nullable();
            $table->foreignId('responsible_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('responsible_name', 120)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'branch_id', 'is_active'], 'fleet_stores_co_br_active_idx');
            $table->index(['company_id', 'store_code'], 'fleet_stores_co_code_idx');
        });

        Schema::create('spare_parts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('part_code', 64);
            $table->string('name', 180);
            $table->string('category_name', 80)->nullable();
            $table->string('part_classification', 32)->default('consumable');
            $table->string('manufacturer', 120)->nullable();
            $table->string('manufacturer_part_number', 120)->nullable();
            $table->string('alternate_part_number', 120)->nullable();
            $table->string('unit_of_measurement', 24)->default('piece');
            $table->boolean('allows_fractional_qty')->default(false);
            $table->string('hsn_code', 32)->nullable();
            $table->decimal('gst_rate_percent', 6, 3)->default(0);
            $table->decimal('reorder_level', 14, 3)->default(0);
            $table->decimal('minimum_stock', 14, 3)->default(0);
            $table->decimal('maximum_stock', 14, 3)->nullable();
            $table->foreignUuid('preferred_vendor_party_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->string('storage_location', 120)->nullable();
            $table->json('compatible_vehicle_types')->nullable();
            $table->json('compatible_makes_models')->nullable();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'is_active', 'part_classification'], 'spare_parts_co_active_class_idx');
            $table->index(['company_id', 'part_code'], 'spare_parts_co_code_idx');
            $table->index(['company_id', 'manufacturer_part_number'], 'spare_parts_co_mfr_pn_idx');
        });

        Schema::create('store_stock_balances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('store_id')->constrained('fleet_stores')->cascadeOnDelete();
            $table->foreignUuid('spare_part_id')->constrained('spare_parts')->cascadeOnDelete();
            $table->decimal('physical_qty', 15, 3)->default(0);
            $table->decimal('reserved_qty', 15, 3)->default(0);
            $table->decimal('total_value', 16, 4)->default(0);
            $table->decimal('weighted_avg_cost', 16, 6)->default(0);
            $table->date('last_transaction_date')->nullable();
            $table->timestamp('last_movement_at')->nullable();
            $table->timestamps();

            $table->unique(['store_id', 'spare_part_id'], 'store_stock_balance_unique');
            $table->index(['company_id', 'spare_part_id'], 'store_stock_bal_co_part_idx');
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignUuid('store_id')->constrained('fleet_stores')->restrictOnDelete();
            $table->foreignUuid('spare_part_id')->constrained('spare_parts')->restrictOnDelete();
            $table->string('transaction_type', 40);
            $table->date('transaction_date');
            $table->decimal('qty_in', 15, 3)->default(0);
            $table->decimal('qty_out', 15, 3)->default(0);
            $table->decimal('unit_cost', 16, 6)->default(0);
            $table->decimal('total_value', 16, 4)->default(0);
            $table->decimal('running_qty', 15, 3)->default(0);
            $table->decimal('running_value', 16, 4)->default(0);
            $table->decimal('running_avg_cost', 16, 6)->default(0);
            $table->string('source_type', 120);
            $table->uuid('source_id');
            $table->string('source_document_number', 64)->nullable();
            $table->uuid('reversed_movement_id')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('remarks')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'store_id', 'spare_part_id', 'transaction_date'], 'stock_mov_store_part_date_idx');
            $table->index(['company_id', 'transaction_date', 'transaction_type'], 'stock_mov_co_date_type_idx');
            $table->index(['source_type', 'source_id'], 'stock_mov_source_idx');
        });

        Schema::create('stock_reservations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('store_id')->constrained('fleet_stores')->cascadeOnDelete();
            $table->foreignUuid('spare_part_id')->constrained('spare_parts')->cascadeOnDelete();
            $table->string('source_type', 120);
            $table->uuid('source_id');
            $table->decimal('reserved_qty', 15, 3);
            $table->decimal('consumed_qty', 15, 3)->default(0);
            $table->decimal('released_qty', 15, 3)->default(0);
            $table->string('status', 32)->default('active');
            $table->text('remarks')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'store_id', 'spare_part_id', 'status'], 'stock_res_store_part_status_idx');
            $table->index(['source_type', 'source_id'], 'stock_res_source_idx');
        });

        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('transfer_number', 64);
            $table->foreignUuid('source_store_id')->constrained('fleet_stores')->restrictOnDelete();
            $table->foreignUuid('destination_store_id')->constrained('fleet_stores')->restrictOnDelete();
            $table->date('transfer_date');
            $table->string('status', 24)->default('dispatched');
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->foreignId('dispatched_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('received_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('dispatch_remarks')->nullable();
            $table->text('receipt_remarks')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'transfer_number'], 'stock_transfers_number_unique');
            $table->index(['company_id', 'status', 'transfer_date'], 'stock_xfer_co_status_date_idx');
        });

        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('stock_transfer_id')->constrained('stock_transfers')->cascadeOnDelete();
            $table->foreignUuid('spare_part_id')->constrained('spare_parts')->restrictOnDelete();
            $table->decimal('quantity', 15, 3);
            $table->decimal('received_quantity', 15, 3)->default(0);
            $table->decimal('unit_cost_snapshot', 16, 6);
            $table->decimal('total_value_snapshot', 16, 4);
            $table->timestamps();
        });

        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignUuid('store_id')->constrained('fleet_stores')->restrictOnDelete();
            $table->string('adjustment_number', 64);
            $table->date('count_date');
            $table->string('status', 24)->default('posted');
            $table->string('reason', 180);
            $table->text('remarks')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'adjustment_number'], 'stock_adjustments_number_unique');
            $table->index(['company_id', 'store_id', 'count_date'], 'stock_adj_co_store_date_idx');
        });

        Schema::create('stock_adjustment_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('stock_adjustment_id')->constrained('stock_adjustments')->cascadeOnDelete();
            $table->foreignUuid('spare_part_id')->constrained('spare_parts')->restrictOnDelete();
            $table->decimal('system_qty', 15, 3);
            $table->decimal('physical_qty', 15, 3);
            $table->decimal('variance_qty', 15, 3);
            $table->decimal('unit_cost_snapshot', 16, 6);
            $table->decimal('variance_value', 16, 4);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_adjustment_items');
        Schema::dropIfExists('stock_adjustments');
        Schema::dropIfExists('stock_transfer_items');
        Schema::dropIfExists('stock_transfers');
        Schema::dropIfExists('stock_reservations');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('store_stock_balances');
        Schema::dropIfExists('spare_parts');
        Schema::dropIfExists('fleet_stores');
    }
};
