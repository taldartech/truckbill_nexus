<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicle_document_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('code', 64);
            $table->string('name', 120);
            $table->boolean('is_expiry_applicable')->default(true);
            $table->boolean('is_expiry_required')->default(true);
            $table->boolean('is_number_required')->default(false);
            $table->boolean('is_attachment_required')->default(false);
            $table->json('reminder_days')->nullable();
            $table->string('compliance_policy', 24)->default('warn');
            $table->boolean('is_system_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'is_active'], 'vdt_co_active_idx');
            $table->index(['company_id', 'code'], 'vdt_co_code_idx');
        });

        Schema::create('vehicle_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignUuid('vehicle_id')->constrained('vehicles')->cascadeOnDelete();
            $table->foreignUuid('vehicle_document_type_id')->constrained('vehicle_document_types')->restrictOnDelete();
            $table->string('document_number', 64)->nullable();
            $table->string('issuing_authority', 150)->nullable();
            $table->date('issue_date')->nullable();
            $table->date('effective_date')->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('document_amount', 14, 2)->nullable();
            $table->foreignUuid('vendor_party_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->string('payment_status', 24)->default('na');
            $table->string('payment_mode', 32)->nullable();
            $table->foreignUuid('bank_cash_account_id')->nullable()->constrained('bank_cash_accounts')->nullOnDelete();
            $table->decimal('paid_amount', 14, 2)->default(0);
            $table->foreignUuid('document_attachment_id')->nullable()->constrained('document_attachments')->nullOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->uuid('root_document_id')->nullable();
            $table->uuid('previous_document_id')->nullable();
            $table->boolean('is_current')->default(true);
            $table->boolean('is_renewal_pending')->default(false);
            $table->timestamp('superseded_at')->nullable();
            $table->json('reminder_days_override')->nullable();
            $table->text('remarks')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'vehicle_id', 'is_current'], 'vd_co_veh_current_idx');
            $table->index(['company_id', 'vehicle_document_type_id', 'is_current'], 'vd_co_type_current_idx');
            $table->index(['company_id', 'is_current', 'expiry_date'], 'vd_co_current_expiry_idx');
            $table->index(['root_document_id', 'version'], 'vd_root_version_idx');
        });

        Schema::table('vehicle_documents', function (Blueprint $table) {
            $table->foreign('root_document_id')
                ->references('id')
                ->on('vehicle_documents')
                ->nullOnDelete();
            $table->foreign('previous_document_id')
                ->references('id')
                ->on('vehicle_documents')
                ->nullOnDelete();
        });

        Schema::create('vehicle_document_reminder_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('vehicle_document_id')->constrained('vehicle_documents')->cascadeOnDelete();
            $table->integer('lead_days');
            $table->date('scheduled_for_date');
            $table->string('channel', 32)->default('in_app');
            $table->string('recipient_key', 120)->default('company_default');
            $table->timestamp('sent_at');
            $table->timestamps();

            $table->unique(
                ['vehicle_document_id', 'lead_days', 'scheduled_for_date'],
                'veh_doc_reminder_dedupe_unique',
            );
            $table->index(['company_id', 'scheduled_for_date'], 'vdrl_co_sched_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_document_reminder_logs');
        Schema::dropIfExists('vehicle_documents');
        Schema::dropIfExists('vehicle_document_types');
    }
};
