<?php

use App\Support\Database\SoftDeleteUniqueIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Convert soft-deletable business uniqueness to SoftDeleteUniqueIndex (active rows only).
 *
 * Fixes:
 * 1) Hard UNIQUE indexes that block reuse of soft-deleted identifiers.
 * 2) Composite UNIQUE (... deleted_at) anti-patterns that fail to enforce active uniqueness
 *    on PostgreSQL (NULLs are distinct) and are fragile on MySQL.
 * 3) Missing active-only uniqueness for soft-deletable master codes.
 */
return new class extends Migration
{
    /**
     * @var list<array{
     *     table: string,
     *     old: ?string,
     *     new: string,
     *     columns: list<string>,
     *     extra_where?: string
     * }>
     */
    private array $conversions = [
        [
            'table' => 'vehicles',
            'old' => 'vehicles_company_id_registration_number_unique',
            'new' => 'vehicles_company_registration_active_unique',
            'columns' => ['company_id', 'registration_number'],
        ],
        [
            'table' => 'bank_cash_accounts',
            'old' => 'bank_cash_accounts_company_id_account_kind_name_unique',
            'new' => 'bank_cash_accounts_company_kind_name_active_unique',
            'columns' => ['company_id', 'account_kind', 'name'],
        ],
        [
            'table' => 'cost_centres',
            'old' => 'cost_centres_company_name_unique',
            'new' => 'cost_centres_company_name_active_unique',
            'columns' => ['company_id', 'name'],
        ],
        [
            'table' => 'stock_transfers',
            'old' => 'stock_transfers_number_unique',
            'new' => 'stock_transfers_company_number_active_unique',
            'columns' => ['company_id', 'transfer_number'],
        ],
        [
            'table' => 'stock_adjustments',
            'old' => 'stock_adjustments_number_unique',
            'new' => 'stock_adjustments_company_number_active_unique',
            'columns' => ['company_id', 'adjustment_number'],
        ],
        [
            'table' => 'workshops',
            'old' => 'workshops_co_code_unique',
            'new' => 'workshops_company_code_active_unique',
            'columns' => ['company_id', 'code'],
        ],
        [
            'table' => 'job_cards',
            'old' => 'jc_company_number_unique',
            'new' => 'job_cards_company_number_active_unique',
            'columns' => ['company_id', 'job_card_number'],
        ],
        [
            'table' => 'maintenance_categories',
            'old' => 'maint_cats_company_code_unique',
            'new' => 'maint_cats_company_code_active_unique',
            'columns' => ['company_id', 'code'],
        ],
        [
            'table' => 'maintenance_task_masters',
            'old' => 'maint_tasks_company_code_unique',
            'new' => 'maint_tasks_company_code_active_unique',
            'columns' => ['company_id', 'code'],
        ],
        [
            'table' => 'vehicle_maintenance_records',
            'old' => 'vmr_co_number_unique',
            'new' => 'vmr_company_number_active_unique',
            'columns' => ['company_id', 'record_number'],
        ],
        [
            'table' => 'print_calibration_profiles',
            'old' => 'pl_calibration_company_name_unique',
            'new' => 'pl_calibration_company_name_active_unique',
            'columns' => ['company_id', 'name'],
        ],
        [
            'table' => 'fleet_stores',
            'old' => null,
            'new' => 'fleet_stores_company_code_active_unique',
            'columns' => ['company_id', 'store_code'],
        ],
        [
            'table' => 'spare_parts',
            'old' => null,
            'new' => 'spare_parts_company_code_active_unique',
            'columns' => ['company_id', 'part_code'],
        ],
        [
            'table' => 'vehicle_document_types',
            'old' => null,
            'new' => 'vdt_company_code_active_unique',
            'columns' => ['company_id', 'code'],
        ],
    ];

    public function up(): void
    {
        foreach ($this->conversions as $conversion) {
            if (! Schema::hasTable($conversion['table'])) {
                continue;
            }

            $this->assertNoActiveDuplicates(
                $conversion['table'],
                $conversion['columns'],
                $conversion['extra_where'] ?? null,
            );

            if ($conversion['old'] !== null) {
                SoftDeleteUniqueIndex::dropUniqueConstraintOrIndexIfExists(
                    $conversion['table'],
                    $conversion['old'],
                );
                SoftDeleteUniqueIndex::dropIndexIfExists(
                    $conversion['table'],
                    $conversion['old'],
                );
            }

            SoftDeleteUniqueIndex::dropIndexIfExists(
                $conversion['table'],
                $conversion['new'],
            );

            SoftDeleteUniqueIndex::createActiveUniqueIndex(
                $conversion['table'],
                $conversion['new'],
                $conversion['columns'],
                $conversion['extra_where'] ?? null,
            );
        }

        // System-linked cost centres: active uniqueness on source, excluding NULL manuals.
        if (Schema::hasTable('cost_centres') && Schema::hasColumn('cost_centres', 'source_type')) {
            SoftDeleteUniqueIndex::dropUniqueConstraintOrIndexIfExists(
                'cost_centres',
                'cost_centres_company_source_unique',
            );
            SoftDeleteUniqueIndex::dropIndexIfExists(
                'cost_centres',
                'cost_centres_company_source_unique',
            );
            SoftDeleteUniqueIndex::dropIndexIfExists(
                'cost_centres',
                'cost_centres_company_source_active_unique',
            );

            $this->assertNoActiveDuplicates(
                'cost_centres',
                ['company_id', 'source_type', 'source_id'],
                'source_type IS NOT NULL AND source_id IS NOT NULL',
            );

            SoftDeleteUniqueIndex::createActiveUniqueIndex(
                'cost_centres',
                'cost_centres_company_source_active_unique',
                ['company_id', 'source_type', 'source_id'],
                'source_type IS NOT NULL AND source_id IS NOT NULL',
            );
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('cost_centres') && Schema::hasColumn('cost_centres', 'source_type')) {
            SoftDeleteUniqueIndex::dropIndexIfExists(
                'cost_centres',
                'cost_centres_company_source_active_unique',
            );
            SoftDeleteUniqueIndex::createUniqueIndex(
                'cost_centres',
                'cost_centres_company_source_unique',
                ['company_id', 'source_type', 'source_id'],
            );
        }

        foreach (array_reverse($this->conversions) as $conversion) {
            if (! Schema::hasTable($conversion['table'])) {
                continue;
            }

            SoftDeleteUniqueIndex::dropIndexIfExists(
                $conversion['table'],
                $conversion['new'],
            );

            if ($conversion['old'] !== null) {
                SoftDeleteUniqueIndex::createUniqueIndex(
                    $conversion['table'],
                    $conversion['old'],
                    $conversion['columns'],
                );
            }
        }
    }

    /**
     * @param  list<string>  $columns
     */
    private function assertNoActiveDuplicates(string $table, array $columns, ?string $extraWhere = null): void
    {
        $group = implode(', ', $columns);
        $where = 'deleted_at IS NULL';
        if ($extraWhere !== null && $extraWhere !== '') {
            $where .= ' AND '.$extraWhere;
        }

        $sql = "SELECT {$group}, COUNT(*) AS active_count
                FROM {$table}
                WHERE {$where}
                GROUP BY {$group}
                HAVING COUNT(*) > 1
                LIMIT 5";

        $rows = DB::select($sql);
        if ($rows === []) {
            return;
        }

        throw new RuntimeException(
            "Cannot convert {$table} uniqueness: active duplicate rows exist for [{$group}]. Reconcile before migrating."
        );
    }
};
