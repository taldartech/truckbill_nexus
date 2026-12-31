import { Form, Head, router, usePage } from '@inertiajs/react';
import { Eye, Pencil, Trash2, UserCheck, UserX } from 'lucide-react';
import { useMemo, useState } from 'react';
import {
    InternalUserConfirmationDialog,
    type InternalUserReview,
} from '@/components/admin/internal-user-confirmation-dialog';
import {
    PortalErrorList,
    PortalFlashBanner,
} from '@/components/admin/portal-feedback';
import { AppIconAction } from '@/components/app-icon-action';
import {
    ResponsiveDataTable,
    type DataTableColumn,
} from '@/components/data-table';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    formText,
    useFormConfirmation,
} from '@/components/form-confirmation/use-form-confirmation';
import { FormSection } from '@/components/form-section';
import { PageShell } from '@/components/page-shell';
import { SearchableCombobox } from '@/components/searchable-combobox';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type InternalUserRow = {
    id: number;
    name: string;
    email: string;
    role_name?: string;
    is_super_admin: boolean;
    is_active: boolean;
    deactivated_at: string | null;
    show_url: string;
    edit_url: string;
    deactivate_url: string;
    reactivate_url: string;
    delete_url: string;
    can_edit: boolean;
    can_manage_lifecycle: boolean;
};

type Props = {
    note: string;
    store_url: string;
    can_create?: boolean;
    roles: { id: string; name: string; slug: string }[];
    users: InternalUserRow[];
    filters?: { q: string; status: string; role: string };
    urls?: { index: string };
};

const CREATE_USER_FORM_ID = 'internal-user-create-form';

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

type LifecycleAction = {
    user: InternalUserRow;
    action: 'deactivate' | 'reactivate' | 'delete';
};

function resolveRoleLabel(row: InternalUserRow): string {
    if (row.role_name) {
        return row.role_name;
    }
    return row.is_super_admin ? 'Super Admin' : '—';
}

