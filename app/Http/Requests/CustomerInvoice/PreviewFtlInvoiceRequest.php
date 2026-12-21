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
            'lorry_receipt_ids' => ['required_without:trip_route_leg_ids', 'array', 'max:500'],
            'lorry_receipt_ids.*' => ['required', 'uuid', 'distinct'],
            'trip_route_leg_ids' => ['required_without:lorry_receipt_ids', 'array', 'max:500'],
            'trip_route_leg_ids.*' => ['required', 'uuid', 'distinct'],
            'invoice_id' => ['nullable', 'uuid'],
            'particulars_mode' => ['nullable', 'string', 'in:separate_lines,combined_freight'],
            'charges' => ['nullable', 'array'],
            'charges.*.charge_type' => ['required_with:charges', 'string'],
            'charges.*.description' => ['required_with:charges', 'string', 'max:255'],
            'charges.*.amount' => ['required_with:charges', 'numeric', 'min:0.01'],
            'charges.*.tax_treatment' => ['nullable', 'string', 'in:taxable'],
            'deductions' => ['nullable', 'array'],
            'deductions.*.description' => ['required_with:deductions', 'string', 'max:255'],
            'deductions.*.amount' => ['required_with:deductions', 'numeric', 'min:0.01'],
            'deductions.*.tax_treatment' => ['nullable', 'string', 'in:taxable'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'charges.*.tax_treatment.in' => 'Additional charges are included in GST and cannot be applied after GST.',
            'deductions.*.tax_treatment.in' => 'Deductions reduce the taxable value before GST. After-GST rebates are not allowed on the invoice.',
        ];
    }

    /**
     * @return list<string>
     */
    public function lorryReceiptIds(): array
    {
        return array_values(array_map('strval', (array) $this->validated('lorry_receipt_ids', [])));
    }

    /**
     * @return list<string>
     */
    public function tripRouteLegIds(): array
    {
        return array_values(array_map('strval', (array) $this->validated('trip_route_leg_ids', [])));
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
