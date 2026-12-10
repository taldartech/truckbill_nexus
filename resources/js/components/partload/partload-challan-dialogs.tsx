import { FileText, PackageCheck, Truck } from 'lucide-react';
import type { ReactNode } from 'react';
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
    ChallanSettlementSection,
    challanSettlementSummary,
    type ChallanSettlementReview,
} from '@/components/partload/partload-challan-settlement';
import { freightTermLabel } from '@/components/partload/partload-freight-term';
import { formatDisplayDate } from '@/lib/dates';
import { formatKgAsMt, formatQuantity } from '@/lib/display-format';

/** One Bilty loaded on the Challan; weight is canonical KG. */
export type ChallanBiltyReview = {
    id: string;
    biltyNumber: string;
    customer: string | null;
    to: string | null;
    packages: string;
    weightKg: string;
    freight: string | null;
    term: string | null;
};

export type ChallanHeaderReview = {
    challanNumber: string;
    challanDate: string | null;
    from: string;
    to: string;
    vehicle: string;
    driver: string;
};

export type PartloadChallanFormReview = ChallanHeaderReview & {
    mode: 'create' | 'edit';
    dispatch: boolean;
    remark: string;
    bilties: ChallanBiltyReview[];
    settlement: ChallanSettlementReview;
    changes: ChangeReview[];
};

type SubmitProps = {
    onOpenChange: (open: boolean) => void;
    processing: boolean;
    errors: string[];
};

const BILTY_PAGE_SIZE = 6;

const DISPATCH_CONSEQUENCES = [
    'Loaded Bilties move to In Transit and leave the loading list; active Accounting posts the settlement.',
    'A dispatched Challan can no longer be edited; it can only be cancelled before Inward.',
];

function sum(
    rows: ChallanBiltyReview[],
    pick: (row: ChallanBiltyReview) => string | null,
) {
    return rows.reduce((total, row) => total + Number(pick(row) || 0), 0);
}

/** Loaded Bilties with packages, weight (MT), freight and To-Pay / Paid / TBB term. */
export function ChallanBiltyTable({
    bilties,
    testId = 'challan-bilties-review',
}: {
    bilties: ChallanBiltyReview[];
    testId?: string;
}) {
    return (
        <ConfirmationDataTable
            caption="Loaded Bilties"
            testId={testId}
            rows={bilties}
            rowKey={(row) => row.id}
            pageSize={BILTY_PAGE_SIZE}
            columns={[
                {
                    key: 'bilty',
                    header: 'Bilty',
                    render: (row) => (
                        <span className="font-medium whitespace-nowrap">
                            {row.biltyNumber}
                        </span>
                    ),
                },
                {
                    key: 'customer',
                    header: 'Customer',
                    render: (row) => (
                        <span
                            className="block max-w-32 truncate"
                            title={row.customer ?? undefined}
                        >
                            {row.customer ?? '—'}
                        </span>
                    ),
                },
                {
                    key: 'to',
                    header: 'To',
                    render: (row) => (
                        <span className="whitespace-nowrap">
                            {row.to ?? '—'}
                        </span>
                    ),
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
                    render: (row) => (
                        <span className="whitespace-nowrap">
                            {formatKgAsMt(row.weightKg)}
                        </span>
                    ),
                },
                {
                    key: 'term',
                    header: 'Term',
                    render: (row) => (
                        <span className="whitespace-nowrap">
                            {freightTermLabel(row.term)}
                        </span>
                    ),
                },
                {
                    key: 'freight',
                    header: 'Freight',
                    align: 'right',
                    render: (row) => (
                        <FinancialValue
                            value={row.freight}
                            role="customerFreight"
                        />
                    ),
                },
            ]}
            footer={
                <tr>
                    <td className="px-2.5 py-1.5" colSpan={3}>
                        {bilties.length} Bilt
                        {bilties.length === 1 ? 'y' : 'ies'}
                    </td>
                    <td className="px-2.5 py-1.5 text-right tabular-nums">
                        {formatQuantity(sum(bilties, (row) => row.packages))}
                    </td>
                    <td className="px-2.5 py-1.5 text-right whitespace-nowrap tabular-nums">
                        {formatKgAsMt(sum(bilties, (row) => row.weightKg))}
                    </td>
                    <td />
                    <td className="px-2.5 py-1.5 text-right whitespace-nowrap tabular-nums">
                        <FinancialValue
                            value={
                                bilties.length > 0 &&
                                bilties.every((row) => row.freight === null)
                                    ? null
                                    : sum(bilties, (row) => row.freight)
                            }
                            role="customerFreight"
                        />
                    </td>
                </tr>
            }
        />
    );
}

