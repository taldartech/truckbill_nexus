<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $table): void {
            $table->string('operational_status', 32)->default('available')->after('is_active');
            $table->decimal('current_odometer_km', 12, 1)->nullable()->after('operational_status');
            $table->timestampTz('odometer_updated_at')->nullable()->after('current_odometer_km');
            $table->unsignedSmallInteger('battery_slot_count')->default(1)->after('odometer_updated_at');

            $table->index(['company_id', 'operational_status'], 'vehicles_company_operational_status_idx');
        });

        Schema::create('vehicle_odometer_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignUuid('vehicle_id')->constrained('vehicles')->restrictOnDelete();
            $table->string('event_type', 48);
            $table->decimal('previous_odometer_km', 12, 1)->nullable();
            $table->decimal('odometer_km', 12, 1);
            $table->decimal('delta_km', 12, 1)->nullable();
            $table->boolean('is_meter_correction')->default(false);
            $table->string('source_type', 191)->nullable();
            $table->uuid('source_id')->nullable();
            $table->timestampTz('recorded_at');
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('remark', 1000)->nullable();
            $table->timestamps();

            $table->index(['company_id', 'vehicle_id', 'recorded_at'], 'vol_company_vehicle_recorded_idx');
            $table->index(['source_type', 'source_id'], 'vol_source_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_odometer_logs');

        Schema::table('vehicles', function (Blueprint $table): void {
            $table->dropIndex('vehicles_company_operational_status_idx');
            $table->dropColumn([
                'operational_status',
                'current_odometer_km',
                'odometer_updated_at',
                'battery_slot_count',
            ]);
        });
    }
};
