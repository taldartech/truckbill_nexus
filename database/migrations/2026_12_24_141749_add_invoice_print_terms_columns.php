<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->boolean('invoice_terms_enabled')->default(false);
            $table->text('invoice_terms')->nullable();
        });

        Schema::table('broker_invoices', function (Blueprint $table): void {
            $table->json('print_terms_snapshot')->nullable();
        });

        Schema::table('platform_billing_profiles', function (Blueprint $table): void {
            $table->boolean('print_invoice_terms')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('platform_billing_profiles', function (Blueprint $table): void {
            $table->dropColumn('print_invoice_terms');
        });

        Schema::table('broker_invoices', function (Blueprint $table): void {
            $table->dropColumn('print_terms_snapshot');
        });

        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn(['invoice_terms_enabled', 'invoice_terms']);
        });
    }
};
