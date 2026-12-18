<?php

namespace App\Http\Requests\CustomerInvoice;

use App\Domains\CustomerInvoice\Ftl\FtlInvoiceAccess;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Unified FTL invoice creation. Authorization runs before validation so unauthorized actors
 * receive 403 instead of field errors. Branch access, Bilty eligibility and invoice-number
 * uniqueness remain enforced by the controller and `FtlInvoiceService`.
 */
class StoreFtlInvoiceRequest extends FormRequest
{
    public function authorize(FtlInvoiceAccess $invoiceAccess): bool
    {
        $user = $this->user();
        $company = $this->route('company');
        $branch = $this->route('branch');

        return $user instanceof User
            && $company instanceof Company
            && $branch instanceof Branch
            && $invoiceAccess->creatableContexts($user, $company, $branch) !== [];
    }

    protected function failedAuthorization(): never
    {
        throw new AuthorizationException('Not authorized to create FTL customer invoices.');
    }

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
            'invoice_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'invoice_number' => ['required', 'string', 'max:64'],
            'suggested_invoice_number' => ['required', 'string', 'max:64'],
            'remark' => ['nullable', 'string', 'max:500'],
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
            'billing_customer_party_id.required' => 'Select the Customer.',
            'lorry_receipt_ids.required' => 'Select at least one Delivered Bilty.',
            'lorry_receipt_ids.min' => 'Select at least one Delivered Bilty.',
            'invoice_date.required' => 'Enter the Invoice Date.',
            'invoice_number.required' => 'Enter the Invoice Number.',
            'charges.*.tax_treatment.in' => 'Additional charges are included in GST and cannot be applied after GST.',
            'deductions.*.tax_treatment.in' => 'Deductions reduce the taxable value before GST. After-GST rebates are not allowed on the invoice.',
        ];
    }

    /**
     * @return array{billing_customer_party_id: string, lorry_receipt_ids: list<string>, invoice_date: string, due_date: string|null, invoice_number: string, suggested_invoice_number: string, remark: string|null}
     */
    public function payload(): array
    {
        return [
            'billing_customer_party_id' => $this->string('billing_customer_party_id')->toString(),
            'lorry_receipt_ids' => array_values(array_map('strval', (array) $this->validated('lorry_receipt_ids', []))),
            'trip_route_leg_ids' => array_values(array_map('strval', (array) $this->validated('trip_route_leg_ids', []))),
            'invoice_date' => $this->string('invoice_date')->toString(),
            'due_date' => $this->filled('due_date') ? $this->string('due_date')->toString() : null,
            'invoice_number' => $this->string('invoice_number')->trim()->toString(),
            'suggested_invoice_number' => $this->string('suggested_invoice_number')->trim()->toString(),
            'remark' => $this->filled('remark') ? $this->string('remark')->toString() : null,
            'particulars_mode' => $this->filled('particulars_mode') ? $this->string('particulars_mode')->toString() : null,
            'charges' => array_values(array_filter((array) $this->input('charges', []), static fn (mixed $row): bool => is_array($row))),
            'deductions' => array_values(array_filter((array) $this->input('deductions', []), static fn (mixed $row): bool => is_array($row))),
        ];
    }
}
