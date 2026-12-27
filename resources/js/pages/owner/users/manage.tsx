import { Head, Link, usePage } from '@inertiajs/react';
import { Settings2, UserRound } from 'lucide-react';
import { useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationSection,
    ConfirmationStatusChange,
} from '@/components/form-confirmation/confirmation-layout';
import InputError from '@/components/input-error';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatDisplayDateTime } from '@/lib/dates';
import {
    errorMessages,
    useConfirmationVisit,
} from '@/components/form-confirmation/use-confirmation-visit';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type MembershipBlock = {
    membership_id: string;
    status: string;
    is_company_owner: boolean;
    company: { id: string; name: string; status: string };
    seat_capacity: {
        included_seats: number;
        additional_purchased_seats: number;
        used_seats: number;
        available_seats: number;
    };
    branches: Array<{ id: string | null; name: string | null }>;
    roles: Array<{
        id: string;
        role: string | null;
        branch: string | null;
        status: string;
    }>;
    urls: { membership: string };
};

type Props = {
    user: {
        id: number;
        name: string;
        email: string;
        status: string;
        email_verified_at: string | null;
        created_at: string | null;
    };
    account: {
        identity_type: string | null;
        deactivated_at: string | null;
    };
    memberships: MembershipBlock[];
    permissions_summary: string[];
    sessions: Array<{
        status: string;
        session_id: string | null;
        updated_at: string | null;
    }>;
    activity: Array<{
        id: number;
        action: string;
        remark: string | null;
        created_at: string | null;
    }>;
    can_manage_account: boolean;
    passwordRules: string;
    links: {
        index: string;
        create: string;
        assign_company: string;
        update_profile: string;
        deactivate: string;
        reactivate: string;
        invalidate_sessions: string;
    };
};

type FlashPageProps = { flash?: { success?: string | null } };

type PendingAction =
    | {
          kind: 'profile';
          name: string;
          hasPasswordChange: boolean;
      }
    | { kind: 'deactivate' }
    | { kind: 'reactivate' }
    | { kind: 'invalidate_sessions' };

