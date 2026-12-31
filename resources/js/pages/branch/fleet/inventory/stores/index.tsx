import { Head, router, useForm, usePage } from '@inertiajs/react';
import { Pencil, Plus, RotateCcw, Trash2, Warehouse } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import InputError from '@/components/input-error';
import { MasterAuditRemarkDialog } from '@/components/masters/master-audit-remark-dialog';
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

type StoreRow = {
    id: string;
    store_code: string;
    name: string;
    branch_id: string | null;
    branch_name: string;
    location: string | null;
    responsible_user_id: number | null;
    responsible_name: string | null;
    is_active: boolean;
    links: {
        update: string;
        destroy: string;
    };
};

type Props = {
    company: { id: string; name: string };
    branch: { id: string; name: string };
    permissions: { can_manage: boolean };
    filters: { search: string; active_only: boolean };
    stores: StoreRow[];
    branches: Array<{ id: string; name: string }>;
    users: Array<{ id: number; name: string; email: string }>;
    storeRoute: string;
};

export default function FleetStoresIndex() {
    const { props } = usePage<Props>();
    const {
        branch,
        permissions,
        filters,
        stores,
        branches,
        users,
        storeRoute,
    } = props;

    const [search, setSearch] = useState(filters.search ?? '');
    const [activeOnly, setActiveOnly] = useState(Boolean(filters.active_only));
    const [createOpen, setCreateOpen] = useState(false);
    const [editing, setEditing] = useState<StoreRow | null>(null);
    const [deleting, setDeleting] = useState<StoreRow | null>(null);

    const createForm = useForm({
        store_code: '',
        name: '',
        store_branch_id: branch.id,
        location: '',
        responsible_user_id: '',
        responsible_name: '',
        is_active: true,
        remarks: '',
    });

    const editForm = useForm({
        store_code: '',
        name: '',
        store_branch_id: '',
        location: '',
        responsible_user_id: '',
        responsible_name: '',
        is_active: true,
        remark: '',
    });

    const applyFilters = (e?: FormEvent) => {
        e?.preventDefault();
        router.get(
            storeRoute,
            {
                search: search || undefined,
                active_only: activeOnly ? '1' : undefined,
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

    const openEdit = (row: StoreRow) => {
        setEditing(row);
        editForm.setData({
            store_code: row.store_code,
            name: row.name,
            store_branch_id: row.branch_id ?? '',
            location: row.location ?? '',
            responsible_user_id: row.responsible_user_id
                ? String(row.responsible_user_id)
                : '',
            responsible_name: row.responsible_name ?? '',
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
            <Head title={`Stores · ${branch.name}`} />

            <AppIndexListCard
                title={
                    <span className="flex items-center gap-2">
                        <Warehouse className="size-4" />
                        Stores ({stores.length})
                    </span>
                }
                toolbar={
                    permissions.can_manage ? (
                        <Button
                            size="sm"
                            variant="primary"
                            onClick={() => {
                                createForm.reset();
                                createForm.setData(
                                    'store_branch_id',
                                    branch.id,
                                );
                                setCreateOpen(true);
                            }}
                        >
                            <Plus className="mr-1.5 h-4 w-4" />
                            Add Store
                        </Button>
                    ) : null
                }
            >
                <AppIndexFilters onSubmit={applyFilters}>
                    <div className="flex w-full flex-wrap items-end gap-3">
                        <div className="w-full space-y-1 sm:w-52">
                            <Label htmlFor="store-search">Search</Label>
                            <Input
                                id="store-search"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Code, store name, or location"
                                className="h-9 w-52"
                            />
                        </div>
                        <div className="flex items-end gap-2">
                            <label className="flex h-9 items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    checked={activeOnly}
                                    onChange={(e) =>
                                        setActiveOnly(e.target.checked)
                                    }
                                />
                                Active stores only
                            </label>
                        </div>
                        <div className="flex shrink-0 items-center gap-2">
                            <Button
                                type="submit"
                                size="sm"
                                variant="primary"
                                className="h-9"
                            >
                                Apply
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                className="h-9"
                                onClick={() => {
                                    setSearch('');
                                    setActiveOnly(false);
                                    router.get(
                                        storeRoute,
                                        {},
                                        { replace: true },
                                    );
                                }}
                            >
                                <RotateCcw className="size-3.5" />
                                Reset
                            </Button>
                        </div>
                    </div>
                </AppIndexFilters>

                {stores.length === 0 ? (
                    <div className="py-10 text-center text-sm text-muted-foreground">
                        No accessible stores found for your branch permissions.
                    </div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b bg-muted/40 text-xs text-muted-foreground uppercase">
                                <tr>
                                    <th className="px-3 py-2">Code</th>
                                    <th className="px-3 py-2">Store Name</th>
                                    <th className="px-3 py-2">Branch Scope</th>
                                    <th className="px-3 py-2">Location</th>
                                    <th className="px-3 py-2">Responsible</th>
                                    <th className="px-3 py-2">Status</th>
                                    <th className="px-3 py-2 text-right">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {stores.map((row) => (
                                    <tr
                                        key={row.id}
                                        className="hover:bg-muted/20"
                                    >
                                        <td className="px-3 py-2 font-mono text-xs font-medium">
                                            {row.store_code}
                                        </td>
                                        <td className="px-3 py-2 font-medium">
                                            {row.name}
                                        </td>
                                        <td className="px-3 py-2 text-xs">
                                            {row.branch_name}
                                        </td>
                                        <td className="px-3 py-2 text-xs text-muted-foreground">
                                            {row.location || '—'}
                                        </td>
                                        <td className="px-3 py-2 text-xs">
                                            {row.responsible_name || '—'}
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
                )}
            </AppIndexListCard>

            <Dialog open={createOpen} onOpenChange={setCreateOpen}>
                <DialogContent className="sm:max-w-lg">
                    <form onSubmit={submitCreate}>
                        <DialogHeader>
                            <DialogTitle>Create Fleet Store</DialogTitle>
                            <DialogDescription>
                                Add a physical workshop or spare parts store
                                scoped to a branch or shared across the company.
                            </DialogDescription>
                        </DialogHeader>
                        <div className="grid gap-3 py-4">
                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <Label htmlFor="c-code">Store Code</Label>
                                    <Input
                                        id="c-code"
                                        value={createForm.data.store_code}
                                        onChange={(e) =>
                                            createForm.setData(
                                                'store_code',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="STR-MAIN"
                                        required
                                    />
                                    <InputError
                                        message={createForm.errors.store_code}
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="c-name">Store Name</Label>
                                    <Input
                                        id="c-name"
                                        value={createForm.data.name}
                                        onChange={(e) =>
                                            createForm.setData(
                                                'name',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Central Workshop Store"
                                        required
                                    />
                                    <InputError
                                        message={createForm.errors.name}
                                    />
                                </div>
                            </div>
                            <div>
                                <Label htmlFor="c-branch">
                                    Branch Scope (leave empty for Company
                                    Shared)
                                </Label>
                                <select
                                    id="c-branch"
                                    className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    value={createForm.data.store_branch_id}
                                    onChange={(e) =>
                                        createForm.setData(
                                            'store_branch_id',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="">
                                        Company Shared (All Accessible Branches)
                                    </option>
                                    {branches.map((b) => (
                                        <option key={b.id} value={b.id}>
                                            {b.name}
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    message={createForm.errors.store_branch_id}
                                />
                            </div>
                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <Label htmlFor="c-user">
                                        Responsible User
                                    </Label>
                                    <select
                                        id="c-user"
                                        className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        value={
                                            createForm.data.responsible_user_id
                                        }
                                        onChange={(e) =>
                                            createForm.setData(
                                                'responsible_user_id',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        <option value="">— Select —</option>
                                        {users.map((u) => (
                                            <option key={u.id} value={u.id}>
                                                {u.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div>
                                    <Label htmlFor="c-rname">
                                        Or Contact Name
                                    </Label>
                                    <Input
                                        id="c-rname"
                                        value={createForm.data.responsible_name}
                                        onChange={(e) =>
                                            createForm.setData(
                                                'responsible_name',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                            </div>
                            <div>
                                <Label htmlFor="c-loc">Physical Location</Label>
                                <Input
                                    id="c-loc"
                                    value={createForm.data.location}
                                    onChange={(e) =>
                                        createForm.setData(
                                            'location',
                                            e.target.value,
                                        )
                                    }
                                    placeholder="Bay 2, Pune Yard"
                                />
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
                                Save Store
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={editing !== null}
                onOpenChange={(open) => !open && setEditing(null)}
            >
                <DialogContent className="sm:max-w-lg">
                    <form onSubmit={submitEdit}>
                        <DialogHeader>
                            <DialogTitle>Edit Store</DialogTitle>
                            <DialogDescription>
                                Update store configuration. Audit remarks are
                                required.
                            </DialogDescription>
                        </DialogHeader>
                        <div className="grid gap-3 py-4">
                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <Label htmlFor="e-code">Store Code</Label>
                                    <Input
                                        id="e-code"
                                        value={editForm.data.store_code}
                                        onChange={(e) =>
                                            editForm.setData(
                                                'store_code',
                                                e.target.value,
                                            )
                                        }
                                        required
                                    />
                                    <InputError
                                        message={editForm.errors.store_code}
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="e-name">Store Name</Label>
                                    <Input
                                        id="e-name"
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
                            <div>
                                <Label htmlFor="e-branch">Branch Scope</Label>
                                <select
                                    id="e-branch"
                                    className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    value={editForm.data.store_branch_id}
                                    onChange={(e) =>
                                        editForm.setData(
                                            'store_branch_id',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="">Company Shared</option>
                                    {branches.map((b) => (
                                        <option key={b.id} value={b.id}>
                                            {b.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <Label htmlFor="e-user">
                                        Responsible User
                                    </Label>
                                    <select
                                        id="e-user"
                                        className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        value={
                                            editForm.data.responsible_user_id
                                        }
                                        onChange={(e) =>
                                            editForm.setData(
                                                'responsible_user_id',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        <option value="">— Select —</option>
                                        {users.map((u) => (
                                            <option key={u.id} value={u.id}>
                                                {u.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div>
                                    <Label htmlFor="e-loc">Location</Label>
                                    <Input
                                        id="e-loc"
                                        value={editForm.data.location}
                                        onChange={(e) =>
                                            editForm.setData(
                                                'location',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                            </div>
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
                            <div>
                                <Label htmlFor="e-remark">Audit Remark</Label>
                                <Input
                                    id="e-remark"
                                    value={editForm.data.remark}
                                    onChange={(e) =>
                                        editForm.setData(
                                            'remark',
                                            e.target.value,
                                        )
                                    }
                                    placeholder="Reason for updating store"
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
                                Update Store
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <MasterAuditRemarkDialog
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                title={`Delete Store ${deleting?.name ?? ''}`}
                description="Stores with stock balances or historical ledger movements cannot be deleted."
                tone="delete"
                onConfirm={(remark) => {
                    if (!deleting) return;
                    router.delete(deleting.links.destroy, {
                        data: { remark },
                        preserveScroll: true,
                        onSuccess: () => setDeleting(null),
                    });
                }}
                confirmLabel="Delete Store"
            />
        </AppIndexPage>
    );
}
