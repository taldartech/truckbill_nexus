<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_pre_invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('pre_invoice_number', 40)->unique();
            $table->string('financial_year', 16);
            $table->date('pre_invoice_date');
            $table->date('valid_until')->nullable();
            $table->string('status', 32);
            $table->string('email_status', 32)->default('not_sent');
            $table->timestamp('emailed_at')->nullable();
            $table->string('email_failure_reason')->nullable();
            $table->uuid('company_id')->nullable();
            $table->uuid('lead_id')->nullable();
            $table->string('customer_name');
            $table->text('billing_address')->nullable();
            $table->string('gstin', 20)->nullable();
            $table->string('email')->nullable();
            $table->string('contact_number', 32)->nullable();
            $table->uuid('state_id')->nullable();
            $table->json('quote_input');
            $table->json('pricing_snapshot')->nullable();
            $table->json('customer_snapshot')->nullable();
            $table->json('supplier_snapshot')->nullable();
            $table->string('billing_period', 40)->nullable();
            $table->string('plan_summary')->nullable();
            $table->decimal('subtotal_amount', 14, 2)->default(0);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('authorized_discount_amount', 14, 2)->default(0);
            $table->decimal('taxable_amount', 14, 2)->default(0);
            $table->decimal('gst_rate_percent', 8, 2)->default(0);
            $table->decimal('cgst_amount', 14, 2)->default(0);
            $table->decimal('sgst_amount', 14, 2)->default(0);
            $table->decimal('igst_amount', 14, 2)->default(0);
            $table->decimal('total_tax_amount', 14, 2)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->decimal('received_amount', 14, 2)->default(0);
            $table->decimal('outstanding_amount', 14, 2)->default(0);
            $table->uuid('platform_billing_profile_id')->nullable();
            $table->text('terms')->nullable();
            $table->text('remarks')->nullable();
            $table->uuid('company_subscription_id')->nullable();
            $table->uuid('payment_intent_id')->nullable();
            $table->uuid('final_invoice_id')->nullable();
            $table->unsignedBigInteger('created_by_user_id');
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->unsignedBigInteger('cancelled_by_user_id')->nullable();
            $table->text('cancellation_remark')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->nullOnDelete();
            $table->foreign('lead_id')->references('id')->on('crm_leads')->nullOnDelete();
            $table->foreign('platform_billing_profile_id')->references('id')->on('platform_billing_profiles')->nullOnDelete();
            $table->foreign('company_subscription_id')->references('id')->on('company_subscriptions')->nullOnDelete();
            $table->foreign('payment_intent_id')->references('id')->on('payment_intents')->nullOnDelete();
            $table->foreign('final_invoice_id')->references('id')->on('subscription_invoices')->nullOnDelete();
            $table->foreign('created_by_user_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('updated_by_user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('cancelled_by_user_id')->references('id')->on('users')->nullOnDelete();

            $table->index(['status', 'pre_invoice_date']);
            $table->index(['company_id', 'status']);
            $table->index(['lead_id', 'status']);
            $table->index(['financial_year', 'pre_invoice_number'], 'spi_fy_number_idx');
        });

        Schema::create('subscription_pre_invoice_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('pre_invoice_id');
            $table->string('payment_mode', 40);
            $table->date('payment_date');
            $table->decimal('amount', 14, 2);
            $table->uuid('platform_billing_profile_id');
            $table->string('transaction_reference')->nullable();
            $table->string('cheque_number')->nullable();
            $table->date('cheque_cleared_on')->nullable();
            $table->uuid('proof_stored_file_id')->nullable();
            $table->text('remarks')->nullable();
            $table->string('verification_status', 40)->default('pending_verification');
            $table->unsignedBigInteger('recorded_by_user_id');
            $table->unsignedBigInteger('verified_by_user_id')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('rejection_reason')->nullable();
            $table->timestamps();

            $table->foreign('pre_invoice_id')->references('id')->on('subscription_pre_invoices')->restrictOnDelete();
            $table->foreign('platform_billing_profile_id', 'spi_pay_billing_profile_fk')->references('id')->on('platform_billing_profiles')->restrictOnDelete();
            $table->foreign('recorded_by_user_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('verified_by_user_id')->references('id')->on('users')->nullOnDelete();

            $table->index(['pre_invoice_id', 'verification_status'], 'spi_pay_verify_idx');
            $table->index(
                ['platform_billing_profile_id', 'payment_mode', 'transaction_reference'],
                'pre_invoice_payments_ref_lookup',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_pre_invoice_payments');
        Schema::dropIfExists('subscription_pre_invoices');
    }
};
