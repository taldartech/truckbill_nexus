<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicle_fastags', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->constrained('vehicles')->cascadeOnDelete();
            $table->string('tag_id', 25);
            $table->string('registration_number', 20);
            $table->string('vehicle_class', 32)->nullable();
            $table->string('tag_status', 16)->nullable();
            $table->string('exception_code', 16)->nullable();
            $table->string('bank_id', 32)->nullable();
            $table->date('issued_on')->nullable();
            $table->boolean('is_commercial')->nullable();
            $table->boolean('is_selected')->default(false);
            $table->timestampTz('last_fetched_at');
            $table->timestamps();

            $table->unique(['company_id', 'vehicle_id', 'tag_id'], 'vft_co_veh_tag_uidx');
        });

        Schema::table('vehicles', function (Blueprint $table) {
            $table->string('toll_category', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropColumn('toll_category');
        });

        Schema::dropIfExists('vehicle_fastags');
    }
};
