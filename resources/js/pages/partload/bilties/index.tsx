import { Head, Link, router } from '@inertiajs/react';
import { Archive, Ban, Eye, Pencil, Plus, Printer, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import {
    PartloadBiltyActionDialog,
    type PartloadBiltyAction,
    type PartloadBiltyActionTarget,
} from '@/components/partload/partload-bilty-action-dialog';
import { TablePagination } from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount, formatKgAsMt } from '@/lib/display-format';

type BiltyRow = {
    id: string;
    lr_number: string;
    lr_date: string | null;
    status: string;
    status_label: string;
    from_station_name: string | null;
    to_station_name: string | null;
    consignor_name: string | null;
    consignee_name: string | null;
    billing_customer_name: string | null;
    freight_payment_term: string | null;
    freight_payment_term_label: string | null;
    package_count_total: number;
    charged_weight_total: string;
    freight_total: string | null;
    additional_charges_total: string | null;
    net_amount: string | null;
    show_url: string;
    edit_url: string | null;
    print_url: string;
    cancel_url: string | null;
    destroy_url: string | null;
};

type Props = {
    filters: {
        q: string;
        status: string;
        from_date: string;
        to_date: string;
        consignor_party_id: string;
        consignee_party_id: string;
        freight_payment_term: string;
    };
    filterOptions: {
        consignors: Array<{ id: string; name: string }>;
        consignees: Array<{ id: string; name: string }>;
        paymentTerms: Array<{ value: string; label: string }>;
    };
    statusOptions: Array<{ value: string; label: string }>;
    permissions: {
        can_create: boolean;
        can_view_freight: boolean;
    };
    bilties: {
        data: BiltyRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page: number;
        };
    };
    urls: {
        index: string;
        create: string;
        pending_loading: string;
        reports: string;
        archived?: string;
    };
};

function actionTargetFor(row: BiltyRow): PartloadBiltyActionTarget {
    return {
        biltyNumber: row.lr_number,
        biltyDate: row.lr_date,
        statusLabel: row.status_label,
        paymentTermLabel: row.freight_payment_term_label,
        from: row.from_station_name,
        to: row.to_station_name,
        consignor: row.consignor_name,
        consignee: row.consignee_name,
        billingCustomer: row.billing_customer_name,
        units: row.package_count_total,
        chargedWeightKg: row.charged_weight_total,
        netAmount: row.net_amount,
    };
}

function cellText(value: string | null | undefined): string {
    const trimmed = value?.trim() ?? '';
    return trimmed !== '' ? trimmed : '—';
}

