import { Head, Link, router, usePage } from '@inertiajs/react';
import { FileSearch, Pencil, Plus, RotateCcw, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import { TablePagination } from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

type Option = { id: string; name: string };

type ExpenseRow = {
    id: string;
    expense_date: string;
    amount: string;
    paid_to: string | null;
    payment_mode: { id: string; name: string } | null;
    paid_from_account: {
        id: string;
        name: string;
    } | null;
    links: {
        edit: string;
        destroy: string;
    };
};

type Props = {
    branch: { id: string; name: string; status: string };
    permissions: {
        can_create: boolean;
        can_edit: boolean;
        can_delete: boolean;
    };
    filters: {
        date_from: string;
        date_to: string;
        payment_mode_id: string;
    };
    page_count: number;
    page_total_amount: string;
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
    };
    links: {
        index: string;
        create: string;
        report: string;
    };
};

export default function GeneralExpensesIndex({
    branch,
    permissions,
    filters,
    page_count,
    page_total_amount,
    expenses,
    form_options,
    links,
}: Props) {
    const { flash } = usePage<{ flash?: { success?: string | null } }>().props;
    const [deleteRow, setDeleteRow] = useState<ExpenseRow | null>(null);
    const [deleteProcessing, setDeleteProcessing] = useState(false);

    return (
        <>
            <Head title={`General Expenses · ${branch.name}`} />
            <AppIndexPage>
                <AppIndexListCard
                    title="General expenses"
                    toolbar={
                        <div className="flex flex-wrap items-center gap-2">
                            <Link
                                href={links.report}
                                className="app-index-header-btn"
                            >
                                <FileSearch className="h-3.5 w-3.5" />
                                Report
                            </Link>
                            {permissions.can_create ? (
                                <Link
                                    href={links.create}
                                    className="app-index-header-btn"
                                >
                                    <Plus className="h-3.5 w-3.5" />
                                    Add expense
                                </Link>
                            ) : null}
                        </div>
                    }
                >
                    {flash?.success ? (
                        <p
                            role="status"
                            className="border-b border-[#e5e7eb] bg-[#f8fafc] px-4 py-2 text-sm text-[#334155]"
                        >
                            {flash.success}
                        </p>
                    ) : null}

                    <AppIndexFilters
                        onSubmit={(event) => {
                            event.preventDefault();
                            const form = event.currentTarget;
                            const dateFrom = (
                                form.elements.namedItem(
                                    'date_from',
                                ) as HTMLInputElement
                            ).value;
                            const dateTo = (
                                form.elements.namedItem(
                                    'date_to',
                                ) as HTMLInputElement
                            ).value;
                            const paymentModeId = (
                                form.elements.namedItem(
                                    'payment_mode_id',
                                ) as HTMLSelectElement
                            ).value;
                            router.get(
                                links.index,
                                {
                                    date_from: dateFrom,
                                    date_to: dateTo,
                                    payment_mode_id: paymentModeId || undefined,
                                },
                                { preserveState: true, replace: true },
                            );
                        }}
                    >
                        <div className="w-full space-y-1 sm:w-auto">
                            <Label htmlFor="date_from">From date</Label>
                            <Input
                                id="date_from"
                                name="date_from"
                                type="date"
                                defaultValue={filters.date_from}
                                className="w-full sm:w-auto"
                            />
                        </div>
                        <div className="w-full space-y-1 sm:w-auto">
                            <Label htmlFor="date_to">To date</Label>
                            <Input
                                id="date_to"
                                name="date_to"
                                type="date"
                                defaultValue={filters.date_to}
                                className="w-full sm:w-auto"
                            />
                        </div>
                        <div className="w-full space-y-1 sm:w-auto">
                            <Label htmlFor="payment_mode_id">
                                Payment mode
                            </Label>
                            <select
                                id="payment_mode_id"
                                name="payment_mode_id"
                                defaultValue={filters.payment_mode_id}
                                className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm sm:min-w-[8rem]"
                            >
                                <option value="">All</option>
                                {form_options.payment_modes.map((mode) => (
                                    <option key={mode.id} value={mode.id}>
                                        {mode.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <Button
                            type="submit"
                            className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                        >
                            Filter
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() =>
                                router.get(links.index, {}, { replace: true })
                            }
                        >
                            <RotateCcw className="mr-1 size-3.5" />
                            Reset
                        </Button>
                    </AppIndexFilters>

                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-[#e5e7eb] bg-[#f8fafc] px-4 py-2 text-sm">
                        <p className="text-[#64748b]">
                            {page_count} expense
                            {page_count === 1 ? '' : 's'}
                        </p>
                        <p className="font-semibold text-[#0f172a]">
                            Total: {formatAmount(page_total_amount)}
                        </p>
                    </div>

                    <div className="overflow-x-auto">
                        <table className="app-index-table min-w-full">
                            <thead>
                                <tr>
                                    <th className="w-px">Date</th>
                                    <th className="w-40">Payment mode</th>
                                    <th className="w-44">Account</th>
                                    <th className="w-44">Paid to</th>
                                    <th className="text-right">Amount</th>
                                    <th className="text-center">Actions</th>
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
                                            <td>
                                                <div className="flex items-center justify-center gap-1">
                                                    <AppIconAction
                                                        icon={Pencil}
                                                        label="Edit expense"
                                                        href={row.links.edit}
                                                        visible={
                                                            permissions.can_edit
                                                        }
                                                    />
                                                    <AppIconAction
                                                        icon={Trash2}
                                                        label="Delete expense"
                                                        variant="destructive"
                                                        visible={
                                                            permissions.can_delete
                                                        }
                                                        onClick={() =>
                                                            setDeleteRow(row)
                                                        }
                                                    />
                                                </div>
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>

                    {expenses.meta.total > 0 ? (
                        <TablePagination
                            baseUrl={links.index}
                            meta={expenses.meta}
                            query={filters}
                        />
                    ) : null}
                </AppIndexListCard>
            </AppIndexPage>

            <ConfirmationDialog
                open={deleteRow !== null}
                onOpenChange={(open) => {
                    if (!open && !deleteProcessing) {
                        setDeleteRow(null);
                    }
                }}
                tone="delete"
                title="Delete general expense?"
                description="This soft-deletes the expense and reverses the related bank/cash accounting entry when accounting is active."
                confirmLabel="Delete expense"
                processing={deleteProcessing}
                onConfirm={() => {
                    if (!deleteRow) {
                        return;
                    }
                    setDeleteProcessing(true);
                    router.delete(deleteRow.links.destroy, {
                        preserveScroll: true,
                        onFinish: () => {
                            setDeleteProcessing(false);
                            setDeleteRow(null);
                        },
                    });
                }}
            >
                {deleteRow ? (
                    <dl className="grid gap-2 text-sm sm:grid-cols-2">
                        <div>
                            <dt className="text-[#64748b]">Date</dt>
                            <dd className="font-medium">
                                {formatDisplayDate(deleteRow.expense_date)}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-[#64748b]">Paid to</dt>
                            <dd className="font-medium">
                                {deleteRow.paid_to || '—'}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-[#64748b]">Amount</dt>
                            <dd className="font-medium tabular-nums">
                                {formatAmount(deleteRow.amount)}
                            </dd>
                        </div>
                    </dl>
                ) : null}
            </ConfirmationDialog>
        </>
    );
}
