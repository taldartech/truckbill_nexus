<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Models\Company;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditWriter;
use Illuminate\Support\Facades\DB;

final class CompanyInvoiceTermsService
{
    public function __construct(
        private readonly InvoicePrintTerms $terms = new InvoicePrintTerms,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * @return array{invoice_terms_enabled: bool, invoice_terms: string}
     */
    public function present(Company $company): array
    {
        return [
            'invoice_terms_enabled' => (bool) $company->invoice_terms_enabled,
            'invoice_terms' => (string) ($company->invoice_terms ?? ''),
        ];
    }

    public function save(Company $company, bool $enabled, mixed $terms): Company
    {
        return DB::transaction(function () use ($company, $enabled, $terms): Company {
            /** @var Company $locked */
            $locked = Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            $before = $this->present($locked);

            $locked->forceFill([
                'invoice_terms_enabled' => $enabled,
                'invoice_terms' => $this->terms->normalize(is_string($terms) ? $terms : null),
            ])->save();

            $fresh = $locked->fresh() ?? $locked;
            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: Company::class,
                subjectId: $fresh->id,
                remark: 'Update invoice Terms & Conditions print configuration',
                before: $before,
                after: $this->present($fresh),
            );

            return $fresh;
        });
    }
}
