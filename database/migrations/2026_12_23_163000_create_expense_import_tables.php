<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_import_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('branch_id');
            $table->string('kind', 32);
            $table->string('status', 32);
            $table->string('original_filename', 255);
            $table->string('stored_path', 500);
            $table->string('content_hash', 64);
            $table->unsignedInteger('header_row')->nullable();
            $table->json('column_map')->nullable();
            $table->string('date_format', 32)->default('auto');
            $table->json('defaults')->nullable();
            $table->unsignedInteger('total_records')->default(0);
            $table->unsignedInteger('valid_records')->default(0);
            $table->unsignedInteger('invalid_records')->default(0);
            $table->unsignedInteger('duplicate_records')->default(0);
            $table->unsignedInteger('unmatched_records')->default(0);
            $table->unsignedInteger('imported_records')->default(0);
            $table->unsignedInteger('failed_records')->default(0);
            $table->unsignedInteger('skipped_records')->default(0);
            $table->decimal('total_amount', 18, 2)->default(0);
            $table->decimal('imported_amount', 18, 2)->default(0);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign(['company_id', 'branch_id'], 'expense_import_batches_company_branch_fk')
                ->references(['company_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();
            $table->unique(['company_id', 'id']);
            $table->index(['company_id', 'branch_id', 'created_at']);
        });

        Schema::create('expense_import_rows', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('expense_import_batch_id');
            $table->unsignedInteger('row_number');
            $table->string('status', 32);
            $table->boolean('selected')->default(false);
            $table->json('source')->nullable();
            $table->json('payload')->nullable();
            $table->json('errors')->nullable();
            $table->string('fingerprint', 64)->nullable();
            $table->uuid('vehicle_id')->nullable();
            $table->uuid('trip_id')->nullable();
            $table->uuid('created_expense_id')->nullable();
            $table->string('created_expense_type', 64)->nullable();
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign(['company_id', 'expense_import_batch_id'], 'expense_import_rows_company_batch_fk')
                ->references(['company_id', 'id'])
                ->on('expense_import_batches')
                ->cascadeOnDelete();
            $table->unique(['expense_import_batch_id', 'row_number']);
            $table->index(['expense_import_batch_id', 'status']);
        });

        Schema::create('expense_import_fingerprints', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->string('fingerprint', 64);
            $table->string('kind', 32);
            $table->uuid('expense_id');
            $table->string('expense_type', 64);
            $table->uuid('expense_import_batch_id')->nullable();
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->unique(['company_id', 'fingerprint'], 'expense_import_fingerprints_unique');
            $table->index('expense_id', 'expense_import_fingerprints_expense_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_import_fingerprints');
        Schema::dropIfExists('expense_import_rows');
        Schema::dropIfExists('expense_import_batches');
    }
};
