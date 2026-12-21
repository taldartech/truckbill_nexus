<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lorry_receipts', function (Blueprint $table) {
            $table->string('gst_payable_by_selection', 32)->nullable()->after('gst_liability_by');
            $table->uuid('gst_payable_by_party_id')->nullable()->after('gst_payable_by_selection');
            $table->string('gst_payable_by_party_name', 255)->nullable()->after('gst_payable_by_party_id');
            $table->string('gst_payable_by_tax_liability', 16)->nullable()->after('gst_payable_by_party_name');

            $table->foreign('gst_payable_by_party_id')
                ->references('id')
                ->on('parties')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('lorry_receipts', function (Blueprint $table) {
            $table->dropForeign(['gst_payable_by_party_id']);
            $table->dropColumn([
                'gst_payable_by_selection',
                'gst_payable_by_party_id',
                'gst_payable_by_party_name',
                'gst_payable_by_tax_liability',
            ]);
        });
    }
};