export default function OwnerUsersManage({
    user,
    memberships,
    permissions_summary,
    sessions,
    activity,
    can_manage_account,
    passwordRules,
    links,
}: Props) {
    const { flash } = usePage<FlashPageProps>().props;
    const [name, setName] = useState(user.name);
    const [password, setPassword] = useState('');
    const [passwordConfirmation, setPasswordConfirmation] = useState('');
    const [passwordClientErrors, setPasswordClientErrors] = useState<{
        password?: string;
        password_confirmation?: string;
    }>({});
    const [pending, setPending] = useState<PendingAction | null>(null);
    const visit = useConfirmationVisit();

    const openAction = (action: PendingAction) => {
        visit.clearErrors();
        setPending(action);
    };

    const openProfileUpdate = () => {
        if (password !== '' && passwordConfirmation === '') {
            setPasswordClientErrors({
                password_confirmation:
                    'Confirm password is required when changing the password.',
            });
            return;
        }

        if (password === '' && passwordConfirmation !== '') {
            setPasswordClientErrors({
                password: 'Enter a new password to confirm.',
            });
            return;
        }

        if (password !== passwordConfirmation) {
            setPasswordClientErrors({
                password_confirmation: 'Password confirmation does not match.',
            });
            return;
        }

        setPasswordClientErrors({});
        openAction({
            kind: 'profile',
            name: name.trim(),
            hasPasswordChange: password !== '',
        });
    };

    const submitAction = (remark?: string) => {
        if (pending === null) {
            return;
        }

        const onSuccess = () => setPending(null);
        const trimmed = remark?.trim() ?? '';

        switch (pending.kind) {
            case 'profile':
                visit.submit(
                    'post',
                    links.update_profile,
                    {
                        remark: trimmed,
                        name: pending.name,
                        ...(pending.hasPasswordChange
                            ? {
                                  password,
                                  password_confirmation: passwordConfirmation,
                              }
                            : {}),
                    },
                    {
                        onSuccess: () => {
                            setPending(null);
                            setPassword('');
                            setPasswordConfirmation('');
                        },
                    },
                );
                break;
            case 'deactivate':
                visit.submit(
                    'post',
                    links.deactivate,
                    { remark: trimmed },
                    { onSuccess },
                );
                break;
            case 'reactivate':
                visit.submit(
                    'post',
                    links.reactivate,
                    { remark: trimmed },
                    { onSuccess },
                );
                break;
            case 'invalidate_sessions':
                visit.submit(
                    'post',
                    links.invalidate_sessions,
                    { remark: trimmed },
                    { onSuccess },
                );
                break;
        }
    };

    const dialogTitle =
        pending?.kind === 'profile'
            ? 'Confirm profile update'
            : pending?.kind === 'deactivate'
              ? 'Deactivate user account'
              : pending?.kind === 'reactivate'
                ? 'Reactivate user account'
                : pending?.kind === 'invalidate_sessions'
                  ? 'Invalidate active sessions'
                  : '';

    return (
        <>
            <Head title={`Manage user · ${user.name}`} />
            <OwnerPageHeader
                title={user.name}
                description={user.email}
                badges={<WorkspaceStatusBadge status={user.status} />}
                actions={
                    <Button asChild variant="outline">
                        <Link href={links.index}>All users</Link>
                    </Button>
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

                <div className="grid gap-6 lg:grid-cols-2">
                    <section className="space-y-4 rounded-xl border border-border bg-card p-4">
                        <h2 className="text-sm font-semibold">
                            Personal information
                        </h2>
                        <ConfirmationInfoGrid
                            items={[
                                { label: 'Email', value: user.email },
                                {
                                    label: 'Email verified',
                                    value: user.email_verified_at
                                        ? 'Yes'
                                        : 'No',
                                },
                                {
                                    label: 'Account status',
                                    value: user.status,
                                },
                                {
                                    label: 'Member since',
                                    value: user.created_at
                                        ? new Date(
                                              user.created_at,
                                          ).toLocaleDateString()
                                        : '—',
                                },
                            ]}
                        />
                        <div className="space-y-2">
                            <Label htmlFor="name">Display name</Label>
                            <Input
                                id="name"
                                value={name}
                                onChange={(event) =>
                                    setName(event.target.value)
                                }
                                disabled={!can_manage_account}
                            />
                            <InputError message={visit.errors.name} />
                        </div>
                        {can_manage_account ? (
                            <>
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="space-y-2">
                                        <Label htmlFor="password">
                                            New password
                                        </Label>
                                        <PasswordInput
                                            id="password"
                                            name="password"
                                            value={password}
                                            onChange={(event) => {
                                                setPassword(event.target.value);
                                                setPasswordClientErrors({});
                                            }}
                                            autoComplete="new-password"
                                        />
                                        <InputError
                                            message={
                                                passwordClientErrors.password ??
                                                visit.errors.password
                                            }
                                        />
                                    </div>
                                    <div className="space-y-2">
                                        <Label htmlFor="password_confirmation">
                                            Confirm password
                                        </Label>
                                        <PasswordInput
                                            id="password_confirmation"
                                            name="password_confirmation"
                                            value={passwordConfirmation}
                                            onChange={(event) => {
                                                setPasswordConfirmation(
                                                    event.target.value,
                                                );
                                                setPasswordClientErrors({});
                                            }}
                                            autoComplete="new-password"
                                        />
                                        <InputError
                                            message={
                                                passwordClientErrors.password_confirmation ??
                                                visit.errors
                                                    .password_confirmation
                                            }
                                        />
                                    </div>
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    Leave blank to keep the existing password.
                                    {passwordRules ? ` ${passwordRules}` : ''}
                                </p>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    disabled={
                                        name.trim() === '' ||
                                        (name.trim() === user.name &&
                                            password === '' &&
                                            passwordConfirmation === '')
                                    }
                                    onClick={openProfileUpdate}
                                >
                                    Save changes
                                </Button>
                            </>
                        ) : null}
                    </section>

                    <section className="space-y-4 rounded-xl border border-border bg-card p-4">
                        <h2 className="text-sm font-semibold">
                            Permissions summary
                        </h2>
                        {permissions_summary.length > 0 ? (
                            <ul className="list-disc space-y-1 pl-5 text-sm">
                                {permissions_summary.map((role) => (
                                    <li key={role}>{role}</li>
                                ))}
                            </ul>
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                No active branch roles.
                            </p>
                        )}
                        <h3 className="pt-2 text-sm font-semibold">
                            Active sessions
                        </h3>
                        {sessions.map((session, index) => (
                            <p key={index} className="text-sm">
                                {session.status}
                                {session.updated_at
                                    ? ` · updated ${formatDisplayDateTime(session.updated_at)}`
                                    : ''}
                            </p>
                        ))}
                        {can_manage_account &&
                        sessions[0]?.status === 'Active' ? (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() =>
                                    openAction({ kind: 'invalidate_sessions' })
                                }
                            >
                                Invalidate sessions
                            </Button>
                        ) : null}
                    </section>
                </div>

                <section className="mt-6 space-y-4">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h2 className="text-sm font-semibold">
                            Company assignments
                        </h2>
                        {user.status === 'Active' ? (
                            <Button asChild variant="outline" size="sm">
                                <Link href={links.assign_company}>
                                    Assign another company
                                </Link>
                            </Button>
                        ) : null}
                    </div>
                    {memberships.map((block) => (
                        <article
                            key={block.membership_id}
                            className="rounded-xl border border-border bg-card p-4"
                        >
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div>
                                    <p className="font-medium">
                                        {block.company.name}
                                    </p>
                                    <div className="flex items-center gap-2 text-xs text-muted-foreground">
                                        <span>Membership</span>
                                        <WorkspaceStatusBadge
                                            status={block.status}
                                        />
                                    </div>
                                </div>
                                <AppIconAction
                                    icon={Settings2}
                                    label="Manage membership"
                                    href={block.urls.membership}
                                    variant="info"
                                />
                            </div>
                            <div className="mt-3 grid gap-2 text-sm md:grid-cols-4">
                                <p>
                                    <span className="text-muted-foreground">
                                        Included seats:
                                    </span>{' '}
                                    {block.seat_capacity.included_seats}
                                </p>
                                <p>
                                    <span className="text-muted-foreground">
                                        Purchased seats:
                                    </span>{' '}
                                    {
                                        block.seat_capacity
                                            .additional_purchased_seats
                                    }
                                </p>
                                <p>
                                    <span className="text-muted-foreground">
                                        Used:
                                    </span>{' '}
                                    {block.seat_capacity.used_seats}
                                </p>
                                <p>
                                    <span className="text-muted-foreground">
                                        Available:
                                    </span>{' '}
                                    {block.seat_capacity.available_seats}
                                </p>
                            </div>
                            <div className="mt-3 grid gap-4 md:grid-cols-2">
                                <div>
                                    <p className="text-xs font-medium text-muted-foreground">
                                        Branches
                                    </p>
                                    <p className="text-sm">
                                        {block.branches.length > 0
                                            ? block.branches
                                                  .map((b) => b.name)
                                                  .join(', ')
                                            : '—'}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-xs font-medium text-muted-foreground">
                                        Roles
                                    </p>
                                    <ul className="text-sm">
                                        {block.roles.map((role) => (
                                            <li key={role.id}>
                                                {role.role ?? '—'} ·{' '}
                                                {role.branch ?? '—'}
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            </div>
                        </article>
                    ))}
                </section>

                {can_manage_account ? (
                    <section className="mt-6 flex flex-wrap gap-2">
                        {user.status === 'Active' ? (
                            <Button
                                type="button"
                                variant="destructive"
                                onClick={() =>
                                    openAction({ kind: 'deactivate' })
                                }
                            >
                                Deactivate account
                            </Button>
                        ) : (
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={() =>
                                    openAction({ kind: 'reactivate' })
                                }
                            >
                                Reactivate account
                            </Button>
                        )}
                    </section>
                ) : null}

                <section className="mt-6 space-y-2 rounded-xl border border-border bg-card p-4">
                    <h2 className="text-sm font-semibold">Account activity</h2>
                    {activity.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No recent activity.
                        </p>
                    ) : (
                        <ul className="space-y-2 text-sm">
                            {activity.map((entry) => (
                                <li
                                    key={entry.id}
                                    className="border-b border-border/60 pb-2 last:border-0"
                                >
                                    <span className="font-medium">
                                        {entry.action}
                                    </span>
                                    {entry.remark ? ` · ${entry.remark}` : ''}
                                    {entry.created_at ? (
                                        <span className="block text-xs text-muted-foreground">
                                            {formatDisplayDateTime(
                                                entry.created_at,
                                            )}
                                        </span>
                                    ) : null}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </OwnerPageHeader>

            <ConfirmationDialog
                open={pending !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setPending(null);
                    }
                }}
                tone={pending?.kind === 'deactivate' ? 'cancel' : 'status'}
                title={dialogTitle}
                description="Provide a mandatory remark for audit history."
                confirmLabel="Confirm"
                processing={visit.processing}
                error={
                    errorMessages(visit.errors).length > 0 ? (
                        <ConfirmationErrorSummary
                            subject="User account"
                            errors={errorMessages(visit.errors)}
                        />
                    ) : undefined
                }
                reason={{
                    label: 'Remark',
                    placeholder: 'Reason for this change',
                    error: visit.errors.remark,
                }}
                onConfirm={submitAction}
            >
                {pending?.kind === 'profile' ? (
                    <ConfirmationSection
                        title="Change"
                        icon={UserRound}
                        tone="business"
                    >
                        {pending.name !== user.name ? (
                            <ConfirmationStatusChange
                                current={user.name}
                                next={pending.name}
                            />
                        ) : null}
                        {pending.hasPasswordChange ? (
                            <ConfirmationNotice tone="info">
                                Password will be updated and active sessions
                                revoked. Share the new password with the user
                                manually.
                            </ConfirmationNotice>
                        ) : null}
                    </ConfirmationSection>
                ) : null}
                {pending?.kind === 'deactivate' ? (
                    <ConfirmationNotice tone="danger">
                        Global deactivation ends sign-in for every company this
                        user belongs to. Membership-specific access changes
                        remain on each company screen.
                    </ConfirmationNotice>
                ) : null}
            </ConfirmationDialog>
        </>
    );
}
