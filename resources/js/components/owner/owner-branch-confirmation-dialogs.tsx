import { Building2, Landmark, Users } from 'lucide-react';
import { ChangeComparisonTable } from '@/components/form-confirmation/change-comparison-table';
import { ConfirmationBadge } from '@/components/form-confirmation/confirmation-badges';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationEditRemark,
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationSection,
    ConfirmationStatusChange,
} from '@/components/form-confirmation/confirmation-layout';
import type { ConfirmationInfoItem } from '@/components/form-confirmation/confirmation-layout';
import type { ChangeReview } from '@/components/form-confirmation/types';
import {
    errorMessages,
    useConfirmationVisit,
} from '@/components/form-confirmation/use-confirmation-visit';

export type OwnerBranchMemberAccess = {
    key: string;
    name: string;
    roles: string[];
};

function BranchIdentitySection({ items }: { items: ConfirmationInfoItem[] }) {
    return (
        <ConfirmationSection title="Branch" icon={Building2} tone="business">
            <ConfirmationInfoGrid columns={3} items={items} />
        </ConfirmationSection>
    );
}

export type OwnerBranchCreateReview = {
    branch: ConfirmationInfoItem[];
    gst: ConfirmationInfoItem[];
    capacity: {
        branchLimit: number;
        availableAfterCreate: number;
    } | null;
    assignments: OwnerBranchMemberAccess[];
};

/** Owner Panel branch create review: identity, GST, capacity impact and initial member roles. */
export function OwnerBranchCreateConfirmationDialog({
    open,
    onOpenChange,
    review,
    processing,
    errors,
    onConfirm,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    review: OwnerBranchCreateReview;
    processing: boolean;
    errors: string[];
    onConfirm: () => void;
}) {
    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={onOpenChange}
            tone="create"
            size="large"
            title="Confirm New Branch"
            description="Review the branch before creating it. Back to Edit keeps every entered value."
            processing={processing}
            error={
                errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The branch"
                        errors={errors}
                    />
                ) : undefined
            }
            onConfirm={onConfirm}
        >
            <div className="grid gap-3 lg:grid-cols-2">
                <BranchIdentitySection items={review.branch} />
                <ConfirmationSection title="GST" icon={Landmark}>
                    <ConfirmationInfoGrid columns={2} items={review.gst} />
                </ConfirmationSection>
            </div>
            <ConfirmationSection
                title={`Member assignments (${review.assignments.length})`}
                icon={Users}
            >
                {review.assignments.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No members assigned now. Owner access is automatic;
                        members can be assigned later.
                    </p>
                ) : (
                    <MemberRoleList members={review.assignments} />
                )}
            </ConfirmationSection>
            <ConfirmationNotice
                tone="info"
                title="What happens next"
                items={[
                    ...(review.capacity
                        ? [
                              `Uses one branch slot: ${review.capacity.availableAfterCreate} of ${review.capacity.branchLimit} will remain available.`,
                          ]
                        : []),
                    ...(review.assignments.length > 0
                        ? [
                              'Assigned members can enter this branch with the permissions of their selected roles.',
                          ]
                        : []),
                    'The branch becomes available in branch selection immediately.',
                ]}
                testId="confirmation-consequences"
            />
        </ConfirmationDialog>
    );
}

function MemberRoleList({ members }: { members: OwnerBranchMemberAccess[] }) {
    return (
        <ul
            className="max-h-32 space-y-1 overflow-y-auto text-sm"
            data-testid="branch-affected-users"
        >
            {members.map((member) => (
                <li key={member.key} className="flex justify-between gap-3">
                    <span className="font-medium">{member.name}</span>
                    <span className="text-muted-foreground">
                        {member.roles.join(', ') || 'Branch member'}
                    </span>
                </li>
            ))}
        </ul>
    );
}

/** Owner Panel branch edit review: identity, changed fields and the edit remark. */
export function OwnerBranchEditConfirmationDialog({
    open,
    onOpenChange,
    branch,
    changes,
    remark,
    processing,
    errors,
    onConfirm,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    branch: ConfirmationInfoItem[];
    changes: ChangeReview[];
    remark: string;
    processing: boolean;
    errors: string[];
    onConfirm: () => void;
}) {
    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={onOpenChange}
            tone="update"
            size="large"
            title="Confirm Branch Update"
            description="Review the changed branch details before updating."
            processing={processing}
            error={
                errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The branch"
                        errors={errors}
                    />
                ) : undefined
            }
            onConfirm={onConfirm}
        >
            <BranchIdentitySection items={branch} />
            {changes.length > 0 ? (
                <ChangeComparisonTable changes={changes} />
            ) : (
                <p className="text-sm text-muted-foreground">
                    No field changes detected.
                </p>
            )}
            <ConfirmationEditRemark remark={remark} />
        </ConfirmationDialog>
    );
}

