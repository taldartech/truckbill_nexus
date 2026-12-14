<?php

declare(strict_types=1);

use App\Domains\Consignment\Enums\FreightRateSemantics;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Partload storage weights are already KG. Nexus previously forced weight_mt rate
 * semantics on Partload bilty saves (UI entered MT → ×1000 on submit). Convert
 * Partload goods rows to weight_kg and scale weight-based rates so freight_amount
 * stays identical: ₹/MT → ₹/KG via ÷1000.
 *
 * Idempotent: only rows still on weight_mt for Partload workflow LRs are touched.
 * Broker / OwnFleet rows are never modified.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lr_goods_rows') || ! Schema::hasTable('lorry_receipts')) {
            return;
        }

        $ids = DB::table('lr_goods_rows as g')
            ->join('lorry_receipts as lr', 'lr.id', '=', 'g.lorry_receipt_id')
            ->where('lr.workflow_context', LrWorkflowContext::Partload->value)
            ->where('g.rate_semantics', FreightRateSemantics::WeightMt->value)
            ->whereNull('g.deleted_at')
            ->whereNull('lr.deleted_at')
            ->orderBy('g.id')
            ->pluck('g.id');

        foreach ($ids->chunk(200) as $chunk) {
            $rows = DB::table('lr_goods_rows')
                ->whereIn('id', $chunk->all())
                ->get(['id', 'freight_rate_type', 'freight_rate']);

            foreach ($rows as $row) {
                $updates = [
                    'rate_semantics' => FreightRateSemantics::WeightKg->value,
                    'updated_at' => now(),
                ];

                if (in_array((string) $row->freight_rate_type, [
                    FreightRateType::PerActualWeight->value,
                    FreightRateType::PerChargedWeight->value,
                    FreightRateType::PerMt->value,
                ], true) && is_numeric($row->freight_rate)) {
                    // Preserve freight_amount: rate_mt × (kg/1000) ≡ (rate_mt/1000) × kg
                    $updates['freight_rate'] = number_format(((float) $row->freight_rate) / 1000.0, 4, '.', '');
                }

                DB::table('lr_goods_rows')->where('id', $row->id)->update($updates);
            }
        }
    }

    public function down(): void
    {
        // Irreversible without restoring prior rates; weights were already KG and stay KG.
    }
};
