<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Soft-delete document number allocations that still reserve Bilty numbers for
 * already soft-deleted Lorry Receipts, so active uniqueness can reuse those numbers.
 *
 * Active uniqueness remains enforced by SoftDeleteUniqueIndex on
 * document_number_allocations (company / branch scope). This migration only
 * repairs historical rows that pre-date allocation release on Bilty soft-delete.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement(<<<'SQL'
                UPDATE document_number_allocations AS dna
                SET deleted_at = COALESCE(lr.deleted_at, NOW())
                FROM lorry_receipts AS lr
                WHERE dna.allocated_to_type = 'App\Models\LorryReceipt'
                  AND dna.allocated_to_id = lr.id
                  AND dna.deleted_at IS NULL
                  AND lr.deleted_at IS NOT NULL
                SQL);

            return;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement(<<<'SQL'
                UPDATE document_number_allocations AS dna
                INNER JOIN lorry_receipts AS lr
                    ON dna.allocated_to_id = lr.id
                   AND dna.allocated_to_type = 'App\\Models\\LorryReceipt'
                SET dna.deleted_at = COALESCE(lr.deleted_at, NOW())
                WHERE dna.deleted_at IS NULL
                  AND lr.deleted_at IS NOT NULL
                SQL);

            return;
        }

        throw new RuntimeException('Unsupported database driver ['.$driver.'] for allocation release migration.');
    }

    public function down(): void
    {
        // Intentionally irreversible: re-activating allocations that point at
        // soft-deleted Bilties would block legitimate number reuse.
    }
};
