import { Head, Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { PrintDocumentShell } from '@/components/print/print-document-shell';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

type Props = {
    company: { name?: string };
    show_url: string;
    purchase: {
        purchase_number: string;
        supplier_name: string;
        supplier_gstin: string | null;
        supplier_invoice_number: string | null;
        receipt_date: string;
        store_name: string;
        place_of_supply: string | null;
        gst_type_label: string;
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
        items: Array<{
            id: string;
            part_code: string;
            part_name: string;
            hsn_code: string | null;
            quantity: string;
            unit_rate: string | null;
            taxable_amount: string | null;
            gst_amount: string | null;
            line_total: string | null;
            serialized_specs: Array<{ serial_number?: string }> | null;
        }>;
    };
};

export default function PrintInventoryPurchase({
    company,
    purchase,
    show_url,
}: Props) {
    return (
        <>
            <Head title={`Print ${purchase.purchase_number}`} />
            <PrintDocumentShell className="mx-auto max-w-4xl space-y-4 p-6 text-sm print:p-0">
                <div className="flex items-center justify-between print:hidden">
                    <Button asChild variant="secondary" size="sm">
                        <Link href={show_url}>Back</Link>
                    </Button>
                    <Button size="sm" onClick={() => window.print()}>
                        Print
                    </Button>
                </div>
                <h1 className="text-lg font-semibold">
                    Asset Purchase {purchase.purchase_number}
                </h1>
                <p>{company.name}</p>
                <dl className="grid gap-2 sm:grid-cols-2">
                    <div>Supplier: {purchase.supplier_name}</div>
                    <div>GSTIN: {purchase.supplier_gstin ?? '—'}</div>
                    <div>
                        Invoice: {purchase.supplier_invoice_number ?? '—'}
                    </div>
                    <div>Date: {formatDisplayDate(purchase.receipt_date)}</div>
                    <div>Store: {purchase.store_name}</div>
                    <div>
                        Place of Supply: {purchase.place_of_supply ?? '—'}
                    </div>
                    <div>GST: {purchase.gst_type_label}</div>
                </dl>
                <table className="w-full border text-xs">
                    <thead>
                        <tr className="bg-muted/40">
                            <th className="border px-2 py-1 text-left">Item</th>
                            <th className="border px-2 py-1">HSN</th>
                            <th className="border px-2 py-1 text-right">Qty</th>
                            <th className="border px-2 py-1 text-right">
                                Rate
                            </th>
                            <th className="border px-2 py-1 text-right">
                                Taxable
                            </th>
                            <th className="border px-2 py-1 text-right">GST</th>
                            <th className="border px-2 py-1 text-right">
                                Total
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {purchase.items.map((item) => (
                            <tr key={item.id}>
                                <td className="border px-2 py-1">
                                    {item.part_code} · {item.part_name}
                                    {(item.serialized_specs ?? []).map(
                                        (unit, index) => (
                                            <div key={index}>
                                                Serial {unit.serial_number}
                                            </div>
                                        ),
                                    )}
                                </td>
                                <td className="border px-2 py-1">
                                    {item.hsn_code ?? '—'}
                                </td>
                                <td className="border px-2 py-1 text-right">
                                    {item.quantity}
                                </td>
                                <td className="border px-2 py-1 text-right">
                                    {item.unit_rate
                                        ? formatAmount(item.unit_rate)
                                        : '—'}
                                </td>
                                <td className="border px-2 py-1 text-right">
                                    {item.taxable_amount
                                        ? formatAmount(item.taxable_amount)
                                        : '—'}
                                </td>
                                <td className="border px-2 py-1 text-right">
                                    {item.gst_amount
                                        ? formatAmount(item.gst_amount)
                                        : '—'}
                                </td>
                                <td className="border px-2 py-1 text-right">
                                    {item.line_total
                                        ? formatAmount(item.line_total)
                                        : '—'}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
                <div className="grid gap-1 sm:grid-cols-2">
                    <div>
                        Taxable:{' '}
                        {purchase.taxable_amount
                            ? formatAmount(purchase.taxable_amount)
                            : '—'}
                    </div>
                    <div>
                        GST:{' '}
                        {purchase.gst_amount
                            ? formatAmount(purchase.gst_amount)
                            : '—'}
                    </div>
                    <div>
                        Total:{' '}
                        {purchase.total_amount
                            ? formatAmount(purchase.total_amount)
                            : '—'}
                    </div>
                    <div>
                        Outstanding:{' '}
                        {purchase.remaining_payable
                            ? formatAmount(purchase.remaining_payable)
                            : '—'}
                    </div>
                </div>
            </PrintDocumentShell>
        </>
    );
}
