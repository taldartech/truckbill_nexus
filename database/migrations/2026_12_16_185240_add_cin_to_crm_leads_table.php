<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_leads', function (Blueprint $table): void {
            $table->string('cin', 21)->nullable()->after('company_name');
            $table->index('cin', 'crm_leads_cin_idx');
        });

        DB::statement(
            'CREATE UNIQUE INDEX crm_leads_cin_active_unique ON crm_leads (lower(cin)) WHERE deleted_at IS NULL AND cin IS NOT NULL',
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS crm_leads_cin_active_unique');

        Schema::table('crm_leads', function (Blueprint $table): void {
            $table->dropIndex('crm_leads_cin_idx');
            $table->dropColumn('cin');
        });
    }
};
