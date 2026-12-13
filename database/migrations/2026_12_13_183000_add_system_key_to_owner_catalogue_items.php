<?php

declare(strict_types=1);

use App\Support\Database\SoftDeleteUniqueIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('owner_catalogue_items', function (Blueprint $table): void {
            $table->string('system_key', 32)->nullable();
        });

        SoftDeleteUniqueIndex::addCheckConstraint(
            'owner_catalogue_items',
            'owner_catalogue_items_system_key_check',
            "system_key IS NULL OR (catalogue_type = 'expense_category' AND system_key IN ('fuel', 'rto'))",
        );

        SoftDeleteUniqueIndex::createActiveUniqueIndex(
            'owner_catalogue_items',
            'owner_catalogue_system_key_active_unique',
            ['owner_user_id', 'catalogue_type', 'system_key'],
            extraWhere: 'system_key IS NOT NULL',
        );
    }

    public function down(): void
    {
        SoftDeleteUniqueIndex::dropIndexIfExists(
            'owner_catalogue_items',
            'owner_catalogue_system_key_active_unique',
        );
        SoftDeleteUniqueIndex::dropCheckConstraintIfExists(
            'owner_catalogue_items',
            'owner_catalogue_items_system_key_check',
        );

        Schema::table('owner_catalogue_items', function (Blueprint $table): void {
            $table->dropColumn('system_key');
        });
    }
};
