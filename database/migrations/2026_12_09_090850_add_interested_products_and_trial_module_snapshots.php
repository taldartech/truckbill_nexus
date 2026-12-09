<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lead multi-product interest, invitation product snapshot, and trial module scope.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_leads', function (Blueprint $table) {
            $table->json('interested_products')->nullable()->after('interested_product');
        });

        Schema::table('lead_onboarding_invitations', function (Blueprint $table) {
            $table->json('interested_products_snapshot')->nullable()->after('lead_id');
        });

        Schema::table('company_subscription_trials', function (Blueprint $table) {
            $table->json('trialed_modules')->nullable()->after('owner_user_id');
        });

        $this->backfillLeadProducts();
    }

    public function down(): void
    {
        Schema::table('company_subscription_trials', function (Blueprint $table) {
            $table->dropColumn('trialed_modules');
        });

        Schema::table('lead_onboarding_invitations', function (Blueprint $table) {
            $table->dropColumn('interested_products_snapshot');
        });

        Schema::table('crm_leads', function (Blueprint $table) {
            $table->dropColumn('interested_products');
        });
    }

    private function backfillLeadProducts(): void
    {
        foreach (DB::table('crm_leads')->select(['id', 'interested_product'])->orderBy('id')->cursor() as $row) {
            $legacy = strtolower(trim((string) ($row->interested_product ?? '')));
            $products = match ($legacy) {
                'broker' => ['broker'],
                'ownfleet' => ['ownfleet'],
                'partload' => ['partload'],
                'combined' => ['broker', 'ownfleet', 'partload'],
                default => [],
            };

            DB::table('crm_leads')->where('id', $row->id)->update([
                'interested_products' => json_encode($products, JSON_THROW_ON_ERROR),
            ]);
        }
    }
};
