<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('direct_payment_receipts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('payment_intent_id')->unique();
            $table->uuid('company_id');
            $table->uuid('lead_id')->nullable();
            $table->uuid('platform_billing_profile_id');
            $table->string('payment_mode', 40);
            $table->date('payment_date');
            $table->decimal('amount_received', 14, 2);
            $table->decimal('allocated_amount', 14, 2)->default(0);
            $table->decimal('unallocated_amount', 14, 2)->default(0);
            $table->string('transaction_reference')->nullable();
            $table->string('cheque_number')->nullable();
            $table->date('cheque_cleared_on')->nullable();
            $table->string('payer_name')->nullable();
            $table->uuid('proof_stored_file_id')->nullable();
            $table->text('remark');
            $table->string('verification_status', 40)->default('recorded');
            // recorded|pending_verification|verified|rejected|cancelled|applied
            $table->unsignedBigInteger('recorded_by_user_id');
            $table->unsignedBigInteger('verified_by_user_id')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->string('rejection_reason')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->foreign('payment_intent_id')->references('id')->on('payment_intents')->restrictOnDelete();
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign('lead_id')->references('id')->on('crm_leads')->nullOnDelete();
            $table->foreign('platform_billing_profile_id')->references('id')->on('platform_billing_profiles')->restrictOnDelete();
            $table->foreign('recorded_by_user_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('verified_by_user_id')->references('id')->on('users')->nullOnDelete();

            $table->index(['company_id', 'verification_status']);
            $table->index(['payment_mode', 'payment_date']);
            $table->index(
                ['platform_billing_profile_id', 'payment_mode', 'transaction_reference'],
                'direct_payment_receipts_ref_lookup'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('direct_payment_receipts');
    }
};
