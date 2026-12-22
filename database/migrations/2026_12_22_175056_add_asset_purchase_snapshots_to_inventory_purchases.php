<?php

use App\Support\Database\SoftDeleteUniqueIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_purchases', function (Blueprint $table) {
            $table->string('supplier_invoice_number', 80)->nullable()->change();
            $table->string('supplier_invoice_normalized', 80)->nullable()->change();
            $table->date('supplier_invoice_date')->nullable()->change();
            $table->string('supplier_gstin', 15)->nullable();
            $table->boolean('supplier_gst_applicable')->default(true);
            $table->string('supplier_state_snapshot', 80)->nullable();
            $table->string('buyer_gstin', 15)->nullable();
            $table->string('buyer_gst_registration_type', 24)->nullable();
            $table->string('buyer_state_snapshot', 80)->nullable();
            $table->string('place_of_supply', 80)->nullable();
            $table->boolean('gst_inclusive')->default(false);
            $table->boolean('itc_eligible')->default(true);
            $table->decimal('round_off_amount', 14, 2)->default(0);
            $table->json('tax_treatment_snapshot')->nullable();
        });

        SoftDeleteUniqueIndex::dropIndexIfExists(
            'inventory_purchases',
            'inv_purchases_supplier_invoice_unique',
        );

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'inventory_purchases',
            'inv_purchases_supplier_invoice_unique',
            ['company_id', 'supplier_party_id', 'supplier_invoice_normalized'],
            "status <> 'cancelled' AND supplier_invoice_normalized IS NOT NULL AND supplier_invoice_normalized <> ''",
        );

        Schema::table('inventory_purchase_items', function (Blueprint $table) {
            $table->string('item_name_snapshot', 160)->nullable();
            $table->string('brand_snapshot', 80)->nullable();
            $table->string('model_snapshot', 120)->nullable();
            $table->string('hsn_code_snapshot', 16)->nullable();
            $table->string('unit_snapshot', 32)->nullable();
            $table->string('classification_snapshot', 32)->nullable();
            $table->decimal('taxable_amount', 14, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('inventory_purchase_items', function (Blueprint $table) {
            $table->dropColumn([
                'item_name_snapshot',
                'brand_snapshot',
                'model_snapshot',
                'hsn_code_snapshot',
                'unit_snapshot',
                'classification_snapshot',
                'taxable_amount',
            ]);
        });

        SoftDeleteUniqueIndex::dropIndexIfExists(
            'inventory_purchases',
            'inv_purchases_supplier_invoice_unique',
        );

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'inventory_purchases',
            'inv_purchases_supplier_invoice_unique',
            ['company_id', 'supplier_party_id', 'supplier_invoice_normalized'],
            "status <> 'cancelled'",
        );

        Schema::table('inventory_purchases', function (Blueprint $table) {
            $table->dropColumn([
                'supplier_gstin',
                'supplier_gst_applicable',
                'supplier_state_snapshot',
                'buyer_gstin',
                'buyer_gst_registration_type',
                'buyer_state_snapshot',
                'place_of_supply',
                'gst_inclusive',
                'itc_eligible',
                'round_off_amount',
                'tax_treatment_snapshot',
            ]);
        });
    }
};
