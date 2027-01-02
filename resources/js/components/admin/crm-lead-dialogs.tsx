import { UserRound } from 'lucide-react';
import { useEffect, useState } from 'react';
import { ConfirmationBadge } from '@/components/form-confirmation/confirmation-badges';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationSection,
    ConfirmationStatusChange,
} from '@/components/form-confirmation/confirmation-layout';
import type { ConfirmationInfoItem } from '@/components/form-confirmation/confirmation-layout';
import {
    errorMessages,
    useConfirmationVisit,
} from '@/components/form-confirmation/use-confirmation-visit';
import { MasterAuditRemarkDialog } from '@/components/masters/master-audit-remark-dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

const CLOSED_STATUSES = ['lost', 'disqualified'];

const selectClass =
    'flex h-8 w-full rounded-md border border-input bg-transparent px-2.5 text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

const textareaClass =
    'min-h-14 w-full rounded-md border border-input bg-transparent px-2.5 py-1.5 text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

type AssignableUser = { id: number; name: string; email: string };

export function leadStatusLabel(status: string): string {
    return status
        .split('_')
        .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
        .join(' ');
}

function LeadSection({ lead }: { lead: ConfirmationInfoItem[] }) {
    return (
        <ConfirmationSection title="Lead" icon={UserRound} tone="business">
            <ConfirmationInfoGrid columns={3} items={lead} />
        </ConfirmationSection>
    );
}

type DialogBaseProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    url: string;
    lead: ConfirmationInfoItem[];
};

function useLeadVisit(onOpenChange: (open: boolean) => void) {
    const visit = useConfirmationVisit();

    return {
        visit,
        handleOpenChange: (next: boolean) => {
            visit.clearErrors();
            onOpenChange(next);
        },
        close: () => onOpenChange(false),
    };
}

/** Internal note entry on a CRM lead; the note is the dialog's mandatory text. */
export function LeadNoteDialog({
    open,
    onOpenChange,
    url,
    lead,
}: DialogBaseProps) {
    const { visit, handleOpenChange, close } = useLeadVisit(onOpenChange);
    const otherErrors = errorMessages(visit.errors, ['body']);

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={handleOpenChange}
            tone="create"
            size="compact"
            title="Add Lead Note"
            description="Notes appear in the lead's activity timeline."
            confirmLabel="Confirm & Add Note"
            dismissLabel="Cancel"
            processing={visit.processing}
            error={
                otherErrors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The note"
                        errors={otherErrors}
                        hint={null}
                    />
                ) : undefined
            }
            reason={{
                label: 'Note',
                placeholder: 'What did you learn or agree with the prospect?',
                error: visit.errors.body,
            }}
            onConfirm={(body) =>
                visit.submit(
                    'post',
                    url,
                    { body: body ?? '' },
                    { onSuccess: close },
                )
            }
        >
            <LeadSection lead={lead} />
        </ConfirmationDialog>
    );
}

