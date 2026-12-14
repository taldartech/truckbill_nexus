import { Head, Link, router } from '@inertiajs/react';
import { Download } from 'lucide-react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import {
    formatAmount,
    formatPercent,
    formatWeightMt,
} from '@/lib/display-format';
import { cn } from '@/lib/utils';

type ReportKey =
    | 'dispatch'
    | 'transporter'
    | 'pending_memo'
    | 'pending_invoice'
    | 'vouchers'
    | 'tds'
    | 'shortage_damage';

type SummaryMetric = {
    label: string;
    value: string;
    format: 'count' | 'amount' | 'weight_mt';
    tone: 'neutral' | 'positive' | 'negative' | 'info';
};

type ColumnSpec = {
    key: string;
    label: string;
    format: 'text' | 'amount' | 'weight_mt' | 'percent' | 'badge';
    align: 'left' | 'right';
    link_key?: string;
};

type ReportRow = Record<string, unknown> & {
    id: string;
    _links?: Record<string, string>;
};

type Props = {
    report: {
        report: ReportKey;
        title: string;
        description: string;
        summary: SummaryMetric[];
        columns: ColumnSpec[];
        rows: ReportRow[];
    };
    filters: {
        report: ReportKey;
        from_date: string;
        to_date: string;
        party_id: string;
        payment_mode: string;
        status: string;
        search: string;
    };
    options: {
        parties: Array<{ id: string; name: string }>;
        paymentModes: Array<{ value: string; label: string }>;
        voucherStatuses: Array<{ value: string; label: string }>;
    };
    permissions: {
        can_view_freight: boolean;
    };
    urls: {
        index: string;
        export: string;
    };
};

const REPORT_TABS: Array<{ key: ReportKey; label: string }> = [
    { key: 'dispatch', label: 'Dispatch & Profit' },
    { key: 'transporter', label: 'Transporter Payable' },
    { key: 'pending_memo', label: 'Pending Memo / POD' },
    { key: 'pending_invoice', label: 'Pending Invoice' },
    { key: 'vouchers', label: 'Voucher Disbursements' },
    { key: 'tds', label: 'TDS & Declarations' },
    { key: 'shortage_damage', label: 'Shortage & Damage' },
];

function formatSummaryValue(metric: SummaryMetric): string {
    if (metric.format === 'amount') {
        return metric.value === '—' ? '—' : formatAmount(metric.value);
    }
    if (metric.format === 'weight_mt') {
        return formatWeightMt(metric.value);
    }

    return metric.value;
}

function formatCellValue(value: unknown, format: ColumnSpec['format']): string {
    if (
        value === null ||
        value === undefined ||
        value === '' ||
        (typeof value !== 'string' &&
            typeof value !== 'number' &&
            typeof value !== 'boolean')
    ) {
        return '—';
    }
    const raw = String(value);
    if (format === 'amount') {
        return formatAmount(raw);
    }
    if (format === 'weight_mt') {
        return formatWeightMt(raw);
    }
    if (format === 'percent') {
        return formatPercent(raw);
    }

    return raw;
}

function buildExportUrl(baseUrl: string, filters: Props['filters']): string {
    const params = new URLSearchParams();
    params.set('report', filters.report);
    if (filters.from_date) {
        params.set('from_date', filters.from_date);
    }
    if (filters.to_date) {
        params.set('to_date', filters.to_date);
    }
    if (filters.party_id) {
        params.set('party_id', filters.party_id);
    }
    if (filters.payment_mode) {
        params.set('payment_mode', filters.payment_mode);
    }
    if (filters.status) {
        params.set('status', filters.status);
    }
    if (filters.search) {
        params.set('search', filters.search);
    }

    return `${baseUrl}?${params.toString()}`;
}

