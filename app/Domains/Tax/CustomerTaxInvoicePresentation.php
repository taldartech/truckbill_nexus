<?php

declare(strict_types=1);

namespace App\Domains\Tax;

use App\Domains\Company\Enums\GstRegistrationType;
use App\Models\Branch;
use App\Models\Company;

/**
 * Resolves customer-facing tax invoice banners and issuance workflow state.
 * Finalized invoices with immutable GST snapshots do not receive sample disclaimers.
 */
final class CustomerTaxInvoicePresentation
{
    public const PREVIEW_BANNER = 'Preview only — not a legally operative tax invoice.';

    public const CANCELLED_BANNER = 'Cancelled invoice — not valid for tax purposes.';

    public const CONFIGURATION_INCOMPLETE_BANNER = 'Complete Company and Branch GST and supplier details before treating documents as tax invoices.';

    public function __construct(
        private readonly EffectiveGstConfigurationResolver $gstResolver = new EffectiveGstConfigurationResolver,
    ) {}

    public function supplierProfileReady(Company $company, Branch $branch): bool
    {
        if (! filled($company->name)) {
            return false;
        }

        $effective = $this->gstResolver->resolve($company, $branch);

        if ($effective->registrationType === GstRegistrationType::Unregistered) {
            return true;
        }

        return filled($effective->gstin) && filled($effective->supplierState);
    }

    public function initialWorkflowState(Company $company, Branch $branch): string
    {
        return $this->supplierProfileReady($company, $branch) ? 'issued' : 'pending_configuration';
    }

    public function workspaceNotice(Company $company, Branch $branch): ?string
    {
        return $this->supplierProfileReady($company, $branch)
            ? null
            : self::CONFIGURATION_INCOMPLETE_BANNER;
    }

    /**
     * @param  array<string, mixed>|null  $gstRateSnapshot
     */
    public function printBanner(
        Company $company,
        Branch $branch,
        bool $isPreview,
        ?string $documentStatus,
        ?array $gstRateSnapshot = null,
        ?string $workflowState = null,
    ): ?string {
        if ($isPreview) {
            return self::PREVIEW_BANNER;
        }

        if ($this->isCancelledStatus($documentStatus)) {
            return self::CANCELLED_BANNER;
        }

        if ($this->persistedTaxDocumentReady($company, $gstRateSnapshot)) {
            return null;
        }

        if ($workflowState === 'pending_sample') {
            return 'This invoice was created under a legacy sample workflow — verify GST settings and reissue if required.';
        }

        if (! $this->supplierProfileReady($company, $branch)) {
            return self::CONFIGURATION_INCOMPLETE_BANNER;
        }

        return self::CONFIGURATION_INCOMPLETE_BANNER;
    }

    private function isCancelledStatus(?string $documentStatus): bool
    {
        return in_array($documentStatus, ['cancelled', 'Cancelled'], true);
    }

    /**
     * @param  array<string, mixed>|null  $gstRateSnapshot
     */
    private function persistedTaxDocumentReady(Company $company, ?array $gstRateSnapshot): bool
    {
        if (! filled($company->name) || $gstRateSnapshot === null || $gstRateSnapshot === []) {
            return false;
        }

        $registration = (string) ($gstRateSnapshot['gst_registration_type'] ?? '');
        if ($registration === GstRegistrationType::Unregistered->value || $registration === '') {
            return true;
        }

        $gstAmount = (float) ($gstRateSnapshot['gst_amount'] ?? 0);
        if ($gstAmount > 0 && ! filled($gstRateSnapshot['supplier_gstin'] ?? null)) {
            return false;
        }

        return filled($gstRateSnapshot['supplier_gstin'] ?? null)
            || $gstAmount <= 0;
    }
}
