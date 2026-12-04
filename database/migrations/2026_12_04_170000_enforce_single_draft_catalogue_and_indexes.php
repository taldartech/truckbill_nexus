<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_catalogue_versions', function (Blueprint $table): void {
            $table->string('draft_lock_slot', 32)->nullable()->after('status');
            $table->unique('draft_lock_slot', 'sub_cat_single_draft_uniq');
            $table->index(['status', 'is_active', 'effective_from'], 'sub_cat_status_eff_idx');
        });

        $drafts = DB::table('subscription_catalogue_versions')
            ->where('status', 'draft')
            ->orderByDesc('created_at')
            ->pluck('id');

        if ($drafts->isNotEmpty()) {
            $newestDraftId = $drafts->first();
            DB::table('subscription_catalogue_versions')
                ->where('id', $newestDraftId)
                ->update(['draft_lock_slot' => 'active_draft']);
        }
    }

    public function down(): void
    {
        Schema::table('subscription_catalogue_versions', function (Blueprint $table): void {
            $table->dropUnique('sub_cat_single_draft_uniq');
            $table->dropIndex('sub_cat_status_eff_idx');
            $table->dropColumn('draft_lock_slot');
        });
    }
};
