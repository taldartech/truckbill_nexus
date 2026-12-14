import { Calculator } from 'lucide-react';
import {
    FinancialValue,
    type ConfirmationSummaryItem,
} from '@/components/form-confirmation/confirmation-financials';
import {
    ConfirmationInfoGrid,
    ConfirmationSection,
} from '@/components/form-confirmation/confirmation-layout';
import type { FinancialRole } from '@/components/form-confirmation/financial-role';

/**
 * Challan / Main Challan charges as entered. `netTotal` comes from the same formula the form
 * previews and the server stores (To Pay + Crossing − deductions + Cash Paid − Cash Received).
 */
export type ChallanSettlementReview = {
    toPay: number | null;
    paid: number | null;
    crossingFreight: number | null;
    truckFreight: number | null;
    labourCharge: number | null;
    kat: number | null;
    homeDeliveryCharge: number | null;
    /** Main Challan only. */
    otherCharge: number | null;
    cashPaid: number | null;
    cashReceived: number | null;
    cartageDalaliPf: number | null;
    gstAmount: number | null;
    netTotal: number | null;
    /** Dr/Cr from the sign of net total (legacy Main Challan style). */
    totalBalanceType?: 'Dr' | 'Cr' | null;
    settlementParty: string | null;
    deliveryAt?: string | null;
};

type SettlementRow = {
    label: string;
    effect: '+' | '−' | 'Recorded';
    amount: number | null;
    role: FinancialRole;
};

function settlementRows(review: ChallanSettlementReview): SettlementRow[] {
    const rows: SettlementRow[] = [
        {
            label: 'To Pay Freight',
            effect: '+',
            amount: review.toPay,
            role: 'outstanding',
        },
        {
            label: 'Crossing Freight',
            effect: '+',
            amount: review.crossingFreight,
            role: 'customerFreight',
        },
        {
            label: 'Truck Freight',
            effect: '−',
            amount: review.truckFreight,
            role: 'deduction',
        },
        {
            label: 'Labour',
            effect: '−',
            amount: review.labourCharge,
            role: 'deduction',
        },
        { label: 'Kat', effect: '−', amount: review.kat, role: 'deduction' },
        {
            label: 'Home Delivery',
            effect: '−',
            amount: review.homeDeliveryCharge,
            role: 'deduction',
        },
    ];
    if (review.otherCharge !== null) {
        rows.push({
            label: 'Other Charge',
            effect: '−',
            amount: review.otherCharge,
            role: 'deduction',
        });
    }
    rows.push(
        {
            label: 'Cash Paid',
            effect: '+',
            amount: review.cashPaid,
            role: 'payment',
        },
        {
            label: 'Cash Received',
            effect: '−',
            amount: review.cashReceived,
            role: 'deduction',
        },
        {
            label: 'Cartage / Dalali / PF',
            effect: 'Recorded',
            amount: review.cartageDalaliPf,
            role: 'neutral',
        },
        {
            label: 'GST Amount',
            effect: 'Recorded',
            amount: review.gstAmount,
            role: 'gst',
        },
    );

    return rows.filter((row) => row.amount !== 0 || row.effect === '+');
}

const EFFECT_SUFFIX: Record<SettlementRow['effect'], string> = {
    '+': '(+)',
    '−': '(−)',
    Recorded: '(recorded only)',
};

/** Charges with their effect on the Challan TOTAL (Challan and Main Challan confirmations). */
export function ChallanSettlementSection({
    review,
}: {
    review: ChallanSettlementReview;
}) {
    return (
        <ConfirmationSection
            title="Freight & Settlement"
            icon={Calculator}
            tone="financial"
            aside={
                review.settlementParty || review.deliveryAt ? (
                    <span className="text-xs text-muted-foreground">
                        {review.settlementParty ? (
                            <>
                                Settlement with{' '}
                                <span className="font-semibold text-foreground">
                                    {review.settlementParty}
                                </span>
                            </>
                        ) : null}
                        {review.settlementParty && review.deliveryAt
                            ? ' · '
                            : null}
                        {review.deliveryAt ? (
                            <>
                                Delivery At{' '}
                                <span className="font-semibold text-foreground">
                                    {review.deliveryAt}
                                </span>
                            </>
                        ) : null}
                    </span>
                ) : null
            }
        >
            <div data-testid="challan-settlement-review">
                <ConfirmationInfoGrid
                    items={settlementRows(review).map((row) => ({
                        label: `${row.label} ${EFFECT_SUFFIX[row.effect]}`,
                        value: (
                            <FinancialValue
                                value={row.amount}
                                role={row.role}
                            />
                        ),
                    }))}
                />
            </div>
        </ConfirmationSection>
    );
}

/** To Pay / Paid / Deductions / TOTAL cards shown under the Challan review. */
export function challanSettlementSummary(
    review: ChallanSettlementReview,
): ConfirmationSummaryItem[] {
    const deductions =
        review.netTotal === null
            ? null
            : (review.truckFreight ?? 0) +
              (review.labourCharge ?? 0) +
              (review.kat ?? 0) +
              (review.homeDeliveryCharge ?? 0) +
              (review.otherCharge ?? 0) +
              (review.cashReceived ?? 0);

    return [
        {
            label: 'To Pay Freight',
            value: review.toPay,
            role: 'outstanding',
            hint: 'Collected at destination',
        },
        {
            label: 'Paid Freight',
            value: review.paid,
            role: 'payment',
            hint: 'Collected at booking',
        },
        { label: 'Deductions', value: deductions, role: 'deduction' },
        {
            label: review.totalBalanceType
                ? `Challan TOTAL (${review.totalBalanceType})`
                : 'Challan TOTAL',
            value: review.netTotal,
            role:
                review.netTotal !== null && review.netTotal < 0
                    ? 'signed'
                    : 'total',
        },
    ];
}
