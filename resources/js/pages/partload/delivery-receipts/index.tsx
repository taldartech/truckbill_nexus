import { Head, Link, router } from '@inertiajs/react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { TablePagination } from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatAmount } from '@/lib/display-format';

type DrRow = {
    id: string;
    dr_number: string;
    dr_date: string | null;
    lr_number: string | null;
    consignee_name: string | null;
    due_from_name: string | null;
    haste: string | null;
    payment_mode_label: string;
    final_amount: string | null;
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
    urls: { index: string; create: string };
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
                        permissions.can_create ? (
                            <Button
                                asChild
                                size="sm"
                                className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                            >
                                <Link href={urls.create}>
                                    Create Delivery Receipt
                                </Link>
                            </Button>
                        ) : null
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
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="from_date">From</Label>
                            <Input
                                id="from_date"
                                name="from_date"
                                type="date"
                                defaultValue={filters.from_date}
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="to_date">To</Label>
                            <Input
                                id="to_date"
                                name="to_date"
                                type="date"
                                defaultValue={filters.to_date}
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="consignee_party_id">
                                Consignee
                            </Label>
                            <select
                                id="consignee_party_id"
                                name="consignee_party_id"
                                defaultValue={filters.consignee_party_id}
                                className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                            >
                                <option value="">All</option>
                                {filterOptions.consignees.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <Button type="submit" variant="outline" size="sm">
                            Apply
                        </Button>
                    </AppIndexFilters>

                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[840px] text-left text-sm">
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
                                        Mode
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Final Amount
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {deliveryReceipts.data.map((row) => (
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
                                            {row.payment_mode_label}
                                        </td>
                                        <td className="px-3 py-2">
                                            {formatAmount(row.final_amount)}
                                        </td>
                                        <td className="flex gap-2 px-3 py-2">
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
                                        </td>
                                    </tr>
                                ))}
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
