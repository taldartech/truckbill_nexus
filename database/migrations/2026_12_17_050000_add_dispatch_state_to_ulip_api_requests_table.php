<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ulip_api_requests', function (Blueprint $table) {
            $table->string('dispatch_state', 40)->default('not_dispatched')->after('was_dispatched');
            $table->timestampTz('dispatch_initiated_at')->nullable()->after('dispatched_at');
            $table->index(['dispatch_state', 'requested_at'], 'ulip_api_requests_dispatch_state_idx');
        });
    }

    public function down(): void
    {
        Schema::table('ulip_api_requests', function (Blueprint $table) {
            $table->dropIndex('ulip_api_requests_dispatch_state_idx');
            $table->dropColumn(['dispatch_state', 'dispatch_initiated_at']);
        });
    }
};
