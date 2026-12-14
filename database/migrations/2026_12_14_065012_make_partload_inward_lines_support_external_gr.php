<?php

use App\Support\Database\SoftDeleteUniqueIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * External transporter GRs on Inward Register lines (legacy inward_register_details).
 *
 * Lines may exist without an internal Partload Bilty (nullable lorry_receipt_id).
 * Forward GRs attach to Challan via partload_inward_line_id; Delivery GRs to DR
 * may likewise omit lorry_receipt_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        SoftDeleteUniqueIndex::dropIndexIfExists(
            'partload_inward_lines',
            'pl_inward_lines_active_lr_unique',
        );

        if ($this->isPgsql()) {
            DB::statement('ALTER TABLE partload_inward_lines ALTER COLUMN lorry_receipt_id DROP NOT NULL');
        } else {
            DB::statement('ALTER TABLE partload_inward_lines MODIFY lorry_receipt_id CHAR(36) NULL');
        }

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'partload_inward_lines',
            'pl_inward_lines_active_lr_unique',
            ['company_id', 'lorry_receipt_id', 'partload_inward_register_id'],
            extraWhere: 'lorry_receipt_id IS NOT NULL',
        );

        Schema::table('partload_inward_lines', function (Blueprint $table): void {
            if (! Schema::hasColumn('partload_inward_lines', 'gr_number')) {
                $table->string('gr_number', 64)->nullable()->after('lorry_receipt_id');
            }
            if (! Schema::hasColumn('partload_inward_lines', 'gr_date')) {
                $table->date('gr_date')->nullable()->after('gr_number');
            }
            if (! Schema::hasColumn('partload_inward_lines', 'from_station_id')) {
                $table->uuid('from_station_id')->nullable()->after('gr_date');
            }
            if (! Schema::hasColumn('partload_inward_lines', 'to_station_id')) {
                $table->uuid('to_station_id')->nullable()->after('from_station_id');
            }
            if (! Schema::hasColumn('partload_inward_lines', 'consignor_party_id')) {
                $table->uuid('consignor_party_id')->nullable()->after('to_station_id');
            }
            if (! Schema::hasColumn('partload_inward_lines', 'consignee_party_id')) {
                $table->uuid('consignee_party_id')->nullable()->after('consignor_party_id');
            }
            if (! Schema::hasColumn('partload_inward_lines', 'goods_type_id')) {
                $table->uuid('goods_type_id')->nullable()->after('consignee_party_id');
            }
            if (! Schema::hasColumn('partload_inward_lines', 'agent_party_id')) {
                $table->uuid('agent_party_id')->nullable()->after('agent_name');
            }
        });

        Schema::table('partload_inward_lines', function (Blueprint $table): void {
            if (! $this->hasForeign('partload_inward_lines', 'pl_inward_lines_from_station_fk')) {
                $table->foreign('from_station_id', 'pl_inward_lines_from_station_fk')
                    ->references('id')->on('stations')->restrictOnDelete();
            }
            if (! $this->hasForeign('partload_inward_lines', 'pl_inward_lines_to_station_fk')) {
                $table->foreign('to_station_id', 'pl_inward_lines_to_station_fk')
                    ->references('id')->on('stations')->restrictOnDelete();
            }
            if (! $this->hasForeign('partload_inward_lines', 'pl_inward_lines_consignor_fk')) {
                $table->foreign(['company_id', 'consignor_party_id'], 'pl_inward_lines_consignor_fk')
                    ->references(['company_id', 'id'])->on('parties')->restrictOnDelete();
            }
            if (! $this->hasForeign('partload_inward_lines', 'pl_inward_lines_consignee_fk')) {
                $table->foreign(['company_id', 'consignee_party_id'], 'pl_inward_lines_consignee_fk')
                    ->references(['company_id', 'id'])->on('parties')->restrictOnDelete();
            }
            if (! $this->hasForeign('partload_inward_lines', 'pl_inward_lines_goods_type_fk')) {
                $table->foreign('goods_type_id', 'pl_inward_lines_goods_type_fk')
                    ->references('id')->on('owner_catalogue_items')->restrictOnDelete();
            }
            if (! $this->hasForeign('partload_inward_lines', 'pl_inward_lines_agent_fk')) {
                $table->foreign(['company_id', 'agent_party_id'], 'pl_inward_lines_agent_fk')
                    ->references(['company_id', 'id'])->on('parties')->restrictOnDelete();
            }
        });

        // Backfill external identity from linked Partload Bilties where present.
        if ($this->isPgsql()) {
            DB::statement(<<<'SQL'
                UPDATE partload_inward_lines AS il
                SET
                    gr_number = COALESCE(il.gr_number, lr.lr_number),
                    gr_date = COALESCE(il.gr_date, lr.lr_date),
                    from_station_id = COALESCE(il.from_station_id, lr.from_station_id),
                    to_station_id = COALESCE(il.to_station_id, lr.to_station_id),
                    consignor_party_id = COALESCE(il.consignor_party_id, lr.consignor_party_id),
                    consignee_party_id = COALESCE(il.consignee_party_id, lr.consignee_party_id)
                FROM lorry_receipts AS lr
                WHERE lr.id = il.lorry_receipt_id
                  AND lr.company_id = il.company_id
                  AND il.lorry_receipt_id IS NOT NULL
            SQL);
        }

        Schema::table('partload_inward_registers', function (Blueprint $table): void {
            if (! Schema::hasColumn('partload_inward_registers', 'delete_remark')) {
                $table->text('delete_remark')->nullable()->after('remark');
            }
            if (! Schema::hasColumn('partload_inward_registers', 'edit_remark')) {
                $table->text('edit_remark')->nullable()->after('remark');
            }
        });

        SoftDeleteUniqueIndex::dropIndexIfExists(
            'partload_challan_lines',
            'partload_challan_lines_challan_lr_unique',
        );
        SoftDeleteUniqueIndex::dropIndexIfExists(
            'partload_challan_lines',
            'partload_challan_lines_active_lr_unique',
        );

        if ($this->isPgsql()) {
            DB::statement('ALTER TABLE partload_challan_lines ALTER COLUMN lorry_receipt_id DROP NOT NULL');
        } else {
            DB::statement('ALTER TABLE partload_challan_lines MODIFY lorry_receipt_id CHAR(36) NULL');
        }

        Schema::table('partload_challan_lines', function (Blueprint $table): void {
            if (! Schema::hasColumn('partload_challan_lines', 'partload_inward_line_id')) {
                $table->uuid('partload_inward_line_id')->nullable()->after('lorry_receipt_id');
            }
        });

        Schema::table('partload_challan_lines', function (Blueprint $table): void {
            if (! $this->hasForeign('partload_challan_lines', 'pl_challan_lines_inward_line_fk')) {
                $table->foreign(['company_id', 'partload_inward_line_id'], 'pl_challan_lines_inward_line_fk')
                    ->references(['company_id', 'id'])
                    ->on('partload_inward_lines')
                    ->restrictOnDelete();
            }
        });

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'partload_challan_lines',
            'partload_challan_lines_challan_lr_unique',
            ['company_id', 'partload_challan_id', 'lorry_receipt_id'],
            extraWhere: 'lorry_receipt_id IS NOT NULL',
        );
        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'partload_challan_lines',
            'partload_challan_lines_challan_inward_unique',
            ['company_id', 'partload_challan_id', 'partload_inward_line_id'],
            extraWhere: 'partload_inward_line_id IS NOT NULL',
        );

        SoftDeleteUniqueIndex::dropIndexIfExists(
            'partload_delivery_receipts',
            'partload_dr_lr_active_unique',
        );

        if (Schema::hasColumn('partload_delivery_receipts', 'lorry_receipt_id')) {
            if ($this->isPgsql()) {
                DB::statement('ALTER TABLE partload_delivery_receipts ALTER COLUMN lorry_receipt_id DROP NOT NULL');
            } else {
                DB::statement('ALTER TABLE partload_delivery_receipts MODIFY lorry_receipt_id CHAR(36) NULL');
            }
        }

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'partload_delivery_receipts',
            'partload_dr_lr_active_unique',
            ['company_id', 'lorry_receipt_id'],
            extraWhere: 'lorry_receipt_id IS NOT NULL',
        );
        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'partload_delivery_receipts',
            'partload_dr_inward_line_active_unique',
            ['company_id', 'partload_inward_line_id'],
            extraWhere: 'partload_inward_line_id IS NOT NULL',
        );
    }

    public function down(): void
    {
        SoftDeleteUniqueIndex::dropIndexIfExists(
            'partload_delivery_receipts',
            'partload_dr_inward_line_active_unique',
        );
        SoftDeleteUniqueIndex::dropIndexIfExists(
            'partload_delivery_receipts',
            'partload_dr_lr_active_unique',
        );

        SoftDeleteUniqueIndex::dropIndexIfExists(
            'partload_challan_lines',
            'partload_challan_lines_challan_inward_unique',
        );
        SoftDeleteUniqueIndex::dropIndexIfExists(
            'partload_challan_lines',
            'partload_challan_lines_challan_lr_unique',
        );

        Schema::table('partload_challan_lines', function (Blueprint $table): void {
            if ($this->hasForeign('partload_challan_lines', 'pl_challan_lines_inward_line_fk')) {
                $table->dropForeign('pl_challan_lines_inward_line_fk');
            }
            if (Schema::hasColumn('partload_challan_lines', 'partload_inward_line_id')) {
                $table->dropColumn('partload_inward_line_id');
            }
        });

        SoftDeleteUniqueIndex::dropIndexIfExists(
            'partload_inward_lines',
            'pl_inward_lines_active_lr_unique',
        );

        Schema::table('partload_inward_lines', function (Blueprint $table): void {
            foreach ([
                'pl_inward_lines_from_station_fk',
                'pl_inward_lines_to_station_fk',
                'pl_inward_lines_consignor_fk',
                'pl_inward_lines_consignee_fk',
                'pl_inward_lines_goods_type_fk',
                'pl_inward_lines_agent_fk',
            ] as $fk) {
                if ($this->hasForeign('partload_inward_lines', $fk)) {
                    $table->dropForeign($fk);
                }
            }

            $cols = array_values(array_filter([
                Schema::hasColumn('partload_inward_lines', 'gr_number') ? 'gr_number' : null,
                Schema::hasColumn('partload_inward_lines', 'gr_date') ? 'gr_date' : null,
                Schema::hasColumn('partload_inward_lines', 'from_station_id') ? 'from_station_id' : null,
                Schema::hasColumn('partload_inward_lines', 'to_station_id') ? 'to_station_id' : null,
                Schema::hasColumn('partload_inward_lines', 'consignor_party_id') ? 'consignor_party_id' : null,
                Schema::hasColumn('partload_inward_lines', 'consignee_party_id') ? 'consignee_party_id' : null,
                Schema::hasColumn('partload_inward_lines', 'goods_type_id') ? 'goods_type_id' : null,
                Schema::hasColumn('partload_inward_lines', 'agent_party_id') ? 'agent_party_id' : null,
            ]));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('partload_inward_registers', function (Blueprint $table): void {
            $cols = array_values(array_filter([
                Schema::hasColumn('partload_inward_registers', 'delete_remark') ? 'delete_remark' : null,
                Schema::hasColumn('partload_inward_registers', 'edit_remark') ? 'edit_remark' : null,
            ]));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }

    private function isPgsql(): bool
    {
        return Schema::getConnection()->getDriverName() === 'pgsql';
    }

    private function hasForeign(string $table, string $name): bool
    {
        if (! $this->isPgsql()) {
            return Schema::hasColumn($table, str_replace(['pl_inward_lines_', 'pl_challan_lines_', '_fk'], '', $name));
        }

        $found = DB::selectOne(
            'SELECT 1 AS ok FROM pg_constraint WHERE conname = ?',
            [$name],
        );

        return $found !== null;
    }
};
