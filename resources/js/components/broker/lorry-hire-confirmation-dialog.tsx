import { FileText, MapPin, Package, Truck } from 'lucide-react';
import { ChangeComparisonTable } from '@/components/form-confirmation/change-comparison-table';
import { ConfirmationDataTable } from '@/components/form-confirmation/confirmation-data-table';
import {
    ConfirmationDialog,
    type ConfirmationSecondaryAction,
} from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationSummaryCards,
    FinancialValue,
    type ConfirmationSummaryItem,
} from '@/components/form-confirmation/confirmation-financials';
import {
    ConfirmationEditRemark,
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationRoute,
    ConfirmationSection,
} from '@/components/form-confirmation/confirmation-layout';
import type { ChangeReview } from '@/components/form-confirmation/types';
import { formatDisplayDate } from '@/lib/dates';
import {
    formatAmount,
    formatKgAsMt,
    formatPercent,
} from '@/lib/display-format';

/** Bilty context inherited by the Lorry Hire (read only on the form). */
export type LorryHireReviewContext = {
    hireNumber: string | null;
    biltyNumber: string | null;
    biltyDate: string | null;
    customer: string | null;
    truck: string | null;
    payee: string | null;
    payeeType: string | null;
    consignor: string | null;
    consignee: string | null;
    from: string | null;
    to: string | null;
    ewayBills: string[];
};

/** One goods line; customer values are null for No-Freight View. */
export type LorryHireReviewGoods = {
    label: string;
    chargedWeightKg: string | null;
    customerRateType: string | null;
    customerRate: string | null;
    customerFreight: string | null;
    transporterRateType: string;
    transporterRate: string;
    transporterFreight: number | null;
};

export type LorryHireCreateReview = {
    mode: 'create';
    context: LorryHireReviewContext;
    remarks: string;
    goods: LorryHireReviewGoods[];
    showCustomerFreight: boolean;
    customAmounts: { description: string; amount: string }[];
    financials: {
        customerFreight: string | null;
        transporterFreight: number;
        customAmounts: number;
        tdsPercent: string | null;
        tdsAmount: number | null;
        netPayable: number;
        profitOrLoss: number | null;
    };
};

export type LorryHireEditReview = {
    mode: 'edit';
    context: LorryHireReviewContext;
    changes: ChangeReview[];
    /** Only Additional Charges changed: financial adjustment tone. */
    adjustmentOnly: boolean;
    editRemark: string;
    revised: {
        netPayable: string;
        voucherTotal: string;
        outstanding: string;
    };
    tdsLockedReason: string | null;
};

export type LorryHireConfirmationReview =
    | LorryHireCreateReview
    | LorryHireEditReview;

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    review: LorryHireConfirmationReview | null;
    processing: boolean;
    errors: string[];
    onConfirm: () => void;
    secondaryAction?: ConfirmationSecondaryAction;
};

const GOODS_PAGE_SIZE = 6;

function present(value: string | null | undefined): string | null {
    return value && value.trim() !== '' ? value : null;
}

/** Lorry Hire create and edit confirmation (Rules §43 / §49). */
export function LorryHireConfirmationDialog({
    open,
    onOpenChange,
    review,
    processing,
    errors,
    onConfirm,
    secondaryAction,
}: Props) {
    if (review === null) {
        return null;
    }
    const isEdit = review.mode === 'edit';
    const tone = isEdit
        ? review.adjustmentOnly
            ? 'adjustment'
            : 'update'
        : 'create';

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={onOpenChange}
            tone={tone}
            size={isEdit ? 'large' : 'xl'}
            title={
                isEdit
                    ? `Confirm Lorry Hire Update — ${review.context.hireNumber ?? ''}`
                    : 'Confirm Lorry Hire'
            }
            description={
                isEdit
                    ? 'Previous and revised values are recalculated by the server, including vouchers already recorded.'
                    : 'Review the Bilty, hire charges and financial summary before saving. Back to Edit keeps every entered value.'
            }
            processing={processing}
            error={
                errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Lorry Hire"
                        errors={errors}
                    />
                ) : undefined
            }
            onConfirm={() => onConfirm()}
            secondaryAction={secondaryAction}
        >
            {review.mode === 'edit' ? (
                <LorryHireEditContent review={review} />
            ) : (
                <LorryHireCreateContent review={review} />
            )}
        </ConfirmationDialog>
    );
}

