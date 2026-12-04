<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_categories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->string('code', 60);
            $table->string('name', 120);
            $table->string('description', 300)->nullable();
            $table->boolean('is_system_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code', 'deleted_at'], 'maint_cats_company_code_unique');
            $table->index(['company_id', 'is_active'], 'maint_cats_company_active_idx');
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
        });

        Schema::create('maintenance_task_masters', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('maintenance_category_id')->nullable();
            $table->string('code', 60);
            $table->string('name', 140);
            $table->json('applicable_vehicle_types')->nullable();
            $table->text('standard_instructions')->nullable();
            $table->decimal('expected_labour_amount', 14, 2)->default('0.00');
            $table->json('expected_spare_parts')->nullable();
            $table->unsignedInteger('recommended_interval_days')->nullable();
            $table->decimal('recommended_interval_km', 12, 1)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code', 'deleted_at'], 'maint_tasks_company_code_unique');
            $table->index(['company_id', 'is_active'], 'maint_tasks_company_active_idx');
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign('maintenance_category_id')->references('id')->on('maintenance_categories')->nullOnDelete();
        });

        Schema::create('vehicle_service_schedules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('branch_id')->nullable();
            $table->uuid('vehicle_id');
            $table->uuid('maintenance_category_id')->nullable();
            $table->uuid('maintenance_task_id')->nullable();
            $table->string('schedule_title', 160);
            $table->string('schedule_basis', 24)->default('both'); // date | kilometres | both | first_of
            $table->unsignedInteger('interval_days')->nullable();
            $table->decimal('interval_km', 12, 1)->nullable();
            $table->unsignedInteger('lead_days')->default(7);
            $table->decimal('lead_km', 12, 1)->default('500.0');
            $table->date('last_service_date')->nullable();
            $table->decimal('last_service_odometer_km', 12, 1)->nullable();
            $table->date('next_due_date')->nullable();
            $table->decimal('next_due_odometer_km', 12, 1)->nullable();
            $table->text('service_instructions')->nullable();
            $table->json('reminder_preferences')->nullable();
            $table->string('status', 24)->default('upcoming'); // upcoming | due | overdue | completed | cancelled
            $table->date('completed_at')->nullable();
            $table->uuid('completed_by_maintenance_id')->nullable();
            $table->string('cancelled_reason', 300)->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'vehicle_id', 'status'], 'vss_co_veh_status_idx');
            $table->index(['company_id', 'next_due_date'], 'vss_co_due_date_idx');
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
            $table->foreign('vehicle_id')->references('id')->on('vehicles')->restrictOnDelete();
            $table->foreign('maintenance_category_id')->references('id')->on('maintenance_categories')->nullOnDelete();
            $table->foreign('maintenance_task_id')->references('id')->on('maintenance_task_masters')->nullOnDelete();
        });

        Schema::create('vehicle_maintenance_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('branch_id');
            $table->uuid('vehicle_id');
            $table->string('record_number', 60);
            $table->string('workflow_mode', 24)->default('quick'); // quick | preventive | corrective | breakdown | job_card
            $table->string('status', 24)->default('completed'); // reported | in_progress | awaiting_parts | completed | cancelled
            $table->string('priority', 20)->default('normal'); // low | normal | high | critical
            $table->uuid('maintenance_category_id')->nullable();
            $table->uuid('maintenance_task_id')->nullable();
            $table->uuid('service_schedule_id')->nullable();
            $table->uuid('next_service_schedule_id')->nullable();
            $table->uuid('job_card_id')->nullable();
            $table->uuid('workshop_id')->nullable();
            $table->date('reported_date');
            $table->date('maintenance_date')->nullable();
            $table->date('completed_date')->nullable();
            $table->decimal('odometer_km', 12, 1)->default('0.0');
            $table->decimal('closing_odometer_km', 12, 1)->nullable();
            $table->string('reported_by_name', 120)->nullable();
            $table->text('work_description');
            $table->text('fault_description')->nullable();
            $table->string('breakdown_location', 200)->nullable();
            $table->uuid('driver_party_id')->nullable();
            $table->uuid('trip_id')->nullable();
            $table->string('assistance_required', 200)->nullable();
            $table->decimal('downtime_hours', 8, 2)->nullable();
            $table->text('resolution_notes')->nullable();
            $table->uuid('vendor_party_id')->nullable();
            $table->string('vendor_invoice_number', 100)->nullable();
            $table->decimal('parts_cost_total', 14, 2)->default('0.00');
            $table->decimal('labour_charges', 14, 2)->default('0.00');
            $table->decimal('external_service_charges', 14, 2)->default('0.00');
            $table->decimal('other_charges', 14, 2)->default('0.00');
            $table->decimal('total_cost', 14, 2)->default('0.00');
            $table->string('expense_attribution', 32)->default('company_direct'); // company_direct | vendor_credit | driver_paid | trip_attributed
            $table->string('payment_status', 20)->default('paid'); // credit | partial | paid | n_a
            $table->decimal('paid_amount', 14, 2)->default('0.00');
            $table->uuid('payment_mode_id')->nullable();
            $table->uuid('bank_cash_account_id')->nullable();
            $table->uuid('driver_advance_entry_id')->nullable();
            $table->boolean('schedule_next_service')->default(false);
            $table->boolean('vehicle_returned_to_service')->default(true);
            $table->text('remarks')->nullable();
            $table->text('cancelled_reason')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->unsignedBigInteger('completed_by_user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'record_number', 'deleted_at'], 'vmr_co_number_unique');
            $table->index(['company_id', 'vehicle_id', 'maintenance_date'], 'vmr_co_veh_date_idx');
            $table->index(['company_id', 'status', 'workflow_mode'], 'vmr_co_status_mode_idx');
            $table->index(['company_id', 'trip_id'], 'vmr_co_trip_idx');
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->restrictOnDelete();
            $table->foreign('vehicle_id')->references('id')->on('vehicles')->restrictOnDelete();
            $table->foreign('maintenance_category_id')->references('id')->on('maintenance_categories')->nullOnDelete();
            $table->foreign('maintenance_task_id')->references('id')->on('maintenance_task_masters')->nullOnDelete();
            $table->foreign('service_schedule_id')->references('id')->on('vehicle_service_schedules')->nullOnDelete();
            $table->foreign('next_service_schedule_id')->references('id')->on('vehicle_service_schedules')->nullOnDelete();
            $table->foreign('driver_party_id')->references('id')->on('parties')->nullOnDelete();
            $table->foreign('trip_id')->references('id')->on('trips')->nullOnDelete();
            $table->foreign('vendor_party_id')->references('id')->on('parties')->nullOnDelete();
            $table->foreign('payment_mode_id')->references('id')->on('payment_modes')->nullOnDelete();
            $table->foreign('bank_cash_account_id')->references('id')->on('bank_cash_accounts')->nullOnDelete();
            $table->foreign('driver_advance_entry_id')->references('id')->on('driver_advance_entries')->nullOnDelete();
        });

        Schema::create('vehicle_maintenance_parts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('branch_id');
            $table->uuid('maintenance_record_id');
            $table->uuid('store_id');
            $table->uuid('spare_part_id');
            $table->decimal('quantity', 14, 3);
            $table->decimal('returned_qty', 14, 3)->default('0.000');
            $table->decimal('unit_cost', 16, 6);
            $table->decimal('total_cost', 14, 2);
            $table->uuid('stock_movement_id')->nullable();
            $table->string('remarks', 300)->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'maintenance_record_id'], 'vmp_co_maint_idx');
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->restrictOnDelete();
            $table->foreign('maintenance_record_id')->references('id')->on('vehicle_maintenance_records')->restrictOnDelete();
            $table->foreign('store_id')->references('id')->on('fleet_stores')->restrictOnDelete();
            $table->foreign('spare_part_id')->references('id')->on('spare_parts')->restrictOnDelete();
            $table->foreign('stock_movement_id')->references('id')->on('stock_movements')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_maintenance_parts');
        Schema::dropIfExists('vehicle_maintenance_records');
        Schema::dropIfExists('vehicle_service_schedules');
        Schema::dropIfExists('maintenance_task_masters');
        Schema::dropIfExists('maintenance_categories');
    }
};
