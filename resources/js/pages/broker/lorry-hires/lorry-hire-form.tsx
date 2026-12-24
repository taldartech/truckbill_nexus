import { Head, Link, router, useForm, useHttp } from '@inertiajs/react';
import { useMemo, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { CreateFormDraftClearButton } from '@/components/create-form-draft-actions';
import {
    CREATE_FORM_KEYS,
    mergeCreateFormDraft,
} from '@/lib/create-form-draft';
import {
    useCreateFormDraftAutosave,
    useRestoredCreateFormDraft,
} from '@/hooks/use-create-form-draft';
import {
    LorryHireConfirmationDialog,
    type LorryHireConfirmationReview,
    type LorryHireReviewContext,
} from '@/components/broker/lorry-hire-confirmation-dialog';
import type { ChangeReview } from '@/components/form-confirmation/types';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    formatAmount,
    formatKgAsMt,
    formatPercent,
    formatQuantity,
    formatRate,
    formatWeightMt,
} from '@/lib/display-format';
import { toneWhenNonZero } from '@/lib/financial-tone';
import type { FinancialTone } from '@/lib/financial-tone';
import { freightRateTypeLabel } from '@/lib/freight-rate-type-options';
import {
    customAmountsTotal,
    hireProfitOrLoss,
    lineTransporterFreight,
    summarizeHireFinancials,
} from '@/lib/lorry-hire-financials';
import { parseNumeric } from '@/lib/operational-weight';
import { CustomAmountsSection } from '@/pages/broker/lorry-hires/components/custom-amounts-section';
import {
    FixedAdjustmentsSection,
    type FixedAdjustmentsDraft,
    emptyFixedAdjustments,
} from '@/pages/broker/lorry-hires/components/fixed-adjustments-section';
import { MemoPodDialog } from '@/components/broker/memo-pod-dialog';
import { HireChargesTable } from '@/pages/broker/lorry-hires/components/hire-charges-table';
import type {
    CustomerFreightLine,
    HireGoodsRow,
    HireLineDraft,
} from '@/pages/broker/lorry-hires/components/hire-charges-table';
import { HireEditMarkDelivered } from '@/pages/broker/lorry-hires/components/hire-edit-mark-delivered';
import { LinkedBiltyContextPanel } from '@/pages/broker/lorry-hires/components/linked-bilty-context-panel';
import {
    LrfActions,
    LrfPage,
    LrfSection,
    LrfSummaryMetrics,
} from '@/pages/branch/lorry-receipts/lr-form-sections';

type RateOption = { value: string; label: string };

type GoodsRow = HireGoodsRow;

type LineDraft = HireLineDraft;

type CustomAmountDraft = {
    id?: string;
    description: string;
    amount: string;
};

type HireFormData = {
    remarks: string;
    edit_remark: string;
    goods_lines: LineDraft[];
    custom_amounts: CustomAmountDraft[];
    fixed_adjustments: FixedAdjustmentsDraft;
};

type RevisionLine = {
    lr_goods_row_id: string;
    rate_type: string;
    rate: string;
    freight_amount: string;
};

type RevisionCustomAmount = {
    id: string | null;
    description: string;
    amount: string;
};

type RevisionSide = {
    remarks: string | null;
    lines: RevisionLine[];
    custom_amounts: RevisionCustomAmount[];
    custom_amounts_total: string;
    freight_total: string;
    tds_amount: string;
    net_payable: string;
    outstanding_amount: string;
};

type RevisionPlan = {
    before: RevisionSide;
    after: RevisionSide;
    settled_amount: string;
    reserved_voucher_amount: string;
    tds_locked_reason: string | null;
    changed: boolean;
};

export type EditableHire = {
    id: string;
    hire_number: string;
    remarks: string | null;
    goods_lines: Array<{
        lr_goods_row_id: string;
        rate_type: string;
        rate: string;
        freight_amount: string;
    }>;
    custom_amounts: CustomAmountDraft[];
    freight_total: string;
    tds_amount: string;
    net_payable: string;
    outstanding_amount: string;
    balance_due?: string;
    negative_adjusted_amount?: string;
    settled_amount: string;
    reserved_voucher_amount: string;
    tds_locked_reason: string | null;
    has_unloading_adjustment: boolean;
    fixed_adjustments: FixedAdjustmentsDraft;
    adjustments_editable?: boolean;
};