function LorryHireEditContent({ review }: { review: LorryHireEditReview }) {
    const { context } = review;

    return (
        <>
            <ConfirmationSection
                title="Lorry Hire"
                icon={FileText}
                tone="business"
            >
                <ConfirmationInfoGrid
                    columns={4}
                    items={[
                        { label: 'Lorry Hire No.', value: context.hireNumber },
                        { label: 'Bilty No.', value: context.biltyNumber },
                        { label: 'Truck', value: context.truck },
                        { label: 'Payee', value: context.payee },
                    ]}
                />
            </ConfirmationSection>
            {review.changes.length > 0 ? (
                <ChangeComparisonTable changes={review.changes} />
            ) : (
                <p className="text-sm text-muted-foreground">
                    No field changes detected.
                </p>
            )}
            <ConfirmationSummaryCards
                items={[
                    {
                        label: 'Revised Net Payable',
                        value: review.revised.netPayable,
                        role: 'netPayable',
                    },
                    {
                        label: 'Total Voucher Amount',
                        value: review.revised.voucherTotal,
                        role: 'payment',
                    },
                    {
                        label: 'Revised Balance Due',
                        value: review.revised.outstanding,
                        role: 'outstanding',
                    },
                ]}
            />
            {review.tdsLockedReason ? (
                <ConfirmationNotice tone="info">
                    {review.tdsLockedReason}
                </ConfirmationNotice>
            ) : null}
            <ConfirmationEditRemark remark={review.editRemark} />
        </>
    );
}

function LorryHireCreateContent({ review }: { review: LorryHireCreateReview }) {
    const { context, financials } = review;

    return (
        <>
            <div className="grid gap-3 lg:grid-cols-3">
                <ConfirmationSection
                    title="Bilty & Hire"
                    icon={FileText}
                    tone="business"
                >
                    <ConfirmationInfoGrid
                        items={[
                            { label: 'Bilty No.', value: context.biltyNumber },
                            {
                                label: 'Bilty Date',
                                value: formatDisplayDate(context.biltyDate),
                            },
                            {
                                label: 'E-way Bill',
                                value:
                                    context.ewayBills.length > 0
                                        ? context.ewayBills.join(', ')
                                        : null,
                            },
                            {
                                label: 'Customer',
                                value: context.customer,
                                span: 'full',
                            },
                            {
                                label: 'Remarks',
                                value: present(review.remarks),
                                span: 'full',
                            },
                        ]}
                    />
                </ConfirmationSection>
                <ConfirmationSection title="Truck & Payee" icon={Truck}>
                    <ConfirmationInfoGrid
                        items={[
                            { label: 'Truck', value: context.truck },
                            { label: 'Payee Type', value: context.payeeType },
                            {
                                label: 'Payee',
                                value: context.payee,
                                span: 'full',
                            },
                            {
                                label: 'Applicable TDS',
                                value: financials.tdsPercent ? (
                                    <FinancialValue
                                        value={financials.tdsPercent}
                                        role="tds"
                                        format="percent"
                                    />
                                ) : null,
                            },
                        ]}
                    />
                </ConfirmationSection>
                <ConfirmationSection
                    title="Parties & Route"
                    icon={MapPin}
                    tone="route"
                >
                    <ConfirmationInfoGrid
                        items={[
                            { label: 'Consignor', value: context.consignor },
                            { label: 'Consignee', value: context.consignee },
                        ]}
                    />
                    <ConfirmationRoute
                        from={context.from ?? ''}
                        to={context.to ?? ''}
                        fromLabel="Loading Station"
                        toLabel="Unloading Station"
                    />
                </ConfirmationSection>
            </div>

            <ConfirmationSection title="Hire Charges" icon={Package}>
                <HireGoodsTable
                    goods={review.goods}
                    showCustomerFreight={review.showCustomerFreight}
                />
                {review.customAmounts.length > 0 ? (
                    <ConfirmationDataTable
                        caption="Custom Amounts"
                        testId="hire-custom-amounts-review"
                        rows={review.customAmounts}
                        rowKey={(_row, index) => String(index)}
                        columns={[
                            {
                                key: 'particulars',
                                header: 'Custom Amount Particulars',
                                render: (row) => row.description,
                            },
                            {
                                key: 'amount',
                                header: 'Amount (+/−)',
                                align: 'right',
                                render: (row) => (
                                    <FinancialValue
                                        value={row.amount}
                                        role="signed"
                                        format="signedAmount"
                                    />
                                ),
                            },
                        ]}
                    />
                ) : null}
                <ConfirmationSummaryCards items={hireSummary(review)} />
                {review.showCustomerFreight &&
                financials.profitOrLoss !== null &&
                financials.profitOrLoss < 0 ? (
                    <ConfirmationNotice
                        tone="warning"
                        testId="hire-loss-warning-dialog"
                    >
                        Bilty freight amount is less than lorry hire amount
                        (Loss: {formatAmount(Math.abs(financials.profitOrLoss))}
                        ).
                    </ConfirmationNotice>
                ) : null}
            </ConfirmationSection>
        </>
    );
}

