<?php

use App\Support\Database\SoftDeleteUniqueIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Enable per-leg and per-allocation customer billing on a single OwnFleet LorryReceipt + Trip:
 * - `lorry_receipts.billing_scope`: server-managed 'whole_lr' (default) vs 'leg_wise'
 * - `trip_route_legs.billing_customer_party_id`: optional per-leg payer (falls back to LR customer)
 * - `trip_drop_pickup_allocations.billing_customer_party_id`: optional per-allocation payer
 * - `broker_invoice_lines.trip_route_leg_id` & `trip_drop_pickup_allocation_id`: optional links with active uniqueness
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lorry_receipts', function (Blueprint $table): void {
            $table->string('billing_scope', 24)->default('whole_lr')->after('billing_customer_party_id');
        });

        Schema::table('trip_route_legs', function (Blueprint $table): void {
            $table->uuid('billing_customer_party_id')->nullable()->after('consignee_party_id');
            $table->unique(['company_id', 'id'], 'trip_route_legs_company_id_unique');
            $table->foreign(['company_id', 'billing_customer_party_id'], 'trip_route_legs_company_billing_customer_fk')
                ->references(['company_id', 'id'])
                ->on('parties')
                ->restrictOnDelete();
        });

        Schema::table('trip_drop_pickup_allocations', function (Blueprint $table): void {
            $table->uuid('billing_customer_party_id')->nullable()->after('lorry_receipt_id');
            $table->unique(['company_id', 'id'], 'trip_allocations_company_id_unique');
            $table->foreign(['company_id', 'billing_customer_party_id'], 'trip_allocations_company_billing_customer_fk')
                ->references(['company_id', 'id'])
                ->on('parties')
                ->restrictOnDelete();
        });

        Schema::table('broker_invoice_lines', function (Blueprint $table): void {
            $table->uuid('trip_route_leg_id')->nullable()->after('lorry_receipt_id');
            $table->uuid('trip_drop_pickup_allocation_id')->nullable()->after('trip_route_leg_id');
            $table->foreign(['company_id', 'trip_route_leg_id'], 'broker_inv_lines_company_leg_fk')
                ->references(['company_id', 'id'])
                ->on('trip_route_legs')
                ->restrictOnDelete();
            $table->foreign(['company_id', 'trip_drop_pickup_allocation_id'], 'broker_inv_lines_company_allocation_fk')
                ->references(['company_id', 'id'])
                ->on('trip_drop_pickup_allocations')
                ->restrictOnDelete();
        });

        SoftDeleteUniqueIndex::dropIndexIfExists(
            'broker_invoice_lines',
            'broker_inv_lines_company_lr_active_unique',
        );

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'broker_invoice_lines',
            'broker_inv_lines_company_lr_active_unique',
            ['company_id', 'lorry_receipt_id'],
            'lorry_receipt_id IS NOT NULL AND trip_route_leg_id IS NULL AND trip_drop_pickup_allocation_id IS NULL',
        );

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'broker_invoice_lines',
            'broker_inv_lines_company_leg_active_unique',
            ['company_id', 'trip_route_leg_id'],
            'trip_route_leg_id IS NOT NULL',
        );

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'broker_invoice_lines',
            'broker_inv_lines_company_allocation_active_unique',
            ['company_id', 'trip_drop_pickup_allocation_id'],
            'trip_drop_pickup_allocation_id IS NOT NULL',
        );
    }

    public function down(): void
    {
        SoftDeleteUniqueIndex::dropIndexIfExists(
            'broker_invoice_lines',
            'broker_inv_lines_company_allocation_active_unique',
        );
        SoftDeleteUniqueIndex::dropIndexIfExists(
            'broker_invoice_lines',
            'broker_inv_lines_company_leg_active_unique',
        );
        SoftDeleteUniqueIndex::dropIndexIfExists(
            'broker_invoice_lines',
            'broker_inv_lines_company_lr_active_unique',
        );

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'broker_invoice_lines',
            'broker_inv_lines_company_lr_active_unique',
            ['company_id', 'lorry_receipt_id'],
            'lorry_receipt_id IS NOT NULL',
        );

        Schema::table('broker_invoice_lines', function (Blueprint $table): void {
            $table->dropForeign('broker_inv_lines_company_allocation_fk');
            $table->dropForeign('broker_inv_lines_company_leg_fk');
            $table->dropColumn(['trip_drop_pickup_allocation_id', 'trip_route_leg_id']);
        });

        Schema::table('trip_drop_pickup_allocations', function (Blueprint $table): void {
            $table->dropForeign('trip_allocations_company_billing_customer_fk');
            $table->dropUnique('trip_allocations_company_id_unique');
            $table->dropColumn('billing_customer_party_id');
        });

        Schema::table('trip_route_legs', function (Blueprint $table): void {
            $table->dropForeign('trip_route_legs_company_billing_customer_fk');
            $table->dropUnique('trip_route_legs_company_id_unique');
            $table->dropColumn('billing_customer_party_id');
        });

        Schema::table('lorry_receipts', function (Blueprint $table): void {
            $table->dropColumn('billing_scope');
        });
    }
};
