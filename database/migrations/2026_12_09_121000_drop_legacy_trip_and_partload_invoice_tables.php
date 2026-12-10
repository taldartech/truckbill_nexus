<?php

use App\Support\Database\SoftDeleteUniqueIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('trip_invoice_payments');
        Schema::dropIfExists('trip_invoice_charges');
        Schema::dropIfExists('trip_invoice_lines');
        SoftDeleteUniqueIndex::dropIndexIfExists('trip_invoices', 'trip_invoices_company_number_active_unique');
        Schema::dropIfExists('trip_invoices');

        Schema::dropIfExists('partload_invoice_payments');
        Schema::dropIfExists('partload_invoice_lines');
        SoftDeleteUniqueIndex::dropIndexIfExists('partload_invoices', 'partload_invoices_company_number_active_unique');
        Schema::dropIfExists('partload_invoices');
    }

    public function down(): void
    {
        // Legacy tables intentionally dropped in favor of unified broker_invoices.
    }
};
