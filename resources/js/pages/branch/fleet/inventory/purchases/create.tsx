import { Head, Link, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useMemo, useState, type FormEvent } from 'react';
import { AppIndexPage } from '@/components/app-index-page';
import InputError from '@/components/input-error';
import { NumericInput } from '@/components/numeric-input';
import {
    SearchablePartySelect,
    type PartyOption,
} from '@/components/searchable-party-select';
import { SearchableBankCashSelect } from '@/components/searchable-bank-cash-select';
import { SearchableCombobox } from '@/components/searchable-combobox';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatAmount } from '@/lib/display-format';

type StoreOption = { id: string; store_code: string; name: string };
type PartOption = {
    id: string;
    part_code: string;
    name: string;
    unit_of_measurement: string;
    gst_rate_percent: string;
    part_classification: string;
    part_classification_label: string;
    is_serialized: boolean;
    manufacturer: string | null;
    manufacturer_part_number: string | null;
    hsn_code: string | null;
};
type BankOption = { id: string; name: string; account_kind: string };
type SelectOption = { value: string; label: string };
type UnitDraft = {
    serial_number: string;
    brand: string;
    model: string;
    size: string;
    tyre_type: string;
    battery_type: string;
    voltage: string;
    capacity_ah: string;
};
type ItemDraft = {
    asset_category: string;
    spare_part_id: string;
    quantity: string;
    unit_rate: string;
    discount_amount: string;
    gst_rate_percent: string;
    warranty_months: string;
    remarks: string;
    units: UnitDraft[];
};

type Props = {
    today: string;
    stores: StoreOption[];
    parts: PartOption[];
    suppliers: PartyOption[];
    bankAccounts: BankOption[];
    gstTypes: SelectOption[];
    paymentStatuses: SelectOption[];
    assetCategories: SelectOption[];
    buyerState: string | null;
    routes: {
        index: string;
        store: string;
        partyOptions: string;
        partyStore: string;
    };
};

const emptyUnit = (part?: PartOption): UnitDraft => ({
    serial_number: '',
    brand: part?.manufacturer ?? '',
    model: part?.manufacturer_part_number ?? '',
    size: part?.manufacturer_part_number ?? '',
    tyre_type: 'Radial',
    battery_type: 'Lead-Acid Flooded',
    voltage: '12V',
    capacity_ah: '150Ah',
});

const emptyItem = (part?: PartOption): ItemDraft => ({
    asset_category: part?.part_classification ?? '',
    spare_part_id: part?.id ?? '',
    quantity: '1',
    unit_rate: '0',
    discount_amount: '0',
    gst_rate_percent: part?.gst_rate_percent ?? '0',
    warranty_months: '',
    remarks: '',
    units: part?.is_serialized ? [emptyUnit(part)] : [],
});

function money(value: number): string {
    return value.toFixed(2);
}