/** CRM lead status change; Lost / Disqualified close the lead and need a remark. */
export function LeadStatusDialog({
    open,
    onOpenChange,
    url,
    lead,
    currentStatus,
    allowedTransitions,
}: DialogBaseProps & {
    currentStatus: string;
    allowedTransitions: string[];
}) {
    const { visit, handleOpenChange, close } = useLeadVisit(onOpenChange);
    const [nextStatus, setNextStatus] = useState(allowedTransitions[0] ?? '');
    const [remark, setRemark] = useState('');
    const selectedStatus = allowedTransitions.includes(nextStatus)
        ? nextStatus
        : (allowedTransitions[0] ?? '');
    const closing = CLOSED_STATUSES.includes(selectedStatus);
    const errors = errorMessages(visit.errors);

    useEffect(() => {
        if (!open) {
            return;
        }
        setNextStatus(allowedTransitions[0] ?? '');
        setRemark('');
    }, [open, allowedTransitions]);

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={handleOpenChange}
            tone={closing ? 'cancel' : 'status'}
            size="compact"
            title="Change Lead Status"
            confirmLabel="Confirm Status Change"
            processing={visit.processing}
            confirmDisabled={
                selectedStatus === '' || (closing && remark.trim() === '')
            }
            error={
                errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The status"
                        errors={errors}
                        outcome="changed"
                    />
                ) : undefined
            }
            onConfirm={() =>
                visit.submit(
                    'post',
                    url,
                    { status: selectedStatus, remark },
                    { onSuccess: close },
                )
            }
        >
            <LeadSection lead={lead} />
            <div className="grid gap-2.5 sm:grid-cols-2">
                <div className="space-y-1">
                    <Label htmlFor="lead-status-dialog" className="text-xs">
                        New status
                    </Label>
                    <select
                        id="lead-status-dialog"
                        className={selectClass}
                        value={selectedStatus}
                        onChange={(event) => setNextStatus(event.target.value)}
                    >
                        {allowedTransitions.map((status) => (
                            <option key={status} value={status}>
                                {leadStatusLabel(status)}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="space-y-1">
                    <Label
                        htmlFor="lead-status-remark-dialog"
                        className="text-xs"
                    >
                        Remark
                    </Label>
                    <Input
                        id="lead-status-remark-dialog"
                        className="h-8 text-xs"
                        placeholder="Required for Disqualified/Lost"
                        value={remark}
                        onChange={(event) => setRemark(event.target.value)}
                    />
                </div>
            </div>
            <ConfirmationStatusChange
                current={
                    <ConfirmationBadge tone="neutral">
                        {leadStatusLabel(currentStatus)}
                    </ConfirmationBadge>
                }
                next={
                    <ConfirmationBadge tone={closing ? 'danger' : 'info'}>
                        {leadStatusLabel(selectedStatus)}
                    </ConfirmationBadge>
                }
            />
            {closing ? (
                <ConfirmationNotice
                    tone={remark.trim() === '' ? 'danger' : 'warning'}
                    title="What happens next"
                    items={[
                        'The lead leaves the active sales pipeline.',
                        ...(remark.trim() === ''
                            ? [
                                  'A remark is required for this status. Enter one to continue.',
                              ]
                            : []),
                    ]}
                    testId="confirmation-consequences"
                />
            ) : null}
        </ConfirmationDialog>
    );
}

/** Assign or reassign a CRM lead with a mandatory handover remark. */
export function LeadAssignDialog({
    open,
    onOpenChange,
    url,
    lead,
    assignableUsers,
    currentAssigneeId,
}: DialogBaseProps & {
    assignableUsers: AssignableUser[];
    currentAssigneeId: number | null;
}) {
    const { visit, handleOpenChange, close } = useLeadVisit(onOpenChange);
    const [assigneeId, setAssigneeId] = useState(
        currentAssigneeId !== null ? String(currentAssigneeId) : '',
    );
    const otherErrors = errorMessages(visit.errors, ['remark']);

    useEffect(() => {
        if (!open) {
            return;
        }
        setAssigneeId(
            currentAssigneeId !== null ? String(currentAssigneeId) : '',
        );
    }, [open, currentAssigneeId]);

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={handleOpenChange}
            tone="update"
            size="compact"
            title="Assign Lead"
            description="Route ownership with a mandatory remark."
            confirmLabel="Confirm Assignment"
            dismissLabel="Cancel"
            processing={visit.processing}
            confirmDisabled={assigneeId === ''}
            error={
                otherErrors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The assignment"
                        errors={otherErrors}
                        outcome="saved"
                        hint={null}
                    />
                ) : undefined
            }
            reason={{
                label: 'Assignment remark',
                placeholder: 'Mandatory handover remark',
                error: visit.errors.remark,
            }}
            onConfirm={(remark) =>
                visit.submit(
                    'post',
                    url,
                    {
                        assigned_to_user_id: Number(assigneeId),
                        remark: remark ?? '',
                    },
                    { onSuccess: close },
                )
            }
        >
            <LeadSection lead={lead} />
            <div className="space-y-1">
                <Label htmlFor="lead-assign-dialog" className="text-xs">
                    Assignee
                </Label>
                <select
                    id="lead-assign-dialog"
                    className={selectClass}
                    value={assigneeId}
                    onChange={(event) => setAssigneeId(event.target.value)}
                    required
                >
                    <option value="" disabled>
                        Select internal user
                    </option>
                    {assignableUsers.map((user) => (
                        <option key={user.id} value={user.id}>
                            {user.name} ({user.email})
                        </option>
                    ))}
                </select>
            </div>
        </ConfirmationDialog>
    );
}

