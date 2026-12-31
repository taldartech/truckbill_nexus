import { Head, Link, router } from '@inertiajs/react';
import {
    ClipboardList,
    Eye,
    Pencil,
    Plus,
    Printer,
    Trash2,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { DateRangeFilterFields } from '@/components/date-range-filter-fields';
import {
    IndexFilterBar,
    IndexFilterField,
} from '@/components/index-filter-bar';
import { IndexHeaderAction } from '@/components/index-header-action';
import { PartloadDeliveryReceiptDeleteDialog } from '@/components/partload/partload-delivery-receipt-dialogs';
import { SearchableCombobox } from '@/components/searchable-combobox';
import { TablePagination } from '@/components/table-pagination';
import { Input } from '@/components/ui/input';
import { formatDisplayDate } from '@/lib/dates';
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

    const rowActions = (row: DrRow) => (
        <>
            <AppIconAction
                href={row.urls.show}
                label="View Delivery Receipt"
                icon={Eye}
                variant="info"
                size="sm"
            />
            <AppIconAction
                href={row.urls.print}
                label="Print Delivery Receipt"
                icon={Printer}
                size="sm"
            />
            {permissions.can_edit ? (
                <AppIconAction
                    href={row.urls.edit}
                    label="Edit Delivery Receipt"
                    icon={Pencil}
                    size="sm"
                />
            ) : null}
            {permissions.can_delete && row.urls.destroy ? (
                <AppIconAction
                    label="Delete Delivery Receipt"
                    icon={Trash2}
                    variant="destructive"
                    size="sm"
                    onClick={() => {
                        setDeleteErrors([]);
                        setDeleteTarget(row);
                    }}
                />
            ) : null}
        </>
    );

    return (
        <>
            <Head title="Partload Delivery Receipts" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Delivery Receipt Management"
                    toolbar={
                        <div className="flex flex-wrap items-center gap-2">
                            {urls.pending_delivery ? (
                                <IndexHeaderAction
                                    href={urls.pending_delivery}
                                    icon={ClipboardList}
                                >
                                    Pending Delivery
                                </IndexHeaderAction>
                            ) : null}
                            {permissions.can_create ? (
                                <IndexHeaderAction
                                    href={urls.create}
                                    icon={Plus}
                                    primary
                                >
                                    Create Delivery Receipt
                                </IndexHeaderAction>
                            ) : null}
                        </div>
                    }
                >
                    <IndexFilterBar
                        onApply={(read) =>
                            router.get(
                                urls.index,
                                {
                                    search: read('search') || undefined,
                                    from_date: read('from_date') || undefined,
                                    to_date: read('to_date') || undefined,
                                    consignee_party_id:
                                        consigneePartyId || undefined,
                                },
                                { preserveState: true },
                            )
                        }
                        onReset={() =>
                            router.get(urls.index, {}, { replace: true })
                        }
                    >
                        <IndexFilterField label="Search" htmlFor="search">
                            <Input
                                id="search"
                                name="search"
                                defaultValue={filters.search}
                                placeholder="Receipt no, GR/bilty"
                                className="h-9"
                            />
                        </IndexFilterField>
                        <DateRangeFilterFields
                            fromDefaultValue={filters.from_date}
                            toDefaultValue={filters.to_date}
                        />
                        <IndexFilterField>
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
                        </IndexFilterField>
                    </IndexFilterBar>

                    <div className="divide-y md:hidden">
                        {deliveryReceipts.data.length === 0 ? (
                            <p className="app-index-empty">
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
                                        {formatDisplayDate(row.dr_date)} ·
                                        GR/Bilty:{' '}
                                        <strong className="text-foreground">
                                            {row.lr_number ?? '—'}
                                        </strong>
                                    </p>
                                    <p className="text-xs">
                                        {row.consignee_name ?? '—'} ·{' '}
                                        {row.payment_mode_label}
                                    </p>
                                    <div className="flex gap-1 pt-1">
                                        {rowActions(row)}
                                    </div>
                                </div>
                            ))
                        )}
                    </div>

                    <div className="hidden overflow-x-auto md:block">
                        <table className="app-index-table min-w-[720px] text-left">
                            <thead>
                                <tr>
                                    <th>Receipt No.</th>
                                    <th>Date</th>
                                    <th>GR/Bilty No.</th>
                                    <th>Consignee</th>
                                    <th>Mode of Payment</th>
                                    <th className="text-right">Final Amount</th>
                                    <th className="text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {deliveryReceipts.data.length === 0 ? (
                                    <tr>
                                        <td colSpan={7}>
                                            <p className="app-index-empty">
                                                No delivery receipts found for
                                                selected filters.
                                            </p>
                                        </td>
                                    </tr>
                                ) : (
                                    deliveryReceipts.data.map((row) => (
                                        <tr key={row.id}>
                                            <td className="font-medium">
                                                <Link
                                                    href={row.urls.show}
                                                    className="text-primary hover:underline"
                                                >
                                                    {row.dr_number}
                                                </Link>
                                            </td>
                                            <td className="whitespace-nowrap">
                                                {formatDisplayDate(row.dr_date)}
                                            </td>
                                            <td>{row.lr_number ?? '—'}</td>
                                            <td>{row.consignee_name ?? '—'}</td>
                                            <td>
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
                                            <td className="text-right font-semibold tabular-nums">
                                                {formatAmount(row.final_amount)}
                                            </td>
                                            <td className="text-end">
                                                <div className="flex justify-end gap-1">
                                                    {rowActions(row)}
                                                </div>
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>

                    <TablePagination
                        baseUrl={urls.index}
                        meta={deliveryReceipts.meta}
                        query={{
                            search: filters.search || undefined,
                            from_date: filters.from_date || undefined,
                            to_date: filters.to_date || undefined,
                            consignee_party_id:
                                filters.consignee_party_id || undefined,
                        }}
                    />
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
