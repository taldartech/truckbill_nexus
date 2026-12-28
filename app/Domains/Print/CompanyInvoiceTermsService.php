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
     * @return array{invoice_terms_enabled: bool, invoice_terms: string, invoice_print_phone: string, invoice_print_email: string}
     */
    public function present(Company $company): array
    {
        return [
            'invoice_terms_enabled' => (bool) $company->invoice_terms_enabled,
            'invoice_terms' => (string) ($company->invoice_terms ?? ''),
            'invoice_print_phone' => (string) ($company->invoice_print_phone ?? ''),
            'invoice_print_email' => (string) ($company->invoice_print_email ?? ''),
        ];
    }

    public function save(
        Company $company,
        bool $enabled,
        mixed $terms,
        mixed $phone = null,
        mixed $email = null,
    ): Company {
        return DB::transaction(function () use ($company, $enabled, $terms, $phone, $email): Company {
            /** @var Company $locked */
            $locked = Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            $before = $this->present($locked);

            $locked->forceFill([
                'invoice_terms_enabled' => $enabled,
                'invoice_terms' => $this->terms->normalize(is_string($terms) ? $terms : null),
                'invoice_print_phone' => $this->terms->normalizePhone($phone),
                'invoice_print_email' => $this->terms->normalizeEmail($email),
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
