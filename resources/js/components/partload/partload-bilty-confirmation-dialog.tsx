import { FileText, MapPin, Package, Receipt } from 'lucide-react';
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
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationRoute,
    ConfirmationSection,
} from '@/components/form-confirmation/confirmation-layout';
import type { ChangeReview } from '@/components/form-confirmation/types';
import {
    FreightTermBadge,
    freightCollectionSummary,
} from '@/components/partload/partload-freight-term';
import { formatDisplayDate } from '@/lib/dates';
import {
    formatAmount,
    formatQuantity,
    formatWeightKg,
} from '@/lib/display-format';

/** One goods line; freight figures are null when the viewer may not see freight. */
export type PartloadBiltyGoodsReview = {
    goods: string;
    packageType: string;
    description: string;
    units: string;
    actualWeightKg: string;
    chargedWeightKg: string;
    rateType: string;
    rate: string | null;
    freight: number | null;
};

/** Amounts from the same calculation the form submits; null when freight is hidden. */
export type PartloadBiltyChargesReview = {
    freight: number;
    charges: { label: string; amount: number }[];
    additionalTotal: number;
    gstRatePercent: number;
    gstAmount: number;
    gstLiability: string;
    gstAddedToTotal: boolean;
    cartageMode?: string | null;
    cartageAccount?: string | null;
    advance: number;
    advanceMode: string;
    total: number;
};

export type PartloadBiltyCreateReview = {
    mode: 'create';
    biltyNumber: string;
    biltyDate: string;
    paymentTerm: string;
    billingCustomer: string;
    referenceBy: string;
    consignor: string;
    consignee: string;
    from: string;
    to: string;
    grNumber: string;
    clientInvoiceNumber: string;
    clientReferenceNumber: string;
    lcNumber: string;
    lcDate: string;
    sealNumber: string;
    declaredValue: number | null;
    ewayBillCount: number;
    goods: PartloadBiltyGoodsReview[];
    totals: { units: number; actualKg: number; chargedKg: number };
    charges: PartloadBiltyChargesReview | null;
};

export type PartloadBiltyEditReview = {
    mode: 'edit';
    biltyNumber: string;
    biltyDate: string;
    paymentTerm: string;
    billingCustomer: string;
    from: string;
    to: string;
    total: number | null;
    changes: ChangeReview[];
};

export type PartloadBiltyConfirmationReview =
    | PartloadBiltyCreateReview
    | PartloadBiltyEditReview;

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    review: PartloadBiltyConfirmationReview | null;
    /** Set when the declared value is below the Bilty total; it must be acknowledged before saving. */
    declaredValueWarning: string | null;
    acknowledged: boolean;
    onAcknowledgedChange: (acknowledged: boolean) => void;
    processing: boolean;
    errors: string[];
    onConfirm: () => void;
    secondaryAction: ConfirmationSecondaryAction;
};

const GOODS_PAGE_SIZE = 6;

/** Partload booking (Bilty) create / update confirmation (Rules §49). */
export function PartloadBiltyConfirmationDialog({
    open,
    onOpenChange,
    review,
    declaredValueWarning,
    acknowledged,
    onAcknowledgedChange,
    processing,
    errors,
    onConfirm,
    secondaryAction,
}: Props) {
    if (review === null) {
        return null;
    }
    const isEdit = review.mode === 'edit';

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={onOpenChange}
            tone={isEdit ? 'update' : 'create'}
            size={isEdit ? 'large' : 'xl'}
            title={
                isEdit
                    ? 'Confirm Partload Bilty Update'
                    : 'Confirm Partload Bilty'
            }
            description={
                isEdit
                    ? 'Review the changed fields before updating this Bilty.'
                    : 'Review the booking before saving. Back to Edit keeps every entered value.'
            }
            processing={processing}
            error={
                errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Partload Bilty"
                        errors={errors}
                    />
                ) : undefined
            }
            confirmDisabled={declaredValueWarning !== null && !acknowledged}
            onConfirm={onConfirm}
            secondaryAction={secondaryAction}
        >
            {review.mode === 'edit' ? (
                <EditContent review={review} />
            ) : (
                <CreateContent review={review} />
            )}
            {declaredValueWarning !== null ? (
                <DeclaredValueAcknowledgement
                    message={declaredValueWarning}
                    acknowledged={acknowledged}
                    onChange={onAcknowledgedChange}
                />
            ) : null}
        </ConfirmationDialog>
    );
}

