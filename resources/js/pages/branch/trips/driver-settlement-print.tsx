import { Head, Link } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { PrintDocumentShell } from '@/components/print/print-document-shell';
import { PrintOuterFrame } from '@/components/print/print-outer-frame';
import { formatAmount, formatAmountInWords } from '@/lib/display-format';
import type { PrintTemplateProps } from '@/lib/print-template';

type Props = {
    trip: {
        id: string;
        trip_number?: string | null;
        lr_number?: string | null;
        status: string;
        trip_type?: string | null;
        departure_at?: string | null;
        arrival_at?: string | null;
        vehicle_registration?: string | null;
        driver_name?: string | null;
        driver_trip_balance?: {
            planned_advance?: string | null;
            advances?: string | null;
            settlements?: string | null;
            recoveries?: string | null;
            net_balance?: string | null;
        } | null;
    };
    driverAdvances?: {
        entries?: Array<{
            id: string;
            driver_name?: string | null;
            entry_type: string;
            amount: string | null;
            entry_date?: string | null;
            payment_mode?: string | null;
            remark?: string | null;
        }>;
    } | null;
    company: {
        name: string;
        branch_name: string;
        gstin: string | null;
        signature_url: string | null;
    };
    urls: {
        expenses?: string;
        lr_show?: string;
        show?: string;
        pdf?: string;
    };
    printTemplate?: PrintTemplateProps;
};

