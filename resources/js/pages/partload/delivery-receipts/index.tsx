import { Head, Link, router } from '@inertiajs/react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { DateRangeFilterFields } from '@/components/date-range-filter-fields';
import { TablePagination } from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    formatAmount,
    formatWeightKg,
    formatQuantity,
} from '@/lib/display-format';

type DrRow = {
    id: string;
    dr_number: string;
    dr_date: string | null;
    haste: string | null;
    lr_number: string | null;
    consignee_name: string | null;
    destination_name: string | null;
    packages: string;
    weight_kg: string;
    freight_payment_term_label: string | null;
    payment_mode_label: string;
    collection_counterparty: string | null;
    collection_amount: string | null;
    final_amount: string | null;
    status_label: string;
    urls: { show: string; edit: string; print: string };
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
    return (
        <>
            <Head title="Partload Delivery Receipts" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Delivery Receipts"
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
                                        get('consignee_party_id') || undefined,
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
                                placeholder="DR#, Bilty#, Consignee, Haste"
                                className="h-9 w-52"
                            />
                        </div>
                        <DateRangeFilterFields
                            fromLabel="From"
                            toLabel="To"
                            fromDefaultValue={filters.from_date}
                            toDefaultValue={filters.to_date}
                        />
                        <div className="space-y-1">
                            <Label htmlFor="consignee_party_id">
                                Consignee
                            </Label>
                            <select
                                id="consignee_party_id"
                                name="consignee_party_id"
                                defaultValue={filters.consignee_party_id}
                                className="h-9 w-full min-w-[10rem] rounded-md border border-input bg-background px-2 text-sm"
                            >
                                <option value="">All</option>
                                {filterOptions.consignees.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <Button type="submit" className="h-9">
                            Apply
                        </Button>
                    </AppIndexFilters>

                    <div className="divide-y md:hidden">
                        {deliveryReceipts.data.length === 0 ? (
                            <p className="px-3 py-8 text-center text-sm text-muted-foreground">
                                No Delivery Receipts match these filters.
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
                                        {row.dr_date ?? '—'} ·{' '}
                                        {row.lr_number ?? '—'} ·{' '}
                                        {row.consignee_name ?? '—'}
                                    </p>
                                    <p className="text-xs">
                                        {row.payment_mode_label}
                                        {row.freight_payment_term_label
                                            ? ` · ${row.freight_payment_term_label}`
                                            : ''}
                                    </p>
                                </div>
                            ))
                        )}
                    </div>
                    <div className="hidden overflow-x-auto md:block">
                        <table className="w-full min-w-[1120px] text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="px-3 py-2 font-medium">
                                        DR No.
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Date
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Bilty No.
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Consignee
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Destination
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Packages
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Weight
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Haste
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Freight term
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        To Pay collection
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Status
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {deliveryReceipts.data.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={12}
                                            className="px-3 py-8 text-center text-muted-foreground"
                                        >
                                            No Delivery Receipts match these
                                            filters.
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
                                            <td className="px-3 py-2">
                                                {row.dr_date}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.lr_number ?? '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.consignee_name ?? '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.destination_name ?? '—'}
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {formatQuantity(row.packages)}
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {formatWeightKg(row.weight_kg)}
                                            </td>
                                            <td
                                                className="max-w-[8rem] truncate px-3 py-2"
                                                title={row.haste ?? undefined}
                                            >
                                                {row.haste?.trim()
                                                    ? row.haste
                                                    : '—'}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {row.freight_payment_term_label ??
                                                    '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                <div className="leading-snug">
                                                    <span className="font-medium">
                                                        {row.payment_mode_label}
                                                    </span>
                                                    {row.collection_counterparty ? (
                                                        <span className="block text-xs text-muted-foreground">
                                                            {
                                                                row.collection_counterparty
                                                            }
                                                        </span>
                                                    ) : null}
                                                    <span className="block tabular-nums">
                                                        {formatAmount(
                                                            row.collection_amount,
                                                        )}
                                                    </span>
                                                </div>
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.status_label}
                                            </td>
                                            <td className="px-3 py-2">
                                                <div className="flex flex-wrap gap-2">
                                                    <Link
                                                        href={row.urls.show}
                                                        className="text-xs underline"
                                                    >
                                                        View
                                                    </Link>
                                                    {permissions.can_edit ? (
                                                        <Link
                                                            href={row.urls.edit}
                                                            className="text-xs underline"
                                                        >
                                                            Edit
                                                        </Link>
                                                    ) : null}
                                                    <Link
                                                        href={row.urls.print}
                                                        className="text-xs underline"
                                                    >
                                                        Print
                                                    </Link>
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
                                    filters.consignee_party_id || undefined,
                            }}
                        />
                    </div>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
