<?php

namespace App\Http\Requests\Owner;

use App\Domains\Numbering\Enums\DocumentNumberResetFrequency;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDocumentNumberConfigurationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->input('branch_id') === '') {
            $this->merge(['branch_id' => null]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'document_type' => ['required', 'string', Rule::enum(DocumentNumberType::class)],
            'branch_id' => ['nullable', 'uuid'],
            'numbering_scope' => ['required', 'string', Rule::enum(DocumentNumberScopeType::class)],
            'prefix' => ['nullable', 'string', 'max:32'],
            'suffix' => ['nullable', 'string', 'max:32'],
            'starting_number' => ['required', 'integer', 'min:1'],
            'number_of_digits' => ['required', 'integer', 'min:0', 'max:12'],
            'next_number' => ['required', 'integer', 'min:1'],
            'reset_frequency' => ['required', 'string', Rule::enum(DocumentNumberResetFrequency::class)],
            'include_financial_year' => ['required', 'boolean'],
            'include_branch_code' => ['required', 'boolean'],
            'remark' => ['required', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'remark.required' => 'Enter a remark for this numbering change.',
        ];
    }
}