export default function BrokerReportsIndex({
    report,
    filters,
    options,
    urls,
}: Props) {
    const switchTab = (tab: ReportKey) => {
        router.get(urls.index, {
            report: tab,
            from_date: filters.from_date || undefined,
            to_date: filters.to_date || undefined,
            party_id: filters.party_id || undefined,
            search: filters.search || undefined,
            payment_mode: filters.payment_mode || undefined,
            status: filters.status || undefined,
        });
    };

    const exportHref = buildExportUrl(urls.export, filters);

    return (
        <>
            <Head title={`Broker Reports · ${report.title}`} />
            <AppIndexPage className="broker-reports-index">
                <div className="mb-3 flex flex-wrap gap-1.5" role="tablist">
                    {REPORT_TABS.map((tab) => {
                        const active = tab.key === report.report;

                        return (
                            <Button
                                key={tab.key}
                                type="button"
                                role="tab"
                                aria-selected={active}
                                size="sm"
                                variant={active ? 'default' : 'outline'}
                                data-testid={`broker-report-tab-${tab.key}`}
                                onClick={() => switchTab(tab.key)}
                            >
                                {tab.label}
                            </Button>
                        );
                    })}
                </div>

                <AppIndexListCard
                    title={report.title}
                    toolbar={
                        <Button
                            asChild
                            size="sm"
                            variant="secondary"
                            data-testid="broker-report-export-csv"
                        >
                            <a href={exportHref}>
                                <Download
                                    className="mr-1.5 size-3.5"
                                    aria-hidden
                                />
                                Export CSV
                            </a>
                        </Button>
                    }
                >
                    <AppIndexFilters
                        className="app-index-filters--legacy"
                        onSubmit={(event) => {
                            event.preventDefault();
                            const data = new FormData(event.currentTarget);
                            router.get(urls.index, {
                                report: report.report,
                                from_date:
                                    (data.get('from_date') as string) ||
                                    undefined,
                                to_date:
                                    (data.get('to_date') as string) ||
                                    undefined,
                                party_id:
                                    (data.get('party_id') as string) ||
                                    undefined,
                                payment_mode:
                                    (data.get('payment_mode') as string) ||
                                    undefined,
                                status:
                                    (data.get('status') as string) || undefined,
                                search:
                                    (data.get('search') as string) || undefined,
                            });
                        }}
                    >
                        <div className="broker-filter-field">
                            <Label htmlFor="from_date">From Date</Label>
                            <Input
                                id="from_date"
                                name="from_date"
                                type="date"
                                defaultValue={filters.from_date}
                                className="broker-filter-control h-8 text-xs"
                            />
                        </div>
                        <div className="broker-filter-field">
                            <Label htmlFor="to_date">To Date</Label>
                            <Input
                                id="to_date"
                                name="to_date"
                                type="date"
                                defaultValue={filters.to_date}
                                className="broker-filter-control h-8 text-xs"
                            />
                        </div>
                        <div className="broker-filter-field">
                            <Label htmlFor="party_id">Party</Label>
                            <select
                                id="party_id"
                                name="party_id"
                                defaultValue={filters.party_id}
                                className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                            >
                                <option value="">All parties</option>
                                {options.parties.map((party) => (
                                    <option key={party.id} value={party.id}>
                                        {party.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        {report.report === 'vouchers' ? (
                            <>
                                <div className="broker-filter-field">
                                    <Label htmlFor="payment_mode">Mode</Label>
                                    <select
                                        id="payment_mode"
                                        name="payment_mode"
                                        defaultValue={filters.payment_mode}
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">All modes</option>
                                        {options.paymentModes.map((mode) => (
                                            <option
                                                key={mode.value}
                                                value={mode.value}
                                            >
                                                {mode.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="broker-filter-field">
                                    <Label htmlFor="status">Status</Label>
                                    <select
                                        id="status"
                                        name="status"
                                        defaultValue={filters.status}
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">All statuses</option>
                                        {options.voucherStatuses.map(
                                            (status) => (
                                                <option
                                                    key={status.value}
                                                    value={status.value}
                                                >
                                                    {status.label}
                                                </option>
                                            ),
                                        )}
                                    </select>
                                </div>
                            </>
                        ) : null}
                        <div className="broker-filter-field">
                            <Label htmlFor="search">Search</Label>
                            <Input
                                id="search"
                                name="search"
                                type="search"
                                defaultValue={filters.search}
                                placeholder="LR / Hire / Truck / Party..."
                                className="broker-filter-control h-8 text-xs"
                            />
                        </div>
                        <div className="flex items-end gap-2">
                            <Button type="submit" size="sm">
                                Apply
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                onClick={() =>
                                    router.get(urls.index, {
                                        report: report.report,
                                    })
                                }
                            >
                                Reset
                            </Button>
                        </div>
                    </AppIndexFilters>

                    <div className="grid gap-3 border-b border-slate-200 bg-slate-50/70 px-4 py-3 sm:grid-cols-2 lg:grid-cols-5">
                        {report.summary.map((metric) => (
                            <div
                                key={metric.label}
                                className="rounded-lg border border-slate-200 bg-white px-3 py-2"
                            >
                                <p className="text-[11px] font-medium tracking-wide text-slate-500 uppercase">
                                    {metric.label}
                                </p>
                                <p
                                    className={cn(
                                        'mt-0.5 text-sm font-semibold tabular-nums',
                                        metric.tone === 'positive' &&
                                            'text-emerald-700',
                                        metric.tone === 'negative' &&
                                            'text-rose-700',
                                        metric.tone === 'info' &&
                                            'text-sky-700',
                                        metric.tone === 'neutral' &&
                                            'text-slate-900',
                                    )}
                                >
                                    {formatSummaryValue(metric)}
                                </p>
                            </div>
                        ))}
                    </div>

                    <div className="overflow-x-auto">
                        <table className="min-w-full divide-y divide-slate-200 text-xs">
                            <thead className="bg-slate-50 text-left text-[11px] font-semibold tracking-wide text-slate-600 uppercase">
                                <tr>
                                    {report.columns.map((column) => (
                                        <th
                                            key={column.key}
                                            className={cn(
                                                'px-3 py-2.5 whitespace-nowrap',
                                                column.align === 'right' &&
                                                    'text-right',
                                            )}
                                        >
                                            {column.label}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 bg-white">
                                {report.rows.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={report.columns.length}
                                            className="px-4 py-8 text-center text-sm text-slate-500"
                                        >
                                            No matching Broker records found for
                                            the selected filters.
                                        </td>
                                    </tr>
                                ) : (
                                    report.rows.map((row) => (
                                        <tr
                                            key={row.id}
                                            className="hover:bg-slate-50/80"
                                        >
                                            {report.columns.map((column) => {
                                                const rawValue =
                                                    row[column.key];
                                                const text = formatCellValue(
                                                    rawValue,
                                                    column.format,
                                                );
                                                const href = column.link_key
                                                    ? row._links?.[
                                                          column.link_key
                                                      ]
                                                    : undefined;

                                                return (
                                                    <td
                                                        key={column.key}
                                                        className={cn(
                                                            'px-3 py-2 whitespace-nowrap',
                                                            column.align ===
                                                                'right' &&
                                                                'text-right tabular-nums',
                                                        )}
                                                    >
                                                        {column.format ===
                                                        'badge' ? (
                                                            <WorkspaceStatusBadge
                                                                status={text}
                                                            />
                                                        ) : href &&
                                                          text !== '—' ? (
                                                            <Link
                                                                href={href}
                                                                className="font-medium text-emerald-700 hover:underline"
                                                            >
                                                                {text}
                                                            </Link>
                                                        ) : (
                                                            text
                                                        )}
                                                    </td>
                                                );
                                            })}
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
