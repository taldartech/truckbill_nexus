import { PackageCheck } from 'lucide-react';
import { ConfirmationBadge } from '@/components/form-confirmation/confirmation-badges';
import { ConfirmationDataTable } from '@/components/form-confirmation/confirmation-data-table';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import { ConfirmationSummaryCards } from '@/components/form-confirmation/confirmation-financials';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationSection,
} from '@/components/form-confirmation/confirmation-layout';
import { formatDisplayDate } from '@/lib/dates';
import { formatQuantity } from '@/lib/display-format';
import { formatInr } from '@/lib/money';

export type InwardLineReview = {
    id: string;
    grNumber: string;
    grDate: string;
    to: string | null;
    disposition: 'delivery' | 'forward';
    packages: number;
    freight: number;
    basis?: string;
};

export type PartloadInwardReview = {
    inwardNumber?: string;
    challanNumber: string;
    challanDate: string;
    inwardDate: string;
    from: string;
    to: string;
    vehicle: string;
    driver: string;
    totalPackages: number;
    totalDeliveryFreight: number;
    totalCrossingFreight: number;
    lines: InwardLineReview[];
};

/** External G.R. inward register: header, lines, and delivery/crossing freight totals. */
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

    const forwardLines = review.lines.filter(
        (line) => line.disposition === 'forward',
    ).length;

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={onOpenChange}
            tone="delivery"
            size="large"
            title={`Confirm Inward${review.inwardNumber ? ` ${review.inwardNumber}` : ''}`}
            description="Back to Edit keeps every field on the form."
            confirmLabel="Confirm Inward"
            processing={processing}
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
                        {
                            label: 'Inward No.',
                            value: review.inwardNumber ?? null,
                        },
                        {
                            label: 'Inward Date',
                            value: formatDisplayDate(review.inwardDate),
                        },
                        {
                            label: 'Challan',
                            value: `${review.challanNumber} · ${formatDisplayDate(review.challanDate)}`,
                        },
                        {
                            label: 'Route',
                            value: `${review.from} → ${review.to}`,
                        },
                        {
                            label: 'Vehicle / Driver',
                            value: `${review.vehicle} · ${review.driver}`,
                            span: 'full',
                        },
                    ]}
                />
            </ConfirmationSection>
            <ConfirmationDataTable
                caption="Goods receipt lines"
                testId="inward-lines-review"
                rows={review.lines}
                rowKey={(row) => row.id}
                pageSize={8}
                columns={[
                    {
                        key: 'gr',
                        header: 'G.R.',
                        render: (row) => (
                            <>
                                <span className="font-medium">
                                    {row.grNumber}
                                </span>
                                <span className="block text-xs text-muted-foreground">
                                    {formatDisplayDate(row.grDate)} · To{' '}
                                    {row.to ?? '—'}
                                </span>
                            </>
                        ),
                    },
                    {
                        key: 'basis',
                        header: 'Basis',
                        render: (row) => row.basis ?? '—',
                    },
                    {
                        key: 'packages',
                        header: 'Pkg.',
                        align: 'right',
                        render: (row) => formatQuantity(row.packages),
                    },
                    {
                        key: 'freight',
                        header: 'Freight',
                        align: 'right',
                        render: (row) => (
                            <span className="font-semibold tabular-nums">
                                {formatInr(row.freight)}
                            </span>
                        ),
                    },
                    {
                        key: 'classification',
                        header: 'Delivery / Forward',
                        render: (row) =>
                            row.disposition === 'forward' ? (
                                <ConfirmationBadge tone="warning">
                                    Forward · {row.to ?? 'next station'}
                                </ConfirmationBadge>
                            ) : (
                                <ConfirmationBadge tone="info">
                                    Delivery
                                </ConfirmationBadge>
                            ),
                    },
                ]}
            />
            <ConfirmationSummaryCards
                testId="inward-summary"
                items={[
                    {
                        label: 'Total Packages',
                        value: review.totalPackages,
                        format: 'quantity',
                    },
                    {
                        label: 'Delivery Freight',
                        value: review.totalDeliveryFreight,
                        format: 'amount',
                    },
                    {
                        label: 'Crossing Freight',
                        value: review.totalCrossingFreight,
                        format: 'amount',
                    },
                    {
                        label: 'Forward Lines',
                        value: forwardLines,
                        format: 'quantity',
                    },
                ]}
            />
        </ConfirmationDialog>
    );
}
