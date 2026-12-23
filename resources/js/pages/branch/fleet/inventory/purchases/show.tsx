import { Head, Link } from '@inertiajs/react';
import { AppIndexPage } from '@/components/app-index-page';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

type Item = {
    id: string;
    part_code: string;
    part_name: string;
    brand: string | null;
    model: string | null;
    hsn_code: string | null;
    uom: string;
    quantity: string;
    unit_rate: string | null;
    discount_amount: string | null;
    taxable_amount: string | null;
    gst_rate_percent: string;
    gst_amount: string | null;
    line_total: string | null;
    serialized_specs: Array<{ serial_number?: string }> | null;
};

type Purchase = {
    purchase_number: string;
    supplier_name: string;
    supplier_gstin: string | null;
    supplier_invoice_number: string | null;
    supplier_invoice_date: string | null;
    receipt_date: string;
    store_name: string;
    place_of_supply: string | null;
    gst_type_label: string;
    itc_eligible: boolean;
    subtotal_amount: string | null;
    discount_amount: string | null;
    taxable_amount: string | null;
    cgst_amount: string | null;
    sgst_amount: string | null;
    igst_amount: string | null;
    gst_amount: string | null;
    additional_charges: string | null;
    round_off_amount: string | null;
    total_amount: string | null;
    paid_amount: string | null;
    remaining_payable: string | null;
    payment_status_label: string;
    status: string;
    remarks: string | null;
    items: Item[];
    assets: {
        tyres: Array<{
            id: string;
            internal_number: string;
            serial_number: string;
            status: string;
            register_url: string;
        }>;
        batteries: Array<{
            id: string;
            internal_number: string;
            serial_number: string;
            status: string;
            register_url: string;
        }>;
    };
    links: {
        index: string;
        edit: string;
        print: string;
        cancel: string;
    };
};

type Props = {
    permissions: { can_purchase: boolean; can_view_amounts: boolean };
    purchase: Purchase;
};

function amount(value: string | null, canView: boolean): string {
    if (!canView || value === null) {
        return 'Restricted';
    }
    return formatAmount(value);
}

