import { Truck, Wallet } from 'lucide-react';
import { ConfirmationBadge } from '@/components/form-confirmation/confirmation-badges';
import { ConfirmationDataTable } from '@/components/form-confirmation/confirmation-data-table';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationSummaryCards,
    FinancialValue,
    type ConfirmationSummaryItem,
} from '@/components/form-confirmation/confirmation-financials';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationSection,
} from '@/components/form-confirmation/confirmation-layout';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

/** One Lorry Hire in the payment; balances are null when unknown. */
export type PaymentAllocationReview = {
    key: string;
    biltyNumber: string | null;
    hireNumber: string;
    existingBalance: number | null;
    allocated: number;
    /** Book balance offsets (Combined Payment negative-balance adjustments). */
    adjustment: number;
    remaining: number | null;
};

export type PaymentConfirmationReview = {
    title: string;
    payee: {
        name: string | null;
        mobile: string | null;
        shortName: string | null;
        beneficiaryId: string | null;
        tdsPercent: string | null;
        truck: string | null;
        bank: {
            name: string | null;
            account: string | null;
            ifsc: string | null;
        } | null;
    };
    details: {
        date: string;
        paymentType: string;
        paymentMode: string;
        accountLabel: string;
        account: string | null;
        pumpReference: string | null;
        initialStatus: string | null;
        remark: string | null;
    };
    rows: PaymentAllocationReview[];
    showAdjustments: boolean;
    /** Adjust in Advance only: the transporter book balance before the adjustment. */
    bookBalance: number | null;
};

export type DuplicatePaymentWarning = {
    message: string;
    confirmed: boolean;
    onConfirmedChange: (confirmed: boolean) => void;
};

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    review: PaymentConfirmationReview;
    processing: boolean;
    errors: string[];
    duplicate: DuplicatePaymentWarning | null;
    onConfirm: () => void;
};

const ALLOCATION_PAGE_SIZE = 8;

function sumOf(values: Array<number | null>): number | null {
    if (values.some((value) => value === null)) {
        return null;
    }

    return values.reduce<number>((total, value) => total + (value ?? 0), 0);
}

/**
 * Voucher, bulk and Combined Payment confirmation (Rules §42 / §49). Remaining balances use
 * the immediate-deduction rule: every active voucher reduces the balance whatever its status.
 */
export function PaymentConfirmationDialog({
    open,
    onOpenChange,
    review,
    processing,
    errors,
    duplicate,
    onConfirm,
}: Props) {
    const isBulk = review.rows.length > 1;
    const single = isBulk ? null : (review.rows[0] ?? null);

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={onOpenChange}
            tone="payment"
            size={
                review.rows.length > ALLOCATION_PAGE_SIZE
                    ? 'fullscreen'
                    : isBulk
                      ? 'xl'
                      : 'large'
            }
            title={review.title}
            description="The voucher amount is deducted from the outstanding balance as soon as it is recorded, whatever its status."
            processing={processing}
            confirmDisabled={duplicate !== null && !duplicate.confirmed}
            error={
                errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The payment"
                        errors={errors}
                    />
                ) : undefined
            }
            onConfirm={() => onConfirm()}
        >
            {duplicate ? <DuplicateNotice duplicate={duplicate} /> : null}
            <div className="grid gap-3 lg:grid-cols-2">
                <ConfirmationSection
                    title="Payee & Truck"
                    icon={Truck}
                    tone="business"
                >
                    <ConfirmationInfoGrid
                        items={[
                            {
                                label: 'Payee',
                                value: review.payee.name,
                                span: 'full',
                            },
                            { label: 'Mobile', value: review.payee.mobile },
                            {
                                label: 'Short Name',
                                value: review.payee.shortName,
                            },
                            { label: 'Truck', value: review.payee.truck },
                            {
                                label: 'TDS',
                                value: review.payee.tdsPercent ? (
                                    <FinancialValue
                                        value={review.payee.tdsPercent}
                                        role="tds"
                                        format="percent"
                                    />
                                ) : null,
                            },
                            {
                                label: 'Beneficiary ID',
                                value: review.payee.beneficiaryId,
                            },
                            {
                                label: 'Bank',
                                value: review.payee.bank
                                    ? [
                                          review.payee.bank.name,
                                          review.payee.bank.account,
                                          review.payee.bank.ifsc,
                                      ]
                                          .filter(Boolean)
                                          .join(' · ') || null
                                    : null,
                                span: 'full',
                            },
                        ]}
                    />
                </ConfirmationSection>
                <ConfirmationSection
                    title="Payment Details"
                    icon={Wallet}
                    tone="financial"
                >
                    <ConfirmationInfoGrid
                        items={[
                            {
                                label: 'Bilty No.',
                                value: single?.biltyNumber ?? null,
                            },
                            {
                                label: 'Lorry Hire No.',
                                value: single?.hireNumber ?? null,
                            },
                            {
                                label: 'Voucher Date',
                                value: formatDisplayDate(review.details.date),
                            },
                            {
                                label: 'Payment Type',
                                value: review.details.paymentType,
                            },
                            {
                                label: 'Payment Mode',
                                value: review.details.paymentMode,
                            },
                            {
                                label: review.details.accountLabel,
                                value: review.details.account,
                            },
                            {
                                label: 'Pump Name',
                                value: review.details.pumpReference,
                            },
                            {
                                label: 'Payment Status',
                                value: review.details.initialStatus ? (
                                    <ConfirmationBadge
                                        tone="warning"
                                        testId="payment-initial-status"
                                    >
                                        {review.details.initialStatus}
                                    </ConfirmationBadge>
                                ) : null,
                            },
                            {
                                label: 'Remarks / Reference',
                                value: review.details.remark,
                                span: 'full',
                            },
                        ]}
                    />
                </ConfirmationSection>
            </div>
            {isBulk ? (
                <AllocationTable
                    rows={review.rows}
                    showAdjustments={review.showAdjustments}
                />
            ) : null}
            <ConfirmationSummaryCards
                testId="payment-summary"
                items={paymentSummary(review)}
            />
        </ConfirmationDialog>
    );
}

