import { FileText } from 'lucide-react';
import { ConfirmationBadge } from '@/components/form-confirmation/confirmation-badges';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationSummaryCards,
    type ConfirmationSummaryItem,
} from '@/components/form-confirmation/confirmation-financials';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationRoute,
    ConfirmationSection,
    ConfirmationStatusChange,
} from '@/components/form-confirmation/confirmation-layout';
import { formatDisplayDate } from '@/lib/dates';

export type PartloadBiltyAction = 'cancel' | 'delete';

/** Identification of the Bilty being cancelled or deleted; `netAmount` is null when freight is hidden. */
export type PartloadBiltyActionTarget = {
    biltyNumber: string;
    biltyDate: string | null;
    statusLabel: string;
    paymentTermLabel: string | null;
    from: string | null;
    to: string | null;
    consignor: string | null;
    consignee: string | null;
    billingCustomer: string | null;
    units: number | null;
    chargedWeightKg: string | null;
    netAmount: string | number | null;
};

type Props = {
    action: PartloadBiltyAction;
    target: PartloadBiltyActionTarget | null;
    onOpenChange: (open: boolean) => void;
    processing: boolean;
    errors: string[];
    onConfirm: (remark: string) => void;
};

const CONSEQUENCES: Record<PartloadBiltyAction, string[]> = {
    cancel: [
        'The Bilty stays in the Register as Cancelled and can no longer be loaded, delivered or invoiced.',
        'For a Paid Bilty, the booking collection posted to accounts is reversed.',
    ],
    delete: [
        'The Bilty is removed from the Booking Register; the audit trail keeps the record and remark.',
        'Deletion is refused once the Bilty is loaded, delivered or invoiced.',
        'For a Paid Bilty, the booking collection posted to accounts is reversed.',
    ],
};

/** Partload Bilty cancellation / deletion confirmation with a mandatory remark (Rules §49). */
export function PartloadBiltyActionDialog({
    action,
    target,
    onOpenChange,
    processing,
    errors,
    onConfirm,
}: Props) {
    if (target === null) {
        return null;
    }
    const isCancel = action === 'cancel';
    const amounts: ConfirmationSummaryItem[] = [
        { label: 'Units', value: target.units, format: 'quantity' },
        {
            label: 'Charged Weight',
            value: target.chargedWeightKg,
            format: 'weightKg',
        },
    ];
    if (target.netAmount !== null) {
        amounts.push({
            label: 'Bilty Amount',
            value: target.netAmount,
            role: 'deduction',
        });
    }

    return (
        <ConfirmationDialog
            open
            onOpenChange={onOpenChange}
            tone={isCancel ? 'cancel' : 'delete'}
            size="large"
            title={`${isCancel ? 'Cancel' : 'Delete'} Partload Bilty ${target.biltyNumber}`}
            description={
                isCancel
                    ? 'Cancellation cannot be undone.'
                    : 'Deletion cannot be undone.'
            }
            processing={processing}
            error={
                errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Partload Bilty"
                        outcome={isCancel ? 'cancelled' : 'deleted'}
                        errors={errors}
                        hint={null}
                    />
                ) : undefined
            }
            reason={{
                label: isCancel ? 'Cancellation Remark' : 'Delete Remark',
                placeholder: isCancel
                    ? 'Why is this Bilty being cancelled?'
                    : 'Why is this Bilty being deleted? (min 3 characters)',
            }}
            onConfirm={(remark) => onConfirm(remark ?? '')}
        >
            <ConfirmationSection
                title="Partload Bilty"
                icon={FileText}
                tone="destructive"
                aside={
                    target.paymentTermLabel ? (
                        <ConfirmationBadge tone="neutral">
                            {target.paymentTermLabel}
                        </ConfirmationBadge>
                    ) : null
                }
            >
                <ConfirmationInfoGrid
                    columns={3}
                    items={[
                        { label: 'Bilty No.', value: target.biltyNumber },
                        {
                            label: 'Bilty Date',
                            value: formatDisplayDate(target.biltyDate),
                        },
                        {
                            label: 'Billing Customer',
                            value: target.billingCustomer ?? '',
                        },
                        { label: 'Consignor', value: target.consignor ?? '' },
                        { label: 'Consignee', value: target.consignee ?? '' },
                    ]}
                />
                <ConfirmationRoute
                    from={target.from ?? ''}
                    to={target.to ?? ''}
                />
                {isCancel ? (
                    <ConfirmationStatusChange
                        current={
                            <ConfirmationBadge tone="neutral">
                                {target.statusLabel}
                            </ConfirmationBadge>
                        }
                        next={
                            <ConfirmationBadge tone="danger">
                                Cancelled
                            </ConfirmationBadge>
                        }
                    />
                ) : null}
                <ConfirmationSummaryCards items={amounts} />
            </ConfirmationSection>
            <ConfirmationNotice
                tone="danger"
                title="Consequences"
                items={CONSEQUENCES[action]}
                testId="confirmation-consequences"
            />
        </ConfirmationDialog>
    );
}
