<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_subscriptions', function (Blueprint $table): void {
            $table->json('contract_snapshot')->nullable();
        });

        Schema::table('company_subscription_items', function (Blueprint $table): void {
            $table->decimal('period_price_snapshot', 12, 2)->nullable();
            $table->unsignedBigInteger('storage_bytes_per_unit_snapshot')->nullable();
            $table->unsignedInteger('credit_units_per_unit_snapshot')->nullable();
            $table->json('required_parent_modules_snapshot')->nullable();
            $table->json('required_parent_addon_codes_snapshot')->nullable();
            $table->string('parent_mode_snapshot', 32)->nullable();
        });

        Schema::table('subscription_catalogue_versions', function (Blueprint $table): void {
            $table->json('commercial_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subscription_catalogue_versions', function (Blueprint $table): void {
            $table->dropColumn('commercial_snapshot');
        });

        Schema::table('company_subscription_items', function (Blueprint $table): void {
            $table->dropColumn([
                'period_price_snapshot',
                'storage_bytes_per_unit_snapshot',
                'credit_units_per_unit_snapshot',
                'required_parent_modules_snapshot',
                'required_parent_addon_codes_snapshot',
                'parent_mode_snapshot',
            ]);
        });

        Schema::table('company_subscriptions', function (Blueprint $table): void {
            $table->dropColumn('contract_snapshot');
        });
    }
};
