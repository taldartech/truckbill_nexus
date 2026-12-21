<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant-scoped lookup indexes for Quick Bilty Search.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lorry_receipts', function (Blueprint $table): void {
            $table->index(
                ['company_id', 'branch_id', 'lr_number'],
                'lorry_receipts_company_branch_lr_number_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::table('lorry_receipts', function (Blueprint $table): void {
            $table->dropIndex('lorry_receipts_company_branch_lr_number_idx');
        });
    }
};
