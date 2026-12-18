<?php

namespace App\Http\Requests\CustomerInvoice;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Unified FTL invoice revision; the Edit Remark is mandatory and audited. Lifecycle restrictions
 * (payments, cancellation, accounting periods) are enforced by `FtlInvoiceService`.
 */
class UpdateFtlInvoiceRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'lorry_receipt_ids' => ['required_without:trip_route_leg_ids', 'array', 'max:500'],
            'lorry_receipt_ids.*' => ['required', 'uuid', 'distinct'],
            'trip_route_leg_ids' => ['required_without:lorry_receipt_ids', 'array', 'max:500'],
            'trip_route_leg_ids.*' => ['required', 'uuid', 'distinct'],
            'invoice_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'remark' => ['nullable', 'string', 'max:500'],
            'edit_remark' => ['required', 'string', 'max:1000'],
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
            'lorry_receipt_ids.required' => 'Keep at least one Bilty on the invoice.',
            'lorry_receipt_ids.min' => 'Keep at least one Bilty on the invoice.',
            'invoice_date.required' => 'Enter the Invoice Date.',
            'edit_remark.required' => 'Enter the Edit Remark.',
            'charges.*.tax_treatment.in' => 'Additional charges are included in GST and cannot be applied after GST.',
            'deductions.*.tax_treatment.in' => 'Deductions reduce the taxable value before GST. After-GST rebates are not allowed on the invoice.',
        ];
    }

    /**
     * @return array{lorry_receipt_ids: list<string>, invoice_date: string, due_date: string|null, remark: string|null, edit_remark: string}
     */
    public function payload(): array
    {
        return [
            'lorry_receipt_ids' => array_values(array_map('strval', (array) $this->validated('lorry_receipt_ids', []))),
            'trip_route_leg_ids' => array_values(array_map('strval', (array) $this->validated('trip_route_leg_ids', []))),
            'invoice_date' => $this->string('invoice_date')->toString(),
            'due_date' => $this->filled('due_date') ? $this->string('due_date')->toString() : null,
            'remark' => $this->filled('remark') ? $this->string('remark')->toString() : null,
            'edit_remark' => $this->string('edit_remark')->toString(),
            'particulars_mode' => $this->filled('particulars_mode') ? $this->string('particulars_mode')->toString() : null,
            'charges' => array_values(array_filter((array) $this->input('charges', []), static fn (mixed $row): bool => is_array($row))),
            'deductions' => array_values(array_filter((array) $this->input('deductions', []), static fn (mixed $row): bool => is_array($row))),
        ];
    }
}
