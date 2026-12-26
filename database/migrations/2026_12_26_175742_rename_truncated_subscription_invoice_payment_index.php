<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'subscription_invoice_payments';

    private const SHORT_INDEX = 'si_pay_verify_idx';

    /**
     * PostgreSQL stores identifiers longer than 63 bytes under this truncated name.
     */
    private const TRUNCATED_INDEX = 'subscription_invoice_payments_subscription_invoice_id_verificat';

    public function up(): void
    {
        $this->renameIfPresent(self::TRUNCATED_INDEX, self::SHORT_INDEX);
    }

    public function down(): void
    {
        // The short index name is valid on PostgreSQL and MySQL. Restoring the
        // truncated PostgreSQL identifier would not improve upgraded schemas.
    }

    private function renameIfPresent(string $from, string $to): void
    {
        if (! Schema::hasTable(self::TABLE) || ! $this->hasIndex($from) || $this->hasIndex($to)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) use ($from, $to): void {
            $table->renameIndex($from, $to);
        });
    }

    private function hasIndex(string $name): bool
    {
        foreach (Schema::getIndexes(self::TABLE) as $index) {
            if ($index['name'] === $name) {
                return true;
            }
        }

        return false;
    }
};
