<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lorry_receipts', function (Blueprint $table): void {
            $table->string('lc_number', 100)->nullable()->after('client_invoice_number');
            $table->date('lc_date')->nullable()->after('lc_number');
            $table->string('seal_number', 100)->nullable()->after('lc_date');
        });

        Schema::table('broker_invoice_lines', function (Blueprint $table): void {
            $table->string('lc_number', 100)->nullable()->after('pod_number');
            $table->date('lc_date')->nullable()->after('lc_number');
        });
    }

    public function down(): void
    {
        Schema::table('lorry_receipts', function (Blueprint $table): void {
            $table->dropColumn(['lc_number', 'lc_date', 'seal_number']);
        });

        Schema::table('broker_invoice_lines', function (Blueprint $table): void {
            $table->dropColumn(['lc_number', 'lc_date']);
        });
    }
};
