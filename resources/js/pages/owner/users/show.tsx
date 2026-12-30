import { Head, Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import OwnerUsersController from '@/actions/App/Http/Controllers/Owner/OwnerUsersController';
import { OwnerMembershipConfirmationDialog } from '@/components/owner/owner-membership-confirmation-dialog';
import type { OwnerMembershipAction } from '@/components/owner/owner-membership-confirmation-dialog';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type OwnerUsersShowProps = {
    company: { id: string; name: string; status: string };
    ownerPanelScope: string;
    canManage: boolean;
    membership: {
        id: string;
        status: string;
        is_owner: boolean;
        user: { id: number | null; name: string | null; email: string | null };
        branch_assignments: Array<{
            id: string;
            status: string;
            branch: { id: string | null; name: string | null };
        }>;
        role_assignments: Array<{
            id: string;
            status: string;
            role: {
                id: string | null;
                name: string | null;
                slug: string | null;
            };
            branch: { id: string | null; name: string | null };
        }>;
    };
    assignableBranches: Array<{ id: string; name: string }>;
    customerRoles: Array<{ id: string; name: string; slug: string }>;
    links: {
        index: string;
        dashboard: string;
        deactivate: string;
        manage_user: string | null;
    };
};

type FlashPageProps = {
    flash?: { success?: string | null };
};

export default function OwnerUsersShow({
    company,
    ownerPanelScope: _ownerPanelScope,
    canManage,
    membership,
    assignableBranches,
    customerRoles,
    links,
}: OwnerUsersShowProps) {
    const { flash } = usePage<FlashPageProps>().props;
    const activeBranchAssignments = membership.branch_assignments.filter(
        (assignment) => assignment.status === 'Active',
    );
    const [assignBranchId, setAssignBranchId] = useState(
        assignableBranches[0]?.id ?? '',
    );
    const [roleBranchId, setRoleBranchId] = useState(
        activeBranchAssignments[0]?.branch.id ?? '',
    );
    const [roleId, setRoleId] = useState('');
    const [pendingAction, setPendingAction] =
        useState<OwnerMembershipAction | null>(null);
    const branchName = (
        branchId: string,
        branches: Array<{ id: string | null; name: string | null }>,
    ) => branches.find((branch) => branch.id === branchId)?.name ?? '—';
    const activeRoleAssignments = membership.role_assignments.filter(
        (assignment) => assignment.status === 'Active',
    );
    const userDetails = [
        { label: 'User', value: membership.user.name ?? '—' },
        { label: 'Email', value: membership.user.email ?? '—' },
        { label: 'Company', value: company.name },
    ];

    return (
        <>
            <Head
                title={`${membership.user.name ?? 'User'} · ${company.name}`}
            />
            <OwnerPageHeader
                title={`${membership.user.name ?? 'User'}${membership.is_owner ? ' · Owner' : ''}`}
                description={`${membership.user.email ?? ''} · ${company.name}`}
                badges={<WorkspaceStatusBadge status={membership.status} />}
                actions={
                    links.manage_user ? (
                        <Button asChild variant="outline" size="sm">
                            <Link href={links.manage_user}>
                                User management hub
                            </Link>
                        </Button>
                    ) : null
                }
            >
                {flash?.success ? (
                    <p
                        role="status"
                        className="rounded-xl border border-border bg-muted/40 px-4 py-3 text-sm"
                    >
                        {flash.success}
                    </p>
                ) : null}

                <section className="space-y-3 rounded-xl border border-border p-4">
                    <h2 className="font-medium">Branch access</h2>
                    {membership.branch_assignments.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No branch assignments.
                        </p>
                    ) : (
                        <ul className="space-y-2" role="list">
                            {membership.branch_assignments.map((assignment) => (
                                <li
                                    key={assignment.id}
                                    className="flex items-center justify-between gap-3 text-sm"
                                >
                                    <span>{assignment.branch.name}</span>
                                    <WorkspaceStatusBadge
                                        status={assignment.status}
                                    />
                                </li>
                            ))}
                        </ul>
                    )}

                    {canManage &&
                    membership.status === 'Active' &&
                    assignableBranches.length > 0 ? (
                        <div className="mt-4 space-y-3 border-t border-border pt-4">
                            <div className="grid gap-2">
                                <Label htmlFor="assign_branch">
                                    Assign branch
                                </Label>
                                <select
                                    id="assign_branch"
                                    value={assignBranchId}
                                    onChange={(event) =>
                                        setAssignBranchId(event.target.value)
                                    }
                                    className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs"
                                >
                                    {assignableBranches.map((branch) => (
                                        <option
                                            key={branch.id}
                                            value={branch.id}
                                        >
                                            {branch.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <Button
                                type="button"
                                disabled={assignBranchId === ''}
                                onClick={() =>
                                    setPendingAction({
                                        kind: 'assignBranch',
                                        url: OwnerUsersController.assignBranch.url(
                                            {
                                                company: company.id,
                                                membership: membership.id,
                                                branch: assignBranchId,
                                            },
                                        ),
                                        branch: branchName(
                                            assignBranchId,
                                            assignableBranches,
                                        ),
                                    })
                                }
                            >
                                Assign branch
                            </Button>
                        </div>
                    ) : null}
                </section>

                <section className="space-y-3 rounded-xl border border-border p-4">
                    <h2 className="font-medium">Branch roles</h2>
                    <p className="text-sm text-muted-foreground">
                        Roles come from the Permission Master Customer domain.
                        Owner Panel access is never granted by these roles.
                    </p>
                    {membership.role_assignments.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No role assignments.
                        </p>
                    ) : (
                        <ul className="space-y-3" role="list">
                            {membership.role_assignments.map((assignment) => (
                                <li
                                    key={assignment.id}
                                    className="rounded-lg border border-border p-3"
                                >
                                    <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                        <div>
                                            <p className="font-medium">
                                                {assignment.role.name}
                                            </p>
                                            <p className="text-sm text-muted-foreground">
                                                {assignment.branch.name}
                                            </p>
                                            <WorkspaceStatusBadge
                                                status={assignment.status}
                                            />
                                        </div>
                                        {canManage &&
                                        assignment.status === 'Active' ? (
                                            <Button
                                                type="button"
                                                variant="secondary"
                                                size="sm"
                                                onClick={() =>
                                                    setPendingAction({
                                                        kind: 'revokeRole',
                                                        url: OwnerUsersController.revokeRole.url(
                                                            {
                                                                company:
                                                                    company.id,
                                                                roleAssignment:
                                                                    assignment.id,
                                                            },
                                                        ),
                                                        branch:
                                                            assignment.branch
                                                                .name ?? '—',
                                                        role:
                                                            assignment.role
                                                                .name ?? '—',
                                                    })
                                                }
                                            >
                                                Revoke role
                                            </Button>
                                        ) : null}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}

                    {canManage &&
                    membership.status === 'Active' &&
                    activeBranchAssignments.length > 0 &&
                    customerRoles.length > 0 ? (
                        <div className="mt-4 space-y-3 border-t border-border pt-4">
                            <div className="grid gap-2">
                                <Label htmlFor="role_branch">Branch</Label>
                                <select
                                    id="role_branch"
                                    value={roleBranchId}
                                    onChange={(event) =>
                                        setRoleBranchId(event.target.value)
                                    }
                                    className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs"
                                >
                                    {activeBranchAssignments.map(
                                        (assignment) => (
                                            <option
                                                key={assignment.id}
                                                value={
                                                    assignment.branch.id ?? ''
                                                }
                                            >
                                                {assignment.branch.name}
                                            </option>
                                        ),
                                    )}
                                </select>
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="role_id" required>
                                    Role
                                </Label>
                                <select
                                    id="role_id"
                                    required
                                    className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs"
                                    value={roleId}
                                    onChange={(event) =>
                                        setRoleId(event.target.value)
                                    }
                                >
                                    <option value="" disabled>
                                        Select role
                                    </option>
                                    {customerRoles.map((role) => (
                                        <option key={role.id} value={role.id}>
                                            {role.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <Button
                                type="button"
                                disabled={roleBranchId === '' || roleId === ''}
                                onClick={() =>
                                    setPendingAction({
                                        kind: 'assignRole',
                                        url: OwnerUsersController.assignRole.url(
                                            {
                                                company: company.id,
                                                membership: membership.id,
                                                branch: roleBranchId,
                                            },
                                        ),
                                        branch: branchName(
                                            roleBranchId,
                                            activeBranchAssignments.map(
                                                (assignment) =>
                                                    assignment.branch,
                                            ),
                                        ),
                                        role:
                                            customerRoles.find(
                                                (role) => role.id === roleId,
                                            )?.name ?? '—',
                                        roleId,
                                    })
                                }
                            >
                                Assign role
                            </Button>
                        </div>
                    ) : null}
                </section>

                {canManage &&
                membership.status === 'Active' &&
                !membership.is_owner ? (
                    <section className="max-w-xl space-y-3 rounded-xl border border-border p-4">
                        <h2 className="font-medium">Deactivate membership</h2>
                        <p className="text-sm text-muted-foreground">
                            Owner membership cannot be deactivated here.
                            Ownership transfer is an Internal Team action.
                        </p>
                        <Button
                            type="button"
                            variant="secondary"
                            data-test="deactivate-membership"
                            onClick={() =>
                                setPendingAction({
                                    kind: 'deactivate',
                                    url: links.deactivate,
                                    branches: activeBranchAssignments.map(
                                        (assignment) =>
                                            assignment.branch.name ?? '—',
                                    ),
                                    roles: activeRoleAssignments.map(
                                        (assignment) =>
                                            `${assignment.role.name ?? '—'} (${assignment.branch.name ?? '—'})`,
                                    ),
                                })
                            }
                        >
                            Deactivate membership
                        </Button>
                    </section>
                ) : null}

                <div className="flex flex-wrap gap-3">
                    <Button asChild variant="secondary">
                        <Link href={links.index}>Back to users</Link>
                    </Button>
                    <Button asChild variant="ghost">
                        <Link href={links.dashboard}>Owner Panel</Link>
                    </Button>
                </div>
            </OwnerPageHeader>

            <OwnerMembershipConfirmationDialog
                action={pendingAction}
                user={userDetails}
                onClose={() => setPendingAction(null)}
            />
        </>
    );
}
