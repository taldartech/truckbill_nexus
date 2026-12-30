import { Form, Head, Link, usePage } from '@inertiajs/react';
import { CompanyOwnerPageShell } from '@/components/owner/owner-page-header';
import {
    SubscriptionInvoiceDocument,
    type SubscriptionInvoiceLayout,
} from '@/components/subscription/subscription-invoice-document';
import { Button } from '@/components/ui/button';

type Props = {
    company: { id: string; name: string; status: string };
    ownerPanelScope: string;
    document: {
        document_title: string;
        banner: string | null;
        supplier_logo_data_uri?: string | null;
        invoice: {
            invoice_number: string;
        };
        layout: SubscriptionInvoiceLayout;
    };
    links: {
        invoices: string;
        download: string;
        email: string | null;
    };
};

export default function InvoicePreview({
    company,
    ownerPanelScope,
    document,
    links,
}: Props) {
    const { flash, errors } = usePage<{
        flash?: { success?: string | null };
        errors?: { email?: string };
    }>().props;
    const inv = document.invoice;

    return (
        <>
            <Head title={`${inv.invoice_number} · ${company.name}`} />
            <CompanyOwnerPageShell
                company={company}
                ownerPanelScope={ownerPanelScope}
                section={document.document_title}
                width="wide"
            >
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 className="text-lg font-semibold tracking-tight">
                            {inv.invoice_number}
                        </h2>
                        <p className="text-xs text-muted-foreground">
                            {document.document_title}
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button asChild variant="outline" size="sm">
                            <Link href={links.invoices}>Back to invoices</Link>
                        </Button>
                        <Button asChild variant="outline" size="sm">
                            <a
                                href={`${links.download}${links.download.includes('?') ? '&' : '?'}print=1`}
                                target="_blank"
                                rel="noreferrer"
                                data-testid="print-subscription-invoice"
                            >
                                Print
                            </a>
                        </Button>
                        <Button asChild size="sm">
                            <a
                                href={`${links.download}${links.download.includes('?') ? '&' : '?'}format=pdf`}
                                data-testid="download-subscription-invoice-pdf"
                            >
                                Download PDF
                            </a>
                        </Button>
                        {links.email ? (
                            <Form action={links.email} method="post">
                                <Button
                                    type="submit"
                                    variant="outline"
                                    size="sm"
                                >
                                    Email Invoice
                                </Button>
                            </Form>
                        ) : null}
                    </div>
                </div>

                {document.banner ? (
                    <p
                        role="status"
                        className="rounded-xl border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm"
                    >
                        {document.banner}
                    </p>
                ) : null}
                {flash?.success ? (
                    <p
                        role="status"
                        className="rounded-xl border border-border bg-muted/40 px-4 py-3 text-sm"
                    >
                        {flash.success}
                    </p>
                ) : null}
                {errors?.email ? (
                    <p className="text-sm text-destructive" role="alert">
                        {errors.email}
                    </p>
                ) : null}

                <SubscriptionInvoiceDocument
                    layout={document.layout}
                    logoDataUri={document.supplier_logo_data_uri}
                />
            </CompanyOwnerPageShell>
        </>
    );
}
