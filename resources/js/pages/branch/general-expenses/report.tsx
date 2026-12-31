import { Head, router } from '@inertiajs/react';
import { FileSpreadsheet, RotateCcw } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { TablePagination } from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

type Option = { id: string; name: string };

type ExpenseRow = {
    id: string;
    expense_date: string;
    amount: string;
    paid_to: string | null;
    remarks: string | null;
    payment_mode: { id: string; name: string } | null;
    paid_from_account: {
        id: string;
        name: string;
    } | null;
};

type Filters = {
    date_from: string;
    date_to: string;
    payment_mode_id: string;
    paid_from_bank_cash_account_id: string;
    paid_to: string;
};

type Props = {
    branch: { id: string; name: string; status: string };
    filters: Filters;
    summary: {
        entries: number;
        total_amount: string;
    };
    expenses: {
        data: ExpenseRow[];
        meta: {
            current_page: number;
            last_page: number;
            per_page: number;
            total: number;
        };
    };
    form_options: {
        payment_modes: Option[];
        bank_cash_accounts: Array<Option & { account_kind: string }>;
    };
    links: {
        report: string;
        export: string;
    };
    permissions: {
        can_export: boolean;
    };
};

export default function GeneralExpenseReport({
    branch,
    filters,
    summary,
    expenses,
    form_options,
    links,
    permissions,
}: Props) {
    const [draft, setDraft] = useState(filters);

    useEffect(() => {
        setDraft(filters);
    }, [filters]);

    const applyFilters = (next: Partial<Filters> = {}) => {
        const merged = { ...draft, ...next };
        setDraft(merged);
        router.get(
            links.report,
            {
                date_from: merged.date_from,
                date_to: merged.date_to,
                payment_mode_id: merged.payment_mode_id || undefined,
                paid_from_bank_cash_account_id:
                    merged.paid_from_bank_cash_account_id || undefined,
                paid_to: merged.paid_to || undefined,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const handleSubmit = (event: FormEvent) => {
        event.preventDefault();
        applyFilters();
    };

    const resetFilters = () => {
        router.get(links.report, {}, { preserveState: true, replace: true });
    };

    const exportUrl = () => {
        const params = new URLSearchParams();
        if (draft.date_from) {
            params.set('date_from', draft.date_from);
        }
        if (draft.date_to) {
            params.set('date_to', draft.date_to);
        }
        if (draft.payment_mode_id) {
            params.set('payment_mode_id', draft.payment_mode_id);
        }
        if (draft.paid_from_bank_cash_account_id) {
            params.set(
                'paid_from_bank_cash_account_id',
                draft.paid_from_bank_cash_account_id,
            );
        }
        if (draft.paid_to) {
            params.set('paid_to', draft.paid_to);
        }
        params.set('format', 'excel');

        return `${links.export}?${params.toString()}`;
    };

    return (
        <>
            <Head title={`General Expense Report · ${branch.name}`} />
            <AppIndexPage>
                <div className="mb-3 grid grid-cols-2 gap-2 sm:grid-cols-4 lg:flex lg:flex-nowrap lg:items-stretch">
                    <div className="rounded-lg border border-slate-200 bg-white px-2.5 py-2 lg:min-w-0 lg:flex-1">
                        <div className="truncate text-[11px] font-medium text-slate-500">
                            Entries
                        </div>
                        <div className="mt-1 inline-block rounded bg-slate-100/70 px-1.5 py-0.5 text-sm font-semibold whitespace-nowrap text-slate-900 tabular-nums">
                            {summary.entries}
                        </div>
                    </div>
                    <div className="rounded-lg border border-red-200/70 bg-red-50/25 px-2.5 py-2 lg:min-w-0 lg:flex-1">
                        <div className="truncate text-[11px] font-medium text-slate-600">
                            Expenses total
                        </div>
                        <div className="mt-1 inline-block rounded bg-red-50 px-1.5 py-0.5 text-sm font-semibold whitespace-nowrap text-red-700 tabular-nums">
                            {formatAmount(summary.total_amount)}
                        </div>
                    </div>
                </div>

                <AppIndexFilters onSubmit={handleSubmit}>
                    <div className="flex w-full flex-wrap items-end gap-1.5">
                        <div className="flex flex-col gap-1">
                            <label
                                htmlFor="date_from"
                                className="text-[11px] font-medium text-slate-600"
                            >
                                From Date
                            </label>
                            <Input
                                id="date_from"
                                type="date"
                                value={draft.date_from}
                                onChange={(event) =>
                                    setDraft({
                                        ...draft,
                                        date_from: event.target.value,
                                    })
                                }
                                className="h-8 w-auto px-2 text-xs"
                            />
                        </div>
                        <div className="flex flex-col gap-1">
                            <label
                                htmlFor="date_to"
                                className="text-[11px] font-medium text-slate-600"
                            >
                                To Date
                            </label>
                            <Input
                                id="date_to"
                                type="date"
                                value={draft.date_to}
                                onChange={(event) =>
                                    setDraft({
                                        ...draft,
                                        date_to: event.target.value,
                                    })
                                }
                                className="h-8 w-auto px-2 text-xs"
                            />
                        </div>
                        <div className="flex flex-col gap-1">
                            <label
                                htmlFor="payment_mode_id"
                                className="text-[11px] font-medium text-slate-600"
                            >
                                Payment mode
                            </label>
                            <select
                                id="payment_mode_id"
                                value={draft.payment_mode_id}
                                onChange={(event) =>
                                    setDraft({
                                        ...draft,
                                        payment_mode_id: event.target.value,
                                    })
                                }
                                className="h-8 rounded-md border border-input bg-background px-2 text-xs"
                            >
                                <option value="">All</option>
                                {form_options.payment_modes.map((mode) => (
                                    <option key={mode.id} value={mode.id}>
                                        {mode.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="flex flex-col gap-1">
                            <label
                                htmlFor="paid_from_bank_cash_account_id"
                                className="text-[11px] font-medium text-slate-600"
                            >
                                Bank
                            </label>
                            <select
                                id="paid_from_bank_cash_account_id"
                                value={draft.paid_from_bank_cash_account_id}
                                onChange={(event) =>
                                    setDraft({
                                        ...draft,
                                        paid_from_bank_cash_account_id:
                                            event.target.value,
                                    })
                                }
                                className="h-8 w-[140px] rounded-md border border-input bg-background px-2 text-xs"
                            >
                                <option value="">All</option>
                                {form_options.bank_cash_accounts.map(
                                    (account) => (
                                        <option
                                            key={account.id}
                                            value={account.id}
                                        >
                                            {account.name}
                                        </option>
                                    ),
                                )}
                            </select>
                        </div>
                        <div className="flex min-w-[140px] flex-1 flex-col gap-1">
                            <label
                                htmlFor="paid_to"
                                className="text-[11px] font-medium text-slate-600"
                            >
                                Search
                            </label>
                            <Input
                                id="paid_to"
                                type="text"
                                placeholder="Search paid to..."
                                maxLength={20}
                                value={draft.paid_to}
                                onChange={(event) =>
                                    setDraft({
                                        ...draft,
                                        paid_to: event.target.value,
                                    })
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
                    title="General expense report"
                    toolbar={
                        permissions.can_export ? (
                            <Button
                                type="button"
                                size="sm"
                                className="border border-white/80 bg-white font-medium text-emerald-700 shadow-xs hover:bg-emerald-50"
                                onClick={() =>
                                    (window.location.href = exportUrl())
                                }
                            >
                                <FileSpreadsheet className="mr-1.5 size-4 text-emerald-600" />
                                Export Excel
                            </Button>
                        ) : null
                    }
                >
                    <div className="overflow-x-auto">
                        <table className="app-index-table min-w-full">
                            <thead>
                                <tr>
                                    <th className="w-px">Date</th>
                                    <th className="w-40">Mode</th>
                                    <th className="w-44">Bank</th>
                                    <th className="w-44">Paid to</th>
                                    <th className="text-right">Amount</th>
                                    <th>Remark</th>
                                </tr>
                            </thead>
                            <tbody>
                                {expenses.data.length === 0 ? (
                                    <tr>
                                        <td colSpan={6}>
                                            <p className="app-index-empty">
                                                No general expenses match these
                                                filters.
                                            </p>
                                        </td>
                                    </tr>
                                ) : (
                                    expenses.data.map((row) => (
                                        <tr key={row.id}>
                                            <td className="w-px">
                                                {formatDisplayDate(
                                                    row.expense_date,
                                                )}
                                            </td>
                                            <td className="w-40">
                                                {row.payment_mode?.name ?? '—'}
                                            </td>
                                            <td className="w-44">
                                                {row.paid_from_account?.name ??
                                                    '—'}
                                            </td>
                                            <td className="w-44">
                                                {row.paid_to || '—'}
                                            </td>
                                            <td className="text-right font-medium tabular-nums">
                                                {formatAmount(row.amount)}
                                            </td>
                                            <td>{row.remarks || '—'}</td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>

                    <TablePagination
                        baseUrl={links.report}
                        meta={expenses.meta}
                        query={filters}
                    />
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
