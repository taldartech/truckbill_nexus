import { Head } from '@inertiajs/react';
import { useCallback, useState } from 'react';
import { AccountingBackAction } from '@/components/accounting/accounting-back-action';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type HistoryRow = {
    id: string;
    export_reference: string;
    from_date: string | null;
    to_date: string | null;
    export_mode: string;
    voucher_count: number;
    exported_at: string | null;
    import_confirmed_at: string | null;
    download_url: string;
};

type Preview = {
    company_name: string;
    from_date: string | null;
    to_date: string | null;
    voucher_count: number;
    total_debit: string;
    total_credit: string;
    previously_exported_count: number;
    new_voucher_count: number;
    modified_voucher_count: number;
    warnings: string[];
};

type Props = {
    settings: {
        target_tally_version: string;
        tally_company_name: string | null;
    };
    minimum_tally_version: string;
    export_modes: string[];
    transaction_scopes: string[];
    history: HistoryRow[];
    urls: { preview: string; generate: string; workspace: string };
};

function csrfToken(): string {
    return (
        document
            .querySelector('meta[name="csrf-token"]')
            ?.getAttribute('content') ?? ''
    );
}

export default function AccountingTallyExportIndex({
    settings,
    minimum_tally_version,
    export_modes,
    transaction_scopes,
    history,
    urls,
}: Props) {
    const [fromDate, setFromDate] = useState('');
    const [toDate, setToDate] = useState('');
    const [exportMode, setExportMode] = useState('masters_and_transactions');
    const [transactionScope, setTransactionScope] = useState('all');
    const [preview, setPreview] = useState<Preview | null>(null);
    const [previewLoading, setPreviewLoading] = useState(false);

    const runPreview = useCallback(async () => {
        setPreviewLoading(true);
        try {
            const response = await fetch(urls.preview, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    from_date: fromDate || null,
                    to_date: toDate || null,
                    export_mode: exportMode,
                    transaction_scope: transactionScope,
                    branch_scope: 'branch',
                }),
            });
            if (!response.ok) {
                throw new Error('Preview failed');
            }
            setPreview((await response.json()) as Preview);
        } finally {
            setPreviewLoading(false);
        }
    }, [exportMode, fromDate, toDate, transactionScope, urls.preview]);

    const generatePackage = () => {
        const query = new URLSearchParams({
            export_mode: exportMode,
            transaction_scope: transactionScope,
            branch_scope: 'branch',
            target: 'package',
            record: '1',
        });
        if (fromDate) {
            query.set('from_date', fromDate);
        }
        if (toDate) {
            query.set('to_date', toDate);
        }
        window.location.href = `${urls.generate}?${query.toString()}`;
    };

    return (
        <>
            <Head title="Tally export" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Tally export"
                    toolbar={<AccountingBackAction href={urls.workspace} />}
                >
                    <div className="mb-6 space-y-2 rounded-lg border p-4 text-sm">
                        <p className="text-muted-foreground">
                            TallyPrime {minimum_tally_version}+ Default Template
                            export. Disposable-company import certification
                            remains pending PO execution.
                        </p>
                        <p className="text-muted-foreground">
                            Target version: {settings.target_tally_version}
                            {settings.tally_company_name
                                ? ` · Tally company: ${settings.tally_company_name}`
                                : ''}
                        </p>
                    </div>

                    <div className="grid gap-4 md:grid-cols-2">
                        <div className="space-y-1">
                            <Label htmlFor="from_date">From date</Label>
                            <Input
                                id="from_date"
                                type="date"
                                value={fromDate}
                                onChange={(e) => setFromDate(e.target.value)}
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="to_date">To date</Label>
                            <Input
                                id="to_date"
                                type="date"
                                value={toDate}
                                onChange={(e) => setToDate(e.target.value)}
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="export_mode">Export mode</Label>
                            <select
                                id="export_mode"
                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                value={exportMode}
                                onChange={(e) => setExportMode(e.target.value)}
                            >
                                {export_modes.map((mode) => (
                                    <option key={mode} value={mode}>
                                        {mode.replaceAll('_', ' ')}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="transaction_scope">
                                Transaction scope
                            </Label>
                            <select
                                id="transaction_scope"
                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                value={transactionScope}
                                onChange={(e) =>
                                    setTransactionScope(e.target.value)
                                }
                            >
                                {transaction_scopes.map((scope) => (
                                    <option key={scope} value={scope}>
                                        {scope.replaceAll('_', ' ')}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>

                    <div className="mt-4 flex flex-wrap gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            disabled={previewLoading}
                            onClick={() => void runPreview()}
                        >
                            {previewLoading
                                ? 'Loading preview…'
                                : 'Preview export'}
                        </Button>
                        <Button type="button" onClick={generatePackage}>
                            Generate package (ZIP)
                        </Button>
                    </div>

                    {preview ? (
                        <div className="mt-6 rounded-lg border bg-muted/30 p-4 text-sm">
                            <p className="font-medium">Export preview</p>
                            <ul className="mt-2 list-disc space-y-1 pl-5">
                                <li>Company: {preview.company_name}</li>
                                <li>
                                    Period: {preview.from_date ?? '—'} →{' '}
                                    {preview.to_date ?? '—'}
                                </li>
                                <li>Vouchers: {preview.voucher_count}</li>
                                <li>
                                    Totals: Dr {preview.total_debit} / Cr{' '}
                                    {preview.total_credit}
                                </li>
                                <li>
                                    New: {preview.new_voucher_count} · Modified:{' '}
                                    {preview.modified_voucher_count} ·
                                    Previously exported:{' '}
                                    {preview.previously_exported_count}
                                </li>
                            </ul>
                            {preview.warnings.length > 0 ? (
                                <ul className="mt-3 list-disc pl-5 text-amber-800 dark:text-amber-200">
                                    {preview.warnings.map((warning) => (
                                        <li key={warning}>{warning}</li>
                                    ))}
                                </ul>
                            ) : null}
                        </div>
                    ) : null}

                    <h3 className="mt-8 mb-2 text-sm font-medium">
                        Export history
                    </h3>
                    <ul className="space-y-2 text-sm">
                        {history.length === 0 ? (
                            <li className="text-muted-foreground">
                                No exports recorded yet.
                            </li>
                        ) : (
                            history.map((row) => (
                                <li
                                    key={row.id}
                                    className="flex flex-wrap items-center justify-between gap-2 border-b py-2"
                                >
                                    <span>
                                        {row.export_reference} ·{' '}
                                        {row.from_date ?? '—'} →{' '}
                                        {row.to_date ?? '—'} ·{' '}
                                        {row.voucher_count} voucher(s)
                                    </span>
                                    <a
                                        href={row.download_url}
                                        className="text-primary underline"
                                    >
                                        Re-download
                                    </a>
                                </li>
                            ))
                        )}
                    </ul>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