function DuplicateNotice({
    duplicate,
}: {
    duplicate: DuplicatePaymentWarning;
}) {
    return (
        <ConfirmationNotice
            tone="warning"
            title="Possible duplicate payment"
            testId="payment-duplicate-warning"
        >
            <p>{duplicate.message}</p>
            <label className="mt-1 flex items-center gap-2 font-medium">
                <input
                    type="checkbox"
                    className="size-4"
                    checked={duplicate.confirmed}
                    onChange={(event) =>
                        duplicate.onConfirmedChange(event.target.checked)
                    }
                />
                This is not a duplicate — record it
            </label>
        </ConfirmationNotice>
    );
}

function AllocationTable({
    rows,
    showAdjustments,
}: {
    rows: PaymentAllocationReview[];
    showAdjustments: boolean;
}) {
    const total = (pick: (row: PaymentAllocationReview) => number | null) =>
        sumOf(rows.map(pick));
    const footerCell =
        'px-2.5 py-1.5 text-right whitespace-nowrap tabular-nums';

    return (
        <ConfirmationDataTable
            caption="Payment allocation"
            testId="payment-allocation-review"
            rows={rows}
            rowKey={(row) => row.key}
            pageSize={ALLOCATION_PAGE_SIZE}
            columns={[
                {
                    key: 'bilty',
                    header: 'Bilty No.',
                    render: (row) => row.biltyNumber ?? '—',
                },
                {
                    key: 'hire',
                    header: 'Lorry Hire No.',
                    render: (row) => (
                        <span className="font-medium">{row.hireNumber}</span>
                    ),
                },
                {
                    key: 'existing',
                    header: 'Existing Balance',
                    align: 'right',
                    render: (row) => (
                        <FinancialValue
                            value={row.existingBalance}
                            role="signed"
                        />
                    ),
                },
                {
                    key: 'allocated',
                    header: 'Allocated',
                    align: 'right',
                    render: (row) => (
                        <FinancialValue value={row.allocated} role="payment" />
                    ),
                },
                ...(showAdjustments
                    ? [
                          {
                              key: 'adjustment',
                              header: 'Adjustments',
                              align: 'right' as const,
                              render: (row: PaymentAllocationReview) => (
                                  <FinancialValue
                                      value={row.adjustment}
                                      role="signed"
                                  />
                              ),
                          },
                      ]
                    : []),
                {
                    key: 'remaining',
                    header: 'Remaining',
                    align: 'right',
                    render: (row) => (
                        <FinancialValue value={row.remaining} role="signed" />
                    ),
                },
            ]}
            footer={
                <tr>
                    <th scope="row" colSpan={2} className="px-2.5 py-1.5">
                        Total ({rows.length} Lorry Hires)
                    </th>
                    <td className={footerCell}>
                        {formatAmount(total((row) => row.existingBalance))}
                    </td>
                    <td className={footerCell}>
                        <FinancialValue
                            value={total((row) => row.allocated)}
                            role="payment"
                        />
                    </td>
                    {showAdjustments ? (
                        <td className={footerCell}>
                            {formatAmount(total((row) => row.adjustment))}
                        </td>
                    ) : null}
                    <td className={footerCell}>
                        {formatAmount(total((row) => row.remaining))}
                    </td>
                </tr>
            }
        />
    );
}

function paymentSummary(
    review: PaymentConfirmationReview,
): ConfirmationSummaryItem[] {
    const existing = sumOf(review.rows.map((row) => row.existingBalance));
    const payment = review.rows.reduce(
        (total, row) => total + row.allocated,
        0,
    );
    const remaining = sumOf(review.rows.map((row) => row.remaining));
    const items: ConfirmationSummaryItem[] = [
        {
            label: 'Existing Outstanding',
            value: existing,
            role: 'signed',
        },
        { label: 'Payment Amount', value: payment, role: 'payment' },
        {
            label: 'Remaining Outstanding',
            value: remaining,
            role: 'outstanding',
        },
    ];
    if (review.bookBalance !== null) {
        items.push(
            {
                label: 'Existing Book Balance',
                value: review.bookBalance,
                role: 'bookBalance',
            },
            { label: 'Adjustment', value: payment, role: 'deduction' },
            {
                label: 'Remaining Book Balance',
                value: review.bookBalance - payment,
                role: 'bookBalance',
            },
        );
    }

    return items;
}
