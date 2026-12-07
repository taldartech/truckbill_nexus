<?php

declare(strict_types=1);

use App\Domains\Support\CrmSupportTicketBackfillService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropForeign(['company_id']);
        });

        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->uuid('company_id')->nullable()->change();
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreignUuid('crm_lead_id')->nullable()->after('branch_id')->constrained('crm_leads')->nullOnDelete();
            $table->uuid('crm_legacy_ticket_id')->nullable()->unique()->after('crm_lead_id');
        });

        Schema::table('crm_support_tickets', function (Blueprint $table): void {
            $table->timestampTz('consolidated_at')->nullable()->after('resolution_notes');
            $table->uuid('platform_ticket_id')->nullable()->unique()->after('consolidated_at');
        });

        app(CrmSupportTicketBackfillService::class)->run();
    }

    public function down(): void
    {
        Schema::table('crm_support_tickets', function (Blueprint $table): void {
            $table->dropColumn(['consolidated_at', 'platform_ticket_id']);
        });

        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropForeign(['crm_lead_id']);
            $table->dropColumn(['crm_lead_id', 'crm_legacy_ticket_id']);
        });
    }
};
