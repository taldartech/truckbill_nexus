<?php

declare(strict_types=1);

use App\Support\Database\SoftDeleteUniqueIndex;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        SoftDeleteUniqueIndex::addCheckConstraint(
            'broker_invoice_charges',
            'broker_invoice_charges_entry_kind_check',
            "entry_kind IN ('charge', 'deduction')",
        );

        SoftDeleteUniqueIndex::addCheckConstraint(
            'broker_invoice_charges',
            'broker_invoice_charges_tax_treatment_check',
            "tax_treatment IN ('taxable')",
        );
    }

    public function down(): void
    {
        SoftDeleteUniqueIndex::dropCheckConstraintIfExists(
            'broker_invoice_charges',
            'broker_invoice_charges_tax_treatment_check',
        );
        SoftDeleteUniqueIndex::dropCheckConstraintIfExists(
            'broker_invoice_charges',
            'broker_invoice_charges_entry_kind_check',
        );
    }
};
