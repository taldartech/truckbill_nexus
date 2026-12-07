<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('direct_payment_receipts', function (Blueprint $table): void {
            $table->text('remark')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('direct_payment_receipts', function (Blueprint $table): void {
            $table->text('remark')->nullable(false)->change();
        });
    }
};
