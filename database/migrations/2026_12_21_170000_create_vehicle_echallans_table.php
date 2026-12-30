<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicle_echallans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->constrained('vehicles')->cascadeOnDelete();
            $table->string('challan_no', 64);
            $table->string('list_bucket', 16);
            $table->string('challan_status', 64)->nullable();
            $table->string('challan_date_time', 64)->nullable();
            $table->string('challan_place', 255)->nullable();
            $table->string('state_code', 16)->nullable();
            $table->string('department', 120)->nullable();
            $table->string('owner_name', 180)->nullable();
            $table->string('name_of_violator', 180)->nullable();
            $table->string('driver_name', 180)->nullable();
            $table->string('dl_no', 64)->nullable();
            $table->string('fine_imposed', 32)->nullable();
            $table->string('amount_of_fine_imposed', 32)->nullable();
            $table->string('received_amount', 32)->nullable();
            $table->string('receipt_no', 64)->nullable();
            $table->text('remark')->nullable();
            $table->string('sent_to_reg_court', 16)->nullable();
            $table->string('sent_to_virtual_court', 16)->nullable();
            $table->string('sent_to_court_on', 64)->nullable();
            $table->string('date_of_proceeding', 64)->nullable();
            $table->string('court_name', 180)->nullable();
            $table->text('court_address')->nullable();
            $table->string('rto_distric_name', 120)->nullable();
            $table->string('document_impounded', 120)->nullable();
            $table->json('offence_details')->nullable();
            $table->timestamp('last_fetched_at');
            $table->timestamps();

            $table->unique(['company_id', 'vehicle_id', 'challan_no'], 'vec_co_veh_challan_uidx');
            $table->index(['company_id', 'vehicle_id', 'list_bucket'], 'vec_co_veh_bucket_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_echallans');
    }
};