export default function CreateInventoryPurchase({
    today,
    stores,
    parts,
    suppliers,
    bankAccounts,
    gstTypes,
    paymentStatuses,
    assetCategories,
    buyerState,
    routes,
}: Props) {
    const form = useForm({
        store_id: stores[0]?.id ?? '',
        supplier_party_id: '',
        purchase_number: '',
        supplier_invoice_number: '',
        supplier_invoice_date: '',
        receipt_date: today,
        gst_type: '',
        gst_inclusive: false,
        place_of_supply: '',
        discount_amount: '0',
        additional_charges: '0',
        round_off_amount: '0',
        payment_status: 'credit',
        paid_amount: '0',
        bank_cash_account_id: bankAccounts[0]?.id ?? '',
        remarks: '',
        invoice_file: null as File | null,
        items: [emptyItem(parts[0])],
    });

    const [selectedSupplier, setSelectedSupplier] =
        useState<PartyOption | null>(
            suppliers.find(
                (supplier) => supplier.id === form.data.supplier_party_id,
            ) ?? null,
        );

    const supplierGstApplicable =
        selectedSupplier === null ||
        Boolean(selectedSupplier.is_gst_applicable) ||
        Boolean(selectedSupplier.gstin);
    const previewGstNone =
        !supplierGstApplicable || form.data.gst_type === 'none';
    const previewGstType = previewGstNone
        ? 'none'
        : form.data.gst_type !== ''
          ? form.data.gst_type
          : selectedSupplier?.state &&
              buyerState &&
              selectedSupplier.state.trim().toLowerCase() !==
                  buyerState.trim().toLowerCase()
            ? 'inter_state'
            : 'intra_state';

    const totals = useMemo(() => {
        let gross = 0;
        let discount = Number.parseFloat(form.data.discount_amount || '0');
        let taxable = 0;
        let gst = 0;
        for (const item of form.data.items) {
            const qty = Number.parseFloat(item.quantity || '0');
            const rate = Number.parseFloat(item.unit_rate || '0');
            const lineDiscount = Number.parseFloat(item.discount_amount || '0');
            const lineGross = qty * rate;
            const lineNet = Math.max(0, lineGross - lineDiscount);
            const gstRate = Number.parseFloat(item.gst_rate_percent || '0');
            gross += lineGross;
            discount += lineDiscount;
            if (previewGstType === 'none' || gstRate <= 0) {
                taxable += lineNet;
            } else if (form.data.gst_inclusive) {
                const lineTaxable = lineNet / (1 + gstRate / 100);
                taxable += lineTaxable;
                gst += lineNet - lineTaxable;
            } else {
                taxable += lineNet;
                gst += (lineNet * gstRate) / 100;
            }
        }
        const headerDiscount = Number.parseFloat(
            form.data.discount_amount || '0',
        );
        if (taxable > 0 && headerDiscount > 0) {
            const ratio = Math.max(0, taxable - headerDiscount) / taxable;
            gst *= ratio;
            taxable = Math.max(0, taxable - headerDiscount);
        }
        const charges = Number.parseFloat(form.data.additional_charges || '0');
        const roundOff = Number.parseFloat(form.data.round_off_amount || '0');
        const total = taxable + gst + charges + roundOff;
        const cgst = previewGstType === 'intra_state' ? gst / 2 : 0;
        const sgst = cgst;
        const igst = previewGstType === 'inter_state' ? gst : 0;
        const paid =
            form.data.payment_status === 'paid'
                ? total
                : form.data.payment_status === 'partial'
                  ? Number.parseFloat(form.data.paid_amount || '0')
                  : 0;

        return {
            gross: money(gross),
            discount: money(discount),
            taxable: money(taxable),
            gst: money(gst),
            cgst: money(cgst),
            sgst: money(sgst),
            igst: money(igst),
            charges: money(charges),
            roundOff: money(roundOff),
            total: money(total),
            paid: money(paid),
            outstanding: money(Math.max(0, total - paid)),
        };
    }, [form.data, previewGstType]);

    const updateItem = (index: number, patch: Partial<ItemDraft>) => {
        const items = form.data.items.map((item, itemIndex) =>
            itemIndex === index ? { ...item, ...patch } : item,
        );
        form.setData('items', items);
    };

    const selectPart = (index: number, partId: string) => {
        const part = parts.find((row) => row.id === partId);
        const quantity = Number.parseInt(
            form.data.items[index]?.quantity || '1',
            10,
        );
        updateItem(index, {
            spare_part_id: partId,
            asset_category: part?.part_classification ?? '',
            gst_rate_percent: part?.gst_rate_percent ?? '0',
            units: part?.is_serialized
                ? Array.from({ length: Math.max(1, quantity) }, () =>
                      emptyUnit(part),
                  )
                : [],
        });
    };

    const selectCategory = (index: number, category: string) => {
        const matching = parts.filter(
            (row) => category === '' || row.part_classification === category,
        );
        const nextPart = matching[0];
        updateItem(index, {
            ...emptyItem(nextPart),
            asset_category: category,
            spare_part_id: nextPart?.id ?? '',
        });
    };

    const changeQuantity = (index: number, quantity: string) => {
        const part = parts.find(
            (row) => row.id === form.data.items[index]?.spare_part_id,
        );
        const count = Math.max(1, Number.parseInt(quantity || '1', 10) || 1);
        const current = form.data.items[index]?.units ?? [];
        updateItem(index, {
            quantity,
            units: part?.is_serialized
                ? Array.from(
                      { length: count },
                      (_, unitIndex) => current[unitIndex] ?? emptyUnit(part),
                  )
                : [],
        });
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (
            !window.confirm(
                'Record this purchase and receive the items into stock?',
            )
        ) {
            return;
        }
        form.post(routes.store, { forceFormData: true });
    };

    return (
        <AppIndexPage>
            <Head title="Create Purchase" />
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 className="text-lg font-semibold">Create Purchase</h1>
                    <p className="text-sm text-muted-foreground">
                        Record tyres, batteries, spare parts and other fleet
                        assets through one purchase.
                    </p>
                </div>
                <Button asChild size="sm" variant="outline">
                    <Link href={routes.index}>Back to Register</Link>
                </Button>
            </div>
            <form onSubmit={submit} className="space-y-6">
                <section className="grid gap-4 rounded-lg border p-4 md:grid-cols-3">
                    <div>
                        <Label htmlFor="purchase_number">Purchase Number</Label>
                        <Input
                            id="purchase_number"
                            value={form.data.purchase_number}
                            onChange={(e) =>
                                form.setData('purchase_number', e.target.value)
                            }
                            placeholder="Auto-generated if left blank"
                        />
                    </div>
                    <div>
                        <Label htmlFor="receipt_date">
                            Purchase Date{' '}
                            <span className="text-destructive">*</span>
                        </Label>
                        <Input
                            id="receipt_date"
                            type="date"
                            required
                            value={form.data.receipt_date}
                            onChange={(e) =>
                                form.setData('receipt_date', e.target.value)
                            }
                        />
                        <InputError message={form.errors.receipt_date} />
                    </div>
                    <div>
                        <Label htmlFor="store_id">
                            Store <span className="text-destructive">*</span>
                        </Label>
                        <select
                            id="store_id"
                            required
                            className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                            value={form.data.store_id}
                            onChange={(e) =>
                                form.setData('store_id', e.target.value)
                            }
                        >
                            {stores.map((store) => (
                                <option key={store.id} value={store.id}>
                                    {store.store_code} · {store.name}
                                </option>
                            ))}
                        </select>
                        <InputError message={form.errors.store_id} />
                    </div>
                    <div className="md:col-span-2">
                        <SearchablePartySelect
                            id="supplier_party_id"
                            name="supplier_party_id"
                            label="Supplier"
                            required
                            options={suppliers}
                            searchUrl={routes.partyOptions}
                            role="general_vendor"
                            roles={['general_vendor', 'pump_vendor']}
                            value={form.data.supplier_party_id}
                            onValueChange={(value) =>
                                form.setData('supplier_party_id', value)
                            }
                            onPartyChange={setSelectedSupplier}
                            createStoreUrl={routes.partyStore}
                            createRole="general_vendor"
                            error={form.errors.supplier_party_id}
                        />
                    </div>
                    <div>
                        <Label>GSTIN</Label>
                        <Input
                            readOnly
                            value={selectedSupplier?.gstin ?? 'Not registered'}
                        />
                    </div>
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
                        <InputError
                            message={form.errors.supplier_invoice_number}
                        />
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
                        <Label htmlFor="gst_type">GST Treatment</Label>
                        <select
                            id="gst_type"
                            className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                            value={form.data.gst_type}
                            onChange={(e) =>
                                form.setData('gst_type', e.target.value)
                            }
                        >
                            <option value="">
                                Auto from supplier / branch
                            </option>
                            {gstTypes.map((type) => (
                                <option key={type.value} value={type.value}>
                                    {type.label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="flex items-end gap-2 pb-2">
                        <input
                            id="gst_inclusive"
                            type="checkbox"
                            checked={form.data.gst_inclusive}
                            onChange={(e) =>
                                form.setData('gst_inclusive', e.target.checked)
                            }
                        />
                        <Label htmlFor="gst_inclusive">Rates include GST</Label>
                    </div>
                    <div className="md:col-span-3">
                        <Label htmlFor="invoice_file">
                            Supplier Invoice Attachment
                        </Label>
                        <Input
                            id="invoice_file"
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png,.webp"
                            onChange={(e) =>
                                form.setData(
                                    'invoice_file',
                                    e.target.files?.[0] ?? null,
                                )
                            }
                        />
                    </div>
                </section>

                <section className="space-y-3 rounded-lg border p-4">
                    <div className="flex items-center justify-between">
                        <h2 className="font-medium">Purchase Items</h2>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() =>
                                form.setData('items', [
                                    ...form.data.items,
                                    emptyItem(parts[0]),
                                ])
                            }
                        >
                            <Plus className="mr-1 size-4" />
                            Add Item
                        </Button>
                    </div>
                    {form.data.items.map((item, index) => {
                        const part = parts.find(
                            (row) => row.id === item.spare_part_id,
                        );
                        const categoryParts = parts.filter(
                            (row) =>
                                item.asset_category === '' ||
                                row.part_classification === item.asset_category,
                        );
                        const qty = Number.parseFloat(item.quantity || '0');
                        const rate = Number.parseFloat(item.unit_rate || '0');
                        const lineDiscount = Number.parseFloat(
                            item.discount_amount || '0',
                        );
                        const lineNet = Math.max(0, qty * rate - lineDiscount);
                        const gstRate = Number.parseFloat(
                            item.gst_rate_percent || '0',
                        );
                        const lineTaxable =
                            previewGstType === 'none' || gstRate <= 0
                                ? lineNet
                                : form.data.gst_inclusive
                                  ? lineNet / (1 + gstRate / 100)
                                  : lineNet;
                        const lineGst =
                            previewGstType === 'none' || gstRate <= 0
                                ? 0
                                : form.data.gst_inclusive
                                  ? lineNet - lineTaxable
                                  : (lineTaxable * gstRate) / 100;
                        const lineTotal = lineTaxable + lineGst;
                        return (
                            <div
                                key={index}
                                className="space-y-3 rounded-md border p-3"
                            >
                                <div className="grid gap-3 md:grid-cols-4">
                                    <div>
                                        <Label htmlFor={`category-${index}`}>
                                            Category{' '}
                                            <span className="text-destructive">
                                                *
                                            </span>
                                        </Label>
                                        <select
                                            id={`category-${index}`}
                                            className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                            value={item.asset_category}
                                            onChange={(e) =>
                                                selectCategory(
                                                    index,
                                                    e.target.value,
                                                )
                                            }
                                        >
                                            <option value="">All</option>
                                            {assetCategories.map((category) => (
                                                <option
                                                    key={category.value}
                                                    value={category.value}
                                                >
                                                    {category.label}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="md:col-span-2">
                                        <SearchableCombobox
                                            id={`item-${index}`}
                                            name={`items[${index}][spare_part_id]`}
                                            label="Item"
                                            required
                                            options={categoryParts.map(
                                                (row) => ({
                                                    id: row.id,
                                                    label: `${row.part_code} · ${row.name}`,
                                                    description:
                                                        row.part_classification_label,
                                                }),
                                            )}
                                            value={item.spare_part_id}
                                            onValueChange={(value) =>
                                                selectPart(index, value)
                                            }
                                        />
                                    </div>
                                    <div>
                                        <Label>Brand</Label>
                                        <Input
                                            readOnly
                                            value={part?.manufacturer ?? '—'}
                                        />
                                    </div>
                                    <div>
                                        <Label>Model / Specification</Label>
                                        <Input
                                            readOnly
                                            value={
                                                part?.manufacturer_part_number ??
                                                '—'
                                            }
                                        />
                                    </div>
                                    <div>
                                        <Label>HSN / Unit</Label>
                                        <Input
                                            readOnly
                                            value={`${part?.hsn_code ?? '—'} · ${part?.unit_of_measurement ?? ''}`}
                                        />
                                    </div>
                                    <div>
                                        <Label>
                                            Quantity{' '}
                                            <span className="text-destructive">
                                                *
                                            </span>
                                        </Label>
                                        <NumericInput
                                            value={item.quantity}
                                            onChange={(value) =>
                                                changeQuantity(index, value)
                                            }
                                        />
                                    </div>
                                    <div>
                                        <Label>
                                            Purchase Rate{' '}
                                            <span className="text-destructive">
                                                *
                                            </span>
                                        </Label>
                                        <NumericInput
                                            value={item.unit_rate}
                                            onChange={(value) =>
                                                updateItem(index, {
                                                    unit_rate: value,
                                                })
                                            }
                                        />
                                    </div>
                                    <div>
                                        <Label>Discount</Label>
                                        <NumericInput
                                            value={item.discount_amount}
                                            onChange={(value) =>
                                                updateItem(index, {
                                                    discount_amount: value,
                                                })
                                            }
                                        />
                                    </div>
                                    <div>
                                        <Label>GST Rate %</Label>
                                        <NumericInput
                                            value={item.gst_rate_percent}
                                            onChange={(value) =>
                                                updateItem(index, {
                                                    gst_rate_percent: value,
                                                })
                                            }
                                        />
                                    </div>
                                    <div>
                                        <Label>Taxable Amount</Label>
                                        <Input
                                            readOnly
                                            value={formatAmount(
                                                money(lineTaxable),
                                            )}
                                        />
                                    </div>
                                    <div>
                                        <Label>GST Amount</Label>
                                        <Input
                                            readOnly
                                            value={formatAmount(money(lineGst))}
                                        />
                                    </div>
                                    <div>
                                        <Label>Total Amount</Label>
                                        <Input
                                            readOnly
                                            value={formatAmount(
                                                money(lineTotal),
                                            )}
                                        />
                                    </div>
                                </div>
                                {part?.is_serialized ? (
                                    <div className="space-y-2">
                                        <p className="text-sm font-medium">
                                            Serial numbers
                                        </p>
                                        {item.units.map((unit, unitIndex) => (
                                            <div
                                                key={unitIndex}
                                                className="grid gap-2 md:grid-cols-4"
                                            >
                                                <Input
                                                    placeholder="Serial number *"
                                                    value={unit.serial_number}
                                                    onChange={(e) => {
                                                        const units =
                                                            item.units.map(
                                                                (
                                                                    row,
                                                                    rowIndex,
                                                                ) =>
                                                                    rowIndex ===
                                                                    unitIndex
                                                                        ? {
                                                                              ...row,
                                                                              serial_number:
                                                                                  e
                                                                                      .target
                                                                                      .value,
                                                                          }
                                                                        : row,
                                                            );
                                                        updateItem(index, {
                                                            units,
                                                        });
                                                    }}
                                                />
                                                {part.part_classification ===
                                                'tyre' ? (
                                                    <Input
                                                        placeholder="Size"
                                                        value={unit.size}
                                                        onChange={(e) => {
                                                            const units =
                                                                item.units.map(
                                                                    (
                                                                        row,
                                                                        rowIndex,
                                                                    ) =>
                                                                        rowIndex ===
                                                                        unitIndex
                                                                            ? {
                                                                                  ...row,
                                                                                  size: e
                                                                                      .target
                                                                                      .value,
                                                                              }
                                                                            : row,
                                                                );
                                                            updateItem(index, {
                                                                units,
                                                            });
                                                        }}
                                                    />
                                                ) : null}
                                                {part.part_classification ===
                                                'battery' ? (
                                                    <>
                                                        <Input
                                                            placeholder="Voltage"
                                                            value={unit.voltage}
                                                            onChange={(e) => {
                                                                const units =
                                                                    item.units.map(
                                                                        (
                                                                            row,
                                                                            rowIndex,
                                                                        ) =>
                                                                            rowIndex ===
                                                                            unitIndex
                                                                                ? {
                                                                                      ...row,
                                                                                      voltage:
                                                                                          e
                                                                                              .target
                                                                                              .value,
                                                                                  }
                                                                                : row,
                                                                    );
                                                                updateItem(
                                                                    index,
                                                                    {
                                                                        units,
                                                                    },
                                                                );
                                                            }}
                                                        />
                                                        <Input
                                                            placeholder="Capacity Ah"
                                                            value={
                                                                unit.capacity_ah
                                                            }
                                                            onChange={(e) => {
                                                                const units =
                                                                    item.units.map(
                                                                        (
                                                                            row,
                                                                            rowIndex,
                                                                        ) =>
                                                                            rowIndex ===
                                                                            unitIndex
                                                                                ? {
                                                                                      ...row,
                                                                                      capacity_ah:
                                                                                          e
                                                                                              .target
                                                                                              .value,
                                                                                  }
                                                                                : row,
                                                                    );
                                                                updateItem(
                                                                    index,
                                                                    {
                                                                        units,
                                                                    },
                                                                );
                                                            }}
                                                        />
                                                    </>
                                                ) : null}
                                            </div>
                                        ))}
                                    </div>
                                ) : null}
                                {form.data.items.length > 1 ? (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="ghost"
                                        onClick={() =>
                                            form.setData(
                                                'items',
                                                form.data.items.filter(
                                                    (_, itemIndex) =>
                                                        itemIndex !== index,
                                                ),
                                            )
                                        }
                                    >
                                        <Trash2 className="mr-1 size-4" />
                                        Remove
                                    </Button>
                                ) : null}
                            </div>
                        );
                    })}
                    <InputError message={form.errors.items} />
                </section>

                <section className="grid gap-4 rounded-lg border p-4 md:grid-cols-4">
                    <div>
                        <Label>Gross Purchase Amount</Label>
                        <Input readOnly value={formatAmount(totals.gross)} />
                    </div>
                    <div>
                        <Label htmlFor="discount_amount">Discount</Label>
                        <NumericInput
                            id="discount_amount"
                            value={form.data.discount_amount}
                            onChange={(value) =>
                                form.setData('discount_amount', value)
                            }
                        />
                    </div>
                    <div>
                        <Label>Taxable Amount</Label>
                        <Input readOnly value={formatAmount(totals.taxable)} />
                    </div>
                    <div>
                        <Label>CGST</Label>
                        <Input readOnly value={formatAmount(totals.cgst)} />
                    </div>
                    <div>
                        <Label>SGST</Label>
                        <Input readOnly value={formatAmount(totals.sgst)} />
                    </div>
                    <div>
                        <Label>IGST</Label>
                        <Input readOnly value={formatAmount(totals.igst)} />
                    </div>
                    <div>
                        <Label>GST Amount</Label>
                        <Input readOnly value={formatAmount(totals.gst)} />
                    </div>
                    <div>
                        <Label htmlFor="additional_charges">
                            Additional Charges
                        </Label>
                        <NumericInput
                            id="additional_charges"
                            value={form.data.additional_charges}
                            onChange={(value) =>
                                form.setData('additional_charges', value)
                            }
                        />
                    </div>
                    <div>
                        <Label htmlFor="round_off_amount">Round Off</Label>
                        <NumericInput
                            id="round_off_amount"
                            value={form.data.round_off_amount}
                            onChange={(value) =>
                                form.setData('round_off_amount', value)
                            }
                        />
                    </div>
                    <div>
                        <Label>Total Invoice Amount</Label>
                        <Input readOnly value={formatAmount(totals.total)} />
                    </div>
                    <div>
                        <Label htmlFor="payment_status">Payment</Label>
                        <select
                            id="payment_status"
                            className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                            value={form.data.payment_status}
                            onChange={(e) =>
                                form.setData('payment_status', e.target.value)
                            }
                        >
                            {paymentStatuses.map((status) => (
                                <option key={status.value} value={status.value}>
                                    {status.label}
                                </option>
                            ))}
                        </select>
                    </div>
                    {form.data.payment_status === 'partial' ? (
                        <div>
                            <Label>Paid Amount</Label>
                            <NumericInput
                                value={form.data.paid_amount}
                                onChange={(value) =>
                                    form.setData('paid_amount', value)
                                }
                            />
                        </div>
                    ) : null}
                    {form.data.payment_status !== 'credit' ? (
                        <div>
                            <SearchableBankCashSelect
                                id="bank_cash_account_id"
                                name="bank_cash_account_id"
                                label="Cash / Bank Account"
                                required
                                accounts={bankAccounts}
                                value={form.data.bank_cash_account_id}
                                onValueChange={(value) =>
                                    form.setData('bank_cash_account_id', value)
                                }
                                error={form.errors.bank_cash_account_id}
                            />
                        </div>
                    ) : null}
                    <div>
                        <Label>Paid</Label>
                        <Input readOnly value={formatAmount(totals.paid)} />
                    </div>
                    <div>
                        <Label>Outstanding</Label>
                        <Input
                            readOnly
                            value={formatAmount(totals.outstanding)}
                        />
                    </div>
                    <div className="md:col-span-4">
                        <Label htmlFor="remarks">Remarks</Label>
                        <Input
                            id="remarks"
                            value={form.data.remarks}
                            onChange={(e) =>
                                form.setData('remarks', e.target.value)
                            }
                        />
                    </div>
                </section>

                <div className="flex justify-end gap-2">
                    <Button asChild variant="outline">
                        <Link href={routes.index}>Cancel</Link>
                    </Button>
                    <Button type="submit" disabled={form.processing}>
                        Record Purchase
                    </Button>
                </div>
            </form>
        </AppIndexPage>
    );
}
