<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('broker_invoice_charges', function (Blueprint $table): void {
            $table->string('entry_kind', 16)->default('charge')->after('broker_invoice_id');
            $table->string('tax_treatment', 24)->default('taxable')->after('entry_kind');
        });

        Schema::table('broker_invoices', function (Blueprint $table): void {
            $table->decimal('invoice_deductions_total', 18, 2)->default(0)->after('additional_charges_total');
        });
    }

    public function down(): void
    {
        Schema::table('broker_invoice_charges', function (Blueprint $table): void {
            $table->dropColumn(['entry_kind', 'tax_treatment']);
        });

        Schema::table('broker_invoices', function (Blueprint $table): void {
            $table->dropColumn('invoice_deductions_total');
        });
    }
};
