import type { ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { PrintDocumentShell } from '@/components/print/print-document-shell';
import { printPdfFromUrl } from '@/lib/print-pdf';
import {
    isLegacyPartloadLayout,
    type PrintTemplateProps,
} from '@/lib/print-template';

type CompanyLike = {
    name: string;
    logo_url?: string | null;
    gstin?: string | null;
    registered_address?: string | null;
    city?: string | null;
    state?: string | null;
    pin?: string | null;
    mobile?: string | null;
};

type BranchLike = {
    name: string;
    address?: string | null;
    contact_number?: string | null;
};

type HeaderProps = {
    company: CompanyLike;
    branch: BranchLike;
    documentTitle: string;
    subtitle?: string | null;
};

export function partloadCompanyAddressLine(
    company: CompanyLike,
    branch: BranchLike,
): string {
    const contact = branch.contact_number || company.mobile;
    const addressParts = [
        branch.address || company.registered_address,
        company.city,
        company.state,
        company.pin,
    ].filter((part): part is string => Boolean(part && part.trim() !== ''));
    const base = addressParts.join(', ');
    if (base && contact) {
        return `${base}, Phone: ${contact}`;
    }

    return base || (contact ? `Phone: ${contact}` : '—');
}

export function PartloadLegacyCompanyHeader({
    company,
    branch,
    documentTitle,
    subtitle,
}: HeaderProps) {
    const meta = partloadCompanyAddressLine(company, branch);

    return (
        <header className="pl-print-header">
            <div className="pl-print-header-top">
                {company.logo_url ? (
                    <div className="pl-print-header-logo">
                        <img
                            src={company.logo_url}
                            alt={`${company.name} logo`}
                        />
                    </div>
                ) : null}
                <div className="pl-print-header-company">
                    <h1 className="pl-company-name">{company.name}</h1>
                    <p className="pl-company-meta">{meta}</p>
                    <p className="pl-company-meta">{branch.name}</p>
                    <h2 className="pl-doc-title pl-doc-title--large">
                        {documentTitle}
                    </h2>
                    {subtitle ? (
                        <p className="pl-company-meta">{subtitle}</p>
                    ) : null}
                </div>
            </div>
        </header>
    );
}

type ShellProps = {
    children: ReactNode;
    printTemplate?: PrintTemplateProps;
    backHref: string;
    backLabel?: string;
    printLabel?: string;
    pdfDownloadUrl?: string | null;
    className?: string;
    showToolbar?: boolean;
    hideFooterBranding?: boolean;
};

export function PartloadLegacyPrintShell({
    children,
    printTemplate,
    backHref,
    backLabel = 'Back',
    printLabel = 'Print',
    pdfDownloadUrl,
    className = 'mx-auto max-w-5xl space-y-4 p-6 print:max-w-none print:p-0',
    showToolbar = true,
    hideFooterBranding = false,
}: ShellProps) {
    const legacy = isLegacyPartloadLayout(printTemplate);

    const content = legacy ? (
        <div className="pl-outer-layout">
            <div className="pl-print-container">{children}</div>
        </div>
    ) : (
        children
    );

    return (
        <PrintDocumentShell printTemplate={printTemplate} className={className}>
            {showToolbar ? (
                <div className="pl-print-toolbar flex items-center justify-between gap-3 print:hidden">
                    <Button asChild variant="secondary">
                        <Link href={backHref}>{backLabel}</Link>
                    </Button>
                    <div className="flex items-center gap-2">
                        {pdfDownloadUrl ? (
                            <Button asChild variant="outline">
                                <a
                                    href={pdfDownloadUrl}
                                    data-testid="download-document-pdf"
                                >
                                    <Download className="mr-1.5 size-4" />
                                    Download PDF
                                </a>
                            </Button>
                        ) : null}
                        <Button
                            type="button"
                            onClick={() =>
                                pdfDownloadUrl
                                    ? printPdfFromUrl(pdfDownloadUrl)
                                    : window.print()
                            }
                        >
                            {printLabel}
                        </Button>
                    </div>
                </div>
            ) : null}
            {content}
            {legacy && !hideFooterBranding ? (
                <p className="pl-managed-by">
                    Digitally managed by TruckBill (www.truckbill.in)
                </p>
            ) : null}
        </PrintDocumentShell>
    );
}
