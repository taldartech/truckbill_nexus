<?php

use App\Support\Database\SoftDeleteUniqueIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_purchases', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignUuid('store_id')->constrained('fleet_stores')->restrictOnDelete();
            $table->string('purchase_number', 64);
            $table->foreignUuid('supplier_party_id')->constrained('parties')->restrictOnDelete();
            $table->string('supplier_invoice_number', 80);
            $table->string('supplier_invoice_normalized', 80);
            $table->date('supplier_invoice_date');
            $table->date('receipt_date');
            $table->string('gst_type', 24)->default('intra_state');
            $table->decimal('subtotal_amount', 14, 2)->default(0);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('cgst_amount', 14, 2)->default(0);
            $table->decimal('sgst_amount', 14, 2)->default(0);
            $table->decimal('igst_amount', 14, 2)->default(0);
            $table->decimal('gst_amount', 14, 2)->default(0);
            $table->decimal('additional_charges', 14, 2)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->string('payment_status', 24)->default('credit');
            $table->decimal('paid_amount', 14, 2)->default(0);
            $table->decimal('returned_amount', 14, 2)->default(0);
            $table->string('payment_mode', 32)->nullable();
            $table->foreignUuid('bank_cash_account_id')->nullable()->constrained('bank_cash_accounts')->nullOnDelete();
            $table->string('status', 24)->default('received');
            $table->text('remarks')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('cancellation_remark')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'branch_id', 'receipt_date'], 'inv_purchases_co_br_date_idx');
            $table->index(['company_id', 'supplier_party_id', 'status'], 'inv_purchases_co_supplier_idx');
            $table->index(['company_id', 'store_id', 'receipt_date'], 'inv_purchases_co_store_idx');
        });

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'inventory_purchases',
            'inv_purchases_number_unique',
            ['company_id', 'purchase_number'],
        );

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'inventory_purchases',
            'inv_purchases_supplier_invoice_unique',
            ['company_id', 'supplier_party_id', 'supplier_invoice_normalized'],
            "status <> 'cancelled'",
        );

        Schema::create('inventory_purchase_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('inventory_purchase_id')->constrained('inventory_purchases')->cascadeOnDelete();
            $table->foreignUuid('spare_part_id')->constrained('spare_parts')->restrictOnDelete();
            $table->decimal('quantity', 15, 3);
            $table->decimal('returned_quantity', 15, 3)->default(0);
            $table->decimal('unit_rate', 16, 4);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('gst_rate_percent', 6, 3)->default(0);
            $table->decimal('gst_amount', 14, 2)->default(0);
            $table->decimal('apportioned_charge_amount', 14, 4)->default(0);
            $table->decimal('effective_unit_cost', 16, 6);
            $table->decimal('line_total', 14, 2);
            $table->unsignedSmallInteger('warranty_months')->nullable();
            $table->date('warranty_expiry_date')->nullable();
            $table->foreignUuid('stock_movement_id')->nullable()->constrained('stock_movements')->nullOnDelete();
            $table->json('serialized_specs')->nullable();
            $table->text('remarks')->nullable();
            $table->timestamps();

            $table->index(['inventory_purchase_id', 'spare_part_id'], 'inv_purchase_items_parent_part_idx');
        });

        Schema::create('inventory_purchase_returns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignUuid('inventory_purchase_id')->constrained('inventory_purchases')->restrictOnDelete();
            $table->foreignUuid('store_id')->constrained('fleet_stores')->restrictOnDelete();
            $table->foreignUuid('supplier_party_id')->constrained('parties')->restrictOnDelete();
            $table->string('return_number', 64);
            $table->date('return_date');
            $table->decimal('subtotal_amount', 14, 2)->default(0);
            $table->decimal('cgst_amount', 14, 2)->default(0);
            $table->decimal('sgst_amount', 14, 2)->default(0);
            $table->decimal('igst_amount', 14, 2)->default(0);
            $table->decimal('gst_amount', 14, 2)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->string('settlement_type', 32)->default('vendor_credit');
            $table->foreignUuid('bank_cash_account_id')->nullable()->constrained('bank_cash_accounts')->nullOnDelete();
            $table->string('status', 24)->default('posted');
            $table->string('reason', 240);
            $table->text('remarks')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'inventory_purchase_id'], 'inv_purchase_ret_purchase_idx');
            $table->index(['company_id', 'supplier_party_id', 'return_date'], 'inv_purchase_ret_supplier_idx');
        });

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'inventory_purchase_returns',
            'inv_purchase_returns_number_unique',
            ['company_id', 'return_number'],
        );

        Schema::create('inventory_purchase_return_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('inventory_purchase_return_id');
            $table->uuid('inventory_purchase_item_id');
            $table->uuid('spare_part_id');
            $table->decimal('quantity', 15, 3);
            $table->decimal('unit_cost', 16, 6);
            $table->decimal('gst_rate_percent', 6, 3)->default(0);
            $table->decimal('gst_amount', 14, 2)->default(0);
            $table->decimal('line_total', 14, 2);
            $table->uuid('stock_movement_id')->nullable();
            $table->timestamps();

            $table->foreign('inventory_purchase_return_id', 'inv_pr_items_return_fk')
                ->references('id')->on('inventory_purchase_returns')->cascadeOnDelete();
            $table->foreign('inventory_purchase_item_id', 'inv_pr_items_item_fk')
                ->references('id')->on('inventory_purchase_items')->restrictOnDelete();
            $table->foreign('spare_part_id', 'inv_pr_items_part_fk')
                ->references('id')->on('spare_parts')->restrictOnDelete();
            $table->foreign('stock_movement_id', 'inv_pr_items_mov_fk')
                ->references('id')->on('stock_movements')->nullOnDelete();

            $table->index(['inventory_purchase_return_id', 'spare_part_id'], 'inv_pr_items_parent_part_idx');
        });

        Schema::table('vendor_expense_payments', function (Blueprint $table) {
            $table->uuid('inventory_purchase_id')->nullable()->after('trip_expense_id');
            $table->uuid('maintenance_record_id')->nullable()->after('inventory_purchase_id');
            $table->foreign('inventory_purchase_id', 'vep_inv_purchase_fk')
                ->references('id')->on('inventory_purchases')->nullOnDelete();
            $table->index(['company_id', 'inventory_purchase_id'], 'vep_co_inv_purchase_idx');
            $table->index(['company_id', 'maintenance_record_id'], 'vep_co_maintenance_idx');
        });
    }

    public function down(): void
    {
        Schema::table('vendor_expense_payments', function (Blueprint $table) {
            $table->dropIndex('vep_co_inv_purchase_idx');
            $table->dropIndex('vep_co_maintenance_idx');
            $table->dropForeign('vep_inv_purchase_fk');
            $table->dropColumn(['inventory_purchase_id', 'maintenance_record_id']);
        });

        Schema::dropIfExists('inventory_purchase_return_items');
        SoftDeleteUniqueIndex::dropUniqueConstraintOrIndexIfExists('inventory_purchase_returns', 'inv_purchase_returns_number_unique');
        Schema::dropIfExists('inventory_purchase_returns');
        Schema::dropIfExists('inventory_purchase_items');
        SoftDeleteUniqueIndex::dropUniqueConstraintOrIndexIfExists('inventory_purchases', 'inv_purchases_supplier_invoice_unique');
        SoftDeleteUniqueIndex::dropUniqueConstraintOrIndexIfExists('inventory_purchases', 'inv_purchases_number_unique');
        Schema::dropIfExists('inventory_purchases');
    }
};