/** Document, vehicle and route panels shared by Challan and Main Challan reviews. */
export function ChallanHeaderSections({
    header,
    status,
    documentLabel = 'Challan',
}: {
    header: ChallanHeaderReview;
    status: ReactNode;
    documentLabel?: 'Challan' | 'Main Challan';
}) {
    return (
        <div className="grid gap-3 lg:grid-cols-3">
            <ConfirmationSection
                title={documentLabel}
                icon={FileText}
                tone="business"
                aside={status}
            >
                <ConfirmationInfoGrid
                    items={[
                        {
                            label: `${documentLabel} No.`,
                            value: header.challanNumber,
                        },
                        {
                            label: `${documentLabel} Date`,
                            value: formatDisplayDate(header.challanDate),
                        },
                    ]}
                />
            </ConfirmationSection>
            <ConfirmationSection title="Vehicle & Driver" icon={Truck}>
                <ConfirmationInfoGrid
                    items={[
                        { label: 'Vehicle', value: header.vehicle },
                        { label: 'Driver', value: header.driver },
                    ]}
                />
            </ConfirmationSection>
            <ConfirmationSection title="Route" tone="route">
                <ConfirmationRoute
                    from={header.from}
                    to={header.to}
                    fromLabel="Loading Station"
                    toLabel="Destination"
                />
            </ConfirmationSection>
        </div>
    );
}

/** Challan create / update (optionally with dispatch) confirmation. */
export function PartloadChallanConfirmationDialog({
    open,
    review,
    onConfirm,
    ...submit
}: SubmitProps & {
    open: boolean;
    review: PartloadChallanFormReview | null;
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
                    ? `Confirm Challan ${verb} & Dispatch`
                    : `Confirm Challan ${verb}`
            }
            description="Back to Edit keeps every entered value and selected Bilty."
            confirmLabel={
                review.dispatch ? `Confirm, ${verb} & Dispatch` : undefined
            }
            processing={submit.processing}
            error={
                submit.errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Challan"
                        errors={submit.errors}
                    />
                ) : undefined
            }
            onConfirm={onConfirm}
        >
            <ChallanHeaderSections
                header={review}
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
                <div className="grid gap-3 lg:grid-cols-[minmax(0,7fr)_minmax(0,3fr)]">
                    <ConfirmationSection title="Loaded Bilties">
                        <ChallanBiltyTable bilties={review.bilties} />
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

/** Draft → Dispatched status change for a saved Challan. */
export function PartloadChallanDispatchDialog({
    open,
    header,
    bilties,
    settlement,
    onConfirm,
    ...submit
}: SubmitProps & {
    open: boolean;
    header: ChallanHeaderReview;
    bilties: ChallanBiltyReview[];
    settlement: ChallanSettlementReview;
    onConfirm: () => void;
}) {
    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={submit.onOpenChange}
            tone="status"
            size="xl"
            title={`Dispatch Challan ${header.challanNumber}`}
            description="Dispatch moves every loaded Bilty into transit."
            confirmLabel="Confirm Dispatch"
            processing={submit.processing}
            error={
                submit.errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Challan"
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
            <ChallanHeaderSections header={header} status={null} />
            <div className="grid gap-3 lg:grid-cols-[minmax(0,7fr)_minmax(0,3fr)]">
                <ConfirmationSection title="Loaded Bilties">
                    <ChallanBiltyTable bilties={bilties} />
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

/** Cancellation of a Draft / Dispatched Challan with mandatory remark. */
export function PartloadChallanCancelDialog({
    open,
    header,
    statusLabel,
    isDispatched,
    biltyCount,
    toPay,
    total,
    onConfirm,
    ...submit
}: SubmitProps & {
    open: boolean;
    header: ChallanHeaderReview;
    statusLabel: string;
    isDispatched: boolean;
    biltyCount: number;
    toPay: string | null;
    total: string | null;
    onConfirm: (remark: string) => void;
}) {
    const consequences = [
        `${biltyCount} loaded Bilt${biltyCount === 1 ? 'y returns' : 'ies return'} to Pending and can be loaded on another Challan.`,
        'The Challan stays in the register as Cancelled for audit.',
    ];
    if (isDispatched) {
        consequences.push(
            'The dispatch settlement posted to accounts is reversed.',
        );
    }

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={submit.onOpenChange}
            tone="cancel"
            size="medium"
            title={`Cancel Challan ${header.challanNumber}`}
            description="Cancellation cannot be undone."
            processing={submit.processing}
            error={
                submit.errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Challan"
                        outcome="cancelled"
                        errors={submit.errors}
                        hint={null}
                    />
                ) : undefined
            }
            reason={{
                label: 'Cancellation Remark',
                placeholder: 'Why is this Challan being cancelled?',
            }}
            onConfirm={(remark) => onConfirm(remark ?? '')}
        >
            <ConfirmationSection
                title="Challan"
                icon={FileText}
                tone="destructive"
            >
                <ConfirmationInfoGrid
                    columns={3}
                    items={[
                        { label: 'Challan No.', value: header.challanNumber },
                        {
                            label: 'Challan Date',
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
                            label: 'Bilties',
                            value: biltyCount,
                            format: 'quantity',
                        },
                        {
                            label: 'To Pay Freight',
                            value: toPay,
                            role: 'outstanding',
                        },
                        {
                            label: 'Challan TOTAL to Reverse',
                            value: total,
                            role: 'deduction',
                        },
                    ]}
                />
            </ConfirmationSection>
            <ConfirmationNotice
                tone="danger"
                title="Consequences"
                items={consequences}
                testId="confirmation-consequences"
            />
        </ConfirmationDialog>
    );
}

