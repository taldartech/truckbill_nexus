import { Head, router, useForm, usePage } from '@inertiajs/react';
import { Package, Pencil, Plus, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import InputError from '@/components/input-error';
import { MasterAuditRemarkDialog } from '@/components/masters/master-audit-remark-dialog';
import { TablePagination } from '@/components/table-pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type SparePartRow = {
    id: string;
    part_code: string;
    name: string;
    category_name: string | null;
    part_classification: string;
    part_classification_label: string;
    is_serialized: boolean;
    manufacturer: string | null;
    manufacturer_part_number: string | null;
    alternate_part_number: string | null;
    unit_of_measurement: string;
    allows_fractional_qty: boolean;
    hsn_code: string | null;
    gst_rate_percent: string;
    reorder_level: string;
    minimum_stock: string;
    maximum_stock: string | null;
    preferred_vendor_party_id: string | null;
    preferred_vendor_name: string | null;
    storage_location: string | null;
    compatible_vehicle_types: string[];
    description: string | null;
    is_active: boolean;
    links: { update: string; destroy: string };
};

type Props = {
    company: { id: string; name: string };
    branch: { id: string; name: string };
    permissions: { can_manage: boolean };
    filters: {
        search: string;
        classification: string;
        category: string;
        is_active: string;
    };
    spareParts: {
        data: SparePartRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page: number;
        };
    };
    classifications: Array<{
        value: string;
        label: string;
        is_serialized: boolean;
    }>;
    uomOptions: Array<{ value: string; label: string }>;
    categories: string[];
    vendors: Array<{ id: string; name: string }>;
    vehicleTypes: Array<{ id: string; name: string }>;
    storeRoute: string;
};

