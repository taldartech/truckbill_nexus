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
            $table->timestamp('last_activity_at')->nullable()->after('escalated_at');
            $table->timestamp('last_customer_reply_at')->nullable()->after('last_activity_at');
            $table->timestamp('last_support_reply_at')->nullable()->after('last_customer_reply_at');
            $table->timestamp('internal_last_activity_at')->nullable()->after('last_support_reply_at');
            $table->timestamp('customer_unread_since')->nullable()->after('internal_last_activity_at');
            $table->timestamp('internal_unread_since')->nullable()->after('customer_unread_since');
            $table->text('resolution_summary')->nullable()->after('description');
            $table->foreignId('resolved_by_user_id')->nullable()->after('resolved_at')->constrained('users')->nullOnDelete();

            $table->index(['company_id', 'last_activity_at']);
        });

        Schema::create('support_ticket_resolution_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            $table->text('summary');
            $table->foreignId('resolved_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('resolved_at');
            $table->foreignId('reopened_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reopened_at')->nullable();
            $table->timestamps();

            $table->index(['ticket_id', 'resolved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_ticket_resolution_events');

        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropForeign(['resolved_by_user_id']);
            $table->dropColumn([
                'last_activity_at',
                'last_customer_reply_at',
                'last_support_reply_at',
                'internal_last_activity_at',
                'customer_unread_since',
                'internal_unread_since',
                'resolution_summary',
                'resolved_by_user_id',
            ]);
        });
    }
};