export type LorryHireFormProps = {
    lorryReceipt: {
        id: string;
        lr_number: string | null;
        lr_date: string | null;
        customer_name: string | null;
        consignor_name: string | null;
        consignee_name: string | null;
        vehicle_registration: string | null;
        vehicle_owner_name: string | null;
        loading_station: string | null;
        unloading_station: string | null;
        payee_type?: string | null;
        payee_type_label?: string | null;
        eway_bill_numbers?: string[];
    };
    payee: { id: string; name: string } | null;
    payeeBlockedReason: string | null;
    tdsPreview: { applicable_percent: string; explanation: string } | null;
    goodsRows: GoodsRow[];
    rateTypeOptions: RateOption[];
    defaults: { rate_type: string };
    permissions: {
        can_create_voucher: boolean;
        can_view_customer_freight?: boolean;
    };
    customer_freight?: {
        lines: CustomerFreightLine[];
        total: string;
    } | null;
    hire?: EditableHire;
    operational_delivery?: {
        can_mark_delivered: boolean;
        lorry_receipt_id: string;
    };
    urls: {
        store: string;
        lr_show: string;
        lr_edit: string;
        preview?: string;
        memo_context?: string | null;
        memo_store?: string | null;
    };
};

function dash(value: string | null | undefined): string {
    return value !== null && value !== undefined && value !== '' ? value : '—';
}

function sumKgAsMtLabel(values: Array<string | null>): string {
    const present = values
        .map((value) => parseNumeric(value))
        .filter((value): value is number => value !== null);

    return present.length === 0
        ? '—'
        : formatKgAsMt(present.reduce((sum, v) => sum + v, 0));
}

function sumUnits(values: Array<string | null>): string {
    const present = values
        .map((value) => parseNumeric(value))
        .filter((value): value is number => value !== null);

    return present.length === 0
        ? '—'
        : formatQuantity(present.reduce((sum, v) => sum + v, 0));
}

/** One transporter rate for the summary card; differing goods rates are detailed in the table. */
function transporterRateSummary(lines: LineDraft[]): string {
    const rates = new Set(
        lines.map((line) => `${line.rate_type}|${parseNumeric(line.rate)}`),
    );
    if (rates.size > 1) {
        return 'Multiple rates';
    }

    return formatRate(lines[0]?.rate);
}

function initialLines(
    goodsRows: GoodsRow[],
    defaultRateType: string,
    hire: EditableHire | undefined,
): LineDraft[] {
    return goodsRows.map((row) => {
        const existing = hire?.goods_lines.find(
            (line) => line.lr_goods_row_id === row.id,
        );

        return {
            lr_goods_row_id: row.id,
            rate_type: existing?.rate_type ?? defaultRateType,
            rate: existing?.rate ?? '',
        };
    });
}

function initialCustomAmounts(
    hire: EditableHire | undefined,
): CustomAmountDraft[] {
    return (hire?.custom_amounts ?? []).map((row) => ({
        id: row.id,
        description: row.description,
        amount: row.amount,
    }));
}

const ADJUSTMENTS_GROUP = 'Additional Charges';
const FINANCIAL_IMPACT_GROUP = 'Financial impact';

const FIXED_ADJUSTMENT_FIELDS: Array<{
    key: keyof FixedAdjustmentsDraft;
    label: string;
}> = [
    { key: 'detention', label: 'Detention' },
    { key: 'deviation', label: 'Deviation' },
    { key: 'misc_expense', label: 'Misc. Expense' },
    { key: 'unloading_weight', label: 'Unloading Weight' },
    { key: 'shortage', label: 'Shortage' },
    { key: 'damage', label: 'Damage' },
];

function fixedAdjustmentLabel(
    key: keyof FixedAdjustmentsDraft,
    value: string,
): string {
    if (value.trim() === '') {
        return '—';
    }

    return key === 'unloading_weight'
        ? formatWeightMt(value)
        : formatAmount(value);
}

/** Additional Charges edits in amber adjustment tone (Rules §49). */
function fixedAdjustmentChanges(
    previous: FixedAdjustmentsDraft,
    next: FixedAdjustmentsDraft,
): ChangeReview[] {
    return FIXED_ADJUSTMENT_FIELDS.flatMap(({ key, label }) => {
        const before = fixedAdjustmentLabel(key, previous[key]);
        const after = fixedAdjustmentLabel(key, next[key]);
        if (before === after) {
            return [];
        }

        return [
            {
                label,
                previous: before,
                next: after,
                changeType:
                    before === '—'
                        ? 'added'
                        : after === '—'
                          ? 'removed'
                          : 'modified',
                nextTone: 'warning',
                group: ADJUSTMENTS_GROUP,
            } satisfies ChangeReview,
        ];
    });
}