export default function SparePartsIndex() {
    const { props } = usePage<Props>();
    const {
        branch,
        permissions,
        filters,
        spareParts,
        classifications,
        uomOptions,
        categories,
        vendors,
        storeRoute,
    } = props;

    const [search, setSearch] = useState(filters.search ?? '');
    const [classification, setClassification] = useState(
        filters.classification ?? '',
    );
    const [category, setCategory] = useState(filters.category ?? '');
    const [createOpen, setCreateOpen] = useState(false);
    const [editing, setEditing] = useState<SparePartRow | null>(null);
    const [deleting, setDeleting] = useState<SparePartRow | null>(null);

    const createForm = useForm({
        part_code: '',
        name: '',
        category_name: '',
        part_classification: 'consumable',
        manufacturer: '',
        manufacturer_part_number: '',
        alternate_part_number: '',
        unit_of_measurement: 'piece',
        allows_fractional_qty: false,
        hsn_code: '',
        gst_rate_percent: '18',
        reorder_level: '2',
        minimum_stock: '1',
        maximum_stock: '',
        preferred_vendor_party_id: '',
        storage_location: '',
        description: '',
        is_active: true,
        remarks: '',
    });

    const editForm = useForm({
        part_code: '',
        name: '',
        category_name: '',
        part_classification: 'consumable',
        manufacturer: '',
        manufacturer_part_number: '',
        alternate_part_number: '',
        unit_of_measurement: 'piece',
        allows_fractional_qty: false,
        hsn_code: '',
        gst_rate_percent: '18',
        reorder_level: '0',
        minimum_stock: '0',
        maximum_stock: '',
        preferred_vendor_party_id: '',
        storage_location: '',
        description: '',
        is_active: true,
        remark: '',
    });

    const applyFilters = (e?: FormEvent) => {
        e?.preventDefault();
        router.get(
            '/fleet/spare-parts',
            {
                search: search || undefined,
                classification: classification || undefined,
                category: category || undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    const submitCreate = (e: FormEvent) => {
        e.preventDefault();
        createForm.post(storeRoute, {
            preserveScroll: true,
            onSuccess: () => {
                setCreateOpen(false);
                createForm.reset();
            },
        });
    };

    const openEdit = (row: SparePartRow) => {
        setEditing(row);
        editForm.setData({
            part_code: row.part_code,
            name: row.name,
            category_name: row.category_name ?? '',
            part_classification: row.part_classification,
            manufacturer: row.manufacturer ?? '',
            manufacturer_part_number: row.manufacturer_part_number ?? '',
            alternate_part_number: row.alternate_part_number ?? '',
            unit_of_measurement: row.unit_of_measurement,
            allows_fractional_qty: row.allows_fractional_qty,
            hsn_code: row.hsn_code ?? '',
            gst_rate_percent: row.gst_rate_percent,
            reorder_level: row.reorder_level,
            minimum_stock: row.minimum_stock,
            maximum_stock: row.maximum_stock ?? '',
            preferred_vendor_party_id: row.preferred_vendor_party_id ?? '',
            storage_location: row.storage_location ?? '',
            description: row.description ?? '',
            is_active: row.is_active,
            remark: '',
        });
    };

    const submitEdit = (e: FormEvent) => {
        e.preventDefault();
        if (!editing) return;
        editForm.patch(editing.links.update, {
            preserveScroll: true,
            onSuccess: () => setEditing(null),
        });
    };

    return (
        <AppIndexPage>
            <Head title={`Spare Parts Catalogue · ${branch.name}`} />

            <AppIndexListCard
                title={
                    <span className="flex items-center gap-2">
                        <Package className="size-4" />
                        Spare Parts Catalogue ({spareParts.meta.total})
                    </span>
                }
                toolbar={
                    permissions.can_manage ? (
                        <Button
                            size="sm"
                            variant="primary"
                            onClick={() => {
                                createForm.reset();
                                setCreateOpen(true);
                            }}
                        >
                            <Plus className="mr-1.5 h-4 w-4" />
                            Add Spare Part
                        </Button>
                    ) : null
                }
            >
                <AppIndexFilters onSubmit={applyFilters}>
                    <div className="grid w-full grid-cols-1 gap-3 sm:grid-cols-4">
                        <div>
                            <Label htmlFor="sp-search">Search</Label>
                            <Input
                                id="sp-search"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Part code, name, or MPN"
                            />
                        </div>
                        <div>
                            <Label htmlFor="sp-class">Classification</Label>
                            <select
                                id="sp-class"
                                className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                value={classification}
                                onChange={(e) =>
                                    setClassification(e.target.value)
                                }
                            >
                                <option value="">All Classifications</option>
                                {classifications.map((c) => (
                                    <option key={c.value} value={c.value}>
                                        {c.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <Label htmlFor="sp-cat">Category</Label>
                            <select
                                id="sp-cat"
                                className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                value={category}
                                onChange={(e) => setCategory(e.target.value)}
                            >
                                <option value="">All Categories</option>
                                {categories.map((cat) => (
                                    <option key={cat} value={cat}>
                                        {cat}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="flex items-end gap-2">
                            <Button type="submit" size="sm" variant="secondary">
                                Filter
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                onClick={() => {
                                    setSearch('');
                                    setClassification('');
                                    setCategory('');
                                    router.get(
                                        '/fleet/spare-parts',
                                        {},
                                        { replace: true },
                                    );
                                }}
                            >
                                Reset
                            </Button>
                        </div>
                    </div>
                </AppIndexFilters>

                {spareParts.data.length === 0 ? (
                    <div className="py-10 text-center text-sm text-muted-foreground">
                        No spare parts found.
                    </div>
                ) : (
                    <>
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b bg-muted/40 text-xs text-muted-foreground uppercase">
                                    <tr>
                                        <th className="px-3 py-2">Part Code</th>
                                        <th className="px-3 py-2">
                                            Name / MPN
                                        </th>
                                        <th className="px-3 py-2">
                                            Classification
                                        </th>
                                        <th className="px-3 py-2">UOM</th>
                                        <th className="px-3 py-2">HSN / GST</th>
                                        <th className="px-3 py-2">
                                            Reorder / Min
                                        </th>
                                        <th className="px-3 py-2">Status</th>
                                        <th className="px-3 py-2 text-right">
                                            Actions
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {spareParts.data.map((row) => (
                                        <tr
                                            key={row.id}
                                            className="hover:bg-muted/20"
                                        >
                                            <td className="px-3 py-2 font-mono text-xs font-medium">
                                                {row.part_code}
                                            </td>
                                            <td className="px-3 py-2">
                                                <div className="font-medium">
                                                    {row.name}
                                                </div>
                                                <div className="text-xs text-muted-foreground">
                                                    {[
                                                        row.category_name,
                                                        row.manufacturer,
                                                        row.manufacturer_part_number,
                                                    ]
                                                        .filter(Boolean)
                                                        .join(' · ') || '—'}
                                                </div>
                                            </td>
                                            <td className="px-3 py-2 text-xs">
                                                {row.part_classification_label}
                                            </td>
                                            <td className="px-3 py-2 text-xs uppercase">
                                                {row.unit_of_measurement}
                                            </td>
                                            <td className="px-3 py-2 text-xs">
                                                {row.hsn_code || '—'} ·{' '}
                                                {Number(row.gst_rate_percent)}%
                                            </td>
                                            <td className="px-3 py-2 font-mono text-xs">
                                                {row.reorder_level} /{' '}
                                                {row.minimum_stock}
                                            </td>
                                            <td className="px-3 py-2">
                                                <Badge
                                                    variant={
                                                        row.is_active
                                                            ? 'default'
                                                            : 'secondary'
                                                    }
                                                >
                                                    {row.is_active
                                                        ? 'Active'
                                                        : 'Inactive'}
                                                </Badge>
                                            </td>
                                            <td className="px-3 py-2 text-right">
                                                {permissions.can_manage ? (
                                                    <div className="inline-flex items-center gap-1">
                                                        <Button
                                                            size="sm"
                                                            variant="ghost"
                                                            onClick={() =>
                                                                openEdit(row)
                                                            }
                                                        >
                                                            <Pencil className="h-3.5 w-3.5" />
                                                        </Button>
                                                        <Button
                                                            size="sm"
                                                            variant="ghost"
                                                            className="text-destructive"
                                                            onClick={() =>
                                                                setDeleting(row)
                                                            }
                                                        >
                                                            <Trash2 className="h-3.5 w-3.5" />
                                                        </Button>
                                                    </div>
                                                ) : (
                                                    <span className="text-xs text-muted-foreground">
                                                        Read-only
                                                    </span>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <TablePagination
                            baseUrl="/fleet/spare-parts"
                            meta={spareParts.meta}
                            query={filters}
                        />
                    </>
                )}
            </AppIndexListCard>

            <Dialog open={createOpen} onOpenChange={setCreateOpen}>
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                    <form onSubmit={submitCreate}>
                        <DialogHeader>
                            <DialogTitle>Add Spare Part</DialogTitle>
                            <DialogDescription>
                                Register a spare part, consumable, tyre SKU, or
                                battery SKU in the catalogue.
                            </DialogDescription>
                        </DialogHeader>
                        <div className="grid gap-3 py-4">
                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <Label htmlFor="sp-c-code">
                                        Part Code *
                                    </Label>
                                    <Input
                                        id="sp-c-code"
                                        value={createForm.data.part_code}
                                        onChange={(e) =>
                                            createForm.setData(
                                                'part_code',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="ENG-OIL-15W40"
                                        required
                                    />
                                    <InputError
                                        message={createForm.errors.part_code}
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="sp-c-name">
                                        Part Name *
                                    </Label>
                                    <Input
                                        id="sp-c-name"
                                        value={createForm.data.name}
                                        onChange={(e) =>
                                            createForm.setData(
                                                'name',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="15W-40 Diesel Engine Oil"
                                        required
                                    />
                                    <InputError
                                        message={createForm.errors.name}
                                    />
                                </div>
                            </div>
                            <div className="grid grid-cols-3 gap-3">
                                <div>
                                    <Label htmlFor="sp-c-cls">
                                        Classification *
                                    </Label>
                                    <select
                                        id="sp-c-cls"
                                        className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        value={
                                            createForm.data.part_classification
                                        }
                                        onChange={(e) =>
                                            createForm.setData(
                                                'part_classification',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        {classifications.map((c) => (
                                            <option
                                                key={c.value}
                                                value={c.value}
                                            >
                                                {c.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div>
                                    <Label htmlFor="sp-c-uom">UOM *</Label>
                                    <select
                                        id="sp-c-uom"
                                        className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        value={
                                            createForm.data.unit_of_measurement
                                        }
                                        onChange={(e) =>
                                            createForm.setData(
                                                'unit_of_measurement',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        {uomOptions.map((u) => (
                                            <option
                                                key={u.value}
                                                value={u.value}
                                            >
                                                {u.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div>
                                    <Label htmlFor="sp-c-cat">Category</Label>
                                    <Input
                                        id="sp-c-cat"
                                        value={createForm.data.category_name}
                                        onChange={(e) =>
                                            createForm.setData(
                                                'category_name',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Lubrication / Filters"
                                    />
                                </div>
                            </div>
                            <div className="grid grid-cols-3 gap-3">
                                <div>
                                    <Label htmlFor="sp-c-mfg">
                                        Manufacturer
                                    </Label>
                                    <Input
                                        id="sp-c-mfg"
                                        value={createForm.data.manufacturer}
                                        onChange={(e) =>
                                            createForm.setData(
                                                'manufacturer',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="sp-c-mpn">
                                        Mfr Part No
                                    </Label>
                                    <Input
                                        id="sp-c-mpn"
                                        value={
                                            createForm.data
                                                .manufacturer_part_number
                                        }
                                        onChange={(e) =>
                                            createForm.setData(
                                                'manufacturer_part_number',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="sp-c-vendor">
                                        Preferred Vendor
                                    </Label>
                                    <select
                                        id="sp-c-vendor"
                                        className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        value={
                                            createForm.data
                                                .preferred_vendor_party_id
                                        }
                                        onChange={(e) =>
                                            createForm.setData(
                                                'preferred_vendor_party_id',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        <option value="">— Optional —</option>
                                        {vendors.map((v) => (
                                            <option key={v.id} value={v.id}>
                                                {v.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </div>
                            <div className="grid grid-cols-4 gap-3">
                                <div>
                                    <Label htmlFor="sp-c-hsn">HSN Code</Label>
                                    <Input
                                        id="sp-c-hsn"
                                        value={createForm.data.hsn_code}
                                        onChange={(e) =>
                                            createForm.setData(
                                                'hsn_code',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="sp-c-gst">GST %</Label>
                                    <Input
                                        id="sp-c-gst"
                                        type="number"
                                        step="0.01"
                                        value={createForm.data.gst_rate_percent}
                                        onChange={(e) =>
                                            createForm.setData(
                                                'gst_rate_percent',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="sp-c-reo">
                                        Reorder Level
                                    </Label>
                                    <Input
                                        id="sp-c-reo"
                                        type="number"
                                        step="0.001"
                                        value={createForm.data.reorder_level}
                                        onChange={(e) =>
                                            createForm.setData(
                                                'reorder_level',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="sp-c-min">Min Stock</Label>
                                    <Input
                                        id="sp-c-min"
                                        type="number"
                                        step="0.001"
                                        value={createForm.data.minimum_stock}
                                        onChange={(e) =>
                                            createForm.setData(
                                                'minimum_stock',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                            </div>
                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <Label htmlFor="sp-c-bin">
                                        Storage Location / Bin
                                    </Label>
                                    <Input
                                        id="sp-c-bin"
                                        value={createForm.data.storage_location}
                                        onChange={(e) =>
                                            createForm.setData(
                                                'storage_location',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Rack A-04"
                                    />
                                </div>
                                <div className="flex items-end pb-1">
                                    <label className="flex items-center gap-2 text-sm">
                                        <input
                                            type="checkbox"
                                            checked={
                                                createForm.data
                                                    .allows_fractional_qty
                                            }
                                            onChange={(e) =>
                                                createForm.setData(
                                                    'allows_fractional_qty',
                                                    e.target.checked,
                                                )
                                            }
                                        />
                                        Allow fractional qty (litres/kg/m)
                                    </label>
                                </div>
                            </div>
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setCreateOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={createForm.processing}
                            >
                                Save Spare Part
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={editing !== null}
                onOpenChange={(open) => !open && setEditing(null)}
            >
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                    <form onSubmit={submitEdit}>
                        <DialogHeader>
                            <DialogTitle>Edit Spare Part</DialogTitle>
                            <DialogDescription>
                                Update catalogue fields. Audit remarks are
                                required.
                            </DialogDescription>
                        </DialogHeader>
                        <div className="grid gap-3 py-4">
                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <Label htmlFor="sp-e-code">
                                        Part Code *
                                    </Label>
                                    <Input
                                        id="sp-e-code"
                                        value={editForm.data.part_code}
                                        onChange={(e) =>
                                            editForm.setData(
                                                'part_code',
                                                e.target.value,
                                            )
                                        }
                                        required
                                    />
                                    <InputError
                                        message={editForm.errors.part_code}
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="sp-e-name">
                                        Part Name *
                                    </Label>
                                    <Input
                                        id="sp-e-name"
                                        value={editForm.data.name}
                                        onChange={(e) =>
                                            editForm.setData(
                                                'name',
                                                e.target.value,
                                            )
                                        }
                                        required
                                    />
                                    <InputError
                                        message={editForm.errors.name}
                                    />
                                </div>
                            </div>
                            <div className="grid grid-cols-3 gap-3">
                                <div>
                                    <Label htmlFor="sp-e-cat">Category</Label>
                                    <Input
                                        id="sp-e-cat"
                                        value={editForm.data.category_name}
                                        onChange={(e) =>
                                            editForm.setData(
                                                'category_name',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="sp-e-gst">GST %</Label>
                                    <Input
                                        id="sp-e-gst"
                                        type="number"
                                        step="0.01"
                                        value={editForm.data.gst_rate_percent}
                                        onChange={(e) =>
                                            editForm.setData(
                                                'gst_rate_percent',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="sp-e-reo">
                                        Reorder Level
                                    </Label>
                                    <Input
                                        id="sp-e-reo"
                                        type="number"
                                        step="0.001"
                                        value={editForm.data.reorder_level}
                                        onChange={(e) =>
                                            editForm.setData(
                                                'reorder_level',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                            </div>
                            <div className="flex items-center gap-4">
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        checked={editForm.data.is_active}
                                        onChange={(e) =>
                                            editForm.setData(
                                                'is_active',
                                                e.target.checked,
                                            )
                                        }
                                    />
                                    Active
                                </label>
                            </div>
                            <div>
                                <Label htmlFor="sp-e-remark">
                                    Audit Remark *
                                </Label>
                                <Input
                                    id="sp-e-remark"
                                    value={editForm.data.remark}
                                    onChange={(e) =>
                                        editForm.setData(
                                            'remark',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                                <InputError message={editForm.errors.remark} />
                            </div>
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setEditing(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={editForm.processing}
                            >
                                Update Part
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <MasterAuditRemarkDialog
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                title={`Delete Part ${deleting?.name ?? ''}`}
                description="Parts with existing stock balances or ledger movements cannot be deleted."
                tone="delete"
                onConfirm={(remark) => {
                    if (!deleting) return;
                    router.delete(deleting.links.destroy, {
                        data: { remark },
                        preserveScroll: true,
                        onSuccess: () => setDeleting(null),
                    });
                }}
                confirmLabel="Delete Part"
            />
        </AppIndexPage>
    );
}
