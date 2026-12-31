import { Head, Link, router } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { DateRangeFilterFields } from '@/components/date-range-filter-fields';
import {
    IndexFilterBar,
    IndexFilterField,
    IndexFilterSelect,
} from '@/components/index-filter-bar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount, formatWeightKg } from '@/lib/display-format';

type SummaryMetric = {
    label: string;
    value: string;
    format: 'count' | 'amount' | 'weight_kg';
    tone: 'neutral' | 'positive' | 'negative' | 'info';
};

type Column = {
    key: string;
    label: string;
    format: 'text' | 'amount' | 'weight_kg' | 'badge';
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
    permissions: { can_view_freight: boolean; can_export: boolean };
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
    permissions,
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
        if (metric.format === 'weight_kg') {
            return formatWeightKg(metric.value);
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
        if (col.format === 'weight_kg') {
            return formatWeightKg(raw);
        }
        if (/^\d{4}-\d{2}-\d{2}$/.test(raw)) {
            return formatDisplayDate(raw);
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
                            {permissions.can_export ? (
                                <Button asChild variant="outline" size="sm">
                                    <a href={exportHref}>
                                        <Download className="mr-1.5 size-4" />
                                        Export CSV
                                    </a>
                                </Button>
                            ) : null}
                        </div>
                    }
                >
                    <div className="grid grid-cols-2 gap-3 border-b bg-muted/15 p-4 lg:grid-cols-4">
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

                    <IndexFilterBar
                        onApply={(read) =>
                            router.get(
                                urls.index,
                                buildQuery({
                                    from_date: read('from_date') || undefined,
                                    to_date: read('to_date') || undefined,
                                    station_id: read('station_id') || undefined,
                                    party_id: read('party_id') || undefined,
                                    payment_term:
                                        read('payment_term') || undefined,
                                    search: read('search') || undefined,
                                }),
                                { preserveState: true },
                            )
                        }
                        onReset={() =>
                            router.get(
                                urls.index,
                                { report: filters.report },
                                { replace: true },
                            )
                        }
                    >
                        <IndexFilterField label="Search" htmlFor="search">
                            <Input
                                id="search"
                                name="search"
                                defaultValue={filters.search}
                                placeholder="No. / Party / Vehicle"
                                className="h-9"
                            />
                        </IndexFilterField>
                        <DateRangeFilterFields
                            fromDefaultValue={filters.from_date}
                            toDefaultValue={filters.to_date}
                        />
                        <IndexFilterSelect
                            id="station_id"
                            label="Station"
                            emptyLabel="All Stations"
                            options={options.stations.map((station) => ({
                                value: station.id,
                                label: station.name,
                            }))}
                            defaultValue={filters.station_id}
                            className="sm:w-40"
                        />
                        <IndexFilterSelect
                            id="party_id"
                            label="Party"
                            emptyLabel="All Parties"
                            options={options.parties.map((party) => ({
                                value: party.id,
                                label: party.name,
                            }))}
                            defaultValue={filters.party_id}
                            className="sm:w-40"
                        />
                        {filters.report === 'bilty_register' ? (
                            <IndexFilterSelect
                                id="payment_term"
                                label="Payment Term"
                                emptyLabel="All"
                                options={options.paymentTerms}
                                defaultValue={filters.payment_term}
                            />
                        ) : null}
                    </IndexFilterBar>

                    <div className="overflow-x-auto">
                        <table className="app-index-table min-w-[920px] text-left [&_th]:whitespace-normal!">
                            <thead>
                                <tr>
                                    {report.columns.map((col) => (
                                        <th
                                            key={col.key}
                                            className={
                                                col.align === 'right'
                                                    ? 'text-right'
                                                    : undefined
                                            }
                                        >
                                            {col.label}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {report.rows.length === 0 ? (
                                    <tr>
                                        <td colSpan={report.columns.length}>
                                            <p className="app-index-empty">
                                                No Partload records match the
                                                selected criteria.
                                            </p>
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
                                                        className={
                                                            col.align ===
                                                            'right'
                                                                ? 'text-right'
                                                                : undefined
                                                        }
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
