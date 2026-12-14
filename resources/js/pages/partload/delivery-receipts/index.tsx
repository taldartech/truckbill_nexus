import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { DateRangeFilterFields } from '@/components/date-range-filter-fields';
import { PartloadDeliveryReceiptDeleteDialog } from '@/components/partload/partload-delivery-receipt-dialogs';
import { SearchableCombobox } from '@/components/searchable-combobox';
import { TablePagination } from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatAmount } from '@/lib/display-format';

type DrRow = {
    id: string;
    dr_number: string;
    dr_date: string | null;
    haste: string | null;
    lr_number: string | null;
    consignee_name: string | null;
    payment_mode_label: string;
    collection_counterparty: string | null;
    final_amount: string | null;
    urls: {
        show: string;
        edit: string;
        print: string;
        destroy?: string;
    };
};

type Props = {
    filters: {
        search: string;
        from_date: string;
        to_date: string;
        consignee_party_id: string;
    };
    filterOptions: {
        consignees: Array<{ id: string; name: string }>;
    };
    permissions: {
        can_create: boolean;
        can_edit: boolean;
        can_delete?: boolean;
        can_view_freight?: boolean;
    };
    deliveryReceipts: {
        data: DrRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page: number;
        };
    };
    urls: { index: string; create: string; pending_delivery?: string };
};

