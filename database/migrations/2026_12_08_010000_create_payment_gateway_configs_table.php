<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_gateway_configs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('provider_key', 64)->unique();
            $table->string('display_name', 191);
            $table->boolean('is_enabled')->default(false);
            $table->text('credentials_encrypted')->nullable();
            $table->string('health_status', 32)->default('unconfigured');
            $table->timestamp('last_health_check_at')->nullable();
            $table->string('last_health_message', 512)->nullable();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_gateway_configs');
    }
};
