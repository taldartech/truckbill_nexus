<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reconstructs Enquiry workflow for Broker quotation requests, manual revisions,
 * negotiated transporter finalization, pending booking details collection, and
 * atomic combined Bilty + Lorry Hire creation (ADR-016).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enquiries', function (Blueprint $table): void {
            $table->text('special_requirements')->nullable()->after('instructions');
            $table->json('booking_details')->nullable()->after('pending_master_resolution');
            $table->timestampTz('pending_details_requested_at')->nullable()->after('booking_details');

            $table->index(['company_id', 'enquiry_date'], 'enquiries_co_date_idx');
            $table->index(['company_id', 'source'], 'enquiries_co_source_idx');
        });

        Schema::table('enquiry_quotations', function (Blueprint $table): void {
            $table->date('quotation_date')->nullable()->after('transporter_party_id');
            $table->string('rate_semantics', 32)->nullable()->after('rate_basis');
            $table->decimal('agreed_freight', 18, 2)->nullable()->after('quoted_freight');
            $table->string('source', 32)->default('direct_manual')->after('selection_status');
            $table->timestampTz('finalized_at')->nullable()->after('source');
            $table->foreignId('finalized_by_user_id')
                ->nullable()
                ->after('finalized_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->unsignedInteger('revision_count')->default(0)->after('finalized_by_user_id');
        });

        Schema::create('enquiry_quotation_revisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('enquiry_id');
            $table->uuid('quotation_id');
            $table->unsignedInteger('revision_number');
            $table->json('previous_snapshot');
            $table->json('new_snapshot');
            $table->text('remark');
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('revised_at');
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign(['company_id', 'enquiry_id'], 'eqrev_company_enquiry_fk')
                ->references(['company_id', 'id'])
                ->on('enquiries')
                ->restrictOnDelete();
            $table->foreign(['company_id', 'quotation_id'], 'eqrev_company_quotation_fk')
                ->references(['company_id', 'id'])
                ->on('enquiry_quotations')
                ->restrictOnDelete();
            $table->index(['company_id', 'quotation_id', 'revision_number'], 'eqrev_co_quot_rev_idx');
        });

        Schema::create('enquiry_communication_links', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('enquiry_id');
            $table->string('request_kind', 32);
            $table->uuid('broadcast_request_id')->nullable();
            $table->uuid('transporter_party_id');
            $table->string('channel', 32);
            $table->uuid('communication_delivery_request_id')->nullable();
            $table->json('requested_fields')->nullable();
            $table->text('message_preview')->nullable();
            $table->uuid('parent_link_id')->nullable();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('requested_at');
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign(['company_id', 'enquiry_id'], 'ecl_company_enquiry_fk')
                ->references(['company_id', 'id'])
                ->on('enquiries')
                ->restrictOnDelete();
            $table->foreign(['company_id', 'broadcast_request_id'], 'ecl_company_broadcast_fk')
                ->references(['company_id', 'id'])
                ->on('enquiry_quotation_broadcast_requests')
                ->restrictOnDelete();
            $table->foreign(['company_id', 'transporter_party_id'], 'ecl_company_transporter_fk')
                ->references(['company_id', 'id'])
                ->on('parties')
                ->restrictOnDelete();
            $table->foreign('communication_delivery_request_id', 'ecl_delivery_req_fk')
                ->references('id')
                ->on('communication_delivery_requests')
                ->nullOnDelete();
            $table->index(['company_id', 'enquiry_id', 'request_kind', 'requested_at'], 'ecl_co_enq_kind_req_idx');
            $table->index(['company_id', 'transporter_party_id', 'requested_at'], 'ecl_co_tr_req_idx');
        });

        Schema::table('enquiry_conversions', function (Blueprint $table): void {
            $table->string('workflow_context', 32)->nullable()->after('enquiry_id');
            $table->uuid('finalized_quotation_id')->nullable()->after('workflow_context');

            $table->foreign(['company_id', 'finalized_quotation_id'], 'ec_company_quotation_fk')
                ->references(['company_id', 'id'])
                ->on('enquiry_quotations')
                ->restrictOnDelete();
        });

        Schema::table('enquiry_conversion_lorry_receipts', function (Blueprint $table): void {
            $table->uuid('lorry_hire_id')->nullable()->after('lorry_receipt_id');

            $table->foreign(['company_id', 'lorry_hire_id'], 'eclr_company_lorry_hire_fk')
                ->references(['company_id', 'id'])
                ->on('lorry_hires')
                ->restrictOnDelete();
            $table->unique(['lorry_hire_id'], 'eclr_lorry_hire_unique');
        });
    }

    public function down(): void
    {
        Schema::table('enquiry_conversion_lorry_receipts', function (Blueprint $table): void {
            $table->dropForeign('eclr_company_lorry_hire_fk');
            $table->dropUnique('eclr_lorry_hire_unique');
            $table->dropColumn('lorry_hire_id');
        });

        Schema::table('enquiry_conversions', function (Blueprint $table): void {
            $table->dropForeign('ec_company_quotation_fk');
            $table->dropColumn(['workflow_context', 'finalized_quotation_id']);
        });

        Schema::dropIfExists('enquiry_communication_links');
        Schema::dropIfExists('enquiry_quotation_revisions');

        Schema::table('enquiry_quotations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('finalized_by_user_id');
            $table->dropColumn([
                'quotation_date',
                'rate_semantics',
                'agreed_freight',
                'source',
                'finalized_at',
                'revision_count',
            ]);
        });

        Schema::table('enquiries', function (Blueprint $table): void {
            $table->dropIndex('enquiries_co_date_idx');
            $table->dropIndex('enquiries_co_source_idx');
            $table->dropColumn([
                'special_requirements',
                'booking_details',
                'pending_details_requested_at',
            ]);
        });
    }
};
