import { Head, Link, router } from '@inertiajs/react';
import { Download } from 'lucide-react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatAmount, formatWeightMt } from '@/lib/display-format';

type SummaryMetric = {
    label: string;
    value: string;
    format: 'count' | 'amount' | 'weight_mt';
    tone: 'neutral' | 'positive' | 'negative' | 'info';
};

type Column = {
    key: string;
    label: string;
    format: 'text' | 'amount' | 'weight_mt' | 'badge';
    align: 'left' | 'right';
    link_key?: string;
};

type Props = {
    report: {
        report: string;
        title: string;
        description: string;
        summary: SummaryMetric[];
        columns: Column[];
        rows: Array<Record<string, unknown>>;
    };
    filters: {
        report: string;
        from_date: string;
        to_date: string;
        station_id: string;
        party_id: string;
        payment_term: string;
        status: string;
        search: string;
    };
    options: {
        stations: Array<{ id: string; name: string }>;
        parties: Array<{ id: string; name: string }>;
        paymentTerms: Array<{ value: string; label: string }>;
    };
    permissions: { can_view_freight: boolean };
    urls: {
        index: string;
        export: string;
    };
};

const TABS = [
    { id: 'bilty_register', label: 'Bilty Register' },
    { id: 'challan_register', label: 'Challan Register' },
    { id: 'customer_billing', label: 'Customer Billing & Outstanding' },
] as const;

