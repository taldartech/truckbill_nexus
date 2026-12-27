import { Head, router } from '@inertiajs/react';
import { FileSpreadsheet, RotateCcw } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { formatAmount } from '@/lib/display-format';
import { cn } from '@/lib/utils';

type ColumnDef = {
    key: string;
    label: string;
    tooltip?: string;
    numeric: boolean;
    truncate?: boolean;
};

type Props = {
    report: {
        report: string;
        columns: ColumnDef[];
        rows: Array<Record<string, string | number | null>>;
        pagination: {
            current_page: number;
            last_page: number;
            per_page: number;
            total: number;
        };
        summary: {
            cards: Array<{
                label: string;
                value: string | null;
                numeric: boolean;
            }>;
        };
        period: string;
    };
    report_options: Array<{
        value: string;
        label: string;
        requires_freight: boolean;
    }>;
    filters: {
        report: string;
        from_date: string;
        to_date: string;
        month: string;
        vehicle_id: string;
        driver_id: string;
        expense_category_id: string;
        status: string;
        dimension: string;
        search: string;
        per_page: number;
    };
    options: {
        vehicles: Array<{ id: string; name: string }>;
        drivers: Array<{ id: string; name: string }>;
        expense_categories: Array<{ id: string; name: string }>;
    };
    permissions: {
        can_view_freight: boolean;
        can_export: boolean;
    };
    links: {
        index: string;
        export: string;
    };
};