export default function DriverSettlementPrint({
    trip,
    driverAdvances,
    company,
    urls,
    printTemplate,
}: Props) {
    const balance = trip.driver_trip_balance;
    const entries = driverAdvances?.entries ?? [];
    const netSettlement = balance?.net_balance ?? null;
    const isDetailed = printTemplate?.layout_variant === 'detailed';
    const netWords = formatAmountInWords(netSettlement);

    return (
        <>
            <Head
                title={`Driver Settlement - ${trip.lr_number ?? trip.trip_number ?? trip.id}`}
            />
            <PrintDocumentShell
                printTemplate={printTemplate}
                className="mx-auto max-w-3xl space-y-6 p-6 text-sm print:p-0"
            >
                <div className="flex items-center justify-between gap-3 print:hidden">
                    <div className="flex items-center gap-2">
                        {urls.expenses ? (
                            <Button asChild variant="secondary" size="sm">
                                <Link href={urls.expenses}>
                                    Back to Manage Expenses
                                </Link>
                            </Button>
                        ) : null}
                        {urls.lr_show ? (
                            <Button asChild variant="outline" size="sm">
                                <Link href={urls.lr_show}>Back to Bilty</Link>
                            </Button>
                        ) : null}
                    </div>
                    <div className="flex items-center gap-2">
                        {urls.pdf ? (
                            <Button asChild variant="outline" size="sm">
                                <a
                                    href={urls.pdf}
                                    data-testid="download-document-pdf"
                                >
                                    <Download className="mr-1.5 size-4" />
                                    Download PDF
                                </a>
                            </Button>
                        ) : null}
                        <Button
                            type="button"
                            size="sm"
                            onClick={() => window.print()}
                        >
                            Print Settlement
                        </Button>
                    </div>
                </div>

                <PrintOuterFrame>
                    <div className="rounded-xl border border-border bg-white p-6 shadow-xs print:border print:border-black print:shadow-none">
                        <div className="flex items-start justify-between border-b border-border pb-4">
                            <div>
                                <h1 className="text-lg font-bold text-slate-900">
                                    {company.name}
                                </h1>
                                <p className="text-xs text-muted-foreground">
                                    {company.branch_name}
                                    {company.gstin
                                        ? ` · GSTIN: ${company.gstin}`
                                        : ''}
                                </p>
                            </div>
                            <div className="text-right">
                                <p className="text-xs font-semibold tracking-wider text-muted-foreground uppercase">
                                    Driver Settlement Voucher
                                </p>
                                <p className="text-base font-bold text-slate-900">
                                    Bilty {trip.lr_number ?? '—'}
                                </p>
                                <p className="text-xs text-muted-foreground">
                                    Status: {trip.status}
                                </p>
                            </div>
                        </div>

                        <div className="mt-4 grid gap-3 sm:grid-cols-3">
                            <div>
                                <p className="text-xs text-muted-foreground uppercase">
                                    Driver
                                </p>
                                <p className="font-semibold text-slate-900">
                                    {trip.driver_name ?? '—'}
                                </p>
                            </div>
                            <div>
                                <p className="text-xs text-muted-foreground uppercase">
                                    Vehicle
                                </p>
                                <p className="font-semibold text-slate-900">
                                    {trip.vehicle_registration ?? '—'}
                                </p>
                            </div>
                            <div>
                                <p className="text-xs text-muted-foreground uppercase">
                                    Trip Dates
                                </p>
                                <p className="font-medium text-slate-900">
                                    {trip.departure_at ?? '—'} →{' '}
                                    {trip.arrival_at ?? 'Open'}
                                </p>
                            </div>
                        </div>

                        {balance ? (
                            <>
                                <div className="mt-5 grid gap-2 rounded-lg border border-border bg-muted/30 p-3 text-xs sm:grid-cols-2 lg:grid-cols-5">
                                    <div>
                                        <span className="block text-muted-foreground">
                                            Planned Advance
                                        </span>
                                        <strong className="text-sm text-slate-900 tabular-nums">
                                            {balance.planned_advance
                                                ? formatAmount(
                                                      balance.planned_advance,
                                                  )
                                                : '—'}
                                        </strong>
                                    </div>
                                    <div>
                                        <span className="block text-muted-foreground">
                                            Advances Paid
                                        </span>
                                        <strong className="text-sm text-slate-900 tabular-nums">
                                            {formatAmount(
                                                balance.advances ?? '0.00',
                                            )}
                                        </strong>
                                    </div>
                                    <div>
                                        <span className="block text-muted-foreground">
                                            Expenses Settled
                                        </span>
                                        <strong className="text-sm text-slate-900 tabular-nums">
                                            {formatAmount(
                                                balance.settlements ?? '0.00',
                                            )}
                                        </strong>
                                    </div>
                                    <div>
                                        <span className="block text-muted-foreground">
                                            Cash Recovered
                                        </span>
                                        <strong className="text-sm text-slate-900 tabular-nums">
                                            {formatAmount(
                                                balance.recoveries ?? '0.00',
                                            )}
                                        </strong>
                                    </div>
                                    <div className="sm:col-span-2 lg:col-span-1">
                                        <span className="block text-muted-foreground">
                                            Net Balance
                                        </span>
                                        <strong className="text-sm text-slate-900 tabular-nums">
                                            {formatAmount(
                                                balance.net_balance ?? '0.00',
                                            )}
                                        </strong>
                                    </div>
                                </div>

                                <div className="mt-4 flex items-center justify-between rounded-lg border border-dashed border-border bg-muted/20 px-4 py-3">
                                    <span className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                        Settlement Amount (Net)
                                    </span>
                                    <span className="text-lg font-bold text-slate-900 tabular-nums">
                                        {netSettlement
                                            ? formatAmount(netSettlement)
                                            : '—'}
                                    </span>
                                </div>
                                {netWords ? (
                                    <p className="mt-2 text-xs text-slate-700">
                                        <strong>
                                            Net Settlement in Words:
                                        </strong>{' '}
                                        {netWords}
                                    </p>
                                ) : null}
                                {isDetailed ? (
                                    <p
                                        className="mt-1 text-xs font-medium text-indigo-800"
                                        data-testid="driver-settlement-detailed-badge"
                                    >
                                        Detailed Settlement Audit — Line-level
                                        advances, expenses settled, cash
                                        recoveries &amp; payment modes shown
                                        below.
                                    </p>
                                ) : null}
                            </>
                        ) : null}

                        <div className="mt-5 overflow-hidden rounded-lg border border-border">
                            <table className="w-full text-left text-sm">
                                <thead className="bg-muted/40 text-xs text-muted-foreground uppercase">
                                    <tr>
                                        <th className="px-3 py-2">Date</th>
                                        <th className="px-3 py-2">Driver</th>
                                        <th className="px-3 py-2">
                                            Entry Type
                                        </th>
                                        <th className="px-3 py-2">Mode</th>
                                        <th className="px-3 py-2">Remark</th>
                                        <th className="px-3 py-2 text-right">
                                            Amount
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {entries.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={6}
                                                className="px-3 py-4 text-center text-muted-foreground"
                                            >
                                                No driver advance or settlement
                                                entries recorded.
                                            </td>
                                        </tr>
                                    ) : (
                                        entries.map((entry) => (
                                            <tr
                                                key={entry.id}
                                                className="border-t border-border"
                                            >
                                                <td className="px-3 py-2">
                                                    {entry.entry_date ?? '—'}
                                                </td>
                                                <td className="px-3 py-2">
                                                    {entry.driver_name ?? '—'}
                                                </td>
                                                <td className="px-3 py-2 capitalize">
                                                    {entry.entry_type.replaceAll(
                                                        '_',
                                                        ' ',
                                                    )}
                                                </td>
                                                <td className="px-3 py-2 capitalize">
                                                    {entry.payment_mode ?? '—'}
                                                </td>
                                                <td className="px-3 py-2">
                                                    {entry.remark ?? '—'}
                                                </td>
                                                <td className="px-3 py-2 text-right font-medium tabular-nums">
                                                    {formatAmount(entry.amount)}
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>

                        <div className="mt-10 grid gap-8 border-t border-border pt-6 text-xs sm:grid-cols-2">
                            <div className="flex min-h-24 flex-col justify-end">
                                <div className="border-t border-slate-400 pt-1 text-center font-medium text-slate-800">
                                    Driver Signature
                                </div>
                            </div>
                            <div className="flex min-h-24 flex-col items-end justify-end text-center">
                                {company.signature_url ? (
                                    <img
                                        src={company.signature_url}
                                        alt="Authorized Signatory"
                                        className="mb-2 h-10 object-contain"
                                    />
                                ) : (
                                    <div className="mb-2 h-10 w-full" />
                                )}
                                <div className="w-full border-t border-slate-400 pt-1 font-medium text-slate-800">
                                    Authorized Signatory · {company.name}
                                </div>
                            </div>
                        </div>
                    </div>
                </PrintOuterFrame>
            </PrintDocumentShell>
        </>
    );
}