/** Schedule the next CRM follow-up. */
export function LeadFollowUpDialog({
    open,
    onOpenChange,
    url,
    lead,
    assignableUsers,
    currentAssigneeId,
    canChooseAssignee,
}: DialogBaseProps & {
    assignableUsers: AssignableUser[];
    currentAssigneeId: number | null;
    canChooseAssignee: boolean;
}) {
    const { visit, handleOpenChange, close } = useLeadVisit(onOpenChange);
    const [dueAt, setDueAt] = useState('');
    const [assigneeId, setAssigneeId] = useState(
        currentAssigneeId !== null ? String(currentAssigneeId) : '',
    );
    const [notes, setNotes] = useState('');
    const errors = errorMessages(visit.errors);

    useEffect(() => {
        if (!open) {
            return;
        }
        setDueAt('');
        setAssigneeId(
            currentAssigneeId !== null ? String(currentAssigneeId) : '',
        );
        setNotes('');
    }, [open, currentAssigneeId]);

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={handleOpenChange}
            tone="create"
            size="compact"
            title="Schedule Follow-up"
            description="Schedule the next touchpoint."
            confirmLabel="Schedule Follow-up"
            dismissLabel="Cancel"
            processing={visit.processing}
            confirmDisabled={dueAt.trim() === ''}
            error={
                errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The follow-up"
                        errors={errors}
                        hint={null}
                    />
                ) : undefined
            }
            onConfirm={() =>
                visit.submit(
                    'post',
                    url,
                    {
                        due_at: dueAt,
                        notes,
                        ...(canChooseAssignee && assigneeId !== ''
                            ? { assigned_to_user_id: Number(assigneeId) }
                            : {}),
                    },
                    { onSuccess: close },
                )
            }
        >
            <LeadSection lead={lead} />
            <div className="space-y-2.5">
                <div className="space-y-1">
                    <Label htmlFor="lead-follow-up-due" className="text-xs">
                        Due at
                    </Label>
                    <Input
                        id="lead-follow-up-due"
                        type="datetime-local"
                        className="h-8 text-xs"
                        value={dueAt}
                        onChange={(event) => setDueAt(event.target.value)}
                        required
                    />
                </div>
                {canChooseAssignee ? (
                    <div className="space-y-1">
                        <Label
                            htmlFor="lead-follow-up-assignee"
                            className="text-xs"
                        >
                            Assignee
                        </Label>
                        <select
                            id="lead-follow-up-assignee"
                            className={selectClass}
                            value={assigneeId}
                            onChange={(event) =>
                                setAssigneeId(event.target.value)
                            }
                        >
                            <option value="">Lead assignee / me</option>
                            {assignableUsers.map((user) => (
                                <option key={user.id} value={user.id}>
                                    {user.name}
                                </option>
                            ))}
                        </select>
                    </div>
                ) : null}
                <div className="space-y-1">
                    <Label htmlFor="lead-follow-up-notes" className="text-xs">
                        Notes
                    </Label>
                    <textarea
                        id="lead-follow-up-notes"
                        rows={2}
                        className={textareaClass}
                        value={notes}
                        onChange={(event) => setNotes(event.target.value)}
                    />
                </div>
            </div>
        </ConfirmationDialog>
    );
}

