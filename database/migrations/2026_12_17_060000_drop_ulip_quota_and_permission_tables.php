<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Removes advanced quota / permission tables.
 * Transaction logs in ulip_api_requests are preserved for SOP retention.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('ulip_quota_reservations');
        Schema::dropIfExists('ulip_api_usage_daily');
        Schema::dropIfExists('ulip_api_limits');
        Schema::dropIfExists('ulip_api_permissions');

        Schema::table('ulip_apis', function (Blueprint $table) {
            if (Schema::hasColumn('ulip_apis', 'default_daily_limit')) {
                $table->dropColumn(['default_daily_limit', 'default_monthly_limit']);
            }
        });
    }

    public function down(): void
    {
        Schema::table('ulip_apis', function (Blueprint $table) {
            $table->unsignedInteger('default_daily_limit')->nullable();
            $table->unsignedInteger('default_monthly_limit')->nullable();
        });

        // Intentionally do not recreate dropped quota tables — they are obsolete.
    }
};
