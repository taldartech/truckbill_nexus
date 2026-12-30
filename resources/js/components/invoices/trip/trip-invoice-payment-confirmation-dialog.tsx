import { Wallet } from 'lucide-react';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationSummaryCards,
    type ConfirmationSummaryItem,
} from '@/components/form-confirmation/confirmation-financials';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationSection,
} from '@/components/form-confirmation/confirmation-layout';
import { formatDisplayDate, formatDisplayToday } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

export type TripInvoicePaymentReview = {
    invoiceNumber: string;
    customer: string | null;
    /** ISO date, or null when the server will use today. */
    paymentDate: string | null;
    mode: string | null;
    reference: string | null;
    /** Paise, so the displayed settlement matches the saved decimals. */
    receivedPaise: number;
    tdsPaise: number;
    shortagePaise: number;
    discountPaise: number;
    discountReason: string | null;
    outstandingPaise: number;
};

export function moneyToPaise(
    value: string | number | null | undefined,
): number {
    if (value === null || value === undefined || value === '') {
        return 0;
    }

    const parsed = typeof value === 'number' ? value : Number(value);

    return Number.isFinite(parsed) ? Math.round(parsed * 100) : 0;
}

function rupees(paise: number): number {
    return paise / 100;
}

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    review: TripInvoicePaymentReview;
    processing: boolean;
    errors: string[];
    onConfirm: () => void;
};

/**
 * Customer payment on an OwnFleet trip invoice (Rules §49, payment tone).
 * Trip invoice payments record a mode and reference; they have no bank account.
 */
export function TripInvoicePaymentConfirmationDialog({
    open,
    onOpenChange,
    review,
    processing,
    errors,
    onConfirm,
}: Props) {
    const settlementPaise =
        review.receivedPaise +
        review.tdsPaise +
        review.shortagePaise +
        review.discountPaise;
    const remainingPaise = review.outstandingPaise - settlementPaise;
    const exceedsBalance = remainingPaise < 0;
    const emptySettlement = settlementPaise <= 0;
    const items: ConfirmationSummaryItem[] = [
        {
            label: 'Outstanding',
            value: rupees(review.outstandingPaise),
            role: 'outstanding',
        },
        {
            label: 'Payment',
            value: rupees(review.receivedPaise),
            role: 'payment',
        },
    ];

    if (review.tdsPaise > 0) {
        items.push({
            label: 'TDS',
            value: rupees(review.tdsPaise),
            role: 'tds',
        });
    }
    if (review.shortagePaise > 0) {
        items.push({
            label: 'Shortage / Damage',
            value: rupees(review.shortagePaise),
            role: 'deduction',
        });
    }
    if (review.discountPaise > 0) {
        items.push({
            label: 'Discount',
            value: rupees(review.discountPaise),
            role: 'deduction',
        });
    }
    items.push({
        label: 'Remaining',
        value: rupees(remainingPaise),
        role: exceedsBalance ? 'deduction' : 'outstanding',
    });

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={onOpenChange}
            tone="payment"
            size="medium"
            title="Confirm Customer Payment"
            description={`${review.invoiceNumber} · customer payment`}
            confirmLabel="Confirm Payment"
            dismissLabel="Back to Edit"
            processing={processing}
            confirmDisabled={exceedsBalance || emptySettlement}
            onConfirm={() => onConfirm()}
            error={
                errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The payment"
                        outcome="recorded"
                        errors={errors}
                    />
                ) : undefined
            }
        >
            <div
                className="space-y-3"
                data-testid="trip-invoice-payment-confirmation"
            >
                <ConfirmationSection
                    title="Payment"
                    icon={Wallet}
                    tone="success"
                >
                    <ConfirmationInfoGrid
                        columns={3}
                        items={[
                            {
                                label: 'Invoice No.',
                                value: review.invoiceNumber,
                            },
                            {
                                label: 'Customer',
                                value: review.customer ?? '',
                            },
                            {
                                label: 'Payment Date',
                                value: review.paymentDate
                                    ? formatDisplayDate(review.paymentDate)
                                    : formatDisplayToday(),
                            },
                            { label: 'Payment Mode', value: review.mode },
                            {
                                label: 'Reference',
                                value: review.reference,
                            },
                            {
                                label: 'Discount Reason',
                                value:
                                    review.discountPaise > 0
                                        ? review.discountReason
                                        : null,
                            },
                        ]}
                    />
                </ConfirmationSection>
                <ConfirmationSummaryCards
                    testId="trip-invoice-payment-summary"
                    items={items}
                />
                {exceedsBalance ? (
                    <ConfirmationNotice
                        tone="danger"
                        title="Settlement exceeds the outstanding balance"
                        testId="trip-invoice-payment-exceeds"
                        items={[
                            `The settlement is ${formatAmount(rupees(settlementPaise))} against an outstanding balance of ${formatAmount(rupees(review.outstandingPaise))}. Go back and correct the amounts.`,
                        ]}
                    />
                ) : null}
                {emptySettlement ? (
                    <ConfirmationNotice
                        tone="danger"
                        title="Enter a settlement amount"
                        items={[
                            'The payment, TDS, shortage and discount together must be greater than zero.',
                        ]}
                    />
                ) : null}
            </div>
        </ConfirmationDialog>
    );
}
