<?php

namespace App\Http\Requests\Owner;

use App\Domains\Print\InvoicePrintTerms;
use Illuminate\Foundation\Http\FormRequest;

class UpdateInvoicePrintTermsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'invoice_terms_enabled' => $this->boolean('invoice_terms_enabled'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'company' => ['nullable', 'uuid'],
            'invoice_terms_enabled' => ['required', 'boolean'],
            'invoice_terms' => ['nullable', 'string', 'max:'.InvoicePrintTerms::MAX_LENGTH],
        ];
    }
}
