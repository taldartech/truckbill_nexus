<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workshops', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('branch_id')->nullable();
            $table->string('code', 60);
            $table->string('name', 160);
            $table->string('workshop_type', 20)->default('internal'); // internal | external
            $table->uuid('vendor_party_id')->nullable();
            $table->uuid('associated_store_id')->nullable();
            $table->string('address', 300)->nullable();
            $table->string('contact_person', 120)->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->json('available_services')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code', 'deleted_at'], 'workshops_co_code_unique');
            $table->index(['company_id', 'workshop_type', 'is_active'], 'workshops_co_type_active_idx');
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
            $table->foreign('vendor_party_id')->references('id')->on('parties')->nullOnDelete();
            $table->foreign('associated_store_id')->references('id')->on('fleet_stores')->nullOnDelete();
        });

        Schema::create('job_cards', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('branch_id');
            $table->uuid('vehicle_id');
            $table->uuid('workshop_id');
            $table->string('job_card_number', 60);
            $table->string('workflow_type', 24)->default('preventive'); // preventive | corrective | breakdown | tyre_battery | overhaul
            $table->string('status', 24)->default('pending'); // pending | in_progress | awaiting_parts | on_hold | completed | cancelled
            $table->string('priority', 20)->default('normal'); // low | normal | high | critical
            $table->uuid('maintenance_category_id')->nullable();
            $table->uuid('service_schedule_id')->nullable();
            $table->uuid('next_service_schedule_id')->nullable();
            $table->uuid('source_maintenance_record_id')->nullable();
            $table->uuid('trip_id')->nullable();
            $table->uuid('driver_party_id')->nullable();
            $table->string('assigned_to_name', 120)->nullable();
            $table->text('reported_issues');
            $table->decimal('opening_odometer_km', 12, 1)->default('0.0');
            $table->decimal('closing_odometer_km', 12, 1)->nullable();
            $table->date('start_date');
            $table->date('expected_completion_date')->nullable();
            $table->date('completed_date')->nullable();
            $table->unsignedInteger('warranty_months')->nullable();
            $table->string('warranty_notes', 300)->nullable();
            $table->string('vendor_invoice_number', 100)->nullable();
            $table->date('vendor_invoice_date')->nullable();
            $table->decimal('estimated_parts_cost', 14, 2)->default('0.00');
            $table->decimal('estimated_labour_cost', 14, 2)->default('0.00');
            $table->decimal('estimated_external_cost', 14, 2)->default('0.00');
            $table->decimal('actual_parts_cost', 14, 2)->default('0.00');
            $table->decimal('actual_internal_labour_cost', 14, 2)->default('0.00');
            $table->decimal('actual_external_service_cost', 14, 2)->default('0.00');
            $table->decimal('actual_other_cost', 14, 2)->default('0.00');
            $table->decimal('actual_total_cost', 14, 2)->default('0.00');
            $table->string('expense_attribution', 32)->default('company_direct'); // company_direct | vendor_credit | driver_paid | trip_attributed
            $table->string('payment_status', 20)->default('n_a'); // n_a | credit | partial | paid
            $table->decimal('paid_amount', 14, 2)->default('0.00');
            $table->uuid('driver_advance_entry_id')->nullable();
            $table->boolean('is_financially_finalized')->default(false);
            $table->text('completion_remarks')->nullable();
            $table->text('remarks')->nullable();
            $table->text('cancelled_reason')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'job_card_number', 'deleted_at'], 'jc_company_number_unique');
            $table->index(['company_id', 'branch_id', 'status'], 'jc_co_br_status_idx');
            $table->index(['company_id', 'vehicle_id', 'status'], 'jc_co_veh_status_idx');
            $table->index(['company_id', 'workshop_id', 'status'], 'jc_co_wk_status_idx');
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->restrictOnDelete();
            $table->foreign('vehicle_id')->references('id')->on('vehicles')->restrictOnDelete();
            $table->foreign('workshop_id')->references('id')->on('workshops')->restrictOnDelete();
            $table->foreign('maintenance_category_id')->references('id')->on('maintenance_categories')->nullOnDelete();
            $table->foreign('service_schedule_id')->references('id')->on('vehicle_service_schedules')->nullOnDelete();
            $table->foreign('next_service_schedule_id')->references('id')->on('vehicle_service_schedules')->nullOnDelete();
            $table->foreign('source_maintenance_record_id')->references('id')->on('vehicle_maintenance_records')->nullOnDelete();
            $table->foreign('trip_id')->references('id')->on('trips')->nullOnDelete();
            $table->foreign('driver_party_id')->references('id')->on('parties')->nullOnDelete();
            $table->foreign('driver_advance_entry_id')->references('id')->on('driver_advance_entries')->nullOnDelete();
        });

        Schema::create('job_card_tasks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('job_card_id');
            $table->unsignedInteger('sequence_no')->default(1);
            $table->uuid('maintenance_task_id')->nullable();
            $table->string('task_title', 180);
            $table->text('instructions')->nullable();
            $table->string('status', 24)->default('pending'); // pending | in_progress | completed | skipped
            $table->string('assigned_technician', 120)->nullable();
            $table->text('observations')->nullable();
            $table->text('actual_work_done')->nullable();
            $table->decimal('estimated_hours', 6, 2)->nullable();
            $table->decimal('actual_hours', 6, 2)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('completed_by_user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['job_card_id', 'sequence_no'], 'jct_jc_seq_idx');
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign('job_card_id')->references('id')->on('job_cards')->cascadeOnDelete();
            $table->foreign('maintenance_task_id')->references('id')->on('maintenance_task_masters')->nullOnDelete();
        });

        Schema::create('job_card_part_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('branch_id');
            $table->uuid('job_card_id');
            $table->uuid('store_id');
            $table->uuid('spare_part_id');
            $table->uuid('stock_reservation_id')->nullable();
            $table->decimal('requested_qty', 12, 3)->default('0.000');
            $table->decimal('reserved_qty', 12, 3)->default('0.000');
            $table->decimal('issued_qty', 12, 3)->default('0.000');
            $table->decimal('returned_qty', 12, 3)->default('0.000');
            $table->decimal('consumed_qty', 12, 3)->default('0.000');
            $table->decimal('unit_cost', 14, 6)->default('0.000000');
            $table->decimal('total_cost', 14, 2)->default('0.00');
            $table->uuid('issue_movement_id')->nullable();
            $table->uuid('return_movement_id')->nullable();
            $table->string('remarks', 300)->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();

            $table->index(['job_card_id', 'spare_part_id'], 'jcpi_jc_part_idx');
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->restrictOnDelete();
            $table->foreign('job_card_id')->references('id')->on('job_cards')->cascadeOnDelete();
            $table->foreign('store_id')->references('id')->on('fleet_stores')->restrictOnDelete();
            $table->foreign('spare_part_id')->references('id')->on('spare_parts')->restrictOnDelete();
            $table->foreign('stock_reservation_id')->references('id')->on('stock_reservations')->nullOnDelete();
            $table->foreign('issue_movement_id')->references('id')->on('stock_movements')->nullOnDelete();
            $table->foreign('return_movement_id')->references('id')->on('stock_movements')->nullOnDelete();
        });

        Schema::create('job_card_labour_charges', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('job_card_id');
            $table->string('charge_type', 24); // internal_labour | external_labour | external_service | other
            $table->string('description', 200);
            $table->string('technician_or_vendor_name', 140)->nullable();
            $table->uuid('vendor_party_id')->nullable();
            $table->decimal('hours', 6, 2)->nullable();
            $table->decimal('rate', 14, 2)->default('0.00');
            $table->decimal('estimated_amount', 14, 2)->default('0.00');
            $table->decimal('actual_amount', 14, 2)->default('0.00');
            $table->boolean('is_estimated_only')->default(false);
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['job_card_id', 'charge_type'], 'jclc_jc_type_idx');
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign('job_card_id')->references('id')->on('job_cards')->cascadeOnDelete();
            $table->foreign('vendor_party_id')->references('id')->on('parties')->nullOnDelete();
        });

        Schema::create('job_card_asset_operations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('job_card_id');
            $table->string('asset_domain', 20); // tyre | battery
            $table->string('operation_type', 24); // install | replace | rotate | remove
            $table->uuid('asset_id');
            $table->uuid('secondary_asset_id')->nullable();
            $table->uuid('vehicle_id');
            $table->string('position_key', 60);
            $table->uuid('lifecycle_event_id')->nullable();
            $table->decimal('odometer_km', 12, 1)->default('0.0');
            $table->string('summary', 240);
            $table->unsignedBigInteger('performed_by_user_id')->nullable();
            $table->timestamps();

            $table->index(['job_card_id', 'asset_domain'], 'jcao_jc_domain_idx');
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign('job_card_id')->references('id')->on('job_cards')->cascadeOnDelete();
            $table->foreign('vehicle_id')->references('id')->on('vehicles')->restrictOnDelete();
        });

        if (Schema::hasTable('vendor_expense_payments') && ! Schema::hasColumn('vendor_expense_payments', 'job_card_id')) {
            Schema::table('vendor_expense_payments', function (Blueprint $table): void {
                $table->uuid('job_card_id')->nullable()->after('maintenance_record_id');
                $table->foreign('job_card_id')->references('id')->on('job_cards')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('vendor_expense_payments') && Schema::hasColumn('vendor_expense_payments', 'job_card_id')) {
            Schema::table('vendor_expense_payments', function (Blueprint $table): void {
                $table->dropForeign(['job_card_id']);
                $table->dropColumn('job_card_id');
            });
        }

        Schema::dropIfExists('job_card_asset_operations');
        Schema::dropIfExists('job_card_labour_charges');
        Schema::dropIfExists('job_card_part_items');
        Schema::dropIfExists('job_card_tasks');
        Schema::dropIfExists('job_cards');
        Schema::dropIfExists('workshops');
    }
};