function HireGoodsTable({
    goods,
    showCustomerFreight,
}: {
    goods: LorryHireReviewGoods[];
    showCustomerFreight: boolean;
}) {
    return (
        <ConfirmationDataTable
            caption="Hire charges"
            testId="hire-goods-review"
            rows={goods}
            rowKey={(_row, index) => String(index)}
            pageSize={GOODS_PAGE_SIZE}
            columns={[
                {
                    key: 'goods',
                    header: 'Goods',
                    render: (row) => (
                        <span className="font-medium">{row.label}</span>
                    ),
                },
                {
                    key: 'charged',
                    header: 'Charged Wt.',
                    align: 'right',
                    render: (row) => formatKgAsMt(row.chargedWeightKg),
                },
                ...(showCustomerFreight
                    ? [
                          {
                              key: 'customerRate',
                              header: 'Customer Rate',
                              align: 'right' as const,
                              render: (row: LorryHireReviewGoods) => (
                                  <>
                                      <FinancialValue
                                          value={row.customerRate}
                                          role="rate"
                                          format="rate"
                                      />
                                      {row.customerRateType ? (
                                          <span className="block text-xs text-muted-foreground">
                                              {row.customerRateType}
                                          </span>
                                      ) : null}
                                  </>
                              ),
                          },
                          {
                              key: 'customerFreight',
                              header: 'Customer Freight',
                              align: 'right' as const,
                              render: (row: LorryHireReviewGoods) => (
                                  <FinancialValue
                                      value={row.customerFreight}
                                      role="customerFreight"
                                  />
                              ),
                          },
                      ]
                    : []),
                {
                    key: 'transporterRate',
                    header: 'Transporter Rate',
                    align: 'right',
                    render: (row) => (
                        <>
                            <FinancialValue
                                value={row.transporterRate}
                                role="rate"
                                format="rate"
                            />
                            <span className="block text-xs text-muted-foreground">
                                {row.transporterRateType}
                            </span>
                        </>
                    ),
                },
                {
                    key: 'transporterFreight',
                    header: 'Transporter Freight',
                    align: 'right',
                    render: (row) => (
                        <FinancialValue
                            value={row.transporterFreight}
                            role="transporterFreight"
                        />
                    ),
                },
            ]}
        />
    );
}

function hireSummary(review: LorryHireCreateReview): ConfirmationSummaryItem[] {
    const { financials } = review;
    const items: ConfirmationSummaryItem[] = [];
    if (financials.customerFreight !== null) {
        items.push({
            label: 'Customer Freight',
            value: financials.customerFreight,
            role: 'customerFreight',
        });
    }
    items.push({
        label: 'Transporter Freight',
        value: financials.transporterFreight,
        role: 'transporterFreight',
    });
    if (financials.customAmounts !== 0) {
        items.push({
            label: 'Custom Amounts',
            value: financials.customAmounts,
            role: 'signed',
            format: 'signedAmount',
        });
    }
    items.push(
        {
            label: financials.tdsPercent
                ? `TDS (${formatPercent(financials.tdsPercent)})`
                : 'TDS',
            value: financials.tdsAmount,
            role: 'tds',
            hint: 'Withheld for the transporter',
        },
        {
            label: 'Balance (Net Payable)',
            value: financials.netPayable,
            role: 'netPayable',
        },
    );
    if (financials.profitOrLoss !== null) {
        items.push({
            label: financials.profitOrLoss < 0 ? 'Loss' : 'Profit',
            value: financials.profitOrLoss,
            role: 'profitLoss',
            format: 'signedAmount',
            hint: 'Before TDS withholding',
        });
    }

    return items;
}
