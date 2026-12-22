import { Head, router, useForm } from '@inertiajs/react';
import { FileSearch } from 'lucide-react';
import { type FormEvent } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { TablePagination } from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

const REPORT_STATUS_OPTIONS: Record<
    string,
    Array<{ value: string; label: string }>
> = {
    documents: [
        { value: 'valid', label: 'Valid' },
        { value: 'expiring_soon', label: 'Expiring Soon' },
        { value: 'expired', label: 'Expired' },
        { value: 'renewal_pending', label: 'Renewal Pending' },
        { value: 'superseded', label: 'Superseded' },
    ],
    tyres: [
        { value: 'in_stock', label: 'In Stock' },
        { value: 'installed', label: 'Installed on Vehicle' },
        { value: 'under_repair', label: 'Under Repair' },
        { value: 'retreading', label: 'Under Retreading' },
        { value: 'warranty_claim', label: 'Warranty Claim' },
        { value: 'scrapped', label: 'Scrapped' },
        { value: 'disposed', label: 'Disposed / Sold' },
    ],
    batteries: [
        { value: 'in_stock', label: 'In Store Stock' },
        { value: 'installed', label: 'Installed on Vehicle' },
        { value: 'under_charging', label: 'Under Charging' },
        { value: 'under_repair', label: 'Under Repair' },
        { value: 'warranty_claim', label: 'Warranty Claim' },
        { value: 'disposed', label: 'Disposed / Sold' },
        { value: 'scrapped', label: 'Scrapped' },
    ],
};

type Props = {
    today: string;
    report: string;
    report_options: Array<{ value: string; label: string }>;
    filters: {
        search: string;
        status: string;
        vehicle_id: string;
        view: string;
        from_date?: string;
        to_date?: string;
    };
    columns: Array<{ key: string; label: string }>;
    rows?: {
        data?: Array<Record<string, string | number | null>>;
        current_page?: number;
        last_page?: number;
        total?: number;
        per_page?: number;
        meta?: {
            current_page?: number;
            last_page?: number;
            total?: number;
            per_page?: number;
        };
    } | null;
    summary: Record<string, string | number>;
    can_export: boolean;
    links: {
        index: string;
        export: string;
    };
};

