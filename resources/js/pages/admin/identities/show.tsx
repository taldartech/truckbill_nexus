import { Head, usePage } from '@inertiajs/react';
import { AppIconAction } from '@/components/app-icon-action';
import { Eye, UserRound } from 'lucide-react';
import { useState } from 'react';
import {
    PortalErrorList,
    PortalFlashBanner,
} from '@/components/admin/portal-feedback';
import { ConfirmationBadge } from '@/components/form-confirmation/confirmation-badges';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationSection,
    ConfirmationStatusChange,
} from '@/components/form-confirmation/confirmation-layout';
import {
    errorMessages,
    useConfirmationVisit,
} from '@/components/form-confirmation/use-confirmation-visit';
import { FormSection } from '@/components/form-section';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type Props = {
    identity: {
        id: number;
        name: string;
        email: string;
        identity_type: string | null;
        is_super_admin: boolean;
        is_active: boolean;
        deactivated_at: string | null;
        is_self: boolean;
    };
    owned_companies: {
        id: string;
        name: string;
        is_active: boolean;
        show_url: string;
    }[];
    urls: {
        index: string;
        deactivate: string;
        reactivate: string;
    };
};

const IDENTITY_TYPE_LABELS: Record<string, string> = {
    internal: 'Internal',
    customer: 'Customer',
};

export default function AdminIdentityShow({
    identity,
    owned_companies,
    urls,
}: Props) {
    const { flash, errors } = usePage<{
        flash?: { success?: string | null };
        errors?: Record<string, string>;
    }>().props;
    const [lifecycleOpen, setLifecycleOpen] = useState(false);
    const visit = useConfirmationVisit();
    const deactivating = identity.is_active;
    const active = <ConfirmationBadge tone="success">Active</ConfirmationBadge>;
    const deactivated = (
        <ConfirmationBadge tone="danger">Deactivated</ConfirmationBadge>
    );
    const otherErrors = errorMessages(visit.errors, ['remark']);

    return (
        <>
            <Head title={`${identity.email} · identity`} />
            <PageShell
                title={identity.name}
                description={`${identity.email} · ${identity.identity_type ?? '—'}${identity.is_super_admin ? ' · Super Admin' : ''}`}
                badges={
                    <WorkspaceStatusBadge
                        status={identity.is_active ? 'active' : 'deactivated'}
                    />
                }
                backHref={urls.index}
                backLabel="Back to identities"
            >
                <PortalFlashBanner message={flash?.success} />
                <PortalErrorList errors={errors} keys={['remark']} />

                <FormSection
                    title={
                        identity.is_active
                            ? 'Deactivate identity'
                            : 'Reactivate identity'
                    }
                    columns={2}
                >
                    {identity.is_self ? (
                        <p className="text-sm text-muted-foreground md:col-span-2">
                            You cannot change your own identity lifecycle from
                            this screen.
                        </p>
                    ) : (
                        <>
                            <p className="text-sm text-muted-foreground md:col-span-2">
                                Deactivation revokes active sessions. Last Super
                                Admin protection remains enforced.
                            </p>
                            <div className="md:col-span-2">
                                <Button
                                    type="button"
                                    variant={
                                        identity.is_active
                                            ? 'destructive'
                                            : 'default'
                                    }
                                    onClick={() => setLifecycleOpen(true)}
                                >
                                    {identity.is_active
                                        ? 'Deactivate identity'
                                        : 'Reactivate identity'}
                                </Button>
                            </div>
                        </>
                    )}
                </FormSection>

                <FormSection title="Owned companies" columns={1}>
                    {owned_companies.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No owned companies.
                        </p>
                    ) : (
                        <ul className="space-y-2 text-sm">
                            {owned_companies.map((company) => (
                                <li
                                    key={company.id}
                                    className="flex flex-wrap items-center justify-between gap-2 rounded-md border border-border bg-muted/20 px-3 py-2"
                                >
                                    <span className="font-medium">
                                        {company.name}
                                    </span>
                                    <div className="flex items-center gap-2">
                                        <WorkspaceStatusBadge
                                            status={
                                                company.is_active
                                                    ? 'active'
                                                    : 'deactivated'
                                            }
                                        />
                                        <AppIconAction
                                            icon={Eye}
                                            label={`Open ${company.name}`}
                                            href={company.show_url}
                                            variant="info"
                                        />
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </FormSection>

                <ConfirmationDialog
                    open={lifecycleOpen}
                    onOpenChange={(open) => {
                        visit.clearErrors();
                        setLifecycleOpen(open);
                    }}
                    tone={deactivating ? 'cancel' : 'status'}
                    size="medium"
                    title={
                        deactivating
                            ? 'Deactivate Identity'
                            : 'Reactivate Identity'
                    }
                    description={identity.email}
                    confirmLabel={
                        deactivating
                            ? 'Confirm Deactivation'
                            : 'Confirm Reactivation'
                    }
                    processing={visit.processing}
                    error={
                        otherErrors.length > 0 ? (
                            <ConfirmationErrorSummary
                                subject="The identity"
                                errors={otherErrors}
                                outcome={
                                    deactivating ? 'deactivated' : 'reactivated'
                                }
                                hint={null}
                            />
                        ) : undefined
                    }
                    reason={{
                        label: 'Remark',
                        placeholder: 'Reason for the lifecycle change',
                        error: visit.errors.remark,
                    }}
                    onConfirm={(remark) =>
                        visit.submit(
                            'post',
                            deactivating ? urls.deactivate : urls.reactivate,
                            { remark: remark ?? '' },
                            { onSuccess: () => setLifecycleOpen(false) },
                        )
                    }
                >
                    <ConfirmationSection
                        title="Identity"
                        icon={UserRound}
                        tone="business"
                    >
                        <ConfirmationInfoGrid
                            columns={3}
                            items={[
                                { label: 'Name', value: identity.name },
                                { label: 'Email', value: identity.email },
                                {
                                    label: 'Identity Type',
                                    value: identity.identity_type
                                        ? (IDENTITY_TYPE_LABELS[
                                              identity.identity_type
                                          ] ?? identity.identity_type)
                                        : '—',
                                },
                                {
                                    label: 'Super Admin',
                                    value: identity.is_super_admin
                                        ? 'Yes'
                                        : 'No',
                                },
                                {
                                    label: 'Owned Companies',
                                    value:
                                        owned_companies.length > 0
                                            ? owned_companies
                                                  .map(
                                                      (company) => company.name,
                                                  )
                                                  .join(', ')
                                            : 'None',
                                    span: 'full',
                                },
                            ]}
                        />
                    </ConfirmationSection>
                    <ConfirmationStatusChange
                        current={deactivating ? active : deactivated}
                        next={deactivating ? deactivated : active}
                    />
                    <ConfirmationNotice
                        tone={deactivating ? 'danger' : 'info'}
                        title="What happens next"
                        items={
                            deactivating
                                ? [
                                      'All active sessions of this identity are signed out and new sign-ins are blocked.',
                                      'Owned companies, memberships and history are kept.',
                                      'The last active Super Admin cannot be deactivated.',
                                  ]
                                : [
                                      'The identity can sign in again with its existing memberships and roles.',
                                  ]
                        }
                        testId="confirmation-consequences"
                    />
                </ConfirmationDialog>
            </PageShell>
        </>
    );
}
