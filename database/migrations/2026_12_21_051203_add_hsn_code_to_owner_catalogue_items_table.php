<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('owner_catalogue_items', function (Blueprint $table) {
            $table->string('hsn_code', 16)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('owner_catalogue_items', function (Blueprint $table) {
            $table->dropColumn('hsn_code');
        });
    }
};