export default function OwnFleetReportsIndex({
    report,
    report_options,
    filters,
    options,
    permissions,
    links,
}: Props) {
    const [draft, setDraft] = useState(filters);

    const applyFilters = (next: Partial<typeof draft> = {}) => {
        const merged = { ...draft, ...next };
        setDraft(merged);
        router.get(links.index, merged, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const handleSubmit = (e: FormEvent) => {
        e.preventDefault();
        applyFilters();
    };

    const resetFilters = () => {
        const clean = {
            report: draft.report,
            from_date: '',
            to_date: '',
            month: '',
            vehicle_id: '',
            driver_id: '',
            expense_category_id: '',
            status: 'all',
            dimension: 'vehicle',
            search: '',
            per_page: 25,
        };
        setDraft(clean);
        router.get(links.index, clean, { preserveState: true });
    };

    const exportUrl = () => {
        const params = new URLSearchParams();
        Object.entries(draft).forEach(([k, v]) => {
            if (v !== '' && v !== null && v !== undefined) {
                params.set(k, String(v));
            }
        });
        params.set('format', 'excel');

        return `${links.export}?${params.toString()}`;
    };

    const isMonthly = draft.report === 'fleet_monthly';
    const isFuelPerf = draft.report === 'fuel_performance';
    const isExpenseSummary = draft.report === 'trip_expense_summary';

    return (
        <AppIndexPage>
            <Head title="OwnFleet Reports" />

            {report.summary.cards.length > 0 ? (
                <div className="mb-3 grid grid-cols-2 gap-2 sm:grid-cols-4 lg:flex lg:flex-nowrap lg:items-stretch">
                    {report.summary.cards.map((card) => {
                        const rawNum =
                            card.value === null
                                ? NaN
                                : Number.parseFloat(
                                      String(card.value).replace(/,/g, ''),
                                  );
                        const label = card.label.toLowerCase();

                        let tone = {
                            box: 'border-slate-200 bg-white',
                            label: 'text-slate-500',
                            value: 'text-slate-900 bg-slate-100/70',
                        };

                        if (card.value === null) {
                            tone = {
                                box: 'border-slate-200 bg-slate-50/50',
                                label: 'text-slate-500',
                                value: 'text-slate-500 bg-slate-100',
                            };
                        } else if (
                            /variance/.test(label) &&
                            !Number.isNaN(rawNum) &&
                            rawNum < 0
                        ) {
                            tone = {
                                box: 'border-emerald-200/70 bg-emerald-50/25',
                                label: 'text-slate-600',
                                value: 'text-emerald-700 bg-emerald-50',
                            };
                        } else if (
                            /loss|idle|overdue|deficit/.test(label) ||
                            (!Number.isNaN(rawNum) && rawNum < 0)
                        ) {
                            tone = {
                                box: 'border-rose-200/70 bg-rose-50/25',
                                label: 'text-slate-600',
                                value: 'text-rose-700 bg-rose-50',
                            };
                        } else if (
                            /profit|margin|income|freight|collection|saving|available/.test(
                                label,
                            )
                        ) {
                            tone = {
                                box: 'border-emerald-200/70 bg-emerald-50/25',
                                label: 'text-slate-600',
                                value: 'text-emerald-700 bg-emerald-50',
                            };
                        } else if (/maintenance|service/.test(label)) {
                            tone = {
                                box: 'border-violet-200/70 bg-violet-50/25',
                                label: 'text-slate-600',
                                value: 'text-violet-700 bg-violet-50',
                            };
                        } else if (/total fuel cost/.test(label)) {
                            tone = {
                                box: 'border-slate-200 bg-white',
                                label: 'text-slate-600',
                                value: 'text-slate-900 bg-slate-100/70',
                            };
                        } else if (/diesel|fuel/.test(label)) {
                            tone = {
                                box: 'border-orange-200/70 bg-orange-50/25',
                                label: 'text-slate-600',
                                value: 'text-orange-700 bg-orange-50',
                            };
                        } else if (/expense|cost|spend/.test(label)) {
                            tone = {
                                box: 'border-red-200/70 bg-red-50/25',
                                label: 'text-slate-600',
                                value: 'text-red-700 bg-red-50',
                            };
                        } else if (/utilization|litre|avg/.test(label)) {
                            tone = {
                                box: 'border-teal-200/70 bg-teal-50/25',
                                label: 'text-slate-600',
                                value: 'text-teal-700 bg-teal-50',
                            };
                        } else if (/in transit|transit/.test(label)) {
                            tone = {
                                box: 'border-sky-200/70 bg-sky-50/25',
                                label: 'text-slate-600',
                                value: 'text-sky-700 bg-sky-50',
                            };
                        } else if (
                            /revenue|bill|bilty|bilties|trip|vehicle|truck|driver|km|distance/.test(
                                label,
                            )
                        ) {
                            tone = {
                                box: 'border-blue-200/70 bg-blue-50/25',
                                label: 'text-slate-600',
                                value: 'text-blue-700 bg-blue-50',
                            };
                        }

                        return (
                            <div
                                key={card.label}
                                className={cn(
                                    'rounded-lg border px-2.5 py-2 lg:min-w-0 lg:flex-1',
                                    tone.box,
                                )}
                            >
                                <div
                                    className={cn(
                                        'truncate text-[11px] font-medium',
                                        tone.label,
                                    )}
                                >
                                    {card.label}
                                </div>
                                <div
                                    className={cn(
                                        'mt-1 inline-block rounded px-1.5 py-0.5 text-sm font-semibold whitespace-nowrap tabular-nums',
                                        tone.value,
                                    )}
                                >
                                    {card.value === null
                                        ? 'Restricted'
                                        : card.numeric
                                          ? formatAmount(card.value)
                                          : card.value}
                                </div>
                            </div>
                        );
                    })}
                </div>
            ) : null}

            <AppIndexFilters onSubmit={handleSubmit}>
                <div className="flex w-full flex-wrap items-end gap-1.5">
                    {isMonthly ? (
                        <div className="flex flex-col gap-1">
                            <label className="text-[11px] font-medium text-slate-600">
                                Month
                            </label>
                            <Input
                                type="month"
                                value={draft.month}
                                onChange={(e) =>
                                    setDraft({
                                        ...draft,
                                        month: e.target.value,
                                    })
                                }
                                className="h-8 w-auto min-w-[172px] text-xs"
                            />
                        </div>
                    ) : (
                        <>
                            <div className="flex flex-col gap-1">
                                <label className="text-[11px] font-medium text-slate-600">
                                    From Date
                                </label>
                                <Input
                                    type="date"
                                    value={draft.from_date}
                                    onChange={(e) =>
                                        setDraft({
                                            ...draft,
                                            from_date: e.target.value,
                                        })
                                    }
                                    className="h-8 w-auto px-2 text-xs"
                                />
                            </div>
                            <div className="flex flex-col gap-1">
                                <label className="text-[11px] font-medium text-slate-600">
                                    To Date
                                </label>
                                <Input
                                    type="date"
                                    value={draft.to_date}
                                    onChange={(e) =>
                                        setDraft({
                                            ...draft,
                                            to_date: e.target.value,
                                        })
                                    }
                                    className="h-8 w-auto px-2 text-xs"
                                />
                            </div>
                        </>
                    )}

                    {isFuelPerf ? (
                        <div className="flex flex-col gap-1">
                            <label className="text-[11px] font-medium text-slate-600">
                                Breakdown
                            </label>
                            <select
                                value={draft.dimension}
                                onChange={(e) =>
                                    applyFilters({ dimension: e.target.value })
                                }
                                className="h-8 rounded-md border border-input bg-background px-2 text-xs"
                            >
                                <option value="vehicle">Vehicle-wise</option>
                                <option value="trip">Trip-wise</option>
                                <option value="driver">Driver-wise</option>
                                <option value="route">Route-wise</option>
                            </select>
                        </div>
                    ) : null}

                    <div className="flex flex-col gap-1">
                        <label className="text-[11px] font-medium text-slate-600">
                            Truck
                        </label>
                        <select
                            value={draft.vehicle_id}
                            onChange={(e) =>
                                applyFilters({ vehicle_id: e.target.value })
                            }
                            className="h-8 w-[125px] rounded-md border border-input bg-background px-2 text-xs"
                        >
                            <option value="">All Trucks</option>
                            {options.vehicles.map((v) => (
                                <option key={v.id} value={v.id}>
                                    {v.name}
                                </option>
                            ))}
                        </select>
                    </div>

                    <div className="flex flex-col gap-1">
                        <label className="text-[11px] font-medium text-slate-600">
                            Driver
                        </label>
                        <select
                            value={draft.driver_id}
                            onChange={(e) =>
                                applyFilters({ driver_id: e.target.value })
                            }
                            className="h-8 w-[125px] rounded-md border border-input bg-background px-2 text-xs"
                        >
                            <option value="">All Drivers</option>
                            {options.drivers.map((d) => (
                                <option key={d.id} value={d.id}>
                                    {d.name}
                                </option>
                            ))}
                        </select>
                    </div>

                    {isExpenseSummary ? (
                        <div className="flex flex-col gap-1">
                            <label className="text-[11px] font-medium text-slate-600">
                                Category
                            </label>
                            <select
                                value={draft.expense_category_id}
                                onChange={(e) =>
                                    applyFilters({
                                        expense_category_id: e.target.value,
                                    })
                                }
                                className="h-8 rounded-md border border-input bg-background px-2 text-xs"
                            >
                                <option value="">All Categories</option>
                                {options.expense_categories.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                    ) : null}

                    <div className="flex min-w-[140px] flex-1 flex-col gap-1">
                        <label className="text-[11px] font-medium text-slate-600">
                            Search
                        </label>
                        <Input
                            type="text"
                            placeholder="Search..."
                            value={draft.search}
                            onChange={(e) =>
                                setDraft({ ...draft, search: e.target.value })
                            }
                            className="h-8 w-full text-xs"
                        />
                    </div>

                    <Button type="submit" size="sm" className="h-8 text-xs">
                        Apply
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        className="h-8 text-xs"
                        onClick={resetFilters}
                    >
                        <RotateCcw className="mr-1 size-3" />
                        Reset
                    </Button>
                </div>
            </AppIndexFilters>

            <AppIndexListCard
                title={
                    <div className="flex items-center gap-2.5">
                        <span className="text-xs font-semibold tracking-wide text-white uppercase">
                            Report
                        </span>
                        <select
                            aria-label="Select Report"
                            className="h-8 min-w-[220px] rounded-md border border-emerald-300 bg-white px-2.5 text-sm font-medium text-slate-900 shadow-xs transition focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/30 focus:outline-none"
                            value={draft.report}
                            onChange={(e) =>
                                applyFilters({ report: e.target.value })
                            }
                        >
                            {report_options.map((opt) => (
                                <option key={opt.value} value={opt.value}>
                                    {opt.label}
                                </option>
                            ))}
                        </select>
                    </div>
                }
                toolbar={
                    permissions.can_export ? (
                        <Button
                            type="button"
                            size="sm"
                            className="border border-white/80 bg-white font-medium text-emerald-700 shadow-xs hover:bg-emerald-50"
                            onClick={() => (window.location.href = exportUrl())}
                        >
                            <FileSpreadsheet className="mr-1.5 size-4 text-emerald-600" />
                            Export Excel
                        </Button>
                    ) : null
                }
            >
                <div className="overflow-x-auto">
                    <table className="w-full border-collapse text-xs">
                        <thead>
                            <tr className="border-b border-slate-200 bg-slate-50 text-slate-700">
                                {report.columns.map((col) => (
                                    <th
                                        key={col.key}
                                        className={cn(
                                            'px-2.5 py-2 font-semibold whitespace-nowrap',
                                            col.numeric
                                                ? 'text-right'
                                                : 'text-left',
                                        )}
                                    >
                                        {col.tooltip ? (
                                            <Tooltip>
                                                <TooltipTrigger asChild>
                                                    <span className="cursor-help">
                                                        {col.label}
                                                    </span>
                                                </TooltipTrigger>
                                                <TooltipContent>
                                                    {col.tooltip}
                                                </TooltipContent>
                                            </Tooltip>
                                        ) : (
                                            col.label
                                        )}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {report.rows.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={report.columns.length}
                                        className="px-4 py-8 text-center text-slate-500"
                                    >
                                        No records found for the selected
                                        filters.
                                    </td>
                                </tr>
                            ) : (
                                report.rows.map((row, idx) => (
                                    <tr
                                        key={idx}
                                        className="hover:bg-slate-50/70"
                                    >
                                        {report.columns.map((col) => {
                                            const raw = row[col.key];
                                            const display =
                                                raw === null ||
                                                raw === undefined
                                                    ? '—'
                                                    : String(raw);

                                            if (col.numeric) {
                                                return (
                                                    <td
                                                        key={col.key}
                                                        className="px-2.5 py-1.5 text-right font-medium whitespace-nowrap text-slate-900 tabular-nums"
                                                    >
                                                        {display}
                                                    </td>
                                                );
                                            }

                                            if (col.truncate) {
                                                return (
                                                    <td
                                                        key={col.key}
                                                        className="max-w-[180px] px-2.5 py-1.5 text-left text-slate-700"
                                                    >
                                                        <Tooltip>
                                                            <TooltipTrigger
                                                                asChild
                                                            >
                                                                <span className="block truncate">
                                                                    {display}
                                                                </span>
                                                            </TooltipTrigger>
                                                            <TooltipContent>
                                                                {display}
                                                            </TooltipContent>
                                                        </Tooltip>
                                                    </td>
                                                );
                                            }

                                            return (
                                                <td
                                                    key={col.key}
                                                    className="px-2.5 py-1.5 text-left whitespace-nowrap text-slate-700"
                                                >
                                                    {display}
                                                </td>
                                            );
                                        })}
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                {report.pagination.last_page > 1 ? (
                    <div className="flex items-center justify-between border-t border-slate-200 px-3 py-2 text-xs text-slate-600">
                        <span>
                            Page {report.pagination.current_page} of{' '}
                            {report.pagination.last_page} (
                            {report.pagination.total} rows)
                        </span>
                        <div className="flex items-center gap-1">
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                className="h-7 px-2 text-xs"
                                disabled={report.pagination.current_page <= 1}
                                onClick={() =>
                                    router.get(
                                        links.index,
                                        {
                                            ...draft,
                                            page:
                                                report.pagination.current_page -
                                                1,
                                        },
                                        { preserveState: true },
                                    )
                                }
                            >
                                Prev
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                className="h-7 px-2 text-xs"
                                disabled={
                                    report.pagination.current_page >=
                                    report.pagination.last_page
                                }
                                onClick={() =>
                                    router.get(
                                        links.index,
                                        {
                                            ...draft,
                                            page:
                                                report.pagination.current_page +
                                                1,
                                        },
                                        { preserveState: true },
                                    )
                                }
                            >
                                Next
                            </Button>
                        </div>
                    </div>
                ) : null}
            </AppIndexListCard>
        </AppIndexPage>
    );
}
