import { ArrowDownLeft, FileText, Package } from 'lucide-react';
import { ChangeComparisonTable } from '@/components/form-confirmation/change-comparison-table';
import { ConfirmationBadge } from '@/components/form-confirmation/confirmation-badges';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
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
    ConfirmationSection,
} from '@/components/form-confirmation/confirmation-layout';
import type { ChangeReview } from '@/components/form-confirmation/types';
import {
    GST_ON_LABEL,
    type DeliveryChargesInput,
    type DeliveryChargesResult,
} from '@/components/partload/partload-delivery-charges';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount, formatPercent } from '@/lib/display-format';

type CollectionReview = {
    /** Raw payment mode: cash / bank / due. */
    mode: string;
    modeLabel: string;
    /** Cash / bank account, or the party the amount is due from. */
    counterparty: string | null;
};

export type DeliveryReceiptCreateReview = {
    mode: 'create';
    drDate: string | Date;
    haste: string;
    biltyNumber: string;
    consignee: string | null;
    customer: string | null;
    collection: CollectionReview;
    charges: DeliveryChargesInput;
    computed: DeliveryChargesResult;
    gstRatePercent: number;
};

export type DeliveryReceiptEditReview = {
    mode: 'edit';
    drNumber: string;
    drDate: string;
    biltyNumber: string;
    consignee: string | null;
    collection: CollectionReview;
    computed: DeliveryChargesResult;
    previousFinalAmount: number | null;
    changes: ChangeReview[];
    editRemark: string;
};

export type DeliveryReceiptReview =
    | DeliveryReceiptCreateReview
    | DeliveryReceiptEditReview;

type SubmitProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    processing: boolean;
    errors: string[];
};

function collectionSummary(
    collection: CollectionReview,
    amount: number,
): ConfirmationSummaryItem {
    return collection.mode === 'due'
        ? { label: 'Outstanding (Due)', value: amount, role: 'outstanding' }
        : {
              label: `Collected (${collection.modeLabel})`,
              value: amount,
              role: 'payment',
          };
}

function chargeItems(charges: DeliveryChargesInput) {
    const extras: [string, number][] = [
        ['Handling', charges.handling],
        ['Delivery', charges.delivery],
        ['Stationery', charges.stationery],
        ['Demurrage', charges.demurrage],
        ['Cartage', charges.cartage],
        ['Other Charge', charges.other],
    ];

    return [
        {
            label: 'Freight',
            value: (
                <FinancialValue
                    value={charges.freight}
                    role="customerFreight"
                />
            ),
        },
        ...extras
            .filter(([, amount]) => amount !== 0)
            .map(([label, amount]) => ({
                label,
                value: formatAmount(amount),
            })),
        {
            label: 'Less Amount',
            value:
                charges.less === 0 ? null : (
                    <FinancialValue value={charges.less} role="deduction" />
                ),
        },
    ];
}

/** Delivery Receipt create (Confirm Delivery) and edit (change comparison) confirmation. */
export function PartloadDeliveryReceiptConfirmationDialog({
    review,
    onConfirm,
    ...submit
}: SubmitProps & {
    review: DeliveryReceiptReview | null;
    onConfirm: () => void;
}) {
    if (review === null) {
        return null;
    }
    const isEdit = review.mode === 'edit';

    return (
        <ConfirmationDialog
            open={submit.open}
            onOpenChange={submit.onOpenChange}
            tone={isEdit ? 'update' : 'delivery'}
            size="large"
            title={
                isEdit
                    ? `Confirm Delivery Receipt ${review.drNumber} Update`
                    : 'Confirm Delivery Receipt'
            }
            description={
                isEdit
                    ? 'Review the changed charges before updating this Delivery Receipt.'
                    : 'Back to Edit keeps every entered charge.'
            }
            processing={submit.processing}
            error={
                submit.errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Delivery Receipt"
                        errors={submit.errors}
                    />
                ) : undefined
            }
            onConfirm={onConfirm}
        >
            {review.mode === 'edit' ? (
                <EditContent review={review} />
            ) : (
                <CreateContent review={review} />
            )}
        </ConfirmationDialog>
    );
}