export default function AdminInternalUsersIndex({
    note,
    store_url,
    can_create = true,
    roles,
    users,
    filters,
    urls,
}: Props) {
    const { flash, errors, url } = usePage<{
        flash?: { success?: string | null };
        errors?: Record<string, string>;
        url: string;
    }>().props;

    const indexUrl = urls?.index ?? url.split('?')[0];
    const [review, setReview] = useState<InternalUserReview>({
        name: '',
        email: '',
        roleName: '',
        isSuperAdmin: false,
    });
    const confirmation = useFormConfirmation(CREATE_USER_FORM_ID, (data) => {
        const role = roles.find(
            (item) => item.id === formText(data, 'role_id'),
        );
        setReview({
            name: formText(data, 'name'),
            email: formText(data, 'email'),
            roleName: role?.name ?? '—',
            isSuperAdmin: role?.slug === 'internal.super_admin',
        });
    });
    const [lifecycle, setLifecycle] = useState<LifecycleAction | null>(null);
    const [lifecycleProcessing, setLifecycleProcessing] = useState(false);
    const roleOptions = roles.map((role) => ({
        id: role.id,
        label: role.name,
        keywords: [role.slug],
    }));

    const columns = useMemo<DataTableColumn<InternalUserRow>[]>(
        () => [
            {
                id: 'name',
                header: 'Name',
                priority: 0,
                cell: (row) => row.name,
            },
            {
                id: 'email',
                header: 'Email',
                priority: 2,
                cell: (row) => row.email,
            },
            {
                id: 'role',
                header: 'Role',
                priority: 2,
                cell: (row) => resolveRoleLabel(row),
            },
            {
                id: 'status',
                header: 'Status',
                priority: 1,
                cell: (row) => (
                    <WorkspaceStatusBadge
                        status={row.is_active ? 'active' : 'deactivated'}
                    />
                ),
            },
        ],
        [],
    );

    const submitLifecycle = (remark?: string): void => {
        if (lifecycle === null) {
            return;
        }
        const payload = { remark: remark ?? '' };
        const options = {
            onFinish: () => {
                setLifecycleProcessing(false);
                setLifecycle(null);
            },
        };
        setLifecycleProcessing(true);
        if (lifecycle.action === 'delete') {
            router.delete(lifecycle.user.delete_url, {
                data: payload,
                ...options,
            });
            return;
        }
        router.post(
            lifecycle.action === 'deactivate'
                ? lifecycle.user.deactivate_url
                : lifecycle.user.reactivate_url,
            payload,
            options,
        );
    };

    return (
        <>
            <Head title="Users" />
            <PageShell title="Users" description={note}>
                <PortalFlashBanner message={flash?.success} />
                <PortalErrorList
                    errors={errors}
                    keys={['email', 'password', 'role_id', 'remark']}
                />

                {filters ? (
                    <FormSection title="Search & filters" columns={2}>
                        <Form
                            action={indexUrl}
                            method="get"
                            className="contents"
                        >
                            <div className="space-y-2">
                                <Label htmlFor="q">Search</Label>
                                <Input
                                    id="q"
                                    name="q"
                                    className="h-9 w-52"
                                    defaultValue={filters.q}
                                    placeholder="Name or email"
                                />
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="status">Status</Label>
                                <select
                                    id="status"
                                    name="status"
                                    defaultValue={filters.status || 'all'}
                                    className={selectClass}
                                >
                                    <option value="all">All</option>
                                    <option value="active">Active</option>
                                    <option value="deactivated">
                                        Deactivated
                                    </option>
                                </select>
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="role">Role</Label>
                                <select
                                    id="role"
                                    name="role"
                                    defaultValue={filters.role || 'all'}
                                    className={selectClass}
                                >
                                    <option value="all">All roles</option>
                                    {roles.map((role) => (
                                        <option key={role.id} value={role.slug}>
                                            {role.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="flex items-end">
                                <Button type="submit" variant="secondary">
                                    Apply filters
                                </Button>
                            </div>
                        </Form>
                    </FormSection>
                ) : null}

                {can_create ? (
                    <Form
                        {...confirmation.formProps}
                        action={store_url}
                        method="post"
                    >
                        {({ processing }) => (
                            <FormSection title="Create user" columns={2}>
                                <div className="space-y-2">
                                    <Label htmlFor="name" required>
                                        Name
                                    </Label>
                                    <Input id="name" name="name" required />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="email" required>
                                        Email
                                    </Label>
                                    <Input
                                        id="email"
                                        name="email"
                                        type="email"
                                        required
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="password" required>
                                        Password
                                    </Label>
                                    <Input
                                        id="password"
                                        name="password"
                                        type="password"
                                        required
                                        autoComplete="new-password"
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label
                                        htmlFor="password_confirmation"
                                        required
                                    >
                                        Confirm password
                                    </Label>
                                    <Input
                                        id="password_confirmation"
                                        name="password_confirmation"
                                        type="password"
                                        required
                                        autoComplete="new-password"
                                    />
                                </div>
                                <div className="space-y-2">
                                    <SearchableCombobox
                                        id="role_id"
                                        name="role_id"
                                        label="Role"
                                        options={roleOptions}
                                        required
                                        placeholder="Search internal roles"
                                        error={errors?.role_id}
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="is_active" required>
                                        Status
                                    </Label>
                                    <select
                                        id="is_active"
                                        name="is_active"
                                        className={selectClass}
                                        defaultValue="1"
                                    >
                                        <option value="1">Active</option>
                                        <option value="0">Inactive</option>
                                    </select>
                                </div>
                                <div className="md:col-span-2">
                                    <Button type="submit" variant="default">
                                        Create user
                                    </Button>
                                </div>
                                <InternalUserConfirmationDialog
                                    open={confirmation.open}
                                    onOpenChange={confirmation.setOpen}
                                    user={review}
                                    processing={processing}
                                    errors={confirmation.errors}
                                    onConfirm={confirmation.confirm}
                                />
                            </FormSection>
                        )}
                    </Form>
                ) : null}

                <div className="overflow-hidden rounded-xl border border-border bg-card shadow-xs">
                    <ResponsiveDataTable
                        caption="Users"
                        columns={columns}
                        rows={users}
                        rowKey={(row) => String(row.id)}
                        emptyTitle="No users"
                        emptyDescription="Create a user using the form above."
                        actions={(user) => (
                            <div className="flex items-center gap-1">
                                <AppIconAction
                                    icon={Eye}
                                    label="View lifecycle"
                                    href={user.show_url}
                                    variant="info"
                                />
                                <AppIconAction
                                    icon={Pencil}
                                    label="Edit"
                                    href={user.edit_url}
                                    visible={user.can_edit}
                                />
                                {user.is_active ? (
                                    <AppIconAction
                                        icon={UserX}
                                        label="Deactivate"
                                        variant="warning"
                                        visible={user.can_manage_lifecycle}
                                        onClick={() =>
                                            setLifecycle({
                                                user,
                                                action: 'deactivate',
                                            })
                                        }
                                    />
                                ) : (
                                    <AppIconAction
                                        icon={UserCheck}
                                        label="Activate"
                                        visible={user.can_manage_lifecycle}
                                        onClick={() =>
                                            setLifecycle({
                                                user,
                                                action: 'reactivate',
                                            })
                                        }
                                    />
                                )}
                                <AppIconAction
                                    icon={Trash2}
                                    label="Delete"
                                    variant="destructive"
                                    visible={user.can_manage_lifecycle}
                                    onClick={() =>
                                        setLifecycle({
                                            user,
                                            action: 'delete',
                                        })
                                    }
                                />
                            </div>
                        )}
                    />
                </div>

                <ConfirmationDialog
                    open={lifecycle !== null}
                    onOpenChange={(open) => {
                        if (!open && !lifecycleProcessing) {
                            setLifecycle(null);
                        }
                    }}
                    tone={
                        lifecycle?.action === 'delete'
                            ? 'delete'
                            : lifecycle?.action === 'deactivate'
                              ? 'cancel'
                              : 'status'
                    }
                    title={
                        lifecycle?.action === 'delete'
                            ? 'Delete user'
                            : lifecycle?.action === 'deactivate'
                              ? 'Deactivate user'
                              : 'Activate user'
                    }
                    description={lifecycle?.user.email}
                    confirmLabel={
                        lifecycle?.action === 'delete'
                            ? 'Confirm deletion'
                            : lifecycle?.action === 'deactivate'
                              ? 'Confirm deactivation'
                              : 'Confirm activation'
                    }
                    processing={lifecycleProcessing}
                    reason={{
                        label: 'Remark',
                        placeholder: 'Reason for this change',
                        error: errors?.remark,
                    }}
                    onConfirm={submitLifecycle}
                />
            </PageShell>
        </>
    );
}
