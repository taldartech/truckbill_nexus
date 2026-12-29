<?php

namespace App\Http\Requests\Owner;

use App\Domains\Print\InvoicePrintTerms;
use App\Rules\IndianMobileNumber;
use Illuminate\Foundation\Http\FormRequest;

class UpdateInvoicePrintTermsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $phone = $this->input('invoice_print_phone');
        $email = $this->input('invoice_print_email');

        $this->merge([
            'invoice_terms_enabled' => $this->boolean('invoice_terms_enabled'),
            'invoice_print_phone' => is_string($phone) && trim($phone) !== ''
                ? IndianMobileNumber::normalizeExternal($phone)
                : null,
            'invoice_print_email' => is_string($email) && trim($email) !== ''
                ? trim($email)
                : null,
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
            'invoice_print_phone' => ['nullable', 'string', new IndianMobileNumber],
            'invoice_print_email' => ['nullable', 'email', 'max:'.InvoicePrintTerms::EMAIL_MAX_LENGTH],
        ];
    }
}
