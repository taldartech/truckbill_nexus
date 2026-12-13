<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds layout fields used by centralized print configuration.
 *
 * Branch overrides stay: print_template_configurations.branch_id and
 * branches.bilty_print_config are preserved. Existing rows are not deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('print_template_configurations', 'branch_id')) {
            Schema::table('print_template_configurations', function (Blueprint $table): void {
                $table->uuid('branch_id')->nullable()->after('company_id');
                $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
            });
        }

        if (! $this->hasIndex('print_template_configurations', 'print_template_config_company_branch_document_unique')) {
            Schema::table('print_template_configurations', function (Blueprint $table): void {
                $table->unique(
                    ['company_id', 'branch_id', 'document_type'],
                    'print_template_config_company_branch_document_unique',
                );
            });
        }

        if ($this->hasIndex('print_template_configurations', 'print_template_config_company_document_unique')) {
            Schema::table('print_template_configurations', function (Blueprint $table): void {
                $table->dropUnique('print_template_config_company_document_unique');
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
        });

        if (Schema::getConnection()->getDriverName() === 'pgsql'
            && ! $this->hasIndex('print_template_configurations', 'print_template_config_company_scope_unique')) {
            DB::statement(
                'CREATE UNIQUE INDEX print_template_config_company_scope_unique ON print_template_configurations (company_id, document_type) WHERE branch_id IS NULL',
            );
        }

        if (! Schema::hasColumn('branches', 'bilty_print_config')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->json('bilty_print_config')->nullable()->after('gst_exemption_limit');
            });
        }
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'pgsql'
            && $this->hasIndex('print_template_configurations', 'print_template_config_company_scope_unique')) {
            Schema::table('print_template_configurations', function (Blueprint $table): void {
                $table->dropIndex('print_template_config_company_scope_unique');
            });
        }

        Schema::table('print_template_configurations', function (Blueprint $table): void {
            if (Schema::hasColumn('print_template_configurations', 'copies')) {
                $table->dropColumn('copies');
            }
            if (Schema::hasColumn('print_template_configurations', 'orientation')) {
                $table->dropColumn('orientation');
            }
            if (Schema::hasColumn('print_template_configurations', 'paper_size')) {
                $table->dropColumn('paper_size');
            }
        });
    }

    private function hasIndex(string $table, string $name): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['name'] ?? '') === $name) {
                return true;
            }
        }

        return false;
    }
};
