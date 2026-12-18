<?php

use App\Support\Database\SoftDeleteUniqueIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Remaining soft-deletable uniqueness corrections (active rows only).
 */
return new class extends Migration
{
    /**
     * @var list<array{table: string, old: string, new: string, columns: list<string>}>
     */
    private array $conversions = [
        [
            'table' => 'party_roles',
            'old' => 'party_roles_party_id_role_unique',
            'new' => 'party_roles_party_role_active_unique',
            'columns' => ['party_id', 'role'],
        ],
        [
            'table' => 'bank_statement_imports',
            'old' => 'bank_stmt_import_hash_unique',
            'new' => 'bank_stmt_import_hash_active_unique',
            'columns' => ['company_id', 'gl_ledger_id', 'content_hash'],
        ],
        [
            'table' => 'company_tds_periods',
            'old' => 'company_tds_periods_company_ym_unique',
            'new' => 'company_tds_periods_company_ym_active_unique',
            'columns' => ['company_id', 'period_year', 'period_month'],
        ],
    ];

    public function up(): void
    {
        foreach ($this->conversions as $conversion) {
            if (! Schema::hasTable($conversion['table'])) {
                continue;
            }

            $this->assertNoActiveDuplicates($conversion['table'], $conversion['columns']);

            SoftDeleteUniqueIndex::dropUniqueConstraintOrIndexIfExists(
                $conversion['table'],
                $conversion['old'],
            );
            SoftDeleteUniqueIndex::dropIndexIfExists(
                $conversion['table'],
                $conversion['old'],
            );
            SoftDeleteUniqueIndex::dropIndexIfExists(
                $conversion['table'],
                $conversion['new'],
            );

            SoftDeleteUniqueIndex::createActiveUniqueIndex(
                $conversion['table'],
                $conversion['new'],
                $conversion['columns'],
            );
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->conversions) as $conversion) {
            if (! Schema::hasTable($conversion['table'])) {
                continue;
            }

            SoftDeleteUniqueIndex::dropIndexIfExists(
                $conversion['table'],
                $conversion['new'],
            );

            SoftDeleteUniqueIndex::createUniqueIndex(
                $conversion['table'],
                $conversion['old'],
                $conversion['columns'],
            );
        }
    }

    /**
     * @param  list<string>  $columns
     */
    private function assertNoActiveDuplicates(string $table, array $columns): void
    {
        $group = implode(', ', $columns);
        $rows = DB::select(
            "SELECT {$group}, COUNT(*) AS active_count
             FROM {$table}
             WHERE deleted_at IS NULL
             GROUP BY {$group}
             HAVING COUNT(*) > 1
             LIMIT 5"
        );

        if ($rows !== []) {
            throw new RuntimeException(
                "Cannot convert {$table} uniqueness: active duplicate rows exist for [{$group}]."
            );
        }
    }
};
