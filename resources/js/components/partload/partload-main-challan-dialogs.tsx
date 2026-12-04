import { FileText } from 'lucide-react';
import { ChangeComparisonTable } from '@/components/form-confirmation/change-comparison-table';
import { ConfirmationBadge } from '@/components/form-confirmation/confirmation-badges';
import { ConfirmationDataTable } from '@/components/form-confirmation/confirmation-data-table';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationSummaryCards,
    FinancialValue,
} from '@/components/form-confirmation/confirmation-financials';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationRoute,
    ConfirmationSection,
    ConfirmationStatusChange,
} from '@/components/form-confirmation/confirmation-layout';
import type { ChangeReview } from '@/components/form-confirmation/types';
import {
    ChallanHeaderSections,
    type ChallanHeaderReview,
} from '@/components/partload/partload-challan-dialogs';
import {
    ChallanSettlementSection,
    challanSettlementSummary,
    type ChallanSettlementReview,
} from '@/components/partload/partload-challan-settlement';
import { formatDisplayDate } from '@/lib/dates';
import { formatKgAsMt, formatQuantity } from '@/lib/display-format';

/** One Draft Challan consolidated on the Main Challan; weight is canonical KG. */
export type MainChallanChallanReview = {
    id: string;
    challanNumber: string;
    challanDate: string | null;
    from: string | null;
    to: string | null;
    vehicle: string | null;
    packages: string;
    weightKg: string;
    toPay: string | null;
    paid: string | null;
};

export type PartloadMainChallanFormReview = ChallanHeaderReview & {
    mode: 'create' | 'edit';
    dispatch: boolean;
    challans: MainChallanChallanReview[];
    settlement: ChallanSettlementReview;
    changes: ChangeReview[];
};

type SubmitProps = {
    onOpenChange: (open: boolean) => void;
    processing: boolean;
    errors: string[];
};

const DISPATCH_CONSEQUENCES = [
    'Every consolidated Challan is dispatched and its Bilties move into transit.',
    'When Accounting is active, the Main Challan settlement is posted to accounts.',
    'A dispatched Main Challan can no longer be edited or cancelled.',
];

function sum(
    rows: MainChallanChallanReview[],
    pick: (row: MainChallanChallanReview) => string | null,
) {
    return rows.reduce((total, row) => total + Number(pick(row) || 0), 0);
}

/** Consolidated Challans with units, weight (MT), To Pay and Paid freight. */
export function MainChallanChallanTable({
    challans,
}: {
    challans: MainChallanChallanReview[];
}) {
    return (
        <ConfirmationDataTable
            caption="Consolidated Challans"
            testId="main-challan-challans-review"
            rows={challans}
            rowKey={(row) => row.id}
            pageSize={6}
            columns={[
                {
                    key: 'challan',
                    header: 'Challan',
                    render: (row) => (
                        <>
                            <span className="font-medium">
                                {row.challanNumber}
                            </span>
                            <span className="block text-xs text-muted-foreground">
                                {formatDisplayDate(row.challanDate)}
                            </span>
                        </>
                    ),
                },
                {
                    key: 'route',
                    header: 'Route',
                    render: (row) => `${row.from ?? '—'} → ${row.to ?? '—'}`,
                },
                {
                    key: 'packages',
                    header: 'Units',
                    align: 'right',
                    render: (row) => formatQuantity(row.packages),
                },
                {
                    key: 'weight',
                    header: 'Weight',
                    align: 'right',
                    render: (row) => formatKgAsMt(row.weightKg),
                },
                {
                    key: 'toPay',
                    header: 'To Pay',
                    align: 'right',
                    render: (row) => (
                        <FinancialValue value={row.toPay} role="outstanding" />
                    ),
                },
                {
                    key: 'paid',
                    header: 'Paid',
                    align: 'right',
                    render: (row) => (
                        <FinancialValue value={row.paid} role="payment" />
                    ),
                },
            ]}
            footer={
                <tr>
                    <td className="px-2.5 py-1.5" colSpan={2}>
                        {challans.length} Challan
                        {challans.length === 1 ? '' : 's'}
                    </td>
                    <td className="px-2.5 py-1.5 text-right tabular-nums">
                        {formatQuantity(sum(challans, (row) => row.packages))}
                    </td>
                    <td className="px-2.5 py-1.5 text-right tabular-nums">
                        {formatKgAsMt(sum(challans, (row) => row.weightKg))}
                    </td>
                    <td className="px-2.5 py-1.5 text-right">
                        <FinancialValue
                            value={
                                challans.length > 0 &&
                                challans.every((row) => row.toPay === null)
                                    ? null
                                    : sum(challans, (row) => row.toPay)
                            }
                            role="outstanding"
                        />
                    </td>
                    <td className="px-2.5 py-1.5 text-right">
                        <FinancialValue
                            value={
                                challans.length > 0 &&
                                challans.every((row) => row.paid === null)
                                    ? null
                                    : sum(challans, (row) => row.paid)
                            }
                            role="payment"
                        />
                    </td>
                </tr>
            }
        />
    );
}

