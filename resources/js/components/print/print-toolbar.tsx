import { Link } from '@inertiajs/react';
import { Download, Printer } from 'lucide-react';
import { AppBackButton } from '@/components/app-back-button';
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
            className="app-page-header mx-auto mb-4 max-w-4xl border-b border-border pb-3 print:hidden"
            data-testid="print-toolbar"
        >
            <div className="flex flex-wrap items-center gap-2">
                {secondaryHref && secondaryLabel ? (
                    <Button asChild variant="ghost" size="sm">
                        <Link href={secondaryHref}>{secondaryLabel}</Link>
                    </Button>
                ) : null}
            </div>
            <div className="app-page-header__actions">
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
                {backHref ? (
                    <AppBackButton href={backHref} label={backLabel} />
                ) : null}
            </div>
        </div>
    );
}
