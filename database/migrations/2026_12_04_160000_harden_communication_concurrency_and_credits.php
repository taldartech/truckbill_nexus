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
            $table->string('execution_token', 36)->nullable()->after('status');
            $table->timestamp('processing_started_at')->nullable()->after('execution_token');
            $table->unsignedSmallInteger('attempt_count')->default(0)->after('processing_started_at');
            $table->unsignedSmallInteger('max_attempts')->default(3)->after('attempt_count');
            $table->timestamp('next_retry_at')->nullable()->after('max_attempts');
            $table->string('last_error_code', 64)->nullable()->after('next_retry_at');
            $table->string('last_error_message', 512)->nullable()->after('last_error_code');
            $table->boolean('is_transient_failure')->default(false)->after('last_error_message');
            $table->bigInteger('credit_micros')->default(0)->after('is_transient_failure');
            $table->string('credit_state', 32)->default('none')->after('credit_micros');

            $table->index(['status', 'next_retry_at'], 'comm_delivery_retry_idx');
            $table->index(['status', 'processing_started_at'], 'comm_delivery_stale_idx');
        });

        Schema::table('communication_delivery_attempts', function (Blueprint $table): void {
            $table->string('error_code', 64)->nullable()->after('provider_response');
            $table->boolean('is_transient')->default(false)->after('error_code');
            $table->string('idempotency_key', 96)->nullable()->after('is_transient');

            $table->unique(['delivery_request_id', 'attempt_number'], 'comm_delivery_att_req_num_uniq');
        });

        Schema::table('communication_credit_ledger_entries', function (Blueprint $table): void {
            $table->string('settlement_key', 128)->nullable()->after('remark');
            $table->unique('settlement_key', 'comm_credit_settlement_uniq');
        });
    }

    public function down(): void
    {
        Schema::table('communication_credit_ledger_entries', function (Blueprint $table): void {
            $table->dropUnique('comm_credit_settlement_uniq');
            $table->dropColumn('settlement_key');
        });

        Schema::table('communication_delivery_attempts', function (Blueprint $table): void {
            $table->dropUnique('comm_delivery_att_req_num_uniq');
            $table->dropColumn(['error_code', 'is_transient', 'idempotency_key']);
        });

        Schema::table('communication_delivery_requests', function (Blueprint $table): void {
            $table->dropIndex('comm_delivery_retry_idx');
            $table->dropIndex('comm_delivery_stale_idx');
            $table->dropColumn([
                'execution_token',
                'processing_started_at',
                'attempt_count',
                'max_attempts',
                'next_retry_at',
                'last_error_code',
                'last_error_message',
                'is_transient_failure',
                'credit_micros',
                'credit_state',
            ]);
        });
    }
};
