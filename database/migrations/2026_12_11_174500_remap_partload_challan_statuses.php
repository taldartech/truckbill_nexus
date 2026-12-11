<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Align Partload challan statuses with legacy: Created, In Progress, Completed, Cancelled.
 * Main Challan draft rows become Created (legacy store persists the operational record immediately).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('partload_challans')->where('status', 'draft')->update(['status' => 'created']);
        DB::table('partload_challans')->where('status', 'dispatched')->update(['status' => 'in_progress']);
        DB::table('partload_challans')->where('status', 'received')->update(['status' => 'completed']);
        DB::table('partload_main_challans')->where('status', 'draft')->update(['status' => 'created']);

        DB::statement("ALTER TABLE partload_challans ALTER COLUMN status SET DEFAULT 'created'");
        DB::statement("ALTER TABLE partload_main_challans ALTER COLUMN status SET DEFAULT 'created'");
    }

    public function down(): void
    {
        DB::table('partload_challans')->where('status', 'created')->update(['status' => 'draft']);
        DB::table('partload_challans')->where('status', 'in_progress')->update(['status' => 'dispatched']);
        DB::table('partload_challans')->where('status', 'completed')->update(['status' => 'received']);
        DB::table('partload_main_challans')->where('status', 'created')->update(['status' => 'draft']);

        DB::statement("ALTER TABLE partload_challans ALTER COLUMN status SET DEFAULT 'draft'");
        DB::statement("ALTER TABLE partload_main_challans ALTER COLUMN status SET DEFAULT 'draft'");
    }
};