export default function ShowInventoryPurchase({
    permissions,
    purchase,
}: Props) {
    return (
        <AppIndexPage>
            <Head title={`Purchase ${purchase.purchase_number}`} />
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 className="text-lg font-semibold">
                        Purchase {purchase.purchase_number}
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        {purchase.supplier_name} · {purchase.store_name}
                    </p>
                </div>
                <div className="flex gap-2">
                    <Button asChild size="sm" variant="outline">
                        <Link href={purchase.links.index}>Register</Link>
                    </Button>
                    <Button asChild size="sm" variant="outline">
                        <Link href={purchase.links.print}>Print</Link>
                    </Button>
                    {permissions.can_purchase &&
                    purchase.status === 'received' ? (
                        <Button asChild size="sm" variant="primary">
                            <Link href={purchase.links.edit}>Edit</Link>
                        </Button>
                    ) : null}
                </div>
            </div>
            <div className="grid gap-4 md:grid-cols-3">
                <div className="rounded-lg border p-4 text-sm">
                    <div>Date: {formatDisplayDate(purchase.receipt_date)}</div>
                    <div>
                        Invoice:{' '}
                        {purchase.supplier_invoice_number ?? 'Not provided'}
                    </div>
                    <div>GSTIN: {purchase.supplier_gstin ?? '—'}</div>
                    <div>
                        Place of Supply: {purchase.place_of_supply ?? '—'}
                    </div>
                    <div>GST: {purchase.gst_type_label}</div>
                    <div>
                        ITC:{' '}
                        {purchase.itc_eligible
                            ? 'Eligible'
                            : 'Ineligible / capitalized'}
                    </div>
                    <Badge className="mt-2">{purchase.status}</Badge>
                </div>
                <div className="rounded-lg border p-4 text-sm md:col-span-2">
                    <div className="grid gap-2 sm:grid-cols-2">
                        <div>
                            Taxable:{' '}
                            {amount(
                                purchase.taxable_amount,
                                permissions.can_view_amounts,
                            )}
                        </div>
                        <div>
                            CGST:{' '}
                            {amount(
                                purchase.cgst_amount,
                                permissions.can_view_amounts,
                            )}
                        </div>
                        <div>
                            SGST:{' '}
                            {amount(
                                purchase.sgst_amount,
                                permissions.can_view_amounts,
                            )}
                        </div>
                        <div>
                            IGST:{' '}
                            {amount(
                                purchase.igst_amount,
                                permissions.can_view_amounts,
                            )}
                        </div>
                        <div>
                            Total:{' '}
                            {amount(
                                purchase.total_amount,
                                permissions.can_view_amounts,
                            )}
                        </div>
                        <div>
                            Paid:{' '}
                            {amount(
                                purchase.paid_amount,
                                permissions.can_view_amounts,
                            )}
                        </div>
                        <div>
                            Outstanding:{' '}
                            {amount(
                                purchase.remaining_payable,
                                permissions.can_view_amounts,
                            )}
                        </div>
                        <div>{purchase.payment_status_label}</div>
                    </div>
                </div>
            </div>

            <div className="mt-4 overflow-x-auto rounded-lg border">
                <table className="w-full text-left text-xs">
                    <thead className="bg-muted/40">
                        <tr>
                            <th className="px-3 py-2">Item</th>
                            <th className="px-3 py-2">HSN</th>
                            <th className="px-3 py-2 text-right">Qty</th>
                            <th className="px-3 py-2 text-right">Rate</th>
                            <th className="px-3 py-2 text-right">Taxable</th>
                            <th className="px-3 py-2 text-right">GST</th>
                            <th className="px-3 py-2 text-right">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        {purchase.items.map((item) => (
                            <tr key={item.id} className="border-t">
                                <td className="px-3 py-2">
                                    <div className="font-medium">
                                        {item.part_code} · {item.part_name}
                                    </div>
                                    <div className="text-muted-foreground">
                                        {item.brand ?? '—'} {item.model ?? ''}
                                    </div>
                                    {(item.serialized_specs ?? []).map(
                                        (unit, index) => (
                                            <div key={index}>
                                                Serial {unit.serial_number}
                                            </div>
                                        ),
                                    )}
                                </td>
                                <td className="px-3 py-2">
                                    {item.hsn_code ?? '—'}
                                </td>
                                <td className="px-3 py-2 text-right">
                                    {item.quantity} {item.uom}
                                </td>
                                <td className="px-3 py-2 text-right">
                                    {amount(
                                        item.unit_rate,
                                        permissions.can_view_amounts,
                                    )}
                                </td>
                                <td className="px-3 py-2 text-right">
                                    {amount(
                                        item.taxable_amount,
                                        permissions.can_view_amounts,
                                    )}
                                </td>
                                <td className="px-3 py-2 text-right">
                                    {amount(
                                        item.gst_amount,
                                        permissions.can_view_amounts,
                                    )}
                                </td>
                                <td className="px-3 py-2 text-right">
                                    {amount(
                                        item.line_total,
                                        permissions.can_view_amounts,
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {purchase.assets.tyres.length > 0 ||
            purchase.assets.batteries.length > 0 ? (
                <div className="mt-4 rounded-lg border p-4 text-sm">
                    <h2 className="mb-2 font-medium">Stocked Assets</h2>
                    {purchase.assets.tyres.map((tyre) => (
                        <div key={tyre.id}>
                            Tyre {tyre.internal_number} · {tyre.serial_number} ·{' '}
                            {tyre.status}
                            {tyre.status === 'in_stock' ? (
                                <>
                                    {' '}
                                    ·{' '}
                                    <Link
                                        href={tyre.register_url}
                                        className="text-primary hover:underline"
                                    >
                                        Install from Tyre Register
                                    </Link>
                                </>
                            ) : null}
                        </div>
                    ))}
                    {purchase.assets.batteries.map((battery) => (
                        <div key={battery.id}>
                            Battery {battery.internal_number} ·{' '}
                            {battery.serial_number} · {battery.status}
                            {battery.status === 'in_stock' ? (
                                <>
                                    {' '}
                                    ·{' '}
                                    <Link
                                        href={battery.register_url}
                                        className="text-primary hover:underline"
                                    >
                                        Install from Battery Register
                                    </Link>
                                </>
                            ) : null}
                        </div>
                    ))}
                </div>
            ) : null}
        </AppIndexPage>
    );
}
