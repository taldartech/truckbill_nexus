<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\ExpenseImport;

use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportKind;
use App\Support\Import\SimpleXlsxTemplate;
use Symfony\Component\HttpFoundation\Response;

final class ExpenseImportTemplateFactory
{
    public function __construct(
        private readonly ExpenseImportFieldCatalog $catalog = new ExpenseImportFieldCatalog,
    ) {}

    public function download(ExpenseImportKind $kind): Response
    {
        $fields = array_values(array_filter(
            $this->catalog->fields($kind),
            static fn (array $field): bool => $field['template'],
        ));
        $required = array_column(
            array_filter($fields, static fn (array $field): bool => $field['required']),
            'label',
        );

        $bytes = (new SimpleXlsxTemplate)->build(
            dataSheetName: $kind->label(),
            headers: array_column($fields, 'label'),
            requiredHeaders: $required,
            instructions: [],
            dropdowns: $kind === ExpenseImportKind::Fuel
                ? [['header' => 'Vendor Due', 'values' => ['Yes', 'No']]]
                : [],
            withInstructions: false,
        );

        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$kind->value.'_expense_template.xlsx"',
        ]);
    }
}
