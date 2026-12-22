import { Head, Link, useForm } from '@inertiajs/react';
import { type FormEvent } from 'react';
import { AppIndexPage } from '@/components/app-index-page';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Purchase = {
    purchase_number: string;
    supplier_invoice_number: string | null;
    supplier_invoice_date: string | null;
    place_of_supply: string | null;
    remarks: string | null;
    links: { show: string; update: string };
};

type Props = {
    purchase: Purchase;
};

export default function EditInventoryPurchase({ purchase }: Props) {
    const form = useForm({
        supplier_invoice_number: purchase.supplier_invoice_number ?? '',
        supplier_invoice_date: purchase.supplier_invoice_date ?? '',
        place_of_supply: purchase.place_of_supply ?? '',
        remarks: purchase.remarks ?? '',
        remark: '',
        invoice_file: null as File | null,
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (
            !window.confirm(
                'Save purchase changes? Posted amounts and GST snapshots stay unchanged.',
            )
        ) {
            return;
        }
        form.transform((data) => ({ ...data, _method: 'put' }));
        form.post(purchase.links.update, { forceFormData: true });
    };

    return (
        <AppIndexPage>
            <Head title={`Edit ${purchase.purchase_number}`} />
            <div className="mb-3">
                <h1 className="text-lg font-semibold">
                    Edit {purchase.purchase_number}
                </h1>
                <p className="text-sm text-muted-foreground">
                    Update invoice metadata. Financial amounts and tax snapshots
                    remain historical.
                </p>
            </div>
            <form onSubmit={submit} className="max-w-xl space-y-4">
                <div>
                    <Label htmlFor="supplier_invoice_number">
                        Supplier Invoice Number
                    </Label>
                    <Input
                        id="supplier_invoice_number"
                        value={form.data.supplier_invoice_number}
                        onChange={(e) =>
                            form.setData(
                                'supplier_invoice_number',
                                e.target.value,
                            )
                        }
                    />
                    <InputError message={form.errors.supplier_invoice_number} />
                </div>
                <div>
                    <Label htmlFor="supplier_invoice_date">
                        Supplier Invoice Date
                    </Label>
                    <Input
                        id="supplier_invoice_date"
                        type="date"
                        value={form.data.supplier_invoice_date}
                        onChange={(e) =>
                            form.setData(
                                'supplier_invoice_date',
                                e.target.value,
                            )
                        }
                    />
                </div>
                <div>
                    <Label htmlFor="place_of_supply">Place of Supply</Label>
                    <Input
                        id="place_of_supply"
                        value={form.data.place_of_supply}
                        onChange={(e) =>
                            form.setData('place_of_supply', e.target.value)
                        }
                    />
                </div>
                <div>
                    <Label htmlFor="remarks">Remarks</Label>
                    <Input
                        id="remarks"
                        value={form.data.remarks}
                        onChange={(e) =>
                            form.setData('remarks', e.target.value)
                        }
                    />
                </div>
                <div>
                    <Label htmlFor="invoice_file">
                        Replacement Invoice Attachment
                    </Label>
                    <Input
                        id="invoice_file"
                        type="file"
                        onChange={(e) =>
                            form.setData(
                                'invoice_file',
                                e.target.files?.[0] ?? null,
                            )
                        }
                    />
                </div>
                <div>
                    <Label htmlFor="remark">
                        Edit Remark <span className="text-destructive">*</span>
                    </Label>
                    <Input
                        id="remark"
                        required
                        value={form.data.remark}
                        onChange={(e) => form.setData('remark', e.target.value)}
                    />
                    <InputError message={form.errors.remark} />
                </div>
                <div className="flex gap-2">
                    <Button asChild variant="outline">
                        <Link href={purchase.links.show}>Cancel</Link>
                    </Button>
                    <Button type="submit" disabled={form.processing}>
                        Save Changes
                    </Button>
                </div>
            </form>
        </AppIndexPage>
    );
}
