<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_templates', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('business_account_id', 64);
            $table->string('meta_template_id', 64)->nullable();
            $table->string('name', 191);
            $table->string('language', 16);
            $table->string('category', 32);
            $table->string('status', 32);
            $table->string('parameter_format', 16)->default('POSITIONAL');
            $table->string('header_format', 16)->nullable();
            $table->text('body_text');
            $table->json('components');
            $table->string('rejection_reason', 512)->nullable();
            $table->timestamp('status_changed_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['business_account_id', 'name', 'language'], 'wa_templates_account_name_lang_uniq');
            $table->index('meta_template_id', 'wa_templates_meta_id_idx');
        });

        Schema::create('whatsapp_template_mappings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('purpose', 64);
            $table->string('language', 16);
            $table->foreignUuid('whatsapp_template_id')->constrained('whatsapp_templates')->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['purpose', 'language'], 'wa_template_map_purpose_lang_uniq');
        });

        Schema::create('whatsapp_company_settings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $table->boolean('customer_messages_enabled')->default(false);
            $table->boolean('alerts_enabled')->default(false);
            $table->string('alert_phone', 20)->nullable();
            $table->json('authorized_user_ids')->nullable();
            $table->json('enabled_purposes')->nullable();
            $table->foreignId('authorized_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('authorized_at')->nullable();
            $table->timestamps();
        });

        Schema::create('whatsapp_opt_outs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('phone_hash', 64)->unique();
            $table->string('masked_phone', 32);
            $table->string('source', 32);
            $table->timestamp('opted_out_at')->nullable();
            $table->timestamp('opted_in_at')->nullable();
            $table->timestamps();
        });

        Schema::create('whatsapp_inbound_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('meta_message_id', 191)->unique();
            $table->string('phone_number_id', 64);
            $table->foreignUuid('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->foreignUuid('delivery_request_id')->nullable()->constrained('communication_delivery_requests')->nullOnDelete();
            $table->string('phone_hash', 64)->nullable();
            $table->text('sender_encrypted')->nullable();
            $table->string('message_type', 32);
            $table->text('body_encrypted')->nullable();
            $table->string('action', 32)->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();

            $table->index(['received_at'], 'wa_inbound_received_idx');
        });

        Schema::table('communication_delivery_requests', function (Blueprint $table): void {
            $table->foreignUuid('whatsapp_template_id')->nullable()->constrained('whatsapp_templates')->nullOnDelete();
            $table->foreignId('initiated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('message_category', 32)->nullable();
            $table->string('recipient_hash', 64)->nullable();
            $table->json('provider_pricing')->nullable();
            $table->boolean('is_billable')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();

            $table->index(['channel', 'created_at'], 'comm_delivery_channel_created_idx');
            $table->index(['company_id', 'recipient_hash'], 'comm_delivery_co_recipient_idx');
        });
    }

    public function down(): void
    {
        Schema::table('communication_delivery_requests', function (Blueprint $table): void {
            $table->dropIndex('comm_delivery_channel_created_idx');
            $table->dropIndex('comm_delivery_co_recipient_idx');
            $table->dropConstrainedForeignId('whatsapp_template_id');
            $table->dropConstrainedForeignId('initiated_by_user_id');
            $table->dropColumn([
                'message_category',
                'recipient_hash',
                'provider_pricing',
                'is_billable',
                'sent_at',
                'delivered_at',
                'read_at',
            ]);
        });

        Schema::dropIfExists('whatsapp_inbound_messages');
        Schema::dropIfExists('whatsapp_opt_outs');
        Schema::dropIfExists('whatsapp_company_settings');
        Schema::dropIfExists('whatsapp_template_mappings');
        Schema::dropIfExists('whatsapp_templates');
    }
};
