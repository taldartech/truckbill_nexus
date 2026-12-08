<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->timestamp('sla_paused_at')->nullable()->after('resolution_due_at');
            $table->unsignedInteger('sla_waiting_seconds')->default(0)->after('sla_paused_at');
        });

        Schema::create('support_ticket_sla_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            $table->string('event_type', 64);
            $table->timestamp('occurred_at');
            $table->json('payload')->nullable();
            $table->string('idempotency_key', 160)->nullable();
            $table->timestamps();

            $table->unique('idempotency_key');
            $table->index(['ticket_id', 'event_type', 'occurred_at']);
            $table->index(['event_type', 'occurred_at']);
        });

        Schema::table('support_ticket_attachments', function (Blueprint $table): void {
            $table->index(['ticket_id', 'message_id']);
        });
    }

    public function down(): void
    {
        Schema::table('support_ticket_attachments', function (Blueprint $table): void {
            $table->dropIndex(['ticket_id', 'message_id']);
        });

        Schema::dropIfExists('support_ticket_sla_events');

        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropColumn(['sla_paused_at', 'sla_waiting_seconds']);
        });
    }
};
