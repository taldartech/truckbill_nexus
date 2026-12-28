<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->string('invoice_print_phone', 20)->nullable()->after('invoice_terms');
            $table->string('invoice_print_email', 255)->nullable()->after('invoice_print_phone');
        });

        Schema::table('lorry_receipts', function (Blueprint $table): void {
            $table->string('client_reference_number', 100)->nullable()->after('client_invoice_number');
        });

        Schema::table('broker_invoice_lines', function (Blueprint $table): void {
            $table->string('client_reference_number', 100)->nullable()->after('lc_date');
        });
    }

    public function down(): void
    {
        Schema::table('broker_invoice_lines', function (Blueprint $table): void {
            $table->dropColumn('client_reference_number');
        });

        Schema::table('lorry_receipts', function (Blueprint $table): void {
            $table->dropColumn('client_reference_number');
        });

        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn(['invoice_print_phone', 'invoice_print_email']);
        });
    }
};
