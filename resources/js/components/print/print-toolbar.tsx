import { Link } from '@inertiajs/react';
import { ArrowLeft, Download, Printer } from 'lucide-react';
import { WhatsAppPdfSendButton } from '@/components/communications/whatsapp-send-button';
import { Button } from '@/components/ui/button';
import { printPdfFromUrl } from '@/lib/print-pdf';

type Props = {
    backHref?: string | null;
    backLabel?: string;
    secondaryHref?: string | null;
    secondaryLabel?: string;
    printLabel?: string;
    templateName?: string | null;
    pdfDownloadUrl?: string | null;
};

export function PrintToolbar({
    backHref,
    backLabel = 'Back',
    secondaryHref,
    secondaryLabel,
    printLabel = 'Print',
    pdfDownloadUrl,
}: Props) {
    return (
        <div
            className="mx-auto mb-4 flex max-w-4xl flex-wrap items-center justify-between gap-2 border-b border-border pb-3 print:hidden"
            data-testid="print-toolbar"
        >
            <div className="flex flex-wrap items-center gap-2">
                {backHref ? (
                    <Button asChild variant="outline" size="sm">
                        <Link href={backHref}>
                            <ArrowLeft className="mr-1.5 size-4" />
                            {backLabel}
                        </Link>
                    </Button>
                ) : null}
                {secondaryHref && secondaryLabel ? (
                    <Button asChild variant="ghost" size="sm">
                        <Link href={secondaryHref}>{secondaryLabel}</Link>
                    </Button>
                ) : null}
            </div>
            <div className="flex items-center gap-2">
                <WhatsAppPdfSendButton pdfUrl={pdfDownloadUrl} />
                {pdfDownloadUrl ? (
                    <Button asChild variant="outline" size="sm">
                        <a
                            href={pdfDownloadUrl}
                            target="_blank"
                            rel="noreferrer"
                        >
                            <Download className="mr-1.5 size-4" />
                            Download PDF
                        </a>
                    </Button>
                ) : null}
                <Button
                    type="button"
                    size="sm"
                    className="bg-[#2FB36F] text-white hover:bg-[#23965C]"
                    onClick={() =>
                        pdfDownloadUrl
                            ? printPdfFromUrl(pdfDownloadUrl)
                            : window.print()
                    }
                >
                    <Printer className="mr-1.5 size-4" />
                    {printLabel}
                </Button>
            </div>
        </div>
    );
}
