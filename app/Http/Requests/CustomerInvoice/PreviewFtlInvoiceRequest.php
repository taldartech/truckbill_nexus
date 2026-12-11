<?php

namespace App\Http\Requests\CustomerInvoice;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Live FTL invoice amounts for a selection; `invoice_id` previews a revision of that invoice.
 */
class PreviewFtlInvoiceRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'billing_customer_party_id' => ['required', 'uuid'],
            'lorry_receipt_ids' => ['required', 'array', 'min:1', 'max:500'],
            'lorry_receipt_ids.*' => ['required', 'uuid', 'distinct'],
            'invoice_id' => ['nullable', 'uuid'],
            'particulars_mode' => ['nullable', 'string', 'in:separate_lines,combined_freight'],
            'charges' => ['nullable', 'array'],
            'charges.*.charge_type' => ['required_with:charges', 'string'],
            'charges.*.description' => ['required_with:charges', 'string', 'max:255'],
            'charges.*.amount' => ['required_with:charges', 'numeric', 'min:0.01'],
            'charges.*.tax_treatment' => ['nullable', 'string', 'in:taxable,non_taxable'],
            'deductions' => ['nullable', 'array'],
            'deductions.*.description' => ['required_with:deductions', 'string', 'max:255'],
            'deductions.*.amount' => ['required_with:deductions', 'numeric', 'min:0.01'],
            'deductions.*.tax_treatment' => ['required_with:deductions', 'string', 'in:taxable,non_taxable'],
        ];
    }

    /**
     * @return list<string>
     */
    public function lorryReceiptIds(): array
    {
        return array_values(array_map('strval', (array) $this->validated('lorry_receipt_ids')));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function charges(): array
    {
        return array_values(array_filter(
            (array) $this->input('charges', []),
            static fn (mixed $row): bool => is_array($row),
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function deductions(): array
    {
        return array_values(array_filter(
            (array) $this->input('deductions', []),
            static fn (mixed $row): bool => is_array($row),
        ));
    }
}