/** Sends or resends the onboarding invitation e-mail of a CRM lead (external, cannot be recalled). */
export function LeadInviteSendDialog({
    open,
    onOpenChange,
    url,
    lead,
    recipient,
    resend,
}: DialogBaseProps & { recipient: string; resend: boolean }) {
    const { visit, handleOpenChange, close } = useLeadVisit(onOpenChange);
    const errors = errorMessages(visit.errors);

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={handleOpenChange}
            tone={resend ? 'update' : 'create'}
            size="compact"
            title={
                resend
                    ? 'Resend Onboarding Invitation'
                    : 'Send Onboarding Invitation'
            }
            description={recipient}
            confirmLabel={resend ? 'Resend Invitation' : 'Send Invitation'}
            processing={visit.processing}
            error={
                errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The invitation"
                        errors={errors}
                        outcome="sent"
                        hint={null}
                    />
                ) : undefined
            }
            onConfirm={() =>
                visit.submit('post', url, {}, { onSuccess: close })
            }
        >
            <LeadSection lead={lead} />
            <ConfirmationNotice
                tone="info"
                title="What happens next"
                items={[
                    `An onboarding e-mail is sent to ${recipient}; a sent e-mail cannot be recalled.`,
                    'The prospect uses the invitation link to set up their TruckBill company.',
                ]}
                testId="confirmation-consequences"
            />
        </ConfirmationDialog>
    );
}

/** Revokes the pending onboarding invitation of a CRM lead. */
export function LeadInviteRevokeDialog({
    open,
    onOpenChange,
    url,
    lead,
    recipient,
}: DialogBaseProps & { recipient: string }) {
    const { visit, handleOpenChange, close } = useLeadVisit(onOpenChange);
    const otherErrors = errorMessages(visit.errors, ['remark']);

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={handleOpenChange}
            tone="cancel"
            size="compact"
            title="Revoke Onboarding Invitation"
            description={recipient}
            confirmLabel="Confirm Revocation"
            processing={visit.processing}
            error={
                otherErrors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The invitation"
                        errors={otherErrors}
                        outcome="revoked"
                        hint={null}
                    />
                ) : undefined
            }
            reason={{
                label: 'Revoke Remark',
                placeholder: 'Reason for revoking this invitation',
                error: visit.errors.remark,
            }}
            onConfirm={(remark) =>
                visit.submit(
                    'post',
                    url,
                    { remark: remark ?? '' },
                    { onSuccess: close },
                )
            }
        >
            <LeadSection lead={lead} />
            <ConfirmationNotice
                tone="danger"
                title="What happens next"
                items={[
                    'The invitation link stops working; the recipient can no longer complete onboarding with it.',
                ]}
                testId="confirmation-consequences"
            />
        </ConfirmationDialog>
    );
}

/** Soft delete of a CRM lead with a mandatory audit remark. */
export function LeadDeleteDialog({
    open,
    onOpenChange,
    url,
    lead,
    contactName,
}: DialogBaseProps & { contactName: string }) {
    const { visit, handleOpenChange, close } = useLeadVisit(onOpenChange);

    return (
        <MasterAuditRemarkDialog
            open={open}
            onOpenChange={handleOpenChange}
            title="Delete Lead"
            description={contactName}
            record={{ subject: 'The lead', details: lead }}
            consequences={[
                'The lead is soft-deleted and leaves the CRM lead list.',
                'Its notes, follow-ups and audit history are kept.',
            ]}
            processing={visit.processing}
            errorMessage={visit.errors.remark}
            errors={errorMessages(visit.errors, ['remark'])}
            onConfirm={(remark) =>
                visit.submit('delete', url, { remark }, { onSuccess: close })
            }
        />
    );
}