/** Owner Panel branch soft deactivation with affected members and a mandatory remark. */
export function OwnerBranchDeactivateDialog({
    open,
    onOpenChange,
    url,
    branch,
    affectedMembers,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    url: string;
    branch: ConfirmationInfoItem[];
    affectedMembers: OwnerBranchMemberAccess[];
}) {
    const visit = useConfirmationVisit();
    const otherErrors = errorMessages(visit.errors, ['remark']);

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={(next) => {
                visit.clearErrors();
                onOpenChange(next);
            }}
            tone="cancel"
            size="medium"
            title="Deactivate Branch"
            confirmLabel="Confirm Deactivation"
            processing={visit.processing}
            error={
                otherErrors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The branch"
                        errors={otherErrors}
                        outcome="deactivated"
                        hint={null}
                    />
                ) : undefined
            }
            reason={{
                label: 'Remark',
                placeholder: 'Why is this branch being deactivated?',
                error: visit.errors.remark,
            }}
            onConfirm={(remark) =>
                visit.submit(
                    'post',
                    url,
                    { remark: remark ?? '' },
                    { onSuccess: () => onOpenChange(false) },
                )
            }
        >
            <BranchIdentitySection items={branch} />
            <ConfirmationStatusChange
                current={
                    <ConfirmationBadge tone="success">Active</ConfirmationBadge>
                }
                next={
                    <ConfirmationBadge tone="danger">
                        Deactivated
                    </ConfirmationBadge>
                }
            />
            <ConfirmationSection
                title={`Affected users (${affectedMembers.length})`}
                icon={Users}
                tone="warning"
            >
                {affectedMembers.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No explicit branch assignments or roles. Owner access is
                        automatic.
                    </p>
                ) : (
                    <MemberRoleList members={affectedMembers} />
                )}
            </ConfirmationSection>
            <ConfirmationNotice
                tone="danger"
                title="What happens next"
                items={[
                    'The branch leaves active branch selection. Members can no longer enter it.',
                    'The Company Owner can still enter the branch to complete, cancel, or delete leftover work.',
                    'New bilties and other new transactions cannot be created while the branch is deactivated.',
                    'Unresolved operational work must be completed or cancelled before deactivation.',
                    'Branch records, assignments and audit history are kept.',
                    'The last active branch of a company cannot be deactivated.',
                ]}
                testId="confirmation-consequences"
            />
        </ConfirmationDialog>
    );
}

/** Owner Panel branch reactivation with a mandatory remark. */
export function OwnerBranchReactivateDialog({
    open,
    onOpenChange,
    url,
    branch,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    url: string;
    branch: ConfirmationInfoItem[];
}) {
    const visit = useConfirmationVisit();
    const otherErrors = errorMessages(visit.errors, ['remark']);

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={(next) => {
                visit.clearErrors();
                onOpenChange(next);
            }}
            tone="status"
            size="medium"
            title="Reactivate Branch"
            confirmLabel="Confirm Reactivation"
            processing={visit.processing}
            error={
                otherErrors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The branch"
                        errors={otherErrors}
                        outcome="reactivated"
                        hint={null}
                    />
                ) : undefined
            }
            reason={{
                label: 'Remark',
                placeholder: 'Why is this branch being reactivated?',
                error: visit.errors.remark,
            }}
            onConfirm={(remark) =>
                visit.submit(
                    'post',
                    url,
                    { remark: remark ?? '' },
                    { onSuccess: () => onOpenChange(false) },
                )
            }
        >
            <BranchIdentitySection items={branch} />
            <ConfirmationStatusChange
                current={
                    <ConfirmationBadge tone="danger">
                        Deactivated
                    </ConfirmationBadge>
                }
                next={
                    <ConfirmationBadge tone="success">Active</ConfirmationBadge>
                }
            />
            <ConfirmationNotice
                tone="info"
                title="What happens next"
                items={[
                    'The branch returns to active branch selection if subscription capacity allows.',
                    'New operational transactions can be created again.',
                    'Historical records and audit history stay unchanged.',
                ]}
            />
        </ConfirmationDialog>
    );
}
