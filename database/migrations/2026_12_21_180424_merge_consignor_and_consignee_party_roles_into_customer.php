<?php

use App\Domains\Master\Party\ObsoletePartyRoleMerger;
use Illuminate\Database\Migrations\Migration;

/**
 * Consignor and Consignee cease to be Party Master roles.
 * Existing assignments become Customer; duplicate Customer rows are not created.
 * Transactional Consignor / Consignee fields and historical party IDs stay unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(ObsoletePartyRoleMerger::class)->merge();
    }

    public function down(): void
    {
        // Role identity cannot be restored: Customer rows may have existed before the merge.
    }
};
