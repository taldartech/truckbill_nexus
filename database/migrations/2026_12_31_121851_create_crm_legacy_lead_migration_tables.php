<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_legacy_lead_maps', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('source_application', 64);
            $table->unsignedBigInteger('legacy_lead_id');
            $table->uuid('nexus_lead_id');
            $table->timestampTz('imported_at');
            $table->timestampsTz();

            $table->unique(['source_application', 'legacy_lead_id'], 'crm_legacy_lead_maps_source_unique');
            $table->foreign('nexus_lead_id')->references('id')->on('crm_leads')->restrictOnDelete();
            $table->index('nexus_lead_id');
        });

        Schema::create('crm_legacy_lead_migration_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('mode', 16);
            $table->string('status', 16);
            $table->unsignedBigInteger('last_legacy_lead_id')->default(0);
            $table->json('counts')->nullable();
            $table->string('report_path', 500)->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();

            $table->index(['mode', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_legacy_lead_migration_runs');
        Schema::dropIfExists('crm_legacy_lead_maps');
    }
};
