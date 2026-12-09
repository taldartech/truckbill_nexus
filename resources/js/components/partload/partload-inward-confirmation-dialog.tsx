import { PackageCheck } from 'lucide-react';
import { ConfirmationBadge } from '@/components/form-confirmation/confirmation-badges';
import { ConfirmationDataTable } from '@/components/form-confirmation/confirmation-data-table';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import { ConfirmationSummaryCards } from '@/components/form-confirmation/confirmation-financials';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationSection,
} from '@/components/form-confirmation/confirmation-layout';
import { formatDisplayDate } from '@/lib/dates';
import { formatKgAsMt, formatQuantity } from '@/lib/display-format';
import { kgToMt } from '@/lib/operational-weight';

/** One Bilty line of the Inward; weights are canonical KG. */
export type InwardLineReview = {
    id: string;
    biltyNumber: string;
    consignee: string | null;
    to: string | null;
    dispatchedPackages: number;
    dispatchedWeightKg: number;
    receivedPackages: number;
    receivedWeightKg: number;
    damaged: boolean;
    disposition: 'delivery' | 'forward';
    note: string;
};

export type PartloadInwardReview = {
    challanNumber: string;
    inwardDate: string;
    from: string;
    to: string;
    vehicle: string;
    driver: string;
    remark: string;
    lines: InwardLineReview[];
};

function totals(lines: InwardLineReview[]) {
    return lines.reduce(
        (sum, line) => ({
            dispatchedPackages:
                sum.dispatchedPackages + line.dispatchedPackages,
            receivedPackages: sum.receivedPackages + line.receivedPackages,
            dispatchedWeightKg:
                sum.dispatchedWeightKg + line.dispatchedWeightKg,
            receivedWeightKg: sum.receivedWeightKg + line.receivedWeightKg,
            damaged: sum.damaged + (line.damaged ? 1 : 0),
            forward: sum.forward + (line.disposition === 'forward' ? 1 : 0),
        }),
        {
            dispatchedPackages: 0,
            receivedPackages: 0,
            dispatchedWeightKg: 0,
            receivedWeightKg: 0,
            damaged: 0,
            forward: 0,
        },
    );
}

function exceedsDispatch(line: InwardLineReview): boolean {
    return (
        line.receivedPackages > line.dispatchedPackages ||
        line.receivedWeightKg > line.dispatchedWeightKg
    );
}

function hasShortage(line: InwardLineReview): boolean {
    return (
        line.receivedPackages < line.dispatchedPackages ||
        line.receivedWeightKg < line.dispatchedWeightKg
    );
}

