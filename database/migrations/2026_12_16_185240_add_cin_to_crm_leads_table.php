<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'crm_leads';

    private const CIN_INDEX = 'crm_leads_cin_idx';

    private const CIN_ACTIVE_UNIQUE = 'crm_leads_cin_active_unique';

    public function up(): void
    {
        Schema::table(self::TABLE, function (Blueprint $table): void {
            if (! Schema::hasColumn(self::TABLE, 'cin')) {
                $table->string('cin', 21)->nullable()->after('company_name');
            }

            if (! $this->hasIndex(self::TABLE, self::CIN_INDEX)) {
                $table->index('cin', self::CIN_INDEX);
            }
        });

        // Soft-delete–aware case-insensitive uniqueness is PostgreSQL-only.
        // MySQL relies on application enforcement (LeadService::assertCinAvailable).
        if ($this->isPgsql() && ! $this->hasIndex(self::TABLE, self::CIN_ACTIVE_UNIQUE)) {
            DB::statement(
                'CREATE UNIQUE INDEX '.self::CIN_ACTIVE_UNIQUE
                .' ON '.self::TABLE.' (lower(cin)) WHERE deleted_at IS NULL AND cin IS NOT NULL',
            );
        }
    }

    public function down(): void
    {
        if ($this->isPgsql() && $this->hasIndex(self::TABLE, self::CIN_ACTIVE_UNIQUE)) {
            DB::statement('DROP INDEX IF EXISTS '.self::CIN_ACTIVE_UNIQUE);
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            if ($this->hasIndex(self::TABLE, self::CIN_INDEX)) {
                $table->dropIndex(self::CIN_INDEX);
            }

            if (Schema::hasColumn(self::TABLE, 'cin')) {
                $table->dropColumn('cin');
            }
        });
    }

    private function isPgsql(): bool
    {
        return Schema::getConnection()->getDriverName() === 'pgsql';
    }

    private function hasIndex(string $table, string $name): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['name'] ?? null) === $name) {
                return true;
            }
        }

        return false;
    }
};
