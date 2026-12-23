<?php

use App\Domains\Numbering\DocumentNumberPattern;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_number_configurations', function (Blueprint $table) {
            $table->string('numbering_pattern', 64)->nullable()->after('numbering_scope');
        });

        DB::table('document_number_configurations')
            ->orderBy('id')
            ->each(function (object $row): void {
                DB::table('document_number_configurations')
                    ->where('id', $row->id)
                    ->update([
                        'numbering_pattern' => DocumentNumberPattern::fromLegacy(
                            $row->prefix,
                            $row->suffix,
                            (bool) $row->include_financial_year,
                            (bool) $row->include_branch_code,
                        ),
                    ]);
            });
    }

    public function down(): void
    {
        Schema::table('document_number_configurations', function (Blueprint $table) {
            $table->dropColumn('numbering_pattern');
        });
    }
};