export type InwardFromChallanLine = ChallanBiltyReview & {
    disposition: 'delivery' | 'forward';
};

/** Receive every loaded Bilty in full into an Inward Register. */
export function PartloadInwardFromChallanDialog({
    open,
    header,
    lines,
    onConfirm,
    ...submit
}: SubmitProps & {
    open: boolean;
    header: ChallanHeaderReview;
    lines: InwardFromChallanLine[];
    onConfirm: () => void;
}) {
    const forwardCount = lines.filter(
        (line) => line.disposition === 'forward',
    ).length;

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={submit.onOpenChange}
            tone="delivery"
            size="large"
            title={`Create Inward for Challan ${header.challanNumber}`}
            description="Every loaded Bilty is received in full. Use Inward Entry to record shortages or damage. A Challan can only be inwarded once."
            confirmLabel="Confirm Inward"
            processing={submit.processing}
            error={
                submit.errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Inward Register"
                        errors={submit.errors}
                        hint={null}
                    />
                ) : undefined
            }
            onConfirm={onConfirm}
        >
            <ConfirmationSection
                title="Challan"
                icon={PackageCheck}
                tone="success"
            >
                <ConfirmationInfoGrid
                    columns={4}
                    items={[
                        { label: 'Challan No.', value: header.challanNumber },
                        {
                            label: 'Inward Date',
                            value: formatDisplayDate(new Date()),
                        },
                        { label: 'Vehicle', value: header.vehicle },
                        {
                            label: 'Route',
                            value: `${header.from} → ${header.to}`,
                        },
                    ]}
                />
            </ConfirmationSection>
            <ConfirmationDataTable
                caption="Bilties received"
                testId="inward-lines-review"
                rows={lines}
                rowKey={(row) => row.id}
                pageSize={BILTY_PAGE_SIZE}
                columns={[
                    {
                        key: 'bilty',
                        header: 'Bilty',
                        render: (row) => (
                            <span className="font-medium">
                                {row.biltyNumber}
                            </span>
                        ),
                    },
                    {
                        key: 'customer',
                        header: 'Customer',
                        render: (row) => row.customer ?? '—',
                    },
                    {
                        key: 'packages',
                        header: 'Units Received',
                        align: 'right',
                        render: (row) => formatQuantity(row.packages),
                    },
                    {
                        key: 'weight',
                        header: 'Weight Received',
                        align: 'right',
                        render: (row) => formatKgAsMt(row.weightKg),
                    },
                    {
                        key: 'disposition',
                        header: 'Next Step',
                        render: (row) =>
                            row.disposition === 'forward' ? (
                                <ConfirmationBadge tone="warning">
                                    Forward to {row.to ?? 'next station'}
                                </ConfirmationBadge>
                            ) : (
                                <ConfirmationBadge tone="success">
                                    Ready for Delivery
                                </ConfirmationBadge>
                            ),
                    },
                ]}
            />
            <ConfirmationNotice
                tone="info"
                title="Consequences"
                items={[
                    'The Challan is marked Received and can no longer be cancelled.',
                    `${lines.length - forwardCount} Bilt${lines.length - forwardCount === 1 ? 'y becomes' : 'ies become'} ready for a Delivery Receipt.`,
                    ...(forwardCount > 0
                        ? [
                              `${forwardCount} Bilt${forwardCount === 1 ? 'y is' : 'ies are'} held for forwarding on a new Challan.`,
                          ]
                        : []),
                ]}
                testId="confirmation-consequences"
            />
        </ConfirmationDialog>
    );
}