/** Main Challan create / update (optionally with dispatch) confirmation. */
export function PartloadMainChallanConfirmationDialog({
    open,
    review,
    onConfirm,
    ...submit
}: SubmitProps & {
    open: boolean;
    review: PartloadMainChallanFormReview | null;
    onConfirm: () => void;
}) {
    if (review === null) {
        return null;
    }
    const isEdit = review.mode === 'edit';
    const verb = isEdit ? 'Update' : 'Create';

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={submit.onOpenChange}
            tone={isEdit ? 'update' : 'create'}
            size={isEdit ? 'large' : 'xl'}
            title={
                review.dispatch
                    ? `Confirm Main Challan ${verb} & Dispatch`
                    : `Confirm Main Challan ${verb}`
            }
            description="Back to Edit keeps every entered value and selected Challan."
            confirmLabel={
                review.dispatch ? `Confirm, ${verb} & Dispatch` : undefined
            }
            processing={submit.processing}
            error={
                submit.errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Main Challan"
                        errors={submit.errors}
                    />
                ) : undefined
            }
            onConfirm={onConfirm}
        >
            <ChallanHeaderSections
                header={review}
                documentLabel="Main Challan"
                status={
                    <ConfirmationBadge
                        tone={review.dispatch ? 'success' : 'neutral'}
                        testId="challan-target-status"
                    >
                        {review.dispatch
                            ? 'Saved as Dispatched'
                            : 'Saved as Draft'}
                    </ConfirmationBadge>
                }
            />
            {isEdit ? (
                review.changes.length > 0 ? (
                    <ChangeComparisonTable changes={review.changes} />
                ) : (
                    <p className="text-sm text-muted-foreground">
                        No field changes detected.
                    </p>
                )
            ) : (
                <div className="grid gap-3 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                    <ConfirmationSection title="Consolidated Challans">
                        <MainChallanChallanTable challans={review.challans} />
                    </ConfirmationSection>
                    <ChallanSettlementSection review={review.settlement} />
                </div>
            )}
            <ConfirmationSummaryCards
                testId="challan-summary"
                items={challanSettlementSummary(review.settlement)}
            />
            {review.dispatch ? (
                <ConfirmationNotice
                    tone="info"
                    title="Dispatch on save"
                    items={DISPATCH_CONSEQUENCES}
                />
            ) : null}
        </ConfirmationDialog>
    );
}

