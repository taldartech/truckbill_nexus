<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PL-WF-015: Legacy Challan Delivery At is an Agent searchable select.
 * Nexus maps agents to Party Master via delivery_at_party_id (no separate Agents table).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partload_challans', function (Blueprint $table): void {
            $table->uuid('delivery_at_party_id')->nullable()->after('to_account_party_id');
            $table->foreign(['company_id', 'delivery_at_party_id'], 'partload_challans_delivery_at_party_fk')
                ->references(['company_id', 'id'])
                ->on('parties')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('partload_challans', function (Blueprint $table): void {
            $table->dropForeign('partload_challans_delivery_at_party_fk');
            $table->dropColumn('delivery_at_party_id');
        });
    }
};
