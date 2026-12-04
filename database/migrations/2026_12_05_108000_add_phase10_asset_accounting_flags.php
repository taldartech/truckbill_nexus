<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10 Stage 9 — track whether serialized tyre/battery purchase cost
 * has already been recognized as maintenance expense on first installation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tyres', function (Blueprint $table) {
            $table->boolean('initial_cost_recognized')->default(false)->after('purchase_cost');
        });

        Schema::table('batteries', function (Blueprint $table) {
            $table->boolean('initial_cost_recognized')->default(false)->after('purchase_cost');
        });
    }

    public function down(): void
    {
        Schema::table('tyres', function (Blueprint $table) {
            $table->dropColumn('initial_cost_recognized');
        });

        Schema::table('batteries', function (Blueprint $table) {
            $table->dropColumn('initial_cost_recognized');
        });
    }
};
