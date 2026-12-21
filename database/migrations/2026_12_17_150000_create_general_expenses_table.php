<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('general_expenses', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('branch_id');
            $table->date('expense_date');
            $table->decimal('amount', 18, 2);
            $table->uuid('payment_mode_id');
            $table->uuid('paid_from_bank_cash_account_id');
            $table->string('paid_to', 20)->nullable();
            $table->text('remarks')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign(['company_id', 'branch_id'], 'general_expenses_company_branch_fk')
                ->references(['company_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();
            $table->foreign('payment_mode_id')->references('id')->on('payment_modes')->restrictOnDelete();
            $table->foreign(['company_id', 'paid_from_bank_cash_account_id'], 'general_expenses_company_bank_fk')
                ->references(['company_id', 'id'])
                ->on('bank_cash_accounts')
                ->restrictOnDelete();
            $table->unique(['company_id', 'id']);
            $table->index(['company_id', 'branch_id', 'expense_date'], 'general_expenses_company_branch_date_idx');
            $table->index(['company_id', 'branch_id', 'payment_mode_id'], 'general_expenses_company_branch_mode_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('general_expenses');
    }
};
