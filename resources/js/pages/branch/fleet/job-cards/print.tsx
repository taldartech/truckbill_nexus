import { Head } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { AppBackButton } from '@/components/app-back-button';
import { Button } from '@/components/ui/button';
import { PrintDocumentShell } from '@/components/print/print-document-shell';
import { TruckBillPrintBrand } from '@/components/print/truckbill-print-brand';

type Props = {
    document: {
        pages?: Array<{
            header_banner?: string;
            meta_pairs?: Array<{ label: string; value: string }>;
            tables?: Array<{
                title?: string;
                columns?: Array<{ label: string }>;
                rows?: string[][];
            }>;
            summary_rows?: Array<{ label: string; value: string }>;
            notes?: string[];
        }>;
        company?: { name?: string };
    };
    variant: string;
    pdf_url: string;
    show_url: string;
};

export default function JobCardPrint({
    document,
    variant,
    pdf_url,
    show_url,
}: Props) {
    const page = document.pages?.[0];

    return (
        <>
            <Head title={page?.header_banner ?? 'Job Card Print'} />
            <PrintDocumentShell className="mx-auto max-w-4xl space-y-4 p-6 text-sm print:p-0">
                <div className="app-page-header print:hidden">
                    <div />
                    <div className="app-page-header__actions">
                        <Button asChild variant="outline" size="sm">
                            <a
                                href={pdf_url}
                                data-testid="download-job-card-pdf"
                            >
                                <Download className="mr-1.5 size-4" />
                                Download PDF
                            </a>
                        </Button>
                        <Button size="sm" onClick={() => window.print()}>
                            Print
                        </Button>
                        <AppBackButton
                            href={show_url}
                            label="Back to Job Card"
                        />
                    </div>
                </div>

                <div className="rounded border p-4">
                    <h1 className="text-lg font-semibold">
                        {page?.header_banner ?? `Job Card (${variant})`}
                    </h1>
                    <p className="text-muted-foreground">
                        {document.company?.name}
                    </p>
                    <dl className="mt-4 grid gap-2 sm:grid-cols-2">
                        {(page?.meta_pairs ?? []).map((pair) => (
                            <div key={pair.label}>
                                <dt className="text-xs text-muted-foreground">
                                    {pair.label}
                                </dt>
                                <dd className="font-medium">{pair.value}</dd>
                            </div>
                        ))}
                    </dl>

                    {(page?.tables ?? []).map((table) => (
                        <div key={table.title ?? 'table'} className="mt-6">
                            <h2 className="mb-2 font-medium">{table.title}</h2>
                            <table className="w-full border text-xs">
                                <thead>
                                    <tr className="bg-muted/40">
                                        {(table.columns ?? []).map((col) => (
                                            <th
                                                key={col.label}
                                                className="border px-2 py-1 text-left"
                                            >
                                                {col.label}
                                            </th>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody>
                                    {(table.rows ?? []).map((row, idx) => (
                                        <tr key={idx}>
                                            {row.map((cell, cIdx) => (
                                                <td
                                                    key={cIdx}
                                                    className="border px-2 py-1"
                                                >
                                                    {cell}
                                                </td>
                                            ))}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    ))}

                    <div className="mt-6 space-y-1">
                        {(page?.summary_rows ?? []).map((row) => (
                            <div
                                key={row.label}
                                className="flex justify-between border-b py-1"
                            >
                                <span>{row.label}</span>
                                <span className="font-medium">{row.value}</span>
                            </div>
                        ))}
                    </div>

                    {(page?.notes ?? []).length > 0 ? (
                        <div className="mt-4 text-xs text-muted-foreground">
                            {(page?.notes ?? []).map((note) => (
                                <p key={note}>{note}</p>
                            ))}
                        </div>
                    ) : null}
                    <TruckBillPrintBrand />
                </div>
            </PrintDocumentShell>
        </>
    );
}
