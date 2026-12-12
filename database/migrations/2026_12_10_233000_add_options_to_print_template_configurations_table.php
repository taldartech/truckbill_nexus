<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('print_template_configurations', 'options')) {
            Schema::table('print_template_configurations', function (Blueprint $table): void {
                $table->json('options')->nullable()->after('copies');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('print_template_configurations', 'options')) {
            Schema::table('print_template_configurations', function (Blueprint $table): void {
                $table->dropColumn('options');
            });
        }
    }
};