export default function PartloadDeliveryReceiptsIndex({
    filters,
    filterOptions,
    permissions,
    deliveryReceipts,
    urls,
}: Props) {
    const [consigneePartyId, setConsigneePartyId] = useState(
        filters.consignee_party_id,
    );
    const [deleteTarget, setDeleteTarget] = useState<DrRow | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [deleteErrors, setDeleteErrors] = useState<string[]>([]);

    const consigneeOptions = useMemo(
        () =>
            filterOptions.consignees.map((party) => ({
                id: party.id,
                label: party.name,
            })),
        [filterOptions.consignees],
    );

    const submitDelete = (remark: string) => {
        if (!deleteTarget?.urls.destroy) {
            return;
        }
        router.delete(deleteTarget.urls.destroy, {
            data: { delete_remark: remark },
            preserveScroll: true,
            onStart: () => setDeleting(true),
            onFinish: () => setDeleting(false),
            onSuccess: () => {
                setDeleteTarget(null);
                setDeleteErrors([]);
            },
            onError: (errors) =>
                setDeleteErrors([...new Set(Object.values(errors))]),
        });
    };

    return (
        <>
            <Head title="Partload Delivery Receipts" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Delivery Receipt Management"
                    toolbar={
                        <div className="flex flex-wrap items-center gap-2">
                            {urls.pending_delivery ? (
                                <Button asChild variant="outline" size="sm">
                                    <Link href={urls.pending_delivery}>
                                        Pending Delivery
                                    </Link>
                                </Button>
                            ) : null}
                            {permissions.can_create ? (
                                <Button
                                    asChild
                                    size="sm"
                                    className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                                >
                                    <Link href={urls.create}>
                                        Create Delivery Receipt
                                    </Link>
                                </Button>
                            ) : null}
                        </div>
                    }
                >
                    <AppIndexFilters
                        onSubmit={(event) => {
                            event.preventDefault();
                            const form = event.currentTarget;
                            const get = (name: string) =>
                                (
                                    form.elements.namedItem(name) as
                                        | HTMLInputElement
                                        | HTMLSelectElement
                                        | null
                                )?.value ?? '';
                            router.get(
                                urls.index,
                                {
                                    search: get('search') || undefined,
                                    from_date: get('from_date') || undefined,
                                    to_date: get('to_date') || undefined,
                                    consignee_party_id:
                                        consigneePartyId || undefined,
                                },
                                { preserveState: true },
                            );
                        }}
                    >
                        <div className="space-y-1">
                            <Label htmlFor="search">Search</Label>
                            <Input
                                id="search"
                                name="search"
                                defaultValue={filters.search}
                                placeholder="Receipt no, GR/bilty"
                                className="h-9 w-52"
                            />
                        </div>
                        <DateRangeFilterFields
                            fromLabel="Receipt Date From"
                            toLabel="To"
                            fromDefaultValue={filters.from_date}
                            toDefaultValue={filters.to_date}
                        />
                        <div className="min-w-[14rem] space-y-1">
                            <SearchableCombobox
                                id="consignee_party_id"
                                name="consignee_party_id"
                                label="Consignee"
                                options={consigneeOptions}
                                value={consigneePartyId}
                                onValueChange={(id) => setConsigneePartyId(id)}
                                placeholder="All consignees"
                                emptyMessage="No consignees found."
                                clearable
                            />
                        </div>
                        <Button type="submit" className="h-9">
                            Apply
                        </Button>
                    </AppIndexFilters>

                    <div className="divide-y md:hidden">
                        {deliveryReceipts.data.length === 0 ? (
                            <p className="px-3 py-8 text-center text-sm text-muted-foreground">
                                No delivery receipts found for selected filters.
                            </p>
                        ) : (
                            deliveryReceipts.data.map((row) => (
                                <div
                                    key={row.id}
                                    className="space-y-1 px-3 py-3"
                                >
                                    <div className="flex items-start justify-between gap-2">
                                        <Link
                                            href={row.urls.show}
                                            className="font-medium text-primary hover:underline"
                                        >
                                            {row.dr_number}
                                        </Link>
                                        <span className="text-sm font-semibold tabular-nums">
                                            {formatAmount(row.final_amount)}
                                        </span>
                                    </div>
                                    <p className="text-xs text-muted-foreground">
                                        {row.dr_date ?? '—'} · GR/Bilty:{' '}
                                        <strong className="text-foreground">
                                            {row.lr_number ?? '—'}
                                        </strong>
                                    </p>
                                    <p className="text-xs">
                                        {row.consignee_name ?? '—'} ·{' '}
                                        {row.payment_mode_label}
                                    </p>
                                    <div className="flex flex-wrap gap-2 pt-1">
                                        <Link
                                            href={row.urls.print}
                                            className="text-xs underline"
                                        >
                                            Print
                                        </Link>
                                        {permissions.can_edit ? (
                                            <Link
                                                href={row.urls.edit}
                                                className="text-xs underline"
                                            >
                                                Edit
                                            </Link>
                                        ) : null}
                                        {permissions.can_delete &&
                                        row.urls.destroy ? (
                                            <button
                                                type="button"
                                                className="text-xs text-destructive underline"
                                                onClick={() => {
                                                    setDeleteErrors([]);
                                                    setDeleteTarget(row);
                                                }}
                                            >
                                                Delete
                                            </button>
                                        ) : null}
                                    </div>
                                </div>
                            ))
                        )}
                    </div>

                    <div className="hidden overflow-x-auto md:block">
                        <table className="w-full min-w-[720px] text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="px-3 py-2 font-medium">
                                        Receipt No.
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Date
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        GR/Bilty No.
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Consignee
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Mode of Payment
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Final Amount
                                    </th>
                                    <th className="px-3 py-2 text-end font-medium">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {deliveryReceipts.data.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={7}
                                            className="px-3 py-8 text-center text-muted-foreground"
                                        >
                                            No delivery receipts found for
                                            selected filters.
                                        </td>
                                    </tr>
                                ) : (
                                    deliveryReceipts.data.map((row) => (
                                        <tr
                                            key={row.id}
                                            className="border-b border-border/60"
                                        >
                                            <td className="px-3 py-2 font-medium">
                                                <Link
                                                    href={row.urls.show}
                                                    className="text-primary hover:underline"
                                                >
                                                    {row.dr_number}
                                                </Link>
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {row.dr_date ?? '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.lr_number ?? '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.consignee_name ?? '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                <div className="leading-snug">
                                                    {row.payment_mode_label}
                                                    {row.collection_counterparty ? (
                                                        <span className="block text-xs text-muted-foreground">
                                                            {
                                                                row.collection_counterparty
                                                            }
                                                        </span>
                                                    ) : null}
                                                </div>
                                            </td>
                                            <td className="px-3 py-2 text-right font-semibold tabular-nums">
                                                {formatAmount(row.final_amount)}
                                            </td>
                                            <td className="px-3 py-2 text-end">
                                                <div className="flex flex-wrap justify-end gap-2">
                                                    <Link
                                                        href={row.urls.print}
                                                        className="text-xs underline"
                                                    >
                                                        Print
                                                    </Link>
                                                    {permissions.can_edit ? (
                                                        <Link
                                                            href={row.urls.edit}
                                                            className="text-xs underline"
                                                        >
                                                            Edit
                                                        </Link>
                                                    ) : null}
                                                    {permissions.can_delete &&
                                                    row.urls.destroy ? (
                                                        <button
                                                            type="button"
                                                            className="text-xs text-destructive underline"
                                                            onClick={() => {
                                                                setDeleteErrors(
                                                                    [],
                                                                );
                                                                setDeleteTarget(
                                                                    row,
                                                                );
                                                            }}
                                                        >
                                                            Delete
                                                        </button>
                                                    ) : null}
                                                </div>
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>

                    <div className="px-4 py-3">
                        <TablePagination
                            baseUrl={urls.index}
                            meta={deliveryReceipts.meta}
                            query={{
                                search: filters.search || undefined,
                                from_date: filters.from_date || undefined,
                                to_date: filters.to_date || undefined,
                                consignee_party_id:
                                    consigneePartyId || undefined,
                            }}
                        />
                    </div>
                </AppIndexListCard>
            </AppIndexPage>

            {deleteTarget ? (
                <PartloadDeliveryReceiptDeleteDialog
                    open={deleteTarget !== null}
                    onOpenChange={(open) => {
                        if (!open) {
                            setDeleteTarget(null);
                        }
                    }}
                    processing={deleting}
                    errors={deleteErrors}
                    target={{
                        drNumber: deleteTarget.dr_number,
                        drDate: deleteTarget.dr_date,
                        biltyNumber: deleteTarget.lr_number,
                        consignee: deleteTarget.consignee_name,
                        paymentModeLabel: deleteTarget.payment_mode_label,
                        finalAmount: deleteTarget.final_amount,
                        hasAccountingVoucher: false,
                    }}
                    onConfirm={submitDelete}
                />
            ) : null}
        </>
    );
}
