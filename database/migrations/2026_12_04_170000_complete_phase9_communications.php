<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_communication_preferences', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('branch_id')->nullable();
            $table->string('branch_scope_key', 36);
            $table->string('event_code', 96);
            $table->string('channel', 32);
            $table->boolean('enabled')->default(true);
            $table->string('dispatch_mode', 16)->default('manual');
            $table->json('recipient_roles')->nullable();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
            $table->unique(
                ['company_id', 'branch_scope_key', 'event_code', 'channel'],
                'comp_comm_pref_uniq',
            );
            $table->index(['company_id', 'event_code', 'channel'], 'comp_comm_pref_lookup_idx');
        });

        Schema::table('communication_delivery_requests', function (Blueprint $table): void {
            $table->uuid('branch_id')->nullable()->after('company_id');
            $table->unsignedInteger('template_version')->nullable()->after('template_id');
            $table->string('rendered_subject', 255)->nullable()->after('template_version');
            $table->text('rendered_body')->nullable()->after('rendered_subject');
            $table->string('subject_type', 64)->nullable()->after('rendered_body');
            $table->string('subject_id', 36)->nullable()->after('subject_type');

            $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
            $table->index(
                ['company_id', 'subject_type', 'subject_id', 'created_at'],
                'comm_delivery_subject_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::table('communication_delivery_requests', function (Blueprint $table): void {
            $table->dropIndex('comm_delivery_subject_idx');
            $table->dropForeign(['branch_id']);
            $table->dropColumn([
                'branch_id',
                'template_version',
                'rendered_subject',
                'rendered_body',
                'subject_type',
                'subject_id',
            ]);
        });

        Schema::dropIfExists('company_communication_preferences');
    }
};
