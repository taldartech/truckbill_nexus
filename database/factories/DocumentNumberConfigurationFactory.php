<?php

namespace Database\Factories;

use App\Domains\Numbering\Enums\DocumentNumberResetFrequency;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Models\Company;
use App\Models\DocumentNumberConfiguration;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<DocumentNumberConfiguration> */
class DocumentNumberConfigurationFactory extends Factory
{
    protected $model = DocumentNumberConfiguration::class;

    public function definition(): array
    {
        return [
            'id' => (string) Str::uuid(),
            'company_id' => Company::factory(),
            'branch_id' => null,
            'document_type' => DocumentNumberType::Enquiry,
            'numbering_scope' => DocumentNumberScopeType::Company,
            'numbering_pattern' => '{NUMBER}',
            'prefix' => null,
            'suffix' => null,
            'starting_number' => 1,
            'number_of_digits' => 0,
            'reset_frequency' => DocumentNumberResetFrequency::Never,
            'include_financial_year' => false,
            'include_branch_code' => false,
        ];
    }
}