function CreateContent({ review }: { review: DeliveryReceiptCreateReview }) {
    const { computed, charges } = review;

    return (
        <>
            <div className="grid gap-3 lg:grid-cols-3">
                <ConfirmationSection
                    title="Delivery Receipt"
                    icon={FileText}
                    tone="business"
                >
                    <ConfirmationInfoGrid
                        items={[
                            {
                                label: 'DR No.',
                                value: 'Auto-generated on save',
                            },
                            {
                                label: 'DR Date',
                                value: formatDisplayDate(review.drDate),
                            },
                            { label: 'Haste', value: review.haste || null },
                        ]}
                    />
                </ConfirmationSection>
                <ConfirmationSection title="Bilty" icon={Package}>
                    <ConfirmationInfoGrid
                        items={[
                            { label: 'Bilty No.', value: review.biltyNumber },
                            {
                                label: 'Consignee',
                                value: review.consignee ?? '',
                            },
                            {
                                label: 'Customer',
                                value: review.customer,
                                span: 'full',
                            },
                        ]}
                    />
                </ConfirmationSection>
                <ConfirmationSection
                    title="Collection"
                    icon={ArrowDownLeft}
                    tone={
                        review.collection.mode === 'due' ? 'warning' : 'success'
                    }
                    aside={
                        <ConfirmationBadge
                            tone={
                                review.collection.mode === 'due'
                                    ? 'warning'
                                    : 'success'
                            }
                        >
                            {review.collection.modeLabel}
                        </ConfirmationBadge>
                    }
                >
                    <ConfirmationInfoGrid
                        columns={1}
                        items={[
                            {
                                label:
                                    review.collection.mode === 'due'
                                        ? 'Payment Due From'
                                        : 'Cash / Bank Account',
                                value: review.collection.counterparty ?? '',
                            },
                        ]}
                    />
                </ConfirmationSection>
            </div>
            <ConfirmationSection title="Charges & GST" tone="financial">
                <ConfirmationInfoGrid
                    columns={4}
                    items={chargeItems(charges)}
                />
                <ConfirmationInfoGrid
                    columns={4}
                    items={[
                        {
                            label: 'GST On',
                            value: GST_ON_LABEL[charges.gstOn] ?? charges.gstOn,
                        },
                        { label: 'GST Pay By', value: charges.gstPayBy },
                        {
                            label: 'GST Rate',
                            value: computed.isExempt
                                ? 'Exempt'
                                : formatPercent(review.gstRatePercent),
                        },
                    ]}
                />
            </ConfirmationSection>
            <ConfirmationSummaryCards
                testId="delivery-receipt-summary"
                items={[
                    {
                        label: 'Freight',
                        value: charges.freight,
                        role: 'customerFreight',
                    },
                    { label: 'GST', value: computed.gstAmount, role: 'gst' },
                    { label: 'Less', value: charges.less, role: 'deduction' },
                    {
                        label: 'Final Amount',
                        value: computed.finalAmount,
                        role: 'total',
                    },
                    collectionSummary(review.collection, computed.finalAmount),
                ]}
            />
            <ConfirmationNotice
                tone="info"
                title="On confirmation"
                items={[
                    'The Bilty is marked Delivered.',
                    review.collection.mode === 'due'
                        ? 'The Final Amount is recorded as due and can be billed on a Partload Invoice.'
                        : 'The Final Amount is recorded as collected into the selected account.',
                ]}
            />
        </>
    );
}

function EditContent({ review }: { review: DeliveryReceiptEditReview }) {
    return (
        <>
            <ConfirmationSection
                title="Delivery Receipt"
                icon={FileText}
                tone="business"
                aside={
                    <ConfirmationBadge
                        tone={
                            review.collection.mode === 'due'
                                ? 'warning'
                                : 'success'
                        }
                    >
                        {review.collection.modeLabel}
                    </ConfirmationBadge>
                }
            >
                <ConfirmationInfoGrid
                    columns={4}
                    items={[
                        { label: 'DR No.', value: review.drNumber },
                        {
                            label: 'DR Date',
                            value: formatDisplayDate(review.drDate),
                        },
                        { label: 'Bilty No.', value: review.biltyNumber },
                        { label: 'Consignee', value: review.consignee ?? '' },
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
                testId="delivery-receipt-summary"
                items={[
                    {
                        label: 'Previous Final Amount',
                        value: review.previousFinalAmount,
                    },
                    {
                        label: 'Revised Final Amount',
                        value: review.computed.finalAmount,
                        role: 'total',
                    },
                    {
                        label: 'Difference',
                        value:
                            review.previousFinalAmount === null
                                ? null
                                : review.computed.finalAmount -
                                  review.previousFinalAmount,
                        role: 'signed',
                        format: 'signedAmount',
                    },
                    collectionSummary(
                        review.collection,
                        review.computed.finalAmount,
                    ),
                ]}
            />
            <ConfirmationEditRemark remark={review.editRemark} />
        </>
    );
}

export type DeliveryReceiptDeleteTarget = {
    drNumber: string;
    drDate: string | null;
    biltyNumber: string | null;
    consignee: string | null;
    paymentModeLabel: string;
    finalAmount: string | null;
    hasAccountingVoucher: boolean;
};

/** Delivery Receipt deletion with mandatory delete remark. */
export function PartloadDeliveryReceiptDeleteDialog({
    target,
    onConfirm,
    ...submit
}: SubmitProps & {
    target: DeliveryReceiptDeleteTarget;
    onConfirm: (remark: string) => void;
}) {
    const consequences = [
        'The Bilty returns to Pending Delivery and can receive a new Delivery Receipt.',
        'Deletion is refused while the Delivery Receipt is billed on an active Partload Invoice.',
    ];
    if (target.hasAccountingVoucher) {
        consequences.push(
            'The accounting voucher posted for this Delivery Receipt is reversed.',
        );
    }

    return (
        <ConfirmationDialog
            open={submit.open}
            onOpenChange={submit.onOpenChange}
            tone="delete"
            size="medium"
            title={`Delete Delivery Receipt ${target.drNumber}`}
            description="Deletion cannot be undone."
            processing={submit.processing}
            error={
                submit.errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Delivery Receipt"
                        outcome="deleted"
                        errors={submit.errors}
                        hint={null}
                    />
                ) : undefined
            }
            reason={{
                label: 'Delete Remark',
                placeholder: 'Why is this Delivery Receipt being deleted?',
            }}
            onConfirm={(remark) => onConfirm(remark ?? '')}
        >
            <ConfirmationSection
                title="Delivery Receipt"
                icon={FileText}
                tone="destructive"
            >
                <ConfirmationInfoGrid
                    columns={3}
                    items={[
                        { label: 'DR No.', value: target.drNumber },
                        {
                            label: 'DR Date',
                            value: formatDisplayDate(target.drDate),
                        },
                        {
                            label: 'Payment Mode',
                            value: target.paymentModeLabel,
                        },
                        { label: 'Bilty No.', value: target.biltyNumber ?? '' },
                        { label: 'Consignee', value: target.consignee ?? '' },
                    ]}
                />
                <ConfirmationSummaryCards
                    items={[
                        {
                            label: 'Final Amount to Reverse',
                            value: target.finalAmount,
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
