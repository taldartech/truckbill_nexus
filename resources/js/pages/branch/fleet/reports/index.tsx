import { Head, router, useForm } from '@inertiajs/react';
import { FileSearch } from 'lucide-react';
import { type FormEvent } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { TablePagination } from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

type Props = {
    today: string;
    report: string;
    report_options: Array<{ value: string; label: string }>;
    filters: {
        search: string;
        status: string;
        vehicle_id: string;
        view: string;
    };
    columns: Array<{ key: string; label: string }>;
    rows?: {
        data?: Array<Record<string, string | number | null>>;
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
            current_page: rows?.meta?.current_page ?? 1,
            last_page: rows?.meta?.last_page ?? 1,
            total: rows?.meta?.total ?? 0,
            per_page: rows?.meta?.per_page ?? 25,
        },
    };

    const filterForm = useForm({
        report,
        search: filters.search ?? '',
        status: filters.status ?? '',
        view: filters.view ?? '',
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
        `${links.export}?report=${encodeURIComponent(report)}&format=${format}&search=${encodeURIComponent(filters.search ?? '')}&status=${encodeURIComponent(filters.status ?? '')}&view=${encodeURIComponent(filters.view ?? '')}`;

    return (
        <AppIndexPage>
            <Head title="Fleet Reports" />
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 className="flex items-center gap-2 text-lg font-semibold">
                        <FileSearch className="size-5 text-primary" />
                        Fleet Reports
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        Document expiry, tyre/battery performance, maintenance,
                        inventory valuation and vehicle operating costs.
                    </p>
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
                        {report === 'documents' ||
                        report === 'tyres' ||
                        report === 'batteries' ? (
                            <Input
                                placeholder="Status filter"
                                value={filterForm.data.status}
                                onChange={(e) =>
                                    filterForm.setData('status', e.target.value)
                                }
                                className="h-9 w-36"
                            />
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
                        view: filters.view || undefined,
                    }}
                />
            </AppIndexListCard>
        </AppIndexPage>
    );
}
