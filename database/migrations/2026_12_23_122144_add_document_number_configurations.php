<?php

use App\Support\Database\SoftDeleteUniqueIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_number_sequences', function (Blueprint $table) {
            $table->string('financial_year', 16)->default('')->after('branch_id');
        });

        SoftDeleteUniqueIndex::dropIndexIfExists(
            'document_number_sequences',
            'document_number_sequences_scope_unique',
            'scope_key',
        );
        SoftDeleteUniqueIndex::createNullableScopeUniqueIndex(
            'document_number_sequences',
            'document_number_sequences_scope_unique',
            ['company_id', 'document_type', 'scope_type', 'financial_year'],
            'branch_id',
        );

        Schema::create('document_number_configurations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('branch_id')->nullable();
            $table->string('document_type', 32);
            $table->string('numbering_scope', 16);
            $table->string('prefix', 32)->nullable();
            $table->string('suffix', 32)->nullable();
            $table->unsignedBigInteger('starting_number')->default(1);
            $table->unsignedTinyInteger('number_of_digits')->default(0);
            $table->string('reset_frequency', 24)->default('never');
            $table->boolean('include_financial_year')->default(false);
            $table->boolean('include_branch_code')->default(false);
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign(['company_id', 'branch_id'])
                ->references(['company_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();
        });

        SoftDeleteUniqueIndex::createNullableScopeUniqueIndex(
            'document_number_configurations',
            'document_number_configurations_scope_unique',
            ['company_id', 'document_type'],
            'branch_id',
            'configuration_scope_key',
        );

        Schema::create('document_number_configuration_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('configuration_id');
            $table->uuid('branch_id')->nullable();
            $table->string('document_type', 32);
            $table->json('previous_values')->nullable();
            $table->json('new_values');
            $table->unsignedBigInteger('previous_next_value')->nullable();
            $table->unsignedBigInteger('new_next_value')->nullable();
            $table->unsignedBigInteger('actor_user_id');
            $table->string('remark', 500);
            $table->timestamp('changed_at');
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign('configuration_id')->references('id')->on('document_number_configurations')->restrictOnDelete();
            $table->foreign('actor_user_id')->references('id')->on('users')->restrictOnDelete();
            $table->index(['company_id', 'document_type', 'changed_at'], 'dncc_company_type_changed_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_number_configuration_changes');
        SoftDeleteUniqueIndex::dropIndexIfExists(
            'document_number_configurations',
            'document_number_configurations_scope_unique',
            'configuration_scope_key',
        );
        Schema::dropIfExists('document_number_configurations');

        SoftDeleteUniqueIndex::dropIndexIfExists(
            'document_number_sequences',
            'document_number_sequences_scope_unique',
            'scope_key',
        );
        Schema::table('document_number_sequences', function (Blueprint $table) {
            $table->dropColumn('financial_year');
        });
        SoftDeleteUniqueIndex::createNullableScopeUniqueIndex(
            'document_number_sequences',
            'document_number_sequences_scope_unique',
            ['company_id', 'document_type', 'scope_type'],
            'branch_id',
        );
    }
};
