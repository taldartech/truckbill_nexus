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
            $table->timestampTz('archived_at')->nullable()->after('sanitized_message');
            $table->index(['archived_at', 'requested_at'], 'ulip_api_requests_archived_idx');
        });
    }

    public function down(): void
    {
        Schema::table('ulip_api_requests', function (Blueprint $table) {
            $table->dropIndex('ulip_api_requests_archived_idx');
            $table->dropColumn('archived_at');
        });
    }
};
