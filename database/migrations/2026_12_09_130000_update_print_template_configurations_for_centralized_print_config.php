<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Remove branch-level overrides before dropping branch_id so (company_id, document_type) is unique.
        if (Schema::hasColumn('print_template_configurations', 'branch_id')) {
            DB::table('print_template_configurations')
                ->whereNotNull('branch_id')
                ->delete();

            Schema::table('print_template_configurations', function (Blueprint $table): void {
                $table->dropForeign(['branch_id']);
                $table->dropUnique('print_template_config_company_branch_document_unique');
                $table->dropColumn('branch_id');
            });
        }

        Schema::table('print_template_configurations', function (Blueprint $table): void {
            if (! Schema::hasColumn('print_template_configurations', 'paper_size')) {
                $table->string('paper_size', 16)->nullable()->after('template_key');
            }
            if (! Schema::hasColumn('print_template_configurations', 'orientation')) {
                $table->string('orientation', 16)->nullable()->after('paper_size');
            }
            if (! Schema::hasColumn('print_template_configurations', 'copies')) {
                $table->json('copies')->nullable()->after('orientation');
            }

            $table->unique(['company_id', 'document_type'], 'print_template_config_company_document_unique');
        });

        if (Schema::hasColumn('branches', 'bilty_print_config')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->dropColumn('bilty_print_config');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('branches', 'bilty_print_config')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->json('bilty_print_config')->nullable()->after('gst_exemption_limit');
            });
        }

        Schema::table('print_template_configurations', function (Blueprint $table): void {
            $table->dropUnique('print_template_config_company_document_unique');
            $table->dropColumn(['paper_size', 'orientation', 'copies']);
        });

        if (! Schema::hasColumn('print_template_configurations', 'branch_id')) {
            Schema::table('print_template_configurations', function (Blueprint $table): void {
                $table->uuid('branch_id')->nullable()->after('company_id');
                $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
                $table->unique(
                    ['company_id', 'branch_id', 'document_type'],
                    'print_template_config_company_branch_document_unique',
                );
            });
        }
    }
};