export default function PartloadBiltiesIndex({
    filters,
    filterOptions,
    statusOptions,
    permissions,
    bilties,
    urls,
}: Props) {
    const [actionTarget, setActionTarget] = useState<{
        action: PartloadBiltyAction;
        row: BiltyRow;
    } | null>(null);
    const [actionProcessing, setActionProcessing] = useState(false);
    const [actionErrors, setActionErrors] = useState<string[]>([]);

    const columnCount = useMemo(
        () => (permissions.can_view_freight ? 13 : 12),
        [permissions.can_view_freight],
    );

    const openAction = (action: PartloadBiltyAction, row: BiltyRow) => {
        setActionErrors([]);
        setActionTarget({ action, row });
    };

    const submitAction = (remark: string) => {
        if (!actionTarget) {
            return;
        }
        const { action, row } = actionTarget;
        const options = {
            preserveScroll: true,
            onStart: () => setActionProcessing(true),
            onFinish: () => setActionProcessing(false),
            onSuccess: () => setActionTarget(null),
            onError: (errors: Record<string, string>) =>
                setActionErrors([...new Set(Object.values(errors))]),
        };
        if (action === 'cancel' && row.cancel_url) {
            router.post(row.cancel_url, { remark }, options);
        } else if (action === 'delete' && row.destroy_url) {
            router.delete(row.destroy_url, { ...options, data: { remark } });
        }
    };

    return (
        <>
            <Head title="Partload Bilties" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Partload Bilties"
                    toolbar={
                        <div className="flex flex-wrap items-center gap-2">
                            <Button asChild variant="outline" size="sm">
                                <Link href={urls.pending_loading}>
                                    Pending Loading
                                </Link>
                            </Button>
                            <Button asChild variant="outline" size="sm">
                                <Link href={urls.reports}>Reports</Link>
                            </Button>
                            {urls.archived ? (
                                <Button asChild variant="outline" size="sm">
                                    <Link
                                        href={urls.archived}
                                        className="gap-1.5"
                                    >
                                        <Archive className="size-3.5" />
                                        Archived Bilties
                                    </Link>
                                </Button>
                            ) : null}
                            {permissions.can_create ? (
                                <Button
                                    asChild
                                    size="sm"
                                    className="gap-1.5 bg-[#2FB36F] text-white hover:bg-[#279960]"
                                >
                                    <Link href={urls.create}>
                                        <Plus className="size-3.5" />
                                        Add Bilty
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
                            const val = (name: string) =>
                                (
                                    form.elements.namedItem(name) as
                                        | HTMLInputElement
                                        | HTMLSelectElement
                                        | null
                                )?.value ?? '';
                            router.get(
                                urls.index,
                                {
                                    q: val('q') || undefined,
                                    status: val('status') || undefined,
                                    from_date: val('from_date') || undefined,
                                    to_date: val('to_date') || undefined,
                                    consignor_party_id:
                                        val('consignor_party_id') || undefined,
                                    consignee_party_id:
                                        val('consignee_party_id') || undefined,
                                    freight_payment_term:
                                        val('freight_payment_term') ||
                                        undefined,
                                    all_dates:
                                        !val('from_date') && !val('to_date')
                                            ? '1'
                                            : undefined,
                                },
                                { preserveState: true },
                            );
                        }}
                    >
                        <div className="min-w-[10rem] flex-1 space-y-1">
                            <Label htmlFor="q">Search</Label>
                            <Input
                                id="q"
                                name="q"
                                defaultValue={filters.q}
                                placeholder="Bilty#, party, station"
                                className="h-9"
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="from_date">From</Label>
                            <Input
                                id="from_date"
                                name="from_date"
                                type="date"
                                defaultValue={filters.from_date}
                                className="h-9 w-[9.5rem]"
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="to_date">To</Label>
                            <Input
                                id="to_date"
                                name="to_date"
                                type="date"
                                defaultValue={filters.to_date}
                                className="h-9 w-[9.5rem]"
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="freight_payment_term">
                                Payment
                            </Label>
                            <select
                                id="freight_payment_term"
                                name="freight_payment_term"
                                defaultValue={filters.freight_payment_term}
                                className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                            >
                                <option value="">All</option>
                                {filterOptions.paymentTerms.map((opt) => (
                                    <option key={opt.value} value={opt.value}>
                                        {opt.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="status">Status</Label>
                            <select
                                id="status"
                                name="status"
                                defaultValue={filters.status}
                                className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                            >
                                <option value="">Active</option>
                                {statusOptions.map((opt) => (
                                    <option key={opt.value} value={opt.value}>
                                        {opt.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <Button type="submit" className="h-9">
                            Apply
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            className="h-9"
                            onClick={() =>
                                router.get(urls.index, { all_dates: '1' })
                            }
                        >
                            Reset
                        </Button>
                    </AppIndexFilters>

                    <div className="overflow-x-auto border-t">
                        <table className="w-full min-w-[1180px] text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="px-3 py-2 font-medium">
                                        Bilty No.
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Date
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Customer
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Consignor
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Consignee
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        From
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        To
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Pkgs
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Weight
                                    </th>
                                    {permissions.can_view_freight ? (
                                        <th className="px-3 py-2 text-right font-medium">
                                            Freight
                                        </th>
                                    ) : null}
                                    <th className="px-3 py-2 font-medium">
                                        Freight term
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Status
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {bilties.data.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={columnCount}
                                            className="px-4 py-10 text-center text-sm text-muted-foreground"
                                        >
                                            No bilties match the selected
                                            filters.
                                        </td>
                                    </tr>
                                ) : (
                                    bilties.data.map((row) => (
                                        <tr
                                            key={row.id}
                                            className="border-b last:border-0 hover:bg-muted/30"
                                        >
                                            <td className="px-3 py-2 font-medium whitespace-nowrap">
                                                <Link
                                                    href={row.show_url}
                                                    className="text-primary hover:underline"
                                                >
                                                    {row.lr_number}
                                                </Link>
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {formatDisplayDate(row.lr_date)}
                                            </td>
                                            <td
                                                className="max-w-[12rem] truncate px-3 py-2"
                                                title={cellText(
                                                    row.billing_customer_name,
                                                )}
                                            >
                                                {cellText(
                                                    row.billing_customer_name,
                                                )}
                                            </td>
                                            <td
                                                className="max-w-[12rem] truncate px-3 py-2"
                                                title={cellText(
                                                    row.consignor_name,
                                                )}
                                            >
                                                {cellText(row.consignor_name)}
                                            </td>
                                            <td
                                                className="max-w-[12rem] truncate px-3 py-2"
                                                title={cellText(
                                                    row.consignee_name,
                                                )}
                                            >
                                                {cellText(row.consignee_name)}
                                            </td>
                                            <td
                                                className="max-w-[10rem] truncate px-3 py-2"
                                                title={cellText(
                                                    row.from_station_name,
                                                )}
                                            >
                                                {cellText(
                                                    row.from_station_name,
                                                )}
                                            </td>
                                            <td
                                                className="max-w-[10rem] truncate px-3 py-2"
                                                title={cellText(
                                                    row.to_station_name,
                                                )}
                                            >
                                                {cellText(row.to_station_name)}
                                            </td>
                                            <td className="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                                                {row.package_count_total}
                                            </td>
                                            <td className="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                                                {formatKgAsMt(
                                                    row.charged_weight_total,
                                                )}
                                            </td>
                                            {permissions.can_view_freight ? (
                                                <td className="px-3 py-2 text-right font-medium whitespace-nowrap tabular-nums">
                                                    {row.freight_total
                                                        ? formatAmount(
                                                              row.freight_total,
                                                          )
                                                        : '—'}
                                                </td>
                                            ) : null}
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {cellText(
                                                    row.freight_payment_term_label,
                                                )}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.status_label}
                                            </td>
                                            <td className="px-3 py-2">
                                                <div className="flex items-center justify-end gap-1">
                                                    <AppIconAction
                                                        href={row.show_url}
                                                        label="View Bilty"
                                                        icon={Eye}
                                                    />
                                                    {row.edit_url ? (
                                                        <AppIconAction
                                                            href={row.edit_url}
                                                            label="Edit Bilty"
                                                            icon={Pencil}
                                                        />
                                                    ) : null}
                                                    <AppIconAction
                                                        href={row.print_url}
                                                        label="Print Bilty"
                                                        icon={Printer}
                                                    />
                                                    {row.cancel_url ? (
                                                        <AppIconAction
                                                            label="Cancel Bilty"
                                                            icon={Ban}
                                                            onClick={() =>
                                                                openAction(
                                                                    'cancel',
                                                                    row,
                                                                )
                                                            }
                                                        />
                                                    ) : null}
                                                    {row.destroy_url ? (
                                                        <AppIconAction
                                                            label="Delete Bilty"
                                                            icon={Trash2}
                                                            variant="destructive"
                                                            onClick={() =>
                                                                openAction(
                                                                    'delete',
                                                                    row,
                                                                )
                                                            }
                                                        />
                                                    ) : null}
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
                        meta={bilties.meta}
                        query={{
                            q: filters.q || undefined,
                            status: filters.status || undefined,
                            from_date: filters.from_date || undefined,
                            to_date: filters.to_date || undefined,
                            consignor_party_id:
                                filters.consignor_party_id || undefined,
                            consignee_party_id:
                                filters.consignee_party_id || undefined,
                            freight_payment_term:
                                filters.freight_payment_term || undefined,
                        }}
                    />
                </AppIndexListCard>
            </AppIndexPage>

            <PartloadBiltyActionDialog
                action={actionTarget?.action ?? 'cancel'}
                target={actionTarget ? actionTargetFor(actionTarget.row) : null}
                onOpenChange={(open) => {
                    if (!open) {
                        setActionTarget(null);
                    }
                }}
                processing={actionProcessing}
                errors={actionErrors}
                onConfirm={submitAction}
            />
        </>
    );
}
