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
        if ($this->input('override_branch') === '') {
            $this->merge(['override_branch' => null]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'document_type' => ['required', 'string', Rule::enum(DocumentNumberType::class)],
            'override_branch' => ['nullable', 'uuid'],
            'numbering_scope' => ['required', 'string', Rule::enum(DocumentNumberScopeType::class)],
            'numbering_pattern' => ['required', 'string', 'max:64'],
            'starting_number' => ['required', 'integer', 'min:1'],
            'number_of_digits' => ['required', 'integer', 'min:0', 'max:12'],
            'next_number' => ['required', 'integer', 'min:1'],
            'reset_frequency' => ['required', 'string', Rule::enum(DocumentNumberResetFrequency::class)],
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
            'numbering_pattern.required' => 'Enter a numbering pattern.',
        ];
    }
}
