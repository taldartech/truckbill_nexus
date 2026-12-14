<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Legacy Partload cartage mode (Cash / Due) + optional due account.
 * Account references branch bank/cash accounts (Cash settlement) for Due payables
 * until full ACC cartage posting is wired.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lorry_receipts', function (Blueprint $table): void {
            if (! Schema::hasColumn('lorry_receipts', 'cartage_type')) {
                $table->string('cartage_type', 16)->nullable()->after('additional_charges_total');
            }

            if (! Schema::hasColumn('lorry_receipts', 'cartage_account_id')) {
                $table->uuid('cartage_account_id')->nullable()->after('cartage_type');
                $table->index('cartage_account_id', 'lorry_receipts_cartage_account_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::table('lorry_receipts', function (Blueprint $table): void {
            if (Schema::hasColumn('lorry_receipts', 'cartage_account_id')) {
                $table->dropIndex('lorry_receipts_cartage_account_idx');
                $table->dropColumn('cartage_account_id');
            }

            if (Schema::hasColumn('lorry_receipts', 'cartage_type')) {
                $table->dropColumn('cartage_type');
            }
        });
    }
};
