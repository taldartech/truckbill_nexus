<?php

use App\Support\Database\SoftDeleteUniqueIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Legacy Inward Registers store typed challan_number / challan_date without an FK.
 * Electronic Nexus challans remain optional; unique challan link applies only when set.
 */
return new class extends Migration
{
    public function up(): void
    {
        SoftDeleteUniqueIndex::dropIndexIfExists(
            'partload_inward_registers',
            'partload_inwards_challan_active_unique',
        );

        $this->dropChallanForeignKey();

        $driver = Schema::getConnection()->getDriverName();
        if (in_array($driver, ['pgsql', 'postgres'], true)) {
            DB::statement('ALTER TABLE partload_inward_registers ALTER COLUMN partload_challan_id DROP NOT NULL');
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE partload_inward_registers MODIFY partload_challan_id CHAR(36) NULL');
        }

        Schema::table('partload_inward_registers', function (Blueprint $table): void {
            if (! Schema::hasColumn('partload_inward_registers', 'challan_number')) {
                $table->string('challan_number', 64)->nullable()->after('partload_challan_id');
            }
            if (! Schema::hasColumn('partload_inward_registers', 'challan_date')) {
                $table->date('challan_date')->nullable()->after('challan_number');
            }
            if (! Schema::hasColumn('partload_inward_registers', 'driver_name')) {
                $table->string('driver_name', 120)->nullable()->after('driver_party_id');
            }
        });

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

    public function down(): void
    {
        SoftDeleteUniqueIndex::dropIndexIfExists(
            'partload_inward_registers',
            'partload_inwards_challan_active_unique',
        );

        Schema::table('partload_inward_registers', function (Blueprint $table): void {
            $table->dropForeign('pl_inward_registers_challan_fk');
        });

        Schema::table('partload_inward_registers', function (Blueprint $table): void {
            if (Schema::hasColumn('partload_inward_registers', 'driver_name')) {
                $table->dropColumn('driver_name');
            }
            if (Schema::hasColumn('partload_inward_registers', 'challan_date')) {
                $table->dropColumn('challan_date');
            }
            if (Schema::hasColumn('partload_inward_registers', 'challan_number')) {
                $table->dropColumn('challan_number');
            }
        });

        $driver = Schema::getConnection()->getDriverName();
        if (in_array($driver, ['pgsql', 'postgres'], true)) {
            DB::statement('ALTER TABLE partload_inward_registers ALTER COLUMN partload_challan_id SET NOT NULL');
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE partload_inward_registers MODIFY partload_challan_id CHAR(36) NOT NULL');
        }

        Schema::table('partload_inward_registers', function (Blueprint $table): void {
            $table->foreign(['company_id', 'partload_challan_id'])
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

    private function dropChallanForeignKey(): void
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
                DB::statement("ALTER TABLE partload_inward_registers DROP CONSTRAINT IF EXISTS {$name}");
            }

            return;
        }

        Schema::table('partload_inward_registers', function (Blueprint $table): void {
            $table->dropForeign(['company_id', 'partload_challan_id']);
        });
    }
};
