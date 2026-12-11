<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Legacy inward lines store freight, basis, and pending|challaned status.
 * Header totals split delivery freight from crossing (forward) freight.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partload_inward_registers', function (Blueprint $table): void {
            if (! Schema::hasColumn('partload_inward_registers', 'total_packages')) {
                $table->decimal('total_packages', 18, 3)->default(0);
            }
            if (! Schema::hasColumn('partload_inward_registers', 'total_delivery_freight')) {
                $table->decimal('total_delivery_freight', 18, 2)->default(0);
            }
            if (! Schema::hasColumn('partload_inward_registers', 'total_crossing_freight')) {
                $table->decimal('total_crossing_freight', 18, 2)->default(0);
            }
        });

        Schema::table('partload_inward_lines', function (Blueprint $table): void {
            if (! Schema::hasColumn('partload_inward_lines', 'freight')) {
                $table->decimal('freight', 18, 2)->default(0);
            }
            if (! Schema::hasColumn('partload_inward_lines', 'basis_of_booking')) {
                $table->string('basis_of_booking', 50)->nullable();
            }
            if (! Schema::hasColumn('partload_inward_lines', 'home_delivery_charge')) {
                $table->decimal('home_delivery_charge', 18, 2)->default(0);
            }
            if (! Schema::hasColumn('partload_inward_lines', 'private_marka')) {
                $table->string('private_marka', 255)->nullable();
            }
            if (! Schema::hasColumn('partload_inward_lines', 'agent_name')) {
                $table->string('agent_name', 255)->nullable();
            }
            if (! Schema::hasColumn('partload_inward_lines', 'status')) {
                $table->string('status', 32)->default('pending');
            }
        });

        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(<<<'SQL'
            UPDATE partload_inward_lines AS il
            SET freight = COALESCE(lr.freight_total, 0),
                basis_of_booking = CASE lr.freight_payment_term
                    WHEN 'paid' THEN 'Paid'
                    WHEN 'to_pay' THEN 'To Pay'
                    WHEN 'tbb' THEN 'TBB'
                    WHEN 'foc' THEN 'FOC'
                    ELSE il.basis_of_booking
                END,
                private_marka = NULLIF(BTRIM(lr.reference_by), ''),
                agent_name = p.name
            FROM lorry_receipts AS lr
            LEFT JOIN parties AS p ON p.id = lr.billing_customer_party_id
            WHERE lr.id = il.lorry_receipt_id
            SQL);

        DB::statement(<<<'SQL'
            UPDATE partload_inward_lines AS il
            SET status = 'challaned'
            FROM partload_inward_registers AS r
            WHERE r.id = il.partload_inward_register_id
              AND il.deleted_at IS NULL
              AND il.disposition = 'forward'
              AND EXISTS (
                  SELECT 1
                  FROM partload_challan_lines AS cl
                  JOIN partload_challans AS c ON c.id = cl.partload_challan_id
                  WHERE cl.lorry_receipt_id = il.lorry_receipt_id
                    AND cl.deleted_at IS NULL
                    AND c.deleted_at IS NULL
                    AND c.status IN ('created', 'in_progress', 'completed')
                    AND (r.partload_challan_id IS NULL OR c.id <> r.partload_challan_id)
              )
            SQL);

        DB::statement(<<<'SQL'
            UPDATE partload_inward_registers AS r
            SET total_packages = COALESCE(s.packages, 0),
                total_delivery_freight = COALESCE(s.delivery_freight, 0),
                total_crossing_freight = COALESCE(s.crossing_freight, 0)
            FROM (
                SELECT partload_inward_register_id,
                       SUM(packages) AS packages,
                       SUM(CASE WHEN disposition = 'delivery' THEN freight ELSE 0 END) AS delivery_freight,
                       SUM(CASE WHEN disposition = 'forward' THEN freight ELSE 0 END) AS crossing_freight
                FROM partload_inward_lines
                WHERE deleted_at IS NULL
                GROUP BY partload_inward_register_id
            ) AS s
            WHERE r.id = s.partload_inward_register_id
            SQL);
    }

    public function down(): void
    {
        Schema::table('partload_inward_lines', function (Blueprint $table): void {
            $columns = array_values(array_filter([
                Schema::hasColumn('partload_inward_lines', 'freight') ? 'freight' : null,
                Schema::hasColumn('partload_inward_lines', 'basis_of_booking') ? 'basis_of_booking' : null,
                Schema::hasColumn('partload_inward_lines', 'home_delivery_charge') ? 'home_delivery_charge' : null,
                Schema::hasColumn('partload_inward_lines', 'private_marka') ? 'private_marka' : null,
                Schema::hasColumn('partload_inward_lines', 'agent_name') ? 'agent_name' : null,
                Schema::hasColumn('partload_inward_lines', 'status') ? 'status' : null,
            ]));
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });

        Schema::table('partload_inward_registers', function (Blueprint $table): void {
            $columns = array_values(array_filter([
                Schema::hasColumn('partload_inward_registers', 'total_packages') ? 'total_packages' : null,
                Schema::hasColumn('partload_inward_registers', 'total_delivery_freight') ? 'total_delivery_freight' : null,
                Schema::hasColumn('partload_inward_registers', 'total_crossing_freight') ? 'total_crossing_freight' : null,
            ]));
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
