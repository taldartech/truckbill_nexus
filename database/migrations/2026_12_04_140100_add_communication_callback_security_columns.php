<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('communication_delivery_requests', function (Blueprint $table): void {
            $table->string('provider_key', 64)->nullable()->after('channel');
            $table->string('provider_account_ref', 191)->nullable()->after('provider_key');
            $table->index(['provider_key', 'status'], 'comm_delivery_req_prov_st_idx');
        });

        Schema::table('communication_delivery_attempts', function (Blueprint $table): void {
            $table->string('provider_key', 64)->nullable()->after('status');
            $table->string('provider_account_ref', 191)->nullable()->after('provider_key');
            $table->index(['provider_key', 'provider_reference'], 'comm_delivery_att_prov_ref_idx');
        });

        Schema::create('communication_webhook_receipts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('provider_key', 64);
            $table->string('provider_account_ref', 191)->nullable();
            $table->string('provider_event_id', 191);
            $table->string('provider_reference', 191)->nullable();
            $table->uuid('delivery_request_id')->nullable();
            $table->uuid('company_id')->nullable();
            $table->string('signature_status', 32);
            $table->string('processing_status', 32);
            $table->string('reported_status', 64)->nullable();
            $table->timestamp('event_timestamp')->nullable();
            $table->string('payload_hash', 64);
            $table->json('payload')->nullable();
            $table->string('rejection_reason', 512)->nullable();
            // MySQL: NOT NULL TIMESTAMP without DEFAULT fails (1067) when another
            // TIMESTAMP exists on the table or explicit_defaults_for_timestamp=ON.
            // PostgreSQL accepts bare timestamp; useCurrent() is portable for both.
            $table->timestamp('received_at')->useCurrent();
            $table->timestamps();

            $table->foreign('delivery_request_id')->references('id')->on('communication_delivery_requests')->nullOnDelete();
            $table->foreign('company_id')->references('id')->on('companies')->nullOnDelete();
            $table->unique(['provider_key', 'provider_event_id'], 'comm_webhook_prov_evt_uniq');
            $table->index(['provider_key', 'provider_reference'], 'comm_webhook_prov_ref_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('communication_webhook_receipts');

        Schema::table('communication_delivery_attempts', function (Blueprint $table): void {
            $table->dropIndex('comm_delivery_att_prov_ref_idx');
            $table->dropColumn(['provider_key', 'provider_account_ref']);
        });

        Schema::table('communication_delivery_requests', function (Blueprint $table): void {
            $table->dropIndex('comm_delivery_req_prov_st_idx');
            $table->dropColumn(['provider_key', 'provider_account_ref']);
        });
    }
};
