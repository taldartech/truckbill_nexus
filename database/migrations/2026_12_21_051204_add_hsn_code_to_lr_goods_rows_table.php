<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lr_goods_rows', function (Blueprint $table) {
            $table->string('hsn_code', 16)->nullable()->after('goods_description');
        });
    }

    public function down(): void
    {
        Schema::table('lr_goods_rows', function (Blueprint $table) {
            $table->dropColumn('hsn_code');
        });
    }
};
