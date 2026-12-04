import { Head, router, useForm } from '@inertiajs/react';
import { Landmark, Plus } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type WorkshopRow = {
    id: string;
    code: string;
    name: string;
    workshop_type: string;
    workshop_type_label: string;
    vendor_name: string | null;
    store_name: string | null;
    contact_person: string | null;
    contact_phone: string | null;
    is_active: boolean;
};

type Props = {
    can_manage: boolean;
    workshops: WorkshopRow[];
    options: {
        workshop_types: Array<{ value: string; label: string }>;
        vendors: Array<{ id: string; name: string }>;
        stores: Array<{ id: string; name: string; store_code: string }>;
    };
    links: {
        index: string;
        store: string;
        job_cards: string;
    };
};

export default function WorkshopsIndex({
    can_manage,
    workshops,
    options,
    links,
}: Props) {
    const [open, setOpen] = useState(false);
    const form = useForm({
        code: '',
        name: '',
        workshop_type: 'internal',
        vendor_party_id: '',
        associated_store_id: '',
        address: '',
        contact_person: '',
        contact_phone: '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(links.store, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setOpen(false);
            },
        });
    };

    return (
        <AppIndexPage>
            <Head title="Workshops" />
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 className="flex items-center gap-2 text-lg font-semibold">
                        <Landmark className="size-5 text-primary" />
                        Workshops
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        Internal and external maintenance workshops linked to
                        authorized stores and Party Master vendors.
                    </p>
                </div>
                <div className="flex items-center gap-2">
                    <Button asChild variant="outline" size="sm">
                        <a href={links.job_cards}>Job Cards</a>
                    </Button>
                    {can_manage ? (
                        <Button
                            size="sm"
                            onClick={() => setOpen(true)}
                            data-testid="workshop-create"
                        >
                            <Plus className="mr-1 size-4" />
                            Add Workshop
                        </Button>
                    ) : null}
                </div>
            </div>

            <AppIndexListCard title={`Workshop Register (${workshops.length})`}>
                {workshops.length === 0 ? (
                    <p className="px-4 py-8 text-center text-sm text-muted-foreground">
                        No workshops configured yet.
                    </p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[720px] text-sm">
                            <thead className="bg-muted/40 text-left text-xs tracking-wide text-muted-foreground uppercase">
                                <tr>
                                    <th className="px-3 py-2">Code</th>
                                    <th className="px-3 py-2">Name</th>
                                    <th className="px-3 py-2">Type</th>
                                    <th className="px-3 py-2">
                                        Vendor / Store
                                    </th>
                                    <th className="px-3 py-2">Contact</th>
                                    <th className="px-3 py-2">Status</th>
                                    <th className="px-3 py-2" />
                                </tr>
                            </thead>
                            <tbody>
                                {workshops.map((ws) => (
                                    <tr
                                        key={ws.id}
                                        className="border-t"
                                        data-testid={`workshop-row-${ws.code}`}
                                    >
                                        <td className="px-3 py-2 font-medium">
                                            {ws.code}
                                        </td>
                                        <td className="px-3 py-2">{ws.name}</td>
                                        <td className="px-3 py-2">
                                            {ws.workshop_type_label}
                                        </td>
                                        <td className="px-3 py-2">
                                            {ws.vendor_name ?? '—'}
                                            {ws.store_name
                                                ? ` / ${ws.store_name}`
                                                : ''}
                                        </td>
                                        <td className="px-3 py-2">
                                            {ws.contact_person ?? '—'}
                                            {ws.contact_phone
                                                ? ` (${ws.contact_phone})`
                                                : ''}
                                        </td>
                                        <td className="px-3 py-2">
                                            <Badge
                                                variant={
                                                    ws.is_active
                                                        ? 'default'
                                                        : 'secondary'
                                                }
                                            >
                                                {ws.is_active
                                                    ? 'Active'
                                                    : 'Inactive'}
                                            </Badge>
                                        </td>
                                        <td className="px-3 py-2 text-right">
                                            {can_manage ? (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    className="h-7 px-2 text-xs"
                                                    onClick={() =>
                                                        router.patch(
                                                            `${links.index.replace(/\/$/, '')}/${ws.id}`,
                                                            {
                                                                is_active:
                                                                    !ws.is_active,
                                                                remark: ws.is_active
                                                                    ? 'Deactivated workshop'
                                                                    : 'Reactivated workshop',
                                                            },
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    {ws.is_active
                                                        ? 'Deactivate'
                                                        : 'Activate'}
                                                </Button>
                                            ) : null}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </AppIndexListCard>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Add Workshop</DialogTitle>
                    </DialogHeader>
                    <form className="space-y-3" onSubmit={submit}>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div>
                                <Label htmlFor="ws-name">Name *</Label>
                                <Input
                                    id="ws-name"
                                    value={form.data.name}
                                    onChange={(e) =>
                                        form.setData('name', e.target.value)
                                    }
                                    required
                                />
                                <InputError message={form.errors.name} />
                            </div>
                            <div>
                                <Label htmlFor="ws-code">Code</Label>
                                <Input
                                    id="ws-code"
                                    value={form.data.code}
                                    onChange={(e) =>
                                        form.setData('code', e.target.value)
                                    }
                                />
                            </div>
                        </div>
                        <div>
                            <Label htmlFor="ws-type">Type *</Label>
                            <select
                                id="ws-type"
                                className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                value={form.data.workshop_type}
                                onChange={(e) =>
                                    form.setData(
                                        'workshop_type',
                                        e.target.value,
                                    )
                                }
                            >
                                {options.workshop_types.map((t) => (
                                    <option key={t.value} value={t.value}>
                                        {t.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        {form.data.workshop_type === 'external' ? (
                            <div>
                                <Label htmlFor="ws-vendor">
                                    Vendor Party *
                                </Label>
                                <select
                                    id="ws-vendor"
                                    className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    value={form.data.vendor_party_id}
                                    onChange={(e) =>
                                        form.setData(
                                            'vendor_party_id',
                                            e.target.value,
                                        )
                                    }
                                    required
                                >
                                    <option value="">Select vendor</option>
                                    {options.vendors.map((v) => (
                                        <option key={v.id} value={v.id}>
                                            {v.name}
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    message={form.errors.vendor_party_id}
                                />
                            </div>
                        ) : null}
                        <div>
                            <Label htmlFor="ws-store">Associated Store</Label>
                            <select
                                id="ws-store"
                                className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                value={form.data.associated_store_id}
                                onChange={(e) =>
                                    form.setData(
                                        'associated_store_id',
                                        e.target.value,
                                    )
                                }
                            >
                                <option value="">None</option>
                                {options.stores.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.store_code} — {s.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div>
                                <Label htmlFor="ws-contact">Contact</Label>
                                <Input
                                    id="ws-contact"
                                    value={form.data.contact_person}
                                    onChange={(e) =>
                                        form.setData(
                                            'contact_person',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div>
                                <Label htmlFor="ws-phone">Phone</Label>
                                <Input
                                    id="ws-phone"
                                    value={form.data.contact_phone}
                                    onChange={(e) =>
                                        form.setData(
                                            'contact_phone',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                Save Workshop
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </AppIndexPage>
    );
}
