<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_invoices', function (Blueprint $table): void {
            $table->dropForeign(['company_id']);
        });
        $this->setCompanyIdNullable(true);

        Schema::table('subscription_invoices', function (Blueprint $table): void {
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->uuid('lead_id')->nullable()->after('company_id');
            $table->string('collection_mode', 32)->default('payment_first')->after('purchase_type');
            $table->string('payment_status', 32)->default('paid')->after('collection_mode');
            $table->decimal('received_amount', 14, 2)->default(0)->after('amount');
            $table->decimal('outstanding_amount', 14, 2)->default(0)->after('received_amount');
            $table->decimal('authorized_discount_amount', 14, 2)->default(0)->after('discount_amount');
            $table->json('quote_input')->nullable()->after('pricing_snapshot');
            $table->uuid('legacy_pre_invoice_id')->nullable()->after('quote_input');
            $table->timestamp('activated_at')->nullable()->after('payment_at');
            $table->timestamp('cancelled_at')->nullable()->after('activated_at');
            $table->unsignedBigInteger('cancelled_by_user_id')->nullable()->after('cancelled_at');
            $table->text('cancellation_remark')->nullable()->after('cancelled_by_user_id');

            $table->foreign('lead_id')->references('id')->on('crm_leads')->nullOnDelete();
            $table->foreign('cancelled_by_user_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['payment_status', 'invoice_date']);
            $table->index(['collection_mode', 'status']);
            $table->index(['lead_id']);
            $table->unique('legacy_pre_invoice_id');
        });

        Schema::create('subscription_invoice_payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('subscription_invoice_id');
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

            $table->foreign('subscription_invoice_id')->references('id')->on('subscription_invoices')->restrictOnDelete();
            $table->foreign('platform_billing_profile_id', 'si_pay_billing_profile_fk')->references('id')->on('platform_billing_profiles')->restrictOnDelete();
            $table->foreign('recorded_by_user_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('verified_by_user_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['subscription_invoice_id', 'verification_status'], 'si_pay_verify_idx');
            $table->index(
                ['platform_billing_profile_id', 'payment_mode', 'transaction_reference'],
                'invoice_payments_ref_lookup',
            );
        });

        DB::table('subscription_invoices')->orderBy('id')->chunkById(100, function ($rows): void {
            foreach ($rows as $row) {
                $paid = $row->payment_intent_id !== null || $row->payment_at !== null;
                DB::table('subscription_invoices')->where('id', $row->id)->update([
                    'collection_mode' => 'payment_first',
                    'payment_status' => $paid ? 'paid' : 'unpaid',
                    'received_amount' => $paid ? $row->amount : 0,
                    'outstanding_amount' => $paid ? 0 : $row->amount,
                ]);
            }
        });

        if (Schema::hasTable('subscription_pre_invoices')) {
            $this->migratePreInvoices();
            Schema::dropIfExists('subscription_pre_invoice_payments');
            Schema::dropIfExists('subscription_pre_invoices');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_invoice_payments');

        Schema::table('subscription_invoices', function (Blueprint $table): void {
            $table->dropForeign(['lead_id']);
            $table->dropForeign(['cancelled_by_user_id']);
            $table->dropForeign(['company_id']);
            $table->dropUnique(['legacy_pre_invoice_id']);
            $table->dropIndex(['payment_status', 'invoice_date']);
            $table->dropIndex(['collection_mode', 'status']);
            $table->dropIndex(['lead_id']);
            $table->dropColumn([
                'lead_id',
                'collection_mode',
                'payment_status',
                'received_amount',
                'outstanding_amount',
                'authorized_discount_amount',
                'quote_input',
                'legacy_pre_invoice_id',
                'activated_at',
                'cancelled_at',
                'cancelled_by_user_id',
                'cancellation_remark',
            ]);
        });

        DB::table('subscription_invoices')->whereNull('company_id')->delete();
        $this->setCompanyIdNullable(false);
        Schema::table('subscription_invoices', function (Blueprint $table): void {
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
        });
    }

    private function setCompanyIdNullable(bool $nullable): void
    {
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            $nullability = $nullable ? 'DROP NOT NULL' : 'SET NOT NULL';
            DB::statement('ALTER TABLE subscription_invoices ALTER COLUMN company_id '.$nullability);

            return;
        }

        $nullability = $nullable ? 'NULL' : 'NOT NULL';
        DB::statement('ALTER TABLE subscription_invoices MODIFY company_id CHAR(36) '.$nullability);
    }

    private function migratePreInvoices(): void
    {
        $preInvoices = DB::table('subscription_pre_invoices')->orderBy('created_at')->get();
        foreach ($preInvoices as $preInvoice) {
            if ($preInvoice->final_invoice_id) {
                DB::table('subscription_invoices')->where('id', $preInvoice->final_invoice_id)->update([
                    'legacy_pre_invoice_id' => $preInvoice->id,
                    'collection_mode' => 'invoice_first',
                    'lead_id' => $preInvoice->lead_id,
                    'quote_input' => $preInvoice->quote_input,
                    'authorized_discount_amount' => $preInvoice->authorized_discount_amount,
                    'payment_status' => $preInvoice->status === 'paid'
                        ? 'paid'
                        : ($preInvoice->received_amount > 0 ? 'partially_paid' : 'unpaid'),
                    'received_amount' => $preInvoice->received_amount,
                    'outstanding_amount' => $preInvoice->outstanding_amount,
                    'activated_at' => $preInvoice->activated_at,
                ]);
                $invoiceId = $preInvoice->final_invoice_id;
            } else {
                $invoiceId = (string) Str::uuid();
                $pricing = json_decode((string) $preInvoice->pricing_snapshot, true) ?: [];
                $pricing['legacy_pre_invoice_number'] = $preInvoice->pre_invoice_number;
                $pricing['legacy_pre_invoice_id'] = $preInvoice->id;
                $gst = is_array($pricing['gst'] ?? null) ? $pricing['gst'] : [];
                $cancelled = $preInvoice->status === 'cancelled';

                DB::table('subscription_invoices')->insert([
                    'id' => $invoiceId,
                    'company_id' => $preInvoice->company_id,
                    'lead_id' => $preInvoice->lead_id,
                    'payment_intent_id' => $preInvoice->payment_intent_id,
                    'company_subscription_id' => $preInvoice->company_subscription_id,
                    'billing_profile_id' => $preInvoice->platform_billing_profile_id,
                    'status' => $cancelled ? 'cancelled' : 'pending_approval',
                    'document_type' => 'tax_invoice',
                    'financial_year' => $preInvoice->financial_year,
                    'invoice_date' => $preInvoice->pre_invoice_date,
                    'service_period_start' => $pricing['service_period_start'] ?? $preInvoice->pre_invoice_date,
                    'service_period_end' => $pricing['service_period_end'] ?? null,
                    'purchase_type' => (string) ($pricing['purchase_type'] ?? $pricing['mode'] ?? 'initial'),
                    'collection_mode' => 'invoice_first',
                    'payment_status' => match ($preInvoice->status) {
                        'paid' => 'paid',
                        'partially_paid' => 'partially_paid',
                        default => 'unpaid',
                    },
                    'sac_code' => $gst['sac_code'] ?? '998315',
                    'subtotal_amount' => $preInvoice->subtotal_amount,
                    'discount_amount' => $preInvoice->discount_amount,
                    'authorized_discount_amount' => $preInvoice->authorized_discount_amount,
                    'taxable_amount' => $preInvoice->taxable_amount,
                    'gst_rate_percent' => $preInvoice->gst_rate_percent,
                    'cgst_amount' => $preInvoice->cgst_amount,
                    'sgst_amount' => $preInvoice->sgst_amount,
                    'igst_amount' => $preInvoice->igst_amount,
                    'total_tax_amount' => $preInvoice->total_tax_amount,
                    'amount' => $preInvoice->total_amount,
                    'received_amount' => $preInvoice->received_amount,
                    'outstanding_amount' => $preInvoice->outstanding_amount,
                    'currency' => 'INR',
                    'line_items' => json_encode($pricing['line_items'] ?? []),
                    'supplier_snapshot' => $preInvoice->supplier_snapshot,
                    'customer_snapshot' => $preInvoice->customer_snapshot,
                    'pricing_snapshot' => json_encode($pricing),
                    'quote_input' => $preInvoice->quote_input,
                    'legacy_pre_invoice_id' => $preInvoice->id,
                    'email_status' => $preInvoice->email_status === 'not_sent' ? null : $preInvoice->email_status,
                    'emailed_at' => $preInvoice->emailed_at,
                    'email_failure_reason' => $preInvoice->email_failure_reason,
                    'activated_at' => $preInvoice->activated_at,
                    'cancelled_at' => $preInvoice->cancelled_at,
                    'cancelled_by_user_id' => $preInvoice->cancelled_by_user_id,
                    'cancellation_remark' => $preInvoice->cancellation_remark,
                    'created_at' => $preInvoice->created_at,
                    'updated_at' => $preInvoice->updated_at,
                ]);
            }

            if (! Schema::hasTable('subscription_pre_invoice_payments')) {
                continue;
            }

            $payments = DB::table('subscription_pre_invoice_payments')
                ->where('pre_invoice_id', $preInvoice->id)
                ->get();
            foreach ($payments as $payment) {
                DB::table('subscription_invoice_payments')->insert([
                    'id' => $payment->id,
                    'subscription_invoice_id' => $invoiceId,
                    'payment_mode' => $payment->payment_mode,
                    'payment_date' => $payment->payment_date,
                    'amount' => $payment->amount,
                    'platform_billing_profile_id' => $payment->platform_billing_profile_id,
                    'transaction_reference' => $payment->transaction_reference,
                    'cheque_number' => $payment->cheque_number,
                    'cheque_cleared_on' => $payment->cheque_cleared_on,
                    'proof_stored_file_id' => $payment->proof_stored_file_id,
                    'remarks' => $payment->remarks,
                    'verification_status' => $payment->verification_status,
                    'recorded_by_user_id' => $payment->recorded_by_user_id,
                    'verified_by_user_id' => $payment->verified_by_user_id,
                    'verified_at' => $payment->verified_at,
                    'rejection_reason' => $payment->rejection_reason,
                    'created_at' => $payment->created_at,
                    'updated_at' => $payment->updated_at,
                ]);
            }
        }
    }
};
