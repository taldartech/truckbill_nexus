<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_stationery_layouts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->string('document_type', 64);
            $table->string('name', 160);
            $table->string('printing_mode', 32)->default('data_only');
            $table->string('paper_size', 32)->nullable();
            $table->decimal('paper_width_mm', 8, 3);
            $table->decimal('paper_height_mm', 8, 3);
            $table->string('orientation', 16)->default('portrait');
            $table->unsignedTinyInteger('copies_per_sheet')->default(1);
            $table->jsonb('layout_json');
            $table->unsignedInteger('schema_version')->default(1);
            $table->uuid('reference_background_file_id')->nullable();
            $table->decimal('reference_opacity', 4, 3)->default(0.350);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('delete_remark')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('reference_background_file_id')->references('id')->on('stored_files')->nullOnDelete();
            $table->index(['company_id', 'document_type', 'is_active'], 'pl_stationery_layouts_company_doc_active_idx');
            $table->index(['company_id', 'name'], 'pl_stationery_layouts_company_name_idx');
        });

        Schema::create('print_stationery_layout_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('branch_id')->nullable();
            $table->string('document_type', 64);
            $table->uuid('print_stationery_layout_id');
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
            $table->foreign('print_stationery_layout_id', 'pl_stationery_assign_layout_fk')
                ->references('id')
                ->on('print_stationery_layouts')
                ->cascadeOnDelete();
            $table->unique(
                ['company_id', 'branch_id', 'document_type'],
                'pl_stationery_assign_company_branch_doc_unique',
            );
            $table->index(['company_id', 'document_type', 'is_default'], 'pl_stationery_assign_default_idx');
        });

        Schema::create('print_calibration_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->string('name', 120);
            $table->string('printer_label', 160)->nullable();
            $table->decimal('offset_x_mm', 8, 3)->default(0);
            $table->decimal('offset_y_mm', 8, 3)->default(0);
            $table->decimal('scale_x', 8, 5)->default(1);
            $table->decimal('scale_y', 8, 5)->default(1);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->index(['company_id', 'is_active'], 'pl_calibration_company_active_idx');
            $table->unique(['company_id', 'name'], 'pl_calibration_company_name_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_calibration_profiles');
        Schema::dropIfExists('print_stationery_layout_assignments');
        Schema::dropIfExists('print_stationery_layouts');
    }
};