/** Draft → Dispatched status change for a saved Main Challan. */
export function PartloadMainChallanDispatchDialog({
    open,
    header,
    challans,
    settlement,
    onConfirm,
    ...submit
}: SubmitProps & {
    open: boolean;
    header: ChallanHeaderReview;
    challans: MainChallanChallanReview[];
    settlement: ChallanSettlementReview;
    onConfirm: () => void;
}) {
    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={submit.onOpenChange}
            tone="status"
            size="xl"
            title={`Dispatch Main Challan ${header.challanNumber}`}
            description="Dispatch moves every consolidated Challan into transit."
            confirmLabel="Confirm Dispatch"
            processing={submit.processing}
            error={
                submit.errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Main Challan"
                        outcome="dispatched"
                        errors={submit.errors}
                        hint={null}
                    />
                ) : undefined
            }
            onConfirm={onConfirm}
        >
            <ConfirmationStatusChange
                current={
                    <ConfirmationBadge tone="neutral">Draft</ConfirmationBadge>
                }
                next={
                    <ConfirmationBadge tone="success">
                        Dispatched
                    </ConfirmationBadge>
                }
                effectiveDate={formatDisplayDate(new Date())}
            />
            <ChallanHeaderSections
                header={header}
                documentLabel="Main Challan"
                status={null}
            />
            <div className="grid gap-3 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                <ConfirmationSection title="Consolidated Challans">
                    <MainChallanChallanTable challans={challans} />
                </ConfirmationSection>
                <ChallanSettlementSection review={settlement} />
            </div>
            <ConfirmationSummaryCards
                testId="challan-summary"
                items={challanSettlementSummary(settlement)}
            />
            <ConfirmationNotice
                tone="info"
                title="Consequences"
                items={DISPATCH_CONSEQUENCES}
                testId="confirmation-consequences"
            />
        </ConfirmationDialog>
    );
}

/** Cancellation of a Draft Main Challan; consolidated Challans are released. */
export function PartloadMainChallanCancelDialog({
    open,
    header,
    statusLabel,
    challanCount,
    total,
    onConfirm,
    ...submit
}: SubmitProps & {
    open: boolean;
    header: ChallanHeaderReview;
    statusLabel: string;
    challanCount: number;
    total: string | null;
    onConfirm: (remark: string) => void;
}) {
    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={submit.onOpenChange}
            tone="cancel"
            size="medium"
            title={`Cancel Main Challan ${header.challanNumber}`}
            description="Cancellation cannot be undone."
            processing={submit.processing}
            error={
                submit.errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Main Challan"
                        outcome="cancelled"
                        errors={submit.errors}
                        hint={null}
                    />
                ) : undefined
            }
            reason={{
                label: 'Cancellation Remark',
                placeholder: 'Why is this Main Challan being cancelled?',
            }}
            onConfirm={(remark) => onConfirm(remark ?? '')}
        >
            <ConfirmationSection
                title="Main Challan"
                icon={FileText}
                tone="destructive"
            >
                <ConfirmationInfoGrid
                    columns={3}
                    items={[
                        {
                            label: 'Main Challan No.',
                            value: header.challanNumber,
                        },
                        {
                            label: 'Date',
                            value: formatDisplayDate(header.challanDate),
                        },
                        { label: 'Vehicle', value: header.vehicle },
                    ]}
                />
                <ConfirmationRoute from={header.from} to={header.to} />
                <ConfirmationStatusChange
                    current={
                        <ConfirmationBadge tone="neutral">
                            {statusLabel}
                        </ConfirmationBadge>
                    }
                    next={
                        <ConfirmationBadge tone="danger">
                            Cancelled
                        </ConfirmationBadge>
                    }
                />
                <ConfirmationSummaryCards
                    items={[
                        {
                            label: 'Challans Released',
                            value: challanCount,
                            format: 'quantity',
                        },
                        {
                            label: 'Main Challan TOTAL',
                            value: total,
                            role: 'deduction',
                        },
                    ]}
                />
            </ConfirmationSection>
            <ConfirmationNotice
                tone="danger"
                title="Consequences"
                items={[
                    `${challanCount} Challan${challanCount === 1 ? ' is' : 's are'} released and can be consolidated again.`,
                    'The Main Challan stays in the register as Cancelled for audit.',
                    'Nothing was posted to accounts for this Draft, so no reversal is needed.',
                ]}
                testId="confirmation-consequences"
            />
        </ConfirmationDialog>
    );
}