/** Server revision plan → highlighted previous / proposed values for the confirmation. */
function revisionChanges(
    plan: RevisionPlan,
    goodsRows: GoodsRow[],
): ChangeReview[] {
    const changes: ChangeReview[] = [];
    const push = (
        label: string,
        previous: string,
        next: string,
        group: string,
    ) => {
        if (previous !== next) {
            changes.push({
                label,
                previous,
                next,
                changeType: 'modified',
                group,
            });
        }
    };

    push(
        'Remarks',
        dash(plan.before.remarks),
        dash(plan.after.remarks),
        'Hire details',
    );

    for (const line of plan.after.lines) {
        const previous = plan.before.lines.find(
            (row) => row.lr_goods_row_id === line.lr_goods_row_id,
        );
        const group =
            goodsRows.find((row) => row.id === line.lr_goods_row_id)?.label ??
            'Goods';
        push(
            'Rate Type',
            previous ? freightRateTypeLabel(previous.rate_type) : '—',
            freightRateTypeLabel(line.rate_type),
            group,
        );
        push(
            'Rate',
            previous ? formatRate(previous.rate) : '—',
            formatRate(line.rate),
            group,
        );
        push(
            'Transporter Freight',
            formatAmount(previous?.freight_amount),
            formatAmount(line.freight_amount),
            group,
        );
    }

    push(
        'Custom Amounts Total',
        formatAmount(plan.before.custom_amounts_total),
        formatAmount(plan.after.custom_amounts_total),
        'Custom Amounts',
    );

    push(
        'Transporter Freight',
        formatAmount(plan.before.freight_total),
        formatAmount(plan.after.freight_total),
        FINANCIAL_IMPACT_GROUP,
    );
    push(
        'TDS',
        formatAmount(plan.before.tds_amount),
        formatAmount(plan.after.tds_amount),
        FINANCIAL_IMPACT_GROUP,
    );
    push(
        'Net Payable',
        formatAmount(plan.before.net_payable),
        formatAmount(plan.after.net_payable),
        FINANCIAL_IMPACT_GROUP,
    );
    push(
        'Outstanding Balance',
        formatAmount(plan.before.outstanding_amount),
        formatAmount(plan.after.outstanding_amount),
        FINANCIAL_IMPACT_GROUP,
    );

    return changes;
}