export default function PartloadReportsIndex({
    report,
    filters,
    options,
    urls,
}: Props) {
    const buildQuery = (overrides: Record<string, string | undefined> = {}) => {
        const merged: Record<string, string | undefined> = {
            report: filters.report || undefined,
            from_date: filters.from_date || undefined,
            to_date: filters.to_date || undefined,
            station_id: filters.station_id || undefined,
            party_id: filters.party_id || undefined,
            payment_term: filters.payment_term || undefined,
            status: filters.status || undefined,
            search: filters.search || undefined,
            ...overrides,
        };
        return Object.fromEntries(
            Object.entries(merged).filter(([, v]) => Boolean(v)),
        ) as Record<string, string>;
    };

    const exportHref = `${urls.export}?${new URLSearchParams(buildQuery()).toString()}`;

    const formatSummaryValue = (metric: SummaryMetric) => {
        if (metric.format === 'amount') {
            return metric.value === '-' ? '—' : formatAmount(metric.value);
        }
        if (metric.format === 'weight_mt') {
            return formatWeightMt(metric.value);
        }
        return metric.value;
    };

    const formatCell = (value: unknown, col: Column) => {
        const raw =
            typeof value === 'string' ||
            typeof value === 'number' ||
            typeof value === 'boolean'
                ? String(value)
                : '';
        if (!raw || raw === '-') {
            return '—';
        }
        if (col.format === 'amount') {
            return formatAmount(raw);
        }
        if (col.format === 'weight_mt') {
            return formatWeightMt(raw);
        }
        return raw;
    };

    return (
        <>
            <Head title={`Partload Reports — ${report.title}`} />
            <AppIndexPage>
                <AppIndexListCard
                    title={report.title}
                    toolbar={
                        <div className="flex flex-wrap items-center gap-2">
                            {TABS.map((tab) => (
                                <Button
                                    key={tab.id}
                                    type="button"
                                    size="sm"
                                    variant={
                                        filters.report === tab.id
                                            ? 'default'
                                            : 'outline'
                                    }
                                    className={
                                        filters.report === tab.id
                                            ? 'bg-[#2FB36F] text-white hover:bg-[#279960]'
                                            : undefined
                                    }
                                    onClick={() =>
                                        router.get(
                                            urls.index,
                                            buildQuery({ report: tab.id }),
                                            { preserveState: true },
                                        )
                                    }
                                >
                                    {tab.label}
                                </Button>
                            ))}
                            <Button asChild variant="outline" size="sm">
                                <a href={exportHref}>
                                    <Download className="mr-1.5 size-4" />
                                    Export CSV
                                </a>
                            </Button>
                        </div>
                    }
                >
                    <p className="border-b px-4 py-2 text-xs text-muted-foreground">
                        {report.description}
                    </p>

                    <div className="grid gap-3 border-b bg-muted/15 p-4 sm:grid-cols-2 lg:grid-cols-4">
                        {report.summary.map((metric) => (
                            <div
                                key={metric.label}
                                className="rounded-md border bg-background p-3"
                            >
                                <div className="text-xs text-muted-foreground">
                                    {metric.label}
                                </div>
                                <div className="mt-1 text-lg font-semibold">
                                    {formatSummaryValue(metric)}
                                </div>
                            </div>
                        ))}
                    </div>

                    <AppIndexFilters
                        onSubmit={(event) => {
                            event.preventDefault();
                            const form = event.currentTarget;
                            const val = (name: string) =>
                                (
                                    form.elements.namedItem(name) as
                                        | HTMLInputElement
                                        | HTMLSelectElement
                                        | null
                                )?.value ?? '';
                            router.get(
                                urls.index,
                                buildQuery({
                                    from_date: val('from_date') || undefined,
                                    to_date: val('to_date') || undefined,
                                    station_id: val('station_id') || undefined,
                                    party_id: val('party_id') || undefined,
                                    payment_term:
                                        val('payment_term') || undefined,
                                    search: val('search') || undefined,
                                }),
                                { preserveState: true },
                            );
                        }}
                    >
                        <div className="space-y-1">
                            <Label htmlFor="from_date">From Date</Label>
                            <Input
                                id="from_date"
                                name="from_date"
                                type="date"
                                defaultValue={filters.from_date}
                                className="h-9 w-36"
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="to_date">To Date</Label>
                            <Input
                                id="to_date"
                                name="to_date"
                                type="date"
                                defaultValue={filters.to_date}
                                className="h-9 w-36"
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="station_id">Station</Label>
                            <select
                                id="station_id"
                                name="station_id"
                                defaultValue={filters.station_id}
                                className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                            >
                                <option value="">All Stations</option>
                                {options.stations.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="party_id">Party</Label>
                            <select
                                id="party_id"
                                name="party_id"
                                defaultValue={filters.party_id}
                                className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                            >
                                <option value="">All Parties</option>
                                {options.parties.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        {filters.report === 'bilty_register' ? (
                            <div className="space-y-1">
                                <Label htmlFor="payment_term">
                                    Payment Term
                                </Label>
                                <select
                                    id="payment_term"
                                    name="payment_term"
                                    defaultValue={filters.payment_term}
                                    className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                                >
                                    <option value="">All</option>
                                    {options.paymentTerms.map((t) => (
                                        <option key={t.value} value={t.value}>
                                            {t.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ) : null}
                        <div className="space-y-1">
                            <Label htmlFor="search">Search</Label>
                            <Input
                                id="search"
                                name="search"
                                defaultValue={filters.search}
                                placeholder="No. / Party / Vehicle"
                                className="h-9 w-44"
                            />
                        </div>
                        <Button type="submit" variant="outline" className="h-9">
                            Apply
                        </Button>
                    </AppIndexFilters>

                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[920px] text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    {report.columns.map((col) => (
                                        <th
                                            key={col.key}
                                            className={`px-3 py-2 font-medium ${col.align === 'right' ? 'text-right' : 'text-left'}`}
                                        >
                                            {col.label}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {report.rows.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={report.columns.length}
                                            className="px-3 py-8 text-center text-muted-foreground"
                                        >
                                            No Partload records match the
                                            selected criteria.
                                        </td>
                                    </tr>
                                ) : (
                                    report.rows.map((row, idx) => (
                                        <tr
                                            key={
                                                typeof row.id === 'string' ||
                                                typeof row.id === 'number'
                                                    ? String(row.id)
                                                    : String(idx)
                                            }
                                            className="border-b last:border-0"
                                        >
                                            {report.columns.map((col) => {
                                                const val = formatCell(
                                                    row[col.key],
                                                    col,
                                                );
                                                const linkUrl =
                                                    col.link_key &&
                                                    typeof row[col.link_key] ===
                                                        'string'
                                                        ? String(
                                                              row[col.link_key],
                                                          )
                                                        : null;
                                                return (
                                                    <td
                                                        key={col.key}
                                                        className={`px-3 py-2 ${col.align === 'right' ? 'text-right' : 'text-left'}`}
                                                    >
                                                        {linkUrl ? (
                                                            <Link
                                                                href={linkUrl}
                                                                className="font-medium text-primary hover:underline"
                                                            >
                                                                {val}
                                                            </Link>
                                                        ) : col.format ===
                                                          'badge' ? (
                                                            <Badge variant="outline">
                                                                {val}
                                                            </Badge>
                                                        ) : (
                                                            val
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
