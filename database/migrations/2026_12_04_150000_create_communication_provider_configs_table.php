<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('communication_provider_configs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('channel', 32);
            $table->string('provider_key', 64)->unique();
            $table->string('display_name', 191);
            $table->boolean('is_enabled')->default(false);
            $table->boolean('is_sandbox')->default(false);
            $table->string('provider_account_ref', 191)->nullable();
            $table->string('sender_identity', 191)->nullable();
            $table->json('supported_channels')->nullable();
            $table->json('capabilities')->nullable();
            $table->text('credentials_encrypted')->nullable();
            $table->string('health_status', 32)->default('unconfigured');
            $table->timestamp('last_health_check_at')->nullable();
            $table->string('last_health_message', 512)->nullable();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['channel', 'is_enabled'], 'comm_provider_cfg_ch_en_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('communication_provider_configs');
    }
};
