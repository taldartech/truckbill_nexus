<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive enrichment of append-only audit_entries (ADR-003).
 * Does not replace the existing table or mutate historical rows beyond nullable columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_entries', function (Blueprint $table) {
            $table->string('module', 64)->nullable()->after('subject_id');
            $table->string('submodule', 64)->nullable()->after('module');
            $table->string('record_number', 120)->nullable()->after('submodule');
            $table->string('actor_label', 191)->nullable()->after('actor_id');
            $table->string('actor_role_snapshot', 191)->nullable()->after('actor_label');

            $table->index(['module', 'created_at'], 'audit_entries_module_created_at_index');
            $table->index(['action', 'created_at'], 'audit_entries_action_created_at_index');
            $table->index(['actor_type', 'actor_id', 'created_at'], 'audit_entries_actor_created_at_index');
            $table->index('record_number', 'audit_entries_record_number_index');
        });
    }

    public function down(): void
    {
        Schema::table('audit_entries', function (Blueprint $table) {
            $table->dropIndex('audit_entries_module_created_at_index');
            $table->dropIndex('audit_entries_action_created_at_index');
            $table->dropIndex('audit_entries_actor_created_at_index');
            $table->dropIndex('audit_entries_record_number_index');

            $table->dropColumn([
                'module',
                'submodule',
                'record_number',
                'actor_label',
                'actor_role_snapshot',
            ]);
        });
    }
};