export default function FleetReportsIndex({
    report,
    report_options,
    filters,
    columns,
    rows,
    summary,
    can_export,
    links,
}: Props) {
    const safeRows = {
        data: Array.isArray(rows?.data) ? rows.data : [],
        meta: {
            current_page: rows?.meta?.current_page ?? rows?.current_page ?? 1,
            last_page: rows?.meta?.last_page ?? rows?.last_page ?? 1,
            total: rows?.meta?.total ?? rows?.total ?? 0,
            per_page: rows?.meta?.per_page ?? rows?.per_page ?? 25,
        },
    };

    const filterForm = useForm({
        report,
        search: filters.search ?? '',
        status: filters.status ?? '',
        vehicle_id: filters.vehicle_id ?? '',
        view: filters.view ?? '',
        from_date: filters.from_date ?? '',
        to_date: filters.to_date ?? '',
    });

    const apply = (e: FormEvent) => {
        e.preventDefault();
        filterForm.get(links.index, { preserveState: true });
    };

    const switchReport = (value: string) => {
        router.get(
            links.index,
            { report: value },
            { preserveState: true, replace: true },
        );
    };

    const exportUrl = (format: string) =>
        `${links.export}?report=${encodeURIComponent(report)}&format=${format}&search=${encodeURIComponent(filters.search ?? '')}&status=${encodeURIComponent(filters.status ?? '')}&vehicle_id=${encodeURIComponent(filters.vehicle_id ?? '')}&view=${encodeURIComponent(filters.view ?? '')}&from_date=${encodeURIComponent(filters.from_date ?? '')}&to_date=${encodeURIComponent(filters.to_date ?? '')}`;

    return (
        <AppIndexPage>
            <Head title="Fleet Reports" />
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 className="flex items-center gap-2 text-base font-semibold md:text-lg">
                        <FileSearch className="size-5 text-primary" />
                        Fleet Reports
                    </h1>
                </div>
                {can_export ? (
                    <div className="flex items-center gap-2">
                        <Button asChild size="sm" variant="outline">
                            <a href={exportUrl('excel')}>Excel</a>
                        </Button>
                        <Button asChild size="sm" variant="outline">
                            <a href={exportUrl('csv')}>CSV</a>
                        </Button>
                        <Button asChild size="sm" variant="outline">
                            <a href={exportUrl('pdf')}>PDF</a>
                        </Button>
                    </div>
                ) : null}
            </div>

            <div className="mb-3 flex flex-wrap gap-2">
                {report_options.map((opt) => (
                    <Button
                        key={opt.value}
                        size="sm"
                        variant={report === opt.value ? 'default' : 'outline'}
                        onClick={() => switchReport(opt.value)}
                        data-testid={`fleet-report-tab-${opt.value}`}
                    >
                        {opt.label}
                    </Button>
                ))}
            </div>

            <AppIndexListCard
                title={`${report_options.find((o) => o.value === report)?.label ?? 'Report'} (${safeRows.meta.total})`}
                toolbar={
                    <form
                        className="flex flex-wrap items-end gap-2"
                        onSubmit={apply}
                    >
                        <Input
                            placeholder="Search"
                            value={filterForm.data.search}
                            onChange={(e) =>
                                filterForm.setData('search', e.target.value)
                            }
                            className="h-9 w-48"
                        />
                        <Input
                            type="date"
                            aria-label="From date"
                            value={filterForm.data.from_date}
                            onChange={(e) =>
                                filterForm.setData('from_date', e.target.value)
                            }
                            className="h-9 w-40"
                        />
                        <Input
                            type="date"
                            aria-label="To date"
                            value={filterForm.data.to_date}
                            onChange={(e) =>
                                filterForm.setData('to_date', e.target.value)
                            }
                            className="h-9 w-40"
                        />
                        {REPORT_STATUS_OPTIONS[report] ? (
                            <div className="space-y-1">
                                <Label className="text-xs">Status</Label>
                                <select
                                    className="h-9 w-40 rounded-md border border-input bg-background px-3 text-sm"
                                    value={filterForm.data.status}
                                    onChange={(e) =>
                                        filterForm.setData(
                                            'status',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="">All statuses</option>
                                    {REPORT_STATUS_OPTIONS[report].map(
                                        (opt) => (
                                            <option
                                                key={opt.value}
                                                value={opt.value}
                                            >
                                                {opt.label}
                                            </option>
                                        ),
                                    )}
                                </select>
                            </div>
                        ) : null}
                        {report === 'maintenance' || report === 'inventory' ? (
                            <select
                                className="h-9 rounded-md border border-input bg-background px-3 text-sm"
                                value={filterForm.data.view}
                                onChange={(e) =>
                                    filterForm.setData('view', e.target.value)
                                }
                            >
                                {report === 'maintenance' ? (
                                    <>
                                        <option value="register">
                                            Register
                                        </option>
                                        <option value="upcoming">
                                            Upcoming
                                        </option>
                                    </>
                                ) : (
                                    <>
                                        <option value="valuation">
                                            Valuation
                                        </option>
                                        <option value="low_stock">
                                            Low Stock
                                        </option>
                                    </>
                                )}
                            </select>
                        ) : null}
                        <Button type="submit" size="sm" variant="secondary">
                            Filter
                        </Button>
                    </form>
                }
            >
                {summary.closing_stock_value ? (
                    <p className="border-b px-4 py-2 text-sm text-muted-foreground">
                        Closing stock value:{' '}
                        {String(summary.closing_stock_value)}
                    </p>
                ) : null}
                {safeRows.data.length === 0 ? (
                    <p className="px-4 py-8 text-center text-sm text-muted-foreground">
                        No rows for this report.
                    </p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[720px] text-sm">
                            <thead className="bg-muted/40 text-left text-xs tracking-wide text-muted-foreground uppercase">
                                <tr>
                                    {columns.map((col) => (
                                        <th key={col.key} className="px-3 py-2">
                                            {col.label}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {safeRows.data.map((row, idx) => (
                                    <tr
                                        key={idx}
                                        className="border-t"
                                        data-testid={`fleet-report-row-${idx}`}
                                    >
                                        {columns.map((col) => (
                                            <td
                                                key={col.key}
                                                className="px-3 py-2"
                                            >
                                                {row[col.key] ?? '—'}
                                            </td>
                                        ))}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <TablePagination
                    baseUrl={links.index}
                    meta={safeRows.meta}
                    query={{
                        report,
                        search: filters.search || undefined,
                        status: filters.status || undefined,
                        vehicle_id: filters.vehicle_id || undefined,
                        view: filters.view || undefined,
                        from_date: filters.from_date || undefined,
                        to_date: filters.to_date || undefined,
                    }}
                />
            </AppIndexListCard>
        </AppIndexPage>
    );
}
