import { Form, Head, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    PortalErrorList,
    PortalFlashBanner,
} from '@/components/admin/portal-feedback';
import { FormSection } from '@/components/form-section';
import { PageShell } from '@/components/page-shell';
import { SearchableCombobox } from '@/components/searchable-combobox';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Props = {
    user: {
        id: number;
        name: string;
        email: string;
        role_id: string | null;
        is_active: boolean;
        is_self: boolean;
    };
    can_manage_lifecycle?: boolean;
    roles: { id: string; name: string; slug: string }[];
    update_url: string;
    index_url: string;
};

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

export default function AdminInternalUsersEdit({
    user,
    can_manage_lifecycle = false,
    roles,
    update_url,
    index_url,
}: Props) {
    const { flash, errors } = usePage<{
        flash?: { success?: string | null };
        errors?: Record<string, string>;
    }>().props;
    const [roleId, setRoleId] = useState(user.role_id ?? '');
    const statusLocked = user.is_self || !can_manage_lifecycle;

    return (
        <>
            <Head title={`Edit ${user.email}`} />
            <PageShell
                title="Edit user"
                description={user.email}
                backHref={index_url}
                backLabel="Back to users"
            >
                <PortalFlashBanner message={flash?.success} />
                <PortalErrorList
                    errors={errors}
                    keys={['name', 'email', 'role_id', 'password', 'is_active']}
                />

                <Form action={update_url} method="put">
                    {({ processing }) => (
                        <FormSection title="User details" columns={2}>
                            <div className="space-y-2">
                                <Label htmlFor="name" required>
                                    Name
                                </Label>
                                <Input
                                    id="name"
                                    name="name"
                                    required
                                    defaultValue={user.name}
                                />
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
                                    defaultValue={user.email}
                                />
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="password">Password</Label>
                                <Input
                                    id="password"
                                    name="password"
                                    type="password"
                                    autoComplete="new-password"
                                />
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="password_confirmation">
                                    Confirm password
                                </Label>
                                <Input
                                    id="password_confirmation"
                                    name="password_confirmation"
                                    type="password"
                                    autoComplete="new-password"
                                />
                            </div>
                            <div className="space-y-2">
                                <SearchableCombobox
                                    id="role_id"
                                    name="role_id"
                                    label="Role"
                                    options={roles.map((role) => ({
                                        id: role.id,
                                        label: role.name,
                                        keywords: [role.slug],
                                    }))}
                                    value={roleId}
                                    onValueChange={(id) => setRoleId(id)}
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
                                    defaultValue={user.is_active ? '1' : '0'}
                                    disabled={statusLocked}
                                >
                                    <option value="1">Active</option>
                                    <option value="0">Inactive</option>
                                </select>
                                {statusLocked ? (
                                    <input
                                        type="hidden"
                                        name="is_active"
                                        value={user.is_active ? '1' : '0'}
                                    />
                                ) : null}
                            </div>
                            <div className="md:col-span-2">
                                <Button type="submit" disabled={processing}>
                                    Save changes
                                </Button>
                            </div>
                        </FormSection>
                    )}
                </Form>
            </PageShell>
        </>
    );
}
