import { ShieldCheck, UserRound } from 'lucide-react';
import { ConfirmationBadge } from '@/components/form-confirmation/confirmation-badges';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationSection,
} from '@/components/form-confirmation/confirmation-layout';

export type InternalUserReview = {
    name: string;
    email: string;
    roleName: string;
    isSuperAdmin: boolean;
};

/** Internal team identity create (Rules §49 access grant: identity, role, Super Admin warning). */
export function InternalUserConfirmationDialog({
    open,
    onOpenChange,
    user,
    processing,
    errors,
    onConfirm,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    user: InternalUserReview;
    processing: boolean;
    errors: string[];
    onConfirm: () => void;
}) {
    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={onOpenChange}
            tone="create"
            size="compact"
            title="Confirm Internal User"
            description="Creates an internal team identity that signs in with the email and password entered."
            confirmLabel="Create User"
            processing={processing}
            error={
                errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The user"
                        errors={errors}
                    />
                ) : undefined
            }
            onConfirm={onConfirm}
        >
            <ConfirmationSection
                title="Identity"
                icon={UserRound}
                tone="business"
            >
                <ConfirmationInfoGrid
                    columns={1}
                    items={[
                        { label: 'Name', value: user.name },
                        { label: 'Email', value: user.email },
                    ]}
                />
            </ConfirmationSection>
            <ConfirmationSection
                title="Access"
                icon={ShieldCheck}
                aside={
                    <ConfirmationBadge
                        tone={user.isSuperAdmin ? 'danger' : 'neutral'}
                        testId="internal-user-super-admin"
                    >
                        {user.isSuperAdmin ? 'Super Admin' : 'Standard'}
                    </ConfirmationBadge>
                }
            >
                <ConfirmationInfoGrid
                    columns={1}
                    items={[{ label: 'Internal Role', value: user.roleName }]}
                />
            </ConfirmationSection>
            {user.isSuperAdmin ? (
                <ConfirmationNotice
                    tone="danger"
                    title="Super Admin access"
                    items={[
                        'Super Admin is a protected system role with complete Internal administrative access.',
                    ]}
                />
            ) : null}
        </ConfirmationDialog>
    );
}
