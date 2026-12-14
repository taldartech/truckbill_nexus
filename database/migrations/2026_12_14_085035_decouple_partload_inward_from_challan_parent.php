<?php

use App\Support\Database\SoftDeleteUniqueIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Inward Registers are external receive documents (typed challan meta only).
 * Forward GR → onward Challan line remains on partload_challan_lines.partload_inward_line_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('partload_inward_registers', 'partload_challan_id')) {
            $driver = Schema::getConnection()->getDriverName();
            if (in_array($driver, ['pgsql', 'postgres'], true)) {
                DB::statement(<<<'SQL'
                    UPDATE partload_inward_registers AS r
                    SET
                        challan_number = c.challan_number,
                        challan_date = COALESCE(r.challan_date, c.challan_date),
                        vehicle_id = COALESCE(r.vehicle_id, c.vehicle_id),
                        driver_party_id = COALESCE(r.driver_party_id, c.driver_party_id),
                        driver_name = COALESCE(r.driver_name, d.name)
                    FROM partload_challans AS c
                    LEFT JOIN parties AS d
                        ON d.id = c.driver_party_id AND d.company_id = c.company_id
                    WHERE r.partload_challan_id = c.id
                      AND r.company_id = c.company_id
                      AND r.partload_challan_id IS NOT NULL
                      AND (r.challan_number IS NULL OR TRIM(r.challan_number) = '')
                    SQL);
            } else {
                DB::table('partload_inward_registers as r')
                    ->join('partload_challans as c', function ($join): void {
                        $join->on('c.id', '=', 'r.partload_challan_id')
                            ->on('c.company_id', '=', 'r.company_id');
                    })
                    ->leftJoin('parties as d', function ($join): void {
                        $join->on('d.id', '=', 'c.driver_party_id')
                            ->on('d.company_id', '=', 'c.company_id');
                    })
                    ->whereNotNull('r.partload_challan_id')
                    ->where(function ($query): void {
                        $query->whereNull('r.challan_number')
                            ->orWhereRaw("TRIM(r.challan_number) = ''");
                    })
                    ->update([
                        'r.challan_number' => DB::raw('c.challan_number'),
                        'r.challan_date' => DB::raw('COALESCE(r.challan_date, c.challan_date)'),
                        'r.vehicle_id' => DB::raw('COALESCE(r.vehicle_id, c.vehicle_id)'),
                        'r.driver_party_id' => DB::raw('COALESCE(r.driver_party_id, c.driver_party_id)'),
                        'r.driver_name' => DB::raw('COALESCE(r.driver_name, d.name)'),
                    ]);
            }
        }

        SoftDeleteUniqueIndex::dropIndexIfExists(
            'partload_inward_registers',
            'partload_inwards_challan_active_unique',
        );

        $this->dropInwardRegisterChallanForeignKeys();

        if (Schema::hasColumn('partload_inward_registers', 'partload_challan_id')) {
            Schema::table('partload_inward_registers', function (Blueprint $table): void {
                $table->dropColumn('partload_challan_id');
            });
        }

        $this->dropInwardLineChallanLineLink();
    }

    public function down(): void
    {
        if (! Schema::hasColumn('partload_inward_registers', 'partload_challan_id')) {
            Schema::table('partload_inward_registers', function (Blueprint $table): void {
                $table->uuid('partload_challan_id')->nullable()->after('inward_date');
            });
        }

        if (! Schema::hasColumn('partload_inward_lines', 'partload_challan_line_id')) {
            Schema::table('partload_inward_lines', function (Blueprint $table): void {
                $table->uuid('partload_challan_line_id')->nullable()->after('lorry_receipt_id');
            });

            Schema::table('partload_inward_lines', function (Blueprint $table): void {
                $table->foreign(['company_id', 'partload_challan_line_id'], 'pl_inward_lines_challan_line_fk')
                    ->references(['company_id', 'id'])
                    ->on('partload_challan_lines')
                    ->nullOnDelete();
            });
        }

        Schema::table('partload_inward_registers', function (Blueprint $table): void {
            $table->foreign(['company_id', 'partload_challan_id'], 'pl_inward_registers_challan_fk')
                ->references(['company_id', 'id'])
                ->on('partload_challans')
                ->restrictOnDelete();
        });

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'partload_inward_registers',
            'partload_inwards_challan_active_unique',
            ['company_id', 'partload_challan_id'],
        );
    }

    private function dropInwardRegisterChallanForeignKeys(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        if (in_array($driver, ['pgsql', 'postgres'], true)) {
            $names = DB::select(<<<'SQL'
                SELECT con.conname AS name
                FROM pg_constraint con
                JOIN pg_class rel ON rel.oid = con.conrelid
                JOIN pg_namespace nsp ON nsp.oid = rel.relnamespace
                WHERE nsp.nspname = current_schema()
                  AND rel.relname = 'partload_inward_registers'
                  AND con.contype = 'f'
                  AND pg_get_constraintdef(con.oid) ILIKE '%partload_challan_id%'
                SQL);

            foreach ($names as $row) {
                $name = (string) $row->name;
                DB::statement("ALTER TABLE partload_inward_registers DROP CONSTRAINT IF EXISTS \"{$name}\"");
            }

            return;
        }

        try {
            Schema::table('partload_inward_registers', function (Blueprint $table): void {
                $table->dropForeign('pl_inward_registers_challan_fk');
            });
        } catch (Throwable) {
            try {
                Schema::table('partload_inward_registers', function (Blueprint $table): void {
                    $table->dropForeign(['company_id', 'partload_challan_id']);
                });
            } catch (Throwable) {
                // Column may already be detached.
            }
        }
    }

    private function dropInwardLineChallanLineLink(): void
    {
        if (! Schema::hasColumn('partload_inward_lines', 'partload_challan_line_id')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();
        if (in_array($driver, ['pgsql', 'postgres'], true)) {
            try {
                DB::statement('ALTER TABLE partload_inward_lines DROP CONSTRAINT IF EXISTS pl_inward_lines_challan_line_fk');
            } catch (Throwable) {
                // Already removed.
            }
        } else {
            try {
                Schema::table('partload_inward_lines', function (Blueprint $table): void {
                    $table->dropForeign('pl_inward_lines_challan_line_fk');
                });
            } catch (Throwable) {
                // Already removed.
            }
        }

        Schema::table('partload_inward_lines', function (Blueprint $table): void {
            $table->dropColumn('partload_challan_line_id');
        });
    }
};