export default function LorryHireForm({
    mode,
    lorryReceipt,
    payee,
    payeeBlockedReason,
    tdsPreview,
    goodsRows,
    rateTypeOptions,
    defaults,
    permissions,
    customer_freight = null,
    hire,
    operational_delivery,
    urls,
}: LorryHireFormProps & { mode: 'create' | 'edit' }) {
    const isEdit = mode === 'edit' && hire !== undefined;
    const restored = useRestoredCreateFormDraft<HireFormData>(
        !isEdit,
        CREATE_FORM_KEYS.lorryHires,
        lorryReceipt.id,
    );
    const form = useForm<HireFormData>({
        remarks: restored?.remarks ?? hire?.remarks ?? '',
        edit_remark: '',
        goods_lines: mergeCreateFormDraft(
            initialLines(goodsRows, defaults.rate_type, hire),
            restored?.goods_lines,
        ),
        custom_amounts: mergeCreateFormDraft(
            initialCustomAmounts(hire),
            restored?.custom_amounts,
        ),
        fixed_adjustments: mergeCreateFormDraft(
            isEdit ? { ...hire.fixed_adjustments } : emptyFixedAdjustments(),
            restored?.fixed_adjustments,
        ),
    });
    const draft = useCreateFormDraftAutosave({
        enabled: !isEdit,
        formKey: CREATE_FORM_KEYS.lorryHires,
        contextId: lorryReceipt.id,
        formId: 'lorry-hire-form',
        watch: form.data,
        getSnapshot: () => ({
            remarks: form.data.remarks,
            edit_remark: '',
            goods_lines: form.data.goods_lines,
            custom_amounts: form.data.custom_amounts,
            fixed_adjustments: form.data.fixed_adjustments,
        }),
    });
    const previewRequest = useHttp<Record<string, never>, RevisionPlan>({});
    const submitting = useRef(false);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);
    const [plan, setPlan] = useState<RevisionPlan | null>(null);
    const [memoDeliverOpen, setMemoDeliverOpen] = useState(false);

    const calculatedFreights = useMemo(
        () =>
            goodsRows.map((row, index) =>
                lineTransporterFreight(
                    form.data.goods_lines[index].rate_type,
                    form.data.goods_lines[index].rate,
                    row,
                ),
            ),
        [goodsRows, form.data.goods_lines],
    );
    const lineFreights = useMemo(
        () => calculatedFreights,
        [calculatedFreights],
    );
    const customTotal = useMemo(
        () => customAmountsTotal(form.data.custom_amounts),
        [form.data.custom_amounts],
    );
    const lockedTds =
        isEdit && hire.tds_locked_reason !== null
            ? Number(hire.tds_amount)
            : null;
    const financials = useMemo(
        () =>
            summarizeHireFinancials(
                lineFreights,
                tdsPreview?.applicable_percent ?? null,
                lockedTds,
                customTotal,
            ),
        [lineFreights, tdsPreview, lockedTds, customTotal],
    );
    const existingCustom = isEdit ? customAmountsTotal(hire.custom_amounts) : 0;
    const baselineAdjustmentsNet = isEdit
        ? Number(hire.net_payable) -
          Number(hire.freight_total) +
          Number(hire.tds_amount) -
          existingCustom
        : 0;
    const fixedAdjustmentImpact = useMemo(() => {
        if (!isEdit) {
            return 0;
        }
        const cur = form.data.fixed_adjustments;
        const base = hire.fixed_adjustments;
        const parseMoney = (value: string) =>
            value.trim() === '' ? 0 : Number(value);
        return (
            parseMoney(cur.detention) -
            parseMoney(base.detention) +
            (parseMoney(cur.deviation) - parseMoney(base.deviation)) -
            (parseMoney(cur.misc_expense) - parseMoney(base.misc_expense)) -
            (parseMoney(cur.shortage) - parseMoney(base.shortage)) -
            (parseMoney(cur.damage) - parseMoney(base.damage))
        );
    }, [form.data.fixed_adjustments, hire, isEdit]);
    const netPayable =
        financials.netPayable + baselineAdjustmentsNet + fixedAdjustmentImpact;
    const adjustmentsEditable =
        isEdit && (hire.adjustments_editable ?? false) === true;

    const goodsLabel = goodsRows.map((row) => row.label).join(', ') || '—';
    const unitsLabel = sumUnits(goodsRows.map((row) => row.package_count));
    const actualWeightLabel = sumKgAsMtLabel(
        goodsRows.map((row) => row.actual_weight),
    );
    const chargedWeightLabel = sumKgAsMtLabel(
        goodsRows.map((row) => row.charged_weight ?? row.actual_weight),
    );
    const tdsPercentLabel = tdsPreview
        ? formatPercent(tdsPreview.applicable_percent)
        : '—';
    const tdsAmountLabel =
        financials.tdsAmount !== null
            ? formatAmount(financials.tdsAmount)
            : '—';
    const visibleCustomerFreight =
        permissions.can_view_customer_freight && customer_freight
            ? customer_freight
            : null;
    const profitOrLoss = visibleCustomerFreight
        ? hireProfitOrLoss(
              visibleCustomerFreight.total,
              netPayable,
              financials.tdsAmount,
          )
        : null;
    const profitTone: FinancialTone =
        profitOrLoss !== null && profitOrLoss < 0 ? 'negative' : 'positive';

    const updateLine = (index: number, patch: Partial<LineDraft>) => {
        form.setData(
            'goods_lines',
            form.data.goods_lines.map((line, i) =>
                i === index ? { ...line, ...patch } : line,
            ),
        );
    };

    const addCustomAmountRow = () => {
        form.setData('custom_amounts', [
            ...form.data.custom_amounts,
            { description: '', amount: '' },
        ]);
    };

    const updateCustomAmount = (
        index: number,
        patch: Partial<CustomAmountDraft>,
    ) => {
        form.setData(
            'custom_amounts',
            form.data.custom_amounts.map((row, i) =>
                i === index ? { ...row, ...patch } : row,
            ),
        );
    };

    const removeCustomAmount = (index: number) => {
        form.setData(
            'custom_amounts',
            form.data.custom_amounts.filter((_, i) => i !== index),
        );
    };

    const deliverBaselineRef = useRef(
        isEdit && hire !== undefined
            ? JSON.stringify({
                  remarks: hire.remarks ?? '',
                  goods_lines: initialLines(
                      goodsRows,
                      defaults.rate_type,
                      hire,
                  ),
                  custom_amounts: initialCustomAmounts(hire),
                  fixed_adjustments: { ...hire.fixed_adjustments },
              })
            : '',
    );

    const payload = (data: HireFormData) => ({
        remarks: data.remarks,
        goods_lines: data.goods_lines.map((line) => ({
            lr_goods_row_id: line.lr_goods_row_id,
            rate_type: line.rate_type,
            rate: line.rate,
        })),
        custom_amounts: data.custom_amounts
            .filter(
                (row) =>
                    row.description.trim() !== '' && row.amount.trim() !== '',
            )
            .map((row) => ({
                ...(row.id ? { id: row.id } : {}),
                description: row.description.trim(),
                amount: row.amount,
            })),
        fixed_adjustments:
            isEdit && (hire?.adjustments_editable ?? false)
                ? {
                      detention: data.fixed_adjustments.detention.trim(),
                      deviation: data.fixed_adjustments.deviation.trim(),
                      misc_expense: data.fixed_adjustments.misc_expense.trim(),
                      unloading_weight:
                          data.fixed_adjustments.unloading_weight.trim(),
                      shortage: data.fixed_adjustments.shortage.trim(),
                      damage: data.fixed_adjustments.damage.trim(),
                  }
                : undefined,
    });

    const reviewContext: LorryHireReviewContext = {
        hireNumber: hire?.hire_number ?? null,
        biltyNumber: lorryReceipt.lr_number,
        biltyDate: lorryReceipt.lr_date,
        customer: lorryReceipt.customer_name,
        truck: lorryReceipt.vehicle_registration,
        payee: payee?.name ?? null,
        payeeType: lorryReceipt.payee_type_label ?? null,
        consignor: lorryReceipt.consignor_name,
        consignee: lorryReceipt.consignee_name,
        from: lorryReceipt.loading_station,
        to: lorryReceipt.unloading_station,
        ewayBills: lorryReceipt.eway_bill_numbers ?? [],
    };

    const createReview = (): LorryHireConfirmationReview => ({
        mode: 'create',
        context: reviewContext,
        remarks: form.data.remarks.trim(),
        showCustomerFreight: visibleCustomerFreight !== null,
        goods: goodsRows.map((row, index) => {
            const line = form.data.goods_lines[index];
            const customerLine = visibleCustomerFreight?.lines.find(
                (candidate) => candidate.lr_goods_row_id === row.id,
            );

            return {
                label: row.label,
                chargedWeightKg: row.charged_weight ?? row.actual_weight,
                customerRateType: customerLine?.rate_type
                    ? freightRateTypeLabel(customerLine.rate_type)
                    : null,
                customerRate: customerLine?.rate ?? null,
                customerFreight: customerLine?.customer_freight_amount ?? null,
                transporterRateType: freightRateTypeLabel(line.rate_type),
                transporterRate: line.rate,
                transporterFreight: lineFreights[index],
            };
        }),
        customAmounts: form.data.custom_amounts
            .filter((row) => row.amount.trim() !== '')
            .map((row) => ({
                description: row.description.trim() || '—',
                amount: row.amount,
            })),
        financials: {
            customerFreight: visibleCustomerFreight?.total ?? null,
            transporterFreight: financials.transporterFreight,
            customAmounts: customTotal,
            tdsPercent: tdsPreview?.applicable_percent ?? null,
            tdsAmount: financials.tdsAmount,
            netPayable,
            profitOrLoss,
        },
    });

    const editReview = (
        revision: RevisionPlan,
    ): LorryHireConfirmationReview | null => {
        if (!isEdit) {
            return null;
        }
        const detailChanges = revisionChanges(revision, goodsRows);
        const adjustmentChanges = fixedAdjustmentChanges(
            hire.fixed_adjustments,
            form.data.fixed_adjustments,
        );
        const isImpact = (change: ChangeReview) =>
            change.group === FINANCIAL_IMPACT_GROUP;
        const fieldChanges = detailChanges.filter(
            (change) => !isImpact(change),
        );

        return {
            mode: 'edit',
            context: reviewContext,
            changes: [
                ...fieldChanges,
                ...adjustmentChanges,
                ...detailChanges.filter(isImpact),
            ],
            adjustmentOnly:
                adjustmentChanges.length > 0 && fieldChanges.length === 0,
            editRemark: form.data.edit_remark.trim(),
            revised: {
                netPayable: revision.after.net_payable,
                voucherTotal: revision.reserved_voucher_amount,
                outstanding: revision.after.outstanding_amount,
            },
            tdsLockedReason: revision.tds_locked_reason,
        };
    };

    const review = isEdit
        ? plan !== null
            ? editReview(plan)
            : null
        : createReview();

    const openConfirmation = () => {
        setConfirmErrors([]);
        setConfirmOpen(true);
    };

    const handleSubmit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (submitting.current || form.processing || payee === null) {
            return;
        }
        if (!isEdit) {
            openConfirmation();

            return;
        }
        if (form.data.edit_remark.trim() === '') {
            form.setError(
                'edit_remark',
                'Enter the reason for editing this Lorry Hire.',
            );

            return;
        }
        if (!urls.preview) {
            return;
        }
        form.clearErrors();
        previewRequest.transform(() => payload(form.data));
        void previewRequest.post(urls.preview, {
            onSuccess: (response) => {
                if (!response.changed) {
                    form.setError('goods_lines', 'No changes to save.');

                    return;
                }
                setPlan(response);
                openConfirmation();
            },
            onError: (errors) => {
                form.setError(
                    errors as Partial<Record<keyof HireFormData, string>>,
                );
            },
        });
    };

    const submitHire = (redirectToVoucher: boolean) => {
        if (submitting.current || form.processing) {
            return;
        }
        submitting.current = true;
        setConfirmErrors([]);
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                draft.markSubmittedSuccessfully();
                setConfirmOpen(false);
            },
            onError: (errors: Record<string, string>) =>
                setConfirmErrors([...new Set(Object.values(errors))]),
            onFinish: () => {
                submitting.current = false;
            },
        };
        if (isEdit) {
            form.transform((data) => ({
                ...payload(data),
                edit_remark: data.edit_remark.trim(),
            }));
            form.put(urls.store, options);

            return;
        }
        form.transform((data) => ({
            ...payload(data),
            redirect_to_voucher: redirectToVoucher,
        }));
        form.post(urls.store, options);
    };

    const lineError = (
        index: number,
        field: 'rate_type' | 'rate' | 'custom_amount',
    ) =>
        (form.errors as Record<string, string | undefined>)[
            `goods_lines.${index}.${field}`
        ];

    const title = isEdit
        ? `Edit Good Hire (Lorry Hire) — ${hire.hire_number}`
        : 'Add New Good Hire (Lorry Hire)';
    const busy = form.processing || previewRequest.processing;

    const deliverSnapshot = useMemo(
        () =>
            JSON.stringify({
                remarks: form.data.remarks,
                goods_lines: form.data.goods_lines,
                custom_amounts: form.data.custom_amounts,
                fixed_adjustments: form.data.fixed_adjustments,
            }),
        [form.data],
    );

    const saveForDelivery = () => {
        if (!isEdit || hire === undefined) {
            return;
        }
        if (form.data.edit_remark.trim() === '') {
            form.setError(
                'edit_remark',
                'Enter the reason for editing this Lorry Hire before continuing.',
            );

            return;
        }
        form.clearErrors();
        form.transform((data) => ({
            ...payload(data),
            edit_remark: data.edit_remark.trim(),
        }));
        form.put(urls.store, {
            preserveScroll: true,
            onSuccess: () => {
                router.reload({
                    onSuccess: () => setMemoDeliverOpen(true),
                });
            },
        });
    };

    const memoUrls =
        urls.memo_context && urls.memo_store
            ? {
                  memo_context: urls.memo_context,
                  memo_store: urls.memo_store,
              }
            : null;

    return (
        <>
            <Head
                title={
                    lorryReceipt.lr_number
                        ? `${title} · ${lorryReceipt.lr_number}`
                        : title
                }
            />
            <LrfPage
                title={title}
                backHref={urls.lr_show}
                backLabel={isEdit ? 'Back to Lorry Hire' : 'Back to bilty'}
                actions={
                    isEdit && operational_delivery?.can_mark_delivered ? (
                        <HireEditMarkDelivered
                            canMarkDelivered={
                                operational_delivery.can_mark_delivered
                            }
                            saveInProgress={busy}
                            deliverBaseline={deliverBaselineRef.current}
                            currentPayload={deliverSnapshot}
                            onProceedToMemo={() => setMemoDeliverOpen(true)}
                            onSaveThenDeliver={saveForDelivery}
                            hireNumber={hire?.hire_number ?? null}
                            biltyNumber={lorryReceipt.lr_number}
                        />
                    ) : null
                }
            >
                <LinkedBiltyContextPanel
                    lorryReceipt={lorryReceipt}
                    payeeName={payee?.name ?? null}
                    goodsLabel={goodsLabel}
                    unitsLabel={unitsLabel}
                    actualWeightLabel={actualWeightLabel}
                    chargedWeightLabel={chargedWeightLabel}
                    isEdit={isEdit}
                />

                {payee === null ? (
                    <div
                        className="space-y-3 rounded-md border border-destructive/40 bg-destructive/5 p-4"
                        role="alert"
                    >
                        <p className="text-sm font-medium text-destructive">
                            Lorry Hire cannot be created yet.
                        </p>
                        <p className="text-sm text-foreground">
                            {payeeBlockedReason ??
                                'The Bilty Payee cannot be used for a Lorry Hire.'}
                        </p>
                        <div className="flex flex-wrap gap-2">
                            <Button asChild>
                                <Link href={urls.lr_edit}>Edit Bilty</Link>
                            </Button>
                            <Button asChild variant="outline">
                                <Link href={urls.lr_show}>Cancel</Link>
                            </Button>
                        </div>
                    </div>
                ) : (
                    <form
                        id="lorry-hire-form"
                        className="grid w-full grid-cols-1 gap-3"
                        onSubmit={handleSubmit}
                        noValidate={isEdit}
                    >
                        <div data-testid="lorry-hire-section-hire-charges">
                            <LrfSection
                                step={1}
                                title="Hire Charges"
                                tone="goods"
                            >
                                <HireChargesTable
                                    goodsRows={goodsRows}
                                    lines={form.data.goods_lines}
                                    lineFreights={lineFreights}
                                    rateTypeOptions={rateTypeOptions}
                                    customerFreight={visibleCustomerFreight}
                                    transporterFreightTotal={
                                        financials.transporterFreight
                                    }
                                    lineError={lineError}
                                    onChange={updateLine}
                                />
                                <InputError
                                    message={form.errors.goods_lines}
                                    className="mt-2"
                                />

                                <div className="mt-4">
                                    <LrfSummaryMetrics
                                        className="lrf-summary-metrics--4"
                                        items={[
                                            {
                                                name: 'TR Rate',
                                                value: transporterRateSummary(
                                                    form.data.goods_lines,
                                                ),
                                                testId: 'hire-card-tr-rate',
                                            },
                                            {
                                                name: tdsPreview
                                                    ? `TDS (${tdsPercentLabel})`
                                                    : 'TDS',
                                                value: tdsAmountLabel,
                                                tone: 'warning',
                                                tinted: true,
                                                testId: 'hire-card-tds',
                                            },
                                            {
                                                name: 'Balance',
                                                value: formatAmount(netPayable),
                                                tone:
                                                    netPayable > 0
                                                        ? 'positive'
                                                        : netPayable < 0
                                                          ? 'negative'
                                                          : undefined,
                                                tinted: netPayable !== 0,
                                                testId: 'hire-card-balance',
                                            },
                                            ...(profitOrLoss !== null
                                                ? [
                                                      {
                                                          name:
                                                              profitOrLoss < 0
                                                                  ? 'Loss'
                                                                  : 'Profit',
                                                          value: formatAmount(
                                                              Math.abs(
                                                                  profitOrLoss,
                                                              ),
                                                          ),
                                                          tone: profitTone,
                                                          tinted: true,
                                                          testId: 'hire-card-profit-loss',
                                                      },
                                                  ]
                                                : []),
                                        ]}
                                    />
                                </div>
                            </LrfSection>
                        </div>

                        {adjustmentsEditable ? (
                            <FixedAdjustmentsSection
                                values={form.data.fixed_adjustments}
                                formErrors={
                                    form.errors as Record<string, string>
                                }
                                chargedWeightKg={
                                    goodsRows[0]?.charged_weight ??
                                    goodsRows[0]?.actual_weight ??
                                    null
                                }
                                onChange={(patch) =>
                                    form.setData('fixed_adjustments', {
                                        ...form.data.fixed_adjustments,
                                        ...patch,
                                    })
                                }
                            />
                        ) : null}

                        {isEdit ? (
                            <CustomAmountsSection
                                rows={form.data.custom_amounts}
                                total={customTotal}
                                formError={form.errors.custom_amounts}
                                onAdd={addCustomAmountRow}
                                onChange={updateCustomAmount}
                                onRemove={removeCustomAmount}
                            />
                        ) : null}

                        <div data-testid="lorry-hire-section-optional-details">
                            <LrfSection
                                step={2}
                                title={
                                    isEdit
                                        ? 'Remarks & Edit Reason'
                                        : 'Optional Details'
                                }
                                tone="optional"
                                collapsible={!isEdit}
                                defaultOpen={
                                    isEdit || form.data.remarks.trim() !== ''
                                }
                            >
                                <div className="space-y-1">
                                    <Label htmlFor="remarks">Remark</Label>
                                    <Input
                                        id="remarks"
                                        value={form.data.remarks}
                                        onChange={(event) =>
                                            form.setData(
                                                'remarks',
                                                event.target.value,
                                            )
                                        }
                                        maxLength={2000}
                                        placeholder="Optional"
                                    />
                                    <InputError message={form.errors.remarks} />
                                </div>

                                {isEdit ? (
                                    <div className="mt-3 space-y-1">
                                        <Label htmlFor="edit_remark" required>
                                            Edit Remark
                                        </Label>
                                        <Input
                                            id="edit_remark"
                                            value={form.data.edit_remark}
                                            onChange={(event) =>
                                                form.setData(
                                                    'edit_remark',
                                                    event.target.value,
                                                )
                                            }
                                            maxLength={2000}
                                            placeholder="Why is this Lorry Hire being changed?"
                                            aria-invalid={
                                                Boolean(
                                                    form.errors.edit_remark,
                                                ) || undefined
                                            }
                                        />
                                        <InputError
                                            message={form.errors.edit_remark}
                                        />
                                    </div>
                                ) : null}
                            </LrfSection>
                        </div>

                        {isEdit ? (
                            <div data-testid="lorry-hire-section-financial-summary">
                                <LrfSection
                                    step={3}
                                    title="Financial summary"
                                    tone="optional"
                                >
                                    <LrfSummaryMetrics
                                        items={[
                                            {
                                                name: 'Transporter Freight',
                                                value: formatAmount(
                                                    financials.transporterFreight,
                                                ),
                                                tone: 'info',
                                            },
                                            ...(customTotal !== 0
                                                ? [
                                                      {
                                                          name: 'Custom Amounts',
                                                          value: formatAmount(
                                                              customTotal,
                                                          ),
                                                      },
                                                  ]
                                                : []),
                                            {
                                                name: `Applicable TDS (${tdsPercentLabel})`,
                                                value: tdsAmountLabel,
                                                tone: 'warning',
                                            },
                                            ...(isEdit &&
                                            baselineAdjustmentsNet +
                                                fixedAdjustmentImpact !==
                                                0
                                                ? [
                                                      {
                                                          name: 'Freight Adjustments',
                                                          value: formatAmount(
                                                              baselineAdjustmentsNet +
                                                                  fixedAdjustmentImpact,
                                                          ),
                                                      },
                                                  ]
                                                : []),
                                            {
                                                name: 'Net Payable',
                                                value: formatAmount(netPayable),
                                                hero: !isEdit,
                                            },
                                            ...(isEdit
                                                ? [
                                                      {
                                                          name: 'Paid / adjusted',
                                                          value: formatAmount(
                                                              hire.settled_amount,
                                                          ),
                                                          tone: toneWhenNonZero(
                                                              hire.settled_amount,
                                                              'positive',
                                                          ),
                                                      },
                                                      {
                                                          name: 'Negative Adjusted Amount',
                                                          value: formatAmount(
                                                              hire.negative_adjusted_amount ??
                                                                  '0.00',
                                                          ),
                                                          tone: toneWhenNonZero(
                                                              hire.negative_adjusted_amount,
                                                              'negative',
                                                          ),
                                                      },
                                                      {
                                                          name: 'Revised Outstanding',
                                                          value: formatAmount(
                                                              netPayable -
                                                                  Number(
                                                                      hire.settled_amount,
                                                                  ),
                                                          ),
                                                          hero: true,
                                                      },
                                                  ]
                                                : []),
                                        ]}
                                    />
                                    {isEdit && hire.tds_locked_reason ? (
                                        <p className="mt-2 text-xs text-muted-foreground">
                                            {hire.tds_locked_reason}
                                        </p>
                                    ) : null}
                                    {isEdit && hire.has_unloading_adjustment ? (
                                        <p className="mt-1 text-xs text-muted-foreground">
                                            An unloading weight adjustment
                                            applies; the final freight is
                                            confirmed on review.
                                        </p>
                                    ) : null}
                                </LrfSection>
                            </div>
                        ) : null}

                        <LrfActions>
                            <CreateFormDraftClearButton
                                enabled={!isEdit}
                                disabled={busy}
                                onClear={draft.clearDraftAndReload}
                            />
                            <Button
                                asChild
                                type="button"
                                variant="outline"
                                disabled={busy}
                                className="lrf-btn lrf-btn--outline"
                            >
                                <Link href={urls.lr_show}>Cancel</Link>
                            </Button>
                            <Button
                                type="submit"
                                disabled={busy}
                                className="lrf-btn lrf-btn--brand"
                            >
                                {isEdit
                                    ? busy
                                        ? 'Checking…'
                                        : 'Review changes'
                                    : form.processing
                                      ? 'Creating…'
                                      : 'Create Lorry Hire'}
                            </Button>
                        </LrfActions>
                    </form>
                )}

                <LorryHireConfirmationDialog
                    open={confirmOpen && review !== null}
                    onOpenChange={setConfirmOpen}
                    review={review}
                    processing={form.processing}
                    errors={confirmErrors}
                    onConfirm={() => submitHire(false)}
                    secondaryAction={
                        !isEdit && permissions.can_create_voucher
                            ? {
                                  label: 'Create & Record Voucher',
                                  onClick: () => submitHire(true),
                              }
                            : undefined
                    }
                />
            </LrfPage>

            {isEdit &&
            memoDeliverOpen &&
            memoUrls &&
            operational_delivery?.lorry_receipt_id ? (
                <MemoPodDialog
                    open={memoDeliverOpen}
                    onOpenChange={setMemoDeliverOpen}
                    lorryReceiptIds={[operational_delivery.lorry_receipt_id]}
                    urls={memoUrls}
                    markDelivered
                    onAssigned={() => {
                        setMemoDeliverOpen(false);
                        router.reload();
                    }}
                />
            ) : null}
        </>
    );
}