/** Inward Register entry: dispatched vs received with shortage, damage and next step. */
export function PartloadInwardConfirmationDialog({
    open,
    onOpenChange,
    review,
    processing,
    errors,
    onConfirm,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    review: PartloadInwardReview | null;
    processing: boolean;
    errors: string[];
    onConfirm: () => void;
}) {
    if (review === null) {
        return null;
    }
    const sum = totals(review.lines);
    const overReceived = review.lines.filter(exceedsDispatch);
    const shortageLines = review.lines.filter(
        (line) => !exceedsDispatch(line) && hasShortage(line),
    );
    const shortageKg = sum.dispatchedWeightKg - sum.receivedWeightKg;

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={onOpenChange}
            tone="delivery"
            size="large"
            title={`Confirm Inward for Challan ${review.challanNumber}`}
            description="Back to Edit keeps every received quantity and note."
            confirmLabel="Confirm Inward"
            processing={processing}
            confirmDisabled={overReceived.length > 0}
            error={
                errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Inward Register"
                        errors={errors}
                    />
                ) : undefined
            }
            onConfirm={onConfirm}
        >
            <ConfirmationSection
                title="Inward"
                icon={PackageCheck}
                tone="success"
            >
                <ConfirmationInfoGrid
                    columns={4}
                    items={[
                        { label: 'Challan No.', value: review.challanNumber },
                        {
                            label: 'Inward Date',
                            value: formatDisplayDate(review.inwardDate),
                        },
                        {
                            label: 'Route',
                            value: `${review.from} → ${review.to}`,
                        },
                        {
                            label: 'Vehicle / Driver',
                            value: `${review.vehicle} · ${review.driver}`,
                        },
                        {
                            label: 'Remark',
                            value: review.remark || null,
                            span: 'full',
                        },
                    ]}
                />
            </ConfirmationSection>
            {overReceived.length > 0 ? (
                <ConfirmationNotice
                    tone="danger"
                    title="Received quantity exceeds the dispatched quantity"
                    items={overReceived.map(
                        (line) =>
                            `${line.biltyNumber}: received ${formatQuantity(line.receivedPackages)} units / ${formatKgAsMt(line.receivedWeightKg)} against ${formatQuantity(line.dispatchedPackages)} units / ${formatKgAsMt(line.dispatchedWeightKg)} dispatched.`,
                    )}
                    testId="inward-over-received"
                />
            ) : null}
            {shortageLines.length > 0 ? (
                <ConfirmationNotice
                    tone="warning"
                    title="Received quantity is below dispatched (shortage)"
                    items={shortageLines.map((line) => {
                        const units =
                            line.dispatchedPackages - line.receivedPackages;
                        const weight =
                            line.dispatchedWeightKg - line.receivedWeightKg;

                        return `${line.biltyNumber}: short ${formatQuantity(Math.max(units, 0))} units / ${formatKgAsMt(Math.max(weight, 0))}.`;
                    })}
                    testId="inward-shortage"
                />
            ) : null}
            <ConfirmationDataTable
                caption="Bilties received"
                testId="inward-lines-review"
                rows={review.lines}
                rowKey={(row) => row.id}
                pageSize={6}
                columns={[
                    {
                        key: 'bilty',
                        header: 'Bilty',
                        render: (row) => (
                            <>
                                <span className="font-medium">
                                    {row.biltyNumber}
                                </span>
                                <span className="block text-xs text-muted-foreground">
                                    {row.consignee ?? '—'}
                                </span>
                                {row.note ? (
                                    <span className="block text-xs text-muted-foreground">
                                        Note: {row.note}
                                    </span>
                                ) : null}
                            </>
                        ),
                    },
                    {
                        key: 'dispatched',
                        header: 'Dispatched',
                        align: 'right',
                        render: (row) =>
                            `${formatQuantity(row.dispatchedPackages)} · ${formatKgAsMt(row.dispatchedWeightKg)}`,
                    },
                    {
                        key: 'received',
                        header: 'Received',
                        align: 'right',
                        render: (row) => (
                            <span className="font-semibold">
                                {formatQuantity(row.receivedPackages)} ·{' '}
                                {formatKgAsMt(row.receivedWeightKg)}
                            </span>
                        ),
                    },
                    {
                        key: 'shortage',
                        header: 'Shortage',
                        align: 'right',
                        render: (row) => {
                            const units =
                                row.dispatchedPackages - row.receivedPackages;
                            const weight =
                                row.dispatchedWeightKg - row.receivedWeightKg;
                            if (units <= 0 && weight <= 0) {
                                return '—';
                            }

                            return (
                                <span className="font-semibold text-destructive">
                                    {formatQuantity(Math.max(units, 0))} ·{' '}
                                    {formatKgAsMt(Math.max(weight, 0))}
                                </span>
                            );
                        },
                    },
                    {
                        key: 'condition',
                        header: 'Condition',
                        render: (row) =>
                            row.damaged ? (
                                <ConfirmationBadge tone="danger">
                                    Damaged
                                </ConfirmationBadge>
                            ) : (
                                <ConfirmationBadge tone="success">
                                    Good
                                </ConfirmationBadge>
                            ),
                    },
                    {
                        key: 'next',
                        header: 'Next Step',
                        render: (row) =>
                            row.disposition === 'forward' ? (
                                <ConfirmationBadge tone="warning">
                                    Forward to {row.to ?? 'next station'}
                                </ConfirmationBadge>
                            ) : (
                                <ConfirmationBadge tone="info">
                                    Pending Delivery
                                </ConfirmationBadge>
                            ),
                    },
                ]}
            />
            <ConfirmationSummaryCards
                testId="inward-summary"
                items={[
                    {
                        label: 'Units Received',
                        value: sum.receivedPackages,
                        format: 'quantity',
                        hint: `of ${formatQuantity(sum.dispatchedPackages)} dispatched`,
                    },
                    {
                        label: 'Weight Received',
                        value: kgToMt(sum.receivedWeightKg),
                        format: 'weightMt',
                        hint: `of ${formatKgAsMt(sum.dispatchedWeightKg)} dispatched`,
                    },
                    {
                        label: 'Weight Shortage',
                        value: kgToMt(Math.max(shortageKg, 0)),
                        format: 'weightMt',
                        role: shortageKg > 0 ? 'deduction' : 'neutral',
                    },
                    {
                        label: 'Damaged Bilties',
                        value: sum.damaged,
                        format: 'quantity',
                        role: sum.damaged > 0 ? 'outstanding' : 'neutral',
                    },
                    {
                        label: 'To Forward',
                        value: sum.forward,
                        format: 'quantity',
                    },
                ]}
            />
            <p className="text-xs text-muted-foreground">
                Confirming marks the Challan as Received; it can no longer be
                cancelled.
            </p>
        </ConfirmationDialog>
    );
}