function DeclaredValueAcknowledgement({
    message,
    acknowledged,
    onChange,
}: {
    message: string;
    acknowledged: boolean;
    onChange: (acknowledged: boolean) => void;
}) {
    return (
        <ConfirmationNotice
            tone="warning"
            title={message}
            testId="declared-value-warning"
        >
            <label className="mt-1 flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    checked={acknowledged}
                    onChange={(event) => onChange(event.target.checked)}
                />
                I confirm the declared value is correct even though it is below
                the total amount.
            </label>
        </ConfirmationNotice>
    );
}

function EditContent({ review }: { review: PartloadBiltyEditReview }) {
    return (
        <>
            <ConfirmationSection
                title="Partload Bilty"
                icon={FileText}
                tone="business"
                aside={<FreightTermBadge term={review.paymentTerm} />}
            >
                <ConfirmationInfoGrid
                    columns={4}
                    items={[
                        { label: 'Bilty No.', value: review.biltyNumber },
                        {
                            label: 'Bilty Date',
                            value: formatDisplayDate(review.biltyDate),
                        },
                        {
                            label: 'Route',
                            value: `${review.from} → ${review.to}`,
                        },
                        ...(review.paymentTerm === 'tbb'
                            ? [
                                  {
                                      label: 'Invoice Party (Consignor)',
                                      value: review.billingCustomer,
                                  },
                              ]
                            : []),
                        {
                            label: 'Revised Total',
                            value:
                                review.total === null ? null : (
                                    <FinancialValue
                                        value={review.total}
                                        role="total"
                                    />
                                ),
                        },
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
        </>
    );
}

function DocumentReferences({ review }: { review: PartloadBiltyCreateReview }) {
    const items = [
        { label: 'GR No.', value: review.grNumber || null },
        {
            label: 'Client Invoice No.',
            value: review.clientInvoiceNumber || null,
        },
        {
            label: 'Client Reference Number',
            value: review.clientReferenceNumber || null,
        },
        { label: 'LC Number', value: review.lcNumber || null },
        {
            label: 'LC Date',
            value: review.lcDate ? formatDisplayDate(review.lcDate) : null,
        },
        { label: 'Seal Number', value: review.sealNumber || null },
        {
            label: 'Declared Value',
            value:
                review.declaredValue === null
                    ? null
                    : formatAmount(review.declaredValue),
        },
        {
            label: 'E-Way Bills',
            value:
                review.ewayBillCount > 0
                    ? formatQuantity(review.ewayBillCount)
                    : null,
        },
    ];

    if (items.every((item) => item.value === null)) {
        return (
            <p className="text-sm text-muted-foreground">
                No document references entered.
            </p>
        );
    }

    return <ConfirmationInfoGrid items={items} />;
}

function CreateContent({ review }: { review: PartloadBiltyCreateReview }) {
    return (
        <>
            <div className="grid gap-3 lg:grid-cols-3">
                <ConfirmationSection
                    title="Bilty Details"
                    icon={FileText}
                    tone="business"
                    aside={<FreightTermBadge term={review.paymentTerm} />}
                >
                    <ConfirmationInfoGrid
                        items={[
                            { label: 'Bilty No.', value: review.biltyNumber },
                            {
                                label: 'Bilty Date',
                                value: formatDisplayDate(review.biltyDate),
                            },
                            ...(review.paymentTerm === 'tbb'
                                ? [
                                      {
                                          label: 'Invoice Party (Consignor)',
                                          value: review.billingCustomer,
                                          span: 'full' as const,
                                      },
                                  ]
                                : []),
                            {
                                label: 'Reference By',
                                value: review.referenceBy || null,
                                span: 'full',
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
                            { label: 'Consignor', value: review.consignor },
                            { label: 'Consignee', value: review.consignee },
                        ]}
                    />
                    <ConfirmationRoute
                        from={review.from}
                        to={review.to}
                        fromLabel="Booking Station"
                        toLabel="Delivery Station"
                    />
                </ConfirmationSection>
                <ConfirmationSection title="Documents" icon={Receipt}>
                    <DocumentReferences review={review} />
                </ConfirmationSection>
            </div>

            <ConfirmationSection title="Goods & Weight" icon={Package}>
                <GoodsTable
                    goods={review.goods}
                    showFreight={review.charges !== null}
                />
                <ConfirmationSummaryCards
                    testId="partload-bilty-weights"
                    items={[
                        {
                            label: 'Units',
                            value: review.totals.units,
                            format: 'quantity',
                        },
                        {
                            label: 'Actual Weight (KG)',
                            value: review.totals.actualKg,
                            format: 'weightKg',
                        },
                        {
                            label: 'Charged Weight (KG)',
                            value: review.totals.chargedKg,
                            format: 'weightKg',
                        },
                    ]}
                />
            </ConfirmationSection>

            {review.charges ? (
                <ChargesSection
                    charges={review.charges}
                    paymentTerm={review.paymentTerm}
                />
            ) : null}
        </>
    );
}

function GoodsTable({
    goods,
    showFreight,
}: {
    goods: PartloadBiltyGoodsReview[];
    showFreight: boolean;
}) {
    return (
        <ConfirmationDataTable
            caption="Goods"
            testId="partload-bilty-goods-review"
            rows={goods}
            rowKey={(_row, index) => String(index)}
            pageSize={GOODS_PAGE_SIZE}
            columns={[
                {
                    key: 'goods',
                    header: 'Goods',
                    render: (row) => (
                        <>
                            <span className="font-medium">{row.goods}</span>
                            {row.description ? (
                                <span className="block text-xs text-muted-foreground">
                                    {row.description}
                                </span>
                            ) : null}
                        </>
                    ),
                },
                {
                    key: 'package',
                    header: 'Package',
                    render: (row) => row.packageType || '—',
                },
                {
                    key: 'units',
                    header: 'Units',
                    align: 'right',
                    render: (row) => formatQuantity(row.units),
                },
                {
                    key: 'actual',
                    header: 'Actual Wt (KG)',
                    align: 'right',
                    render: (row) => formatWeightKg(row.actualWeightKg),
                },
                {
                    key: 'charged',
                    header: 'Charged Wt (KG)',
                    align: 'right',
                    render: (row) => formatWeightKg(row.chargedWeightKg),
                },
                {
                    key: 'rateType',
                    header: 'Rate Type',
                    render: (row) => row.rateType,
                },
                ...(showFreight
                    ? [
                          {
                              key: 'rate',
                              header: 'Rate',
                              align: 'right' as const,
                              render: (row: PartloadBiltyGoodsReview) => (
                                  <FinancialValue
                                      value={row.rate}
                                      role="rate"
                                      format="rate"
                                  />
                              ),
                          },
                          {
                              key: 'freight',
                              header: 'Freight',
                              align: 'right' as const,
                              render: (row: PartloadBiltyGoodsReview) => (
                                  <FinancialValue
                                      value={row.freight}
                                      role="customerFreight"
                                  />
                              ),
                          },
                      ]
                    : []),
            ]}
        />
    );
}

function ChargesSection({
    charges,
    paymentTerm,
}: {
    charges: PartloadBiltyChargesReview;
    paymentTerm: string;
}) {
    const gstLabel =
        charges.gstRatePercent > 0 && charges.gstLiability
            ? `GST ${formatQuantity(charges.gstRatePercent)}% (${charges.gstLiability})`
            : `GST (${formatQuantity(charges.gstRatePercent)}%)`;
    const cards: ConfirmationSummaryItem[] = [
        { label: 'Freight', value: charges.freight, role: 'customerFreight' },
        { label: 'Additional Charges', value: charges.additionalTotal },
        {
            label: gstLabel,
            value: charges.gstAmount,
            role: 'gst',
            hint: charges.gstAddedToTotal
                ? 'Added to the Bilty total'
                : 'Payable by the liable party; not added',
        },
    ];
    if (charges.advance > 0) {
        cards.push({
            label: 'Less Advance Received',
            value: charges.advance,
            role: 'payment',
            hint: charges.advanceMode
                ? `Collected by ${charges.advanceMode}`
                : undefined,
        });
    }
    cards.push(
        { label: 'Total Amount', value: charges.total, role: 'total' },
        freightCollectionSummary(paymentTerm, charges.total),
    );

    const cartageModeItems: { label: string; value: string }[] = [];
    if (charges.cartageMode) {
        cartageModeItems.push({
            label: 'Cartage Mode',
            value: charges.cartageMode,
        });
        if (charges.cartageAccount) {
            cartageModeItems.push({
                label: 'Cartage Account',
                value: charges.cartageAccount,
            });
        }
    }

    return (
        <ConfirmationSection title="Charges & Collection" tone="financial">
            {charges.charges.length > 0 ? (
                <ConfirmationInfoGrid
                    columns={4}
                    items={charges.charges.map((charge) => ({
                        label: charge.label,
                        value: formatAmount(charge.amount),
                    }))}
                />
            ) : null}
            {cartageModeItems.length > 0 ? (
                <ConfirmationInfoGrid columns={4} items={cartageModeItems} />
            ) : null}
            <ConfirmationSummaryCards
                testId="partload-bilty-charges"
                items={cards}
            />
        </ConfirmationSection>
    );
}
