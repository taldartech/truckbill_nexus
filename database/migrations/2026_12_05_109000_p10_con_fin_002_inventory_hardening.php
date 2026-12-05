<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_purchase_returns', function (Blueprint $table): void {
            $table->decimal('inventory_value_amount', 14, 4)->default(0)->after('subtotal_amount');
            $table->decimal('valuation_difference_amount', 14, 4)->default(0)->after('inventory_value_amount');
        });

        Schema::table('inventory_purchase_return_items', function (Blueprint $table): void {
            $table->decimal('inventory_value_amount', 14, 4)->default(0)->after('unit_cost');
            $table->decimal('valuation_difference_amount', 14, 4)->default(0)->after('inventory_value_amount');
        });

        Schema::table('tyre_retreads', function (Blueprint $table): void {
            $table->boolean('store_stock_deducted_on_dispatch')->default(false)->after('dispatch_condition');
        });
    }

    public function down(): void
    {
        Schema::table('tyre_retreads', function (Blueprint $table): void {
            $table->dropColumn('store_stock_deducted_on_dispatch');
        });

        Schema::table('inventory_purchase_return_items', function (Blueprint $table): void {
            $table->dropColumn(['inventory_value_amount', 'valuation_difference_amount']);
        });

        Schema::table('inventory_purchase_returns', function (Blueprint $table): void {
            $table->dropColumn(['inventory_value_amount', 'valuation_difference_amount']);
        });
    }
};
