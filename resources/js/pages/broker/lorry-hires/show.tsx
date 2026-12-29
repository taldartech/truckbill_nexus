import { Head, Link, useForm } from '@inertiajs/react';
import { DocumentCommunicationPanel } from '@/components/communications/document-communication-panel';
import type { DocumentCommunicationSummary } from '@/components/communications/types';
import { AppIconAction } from '@/components/app-icon-action';
import { MarkDeliveredDialog } from '@/components/broker/mark-delivered-dialog';
import { MemoPodDialog } from '@/components/broker/memo-pod-dialog';
import { VoucherPaymentDialog } from '@/components/broker/voucher-payment-dialog';
import {
    FbDetailCard,
    FbDetailLayout,
    FbDetailPage,
    FbFinancialSummary,
    FbInfoGrid,
    FbInfoItem,
    FbRouteCard,
} from '@/components/fb-detail';
import {
    ArrowLeft,
    ExternalLink,
    FileText,
    PackageCheck,
    Pencil,
    Printer,
    ReceiptText,
    Wallet,
} from 'lucide-react';
import { DisplayDate } from '@/components/display-date';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import {
    formatAmount,
    formatKgAsMt,
    formatPercent,
    formatQuantity,
    formatRate,
    formatWeightMt,
} from '@/lib/display-format';
import { financialToneClass, toneWhenNonZero } from '@/lib/financial-tone';
import type { FinancialTone } from '@/lib/financial-tone';
import { cn } from '@/lib/utils';
import { useMemo, useState } from 'react';
import {
    LorryHireCancelDialog,
    type LorryHireCancelReview,
} from '@/components/broker/lorry-hire-cancel-dialog';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type GoodsLine = {
    id: string;
    goods_type_name?: string | null;
    goods_description: string | null;
    goods_label?: string | null;
    rate_type: string;
    rate_type_label?: string | null;
    rate: string | null;
    freight_amount: string | null;
    loading_weight: string | null;
    is_fixed_amount: boolean;
};

type RevisionRow = {
    id: string;
    created_at: string | null;
    created_by: string | null;
    remark: string;
    freight_before: string | null;
    freight_after: string | null;
    tds_before: string | null;
    tds_after: string | null;
    net_payable_before: string | null;
    net_payable_after: string | null;
};

type AdjustmentRow = {
    id: string;
    type: string;
    amount: string | null;
    previous_weight: string | null;
    new_weight: string | null;
    quantity: string | null;
    rate: string | null;
    reason: string | null;
    created_at: string | null;
};

type Props = {
    lorryHire: {
        id: string;
        hire_number: string;
        status: string;
        lr_number: string | null;
        lr_date?: string | null;
        from_station_name: string | null;
        to_station_name: string | null;
        billing_customer_name?: string | null;
        consignor_name?: string | null;
        consignee_name?: string | null;
        vehicle_registration: string | null;
        transporter_name: string | null;
        customer_freight_total?: string | null;
        remarks: string | null;
        freight_total: string | null;
        tds_percent: string | null;
        tds_amount: string | null;
        net_payable: string | null;
        outstanding_amount: string | null;
        balance_due?: string | null;
        negative_adjusted_amount?: string | null;
        remaining_payable?: string | null;
        active_voucher_amount?: string | null;
        reserved_voucher_amount?: string | null;
        paid_voucher_amount?: string | null;
        in_progress_voucher_amount?: string | null;
        payee_type?: string | null;
        payee_type_label?: string | null;
        goods_lines: GoodsLine[];
        custom_amounts: Array<{
            id: string;
            description: string;
            amount: string | null;
        }>;
        custom_amounts_total?: string | null;
        tds_declaration_submitted: boolean | null;
        created_at: string | null;
        cancelled_at: string | null;
        cancellation_remark: string | null;
        settle_outstanding: boolean | null;
        vouchers?: Array<{
            id: string;
            voucher_number: string;
            voucher_date: string | null;
            payment_type: string;
            payment_type_value?: string;
            payment_mode: string | null;
            payment_mode_value?: string | null;
            amount: string | null;
            status: string;
            bank_cash_account_name: string | null;
            pump_reference: string | null;
            linked_bilty_group_id: string | null;
            is_combined: boolean;
            urls: { show: string };
        }>;
    };
    linkedGroup?: {
        id: string;
        group_number: string;
        member_count: number;
        combined_amount: string | null;
        shortage_amount: string | null;
        damage_amount: string | null;
        show_url: string;
    } | null;
    cancelPreview: {
        hire_number?: string;
        transporter_name?: string | null;
        freight_total: string;
        tds_amount: string;
        net_payable: string;
        paid_voucher_amount?: string;
        pending_voucher_amount?: string;
        in_progress_voucher_amount?: string;
        unpaid_balance?: string;
        outstanding_amount: string;
        eligible_paid_voucher_settlement?: string;
        eligible_advance_restore?: string;
        eligible_settlement_total?: string;
        can_settle_to_book?: boolean;
        settle_yes_description: string;
        settle_no_description: string;
        adjustments: Array<{
            id: string;
            type: string;
            amount: string;
            reason: string | null;
        }>;
        vouchers: Array<{
            id: string;
            voucher_number: string;
            amount: string;
            status: string;
        }>;
    } | null;
    adjustments: AdjustmentRow[];
    revisions?: RevisionRow[];
    adjustmentTypeOptions: Array<{ value: string; label: string }>;
    fixed_adjustments: {
        detention: string;
        deviation: string;
        misc_expense: string;
        unloading_weight: string;
        shortage: string;
        damage: string;
    };
    delivery: {
        status: string | null;
        is_delivered: boolean;
        memo_number: string | null;
        memo_date: string | null;
        pod_number: string | null;
        delivery_date: string | null;
        lr_delivered_at: string | null;
        lr_status: string | null;
        can_mark_delivered?: boolean;
        can_assign_memo?: boolean;
        lorry_receipt_id?: string | null;
    };
    permissions: {
        can_cancel?: boolean;
        can_create_adjustment?: boolean;
        can_view_adjustment?: boolean;
        can_manage_delivery?: boolean;
        can_correct_memo?: boolean;
        can_pay?: boolean;
        can_pay_combined?: boolean;
        can_edit?: boolean;
    };
    urls: {
        index: string;
        lr_show: string;
        adjustment_store: string;
        deliveries: string;
        payment_context: string | null;
        voucher_store: string | null;
        cancel: string | null;
        edit?: string | null;
        print?: string;
        memo_print?: string | null;
        memo_update?: string;
        memo_context?: string | null;
        memo_store?: string | null;
    };
    communication?: DocumentCommunicationSummary | null;
};

function formatStatusLabel(value: string | null | undefined): string {
    if (!value) {
        return '—';
    }

    return value
        .trim()
        .replace(/_/g, ' ')
        .replace(/\b\w/g, (char) => char.toUpperCase());
}

export default function LorryHireShow({
    lorryHire,
    cancelPreview,
    adjustments,
    revisions = [],
    fixed_adjustments,
    delivery,
    linkedGroup = null,
    permissions,
    urls,
    communication = null,
}: Props) {
    const [markDeliveredOpen, setMarkDeliveredOpen] = useState(false);
    /** `deliver`: Mark as Delivered → Yes (deliver + assign); `assign`: Memo / POD only. */
    const [memoPodMode, setMemoPodMode] = useState<'assign' | 'deliver' | null>(
        null,
    );
    const memoPodUrls =
        delivery.lorry_receipt_id && urls.memo_context && urls.memo_store
            ? { memo_context: urls.memo_context, memo_store: urls.memo_store }
            : null;
    const deliveryStatusLabel = delivery.is_delivered
        ? 'Delivered'
        : 'In Progress';
    const [paymentOpen, setPaymentOpen] = useState(
        () =>
            Boolean(permissions.can_pay) &&
            typeof window !== 'undefined' &&
            new URLSearchParams(window.location.search).get('pay') === '1',
    );
    const closePayment = (open: boolean) => {
        setPaymentOpen(open);
        if (!open && window.location.search.includes('pay=1')) {
            window.history.replaceState(
                window.history.state,
                '',
                window.location.pathname,
            );
        }
    };
    const [cancelConfirmOpen, setCancelConfirmOpen] = useState(false);
    const [cancelErrors, setCancelErrors] = useState<string[]>([]);

    const cancelForm = useForm({
        reason: '',
        settle_outstanding: (cancelPreview?.can_settle_to_book ??
            false) as boolean,
    });
    const memoForm = useForm({
        memo_number: delivery.memo_number ?? '',
        remark: '',
    });

    const cancelReview: LorryHireCancelReview | null = cancelPreview
        ? {
              hireNumber: lorryHire.hire_number,
              biltyNumber: lorryHire.lr_number,
              truck: lorryHire.vehicle_registration,
              transporter:
                  cancelPreview.transporter_name ?? lorryHire.transporter_name,
              netPayable: cancelPreview.net_payable,
              paidVoucherAmount: cancelPreview.paid_voucher_amount ?? '0',
              pendingVoucherAmount: String(
                  Number(cancelPreview.pending_voucher_amount ?? 0) +
                      Number(cancelPreview.in_progress_voucher_amount ?? 0),
              ),
              unpaidBalance:
                  cancelPreview.unpaid_balance ??
                  cancelPreview.outstanding_amount,
              eligibleSettlement:
                  cancelPreview.eligible_settlement_total ?? '0',
              settlementOutcome:
                  cancelPreview.can_settle_to_book &&
                  cancelForm.data.settle_outstanding
                      ? cancelPreview.settle_yes_description
                      : cancelPreview.settle_no_description,
              vouchers: cancelPreview.vouchers.map((voucher) => ({
                  id: voucher.id,
                  number: voucher.voucher_number,
                  status: formatStatusLabel(voucher.status),
                  amount: voucher.amount,
              })),
              reason: cancelForm.data.reason.trim(),
          }
        : null;

    const submitCancel = () => {
        if (!urls.cancel) {
            return;
        }
        setCancelErrors([]);
        cancelForm.post(urls.cancel, {
            preserveScroll: true,
            onSuccess: () => setCancelConfirmOpen(false),
            onError: (errors) =>
                setCancelErrors([...new Set(Object.values(errors))]),
        });
    };

    const goodsLabel = useMemo(() => {
        const first = lorryHire.goods_lines[0];
        if (!first) {
            return '—';
        }
        if (lorryHire.goods_lines.length > 1) {
            return `${first.goods_label ?? first.goods_type_name ?? 'Goods'} +${lorryHire.goods_lines.length - 1}`;
        }
        return first.goods_label ?? first.goods_type_name ?? '—';
    }, [lorryHire.goods_lines]);

    const totalWeightMt = useMemo(() => {
        const kg = lorryHire.goods_lines.reduce(
            (sum, line) => sum + Number(line.loading_weight ?? 0),
            0,
        );
        return formatKgAsMt(kg);
    }, [lorryHire.goods_lines]);

    const balanceDueNumber = Number(
        lorryHire.balance_due ?? lorryHire.outstanding_amount ?? NaN,
    );
    const balanceDue =
        Number.isFinite(balanceDueNumber) && balanceDueNumber > 0;
    const cleared = Number.isFinite(balanceDueNumber) && balanceDueNumber <= 0;

    return (
        <>
            <Head title={`Lorry Hire ${lorryHire.hire_number}`} />
            <FbDetailPage className="freight-booking-show">
                {lorryHire.status === 'cancelled' ? (
                    <div
                        className="mb-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900"
                        role="alert"
                    >
                        <strong>Cancelled good hire</strong>
                        <div className="text-xs">
                            {lorryHire.cancellation_remark ??
                                'This booking cannot be modified.'}
                        </div>
                    </div>
                ) : null}

                <FbDetailLayout
                    main={
                        <>
                            <FbDetailCard
                                title={`Good hire ${lorryHire.hire_number}`}
                                actions={
                                    <>
                                        <AppIconAction
                                            icon={ArrowLeft}
                                            label="Back to list"
                                            href={urls.index}
                                            variant="outline"
                                            size="sm"
                                        />
                                        <AppIconAction
                                            icon={FileText}
                                            label="Open bilty"
                                            href={urls.lr_show}
                                            variant="info"
                                            size="sm"
                                        />
                                        {permissions.can_edit && urls.edit ? (
                                            <AppIconAction
                                                icon={Pencil}
                                                label="Edit Lorry Hire"
                                                href={urls.edit}
                                                variant="outline"
                                                size="sm"
                                            />
                                        ) : null}
                                        {urls.print ? (
                                            <AppIconAction
                                                icon={Printer}
                                                label="Print good hire"
                                                href={urls.print}
                                                external
                                                variant="outline"
                                                size="sm"
                                            />
                                        ) : null}
                                        {urls.memo_print ? (
                                            <AppIconAction
                                                icon={Printer}
                                                label="Print memo"
                                                href={urls.memo_print}
                                                external
                                                variant="outline"
                                                size="sm"
                                            />
                                        ) : null}
                                        {delivery.can_mark_delivered &&
                                        memoPodUrls ? (
                                            <AppIconAction
                                                icon={PackageCheck}
                                                label="Mark as Delivered"
                                                onClick={() =>
                                                    setMarkDeliveredOpen(true)
                                                }
                                                variant="primary"
                                                size="sm"
                                            />
                                        ) : null}
                                        {delivery.can_assign_memo &&
                                        memoPodUrls ? (
                                            <AppIconAction
                                                icon={ReceiptText}
                                                label="Assign Memo / POD"
                                                onClick={() =>
                                                    setMemoPodMode('assign')
                                                }
                                                variant="outline"
                                                size="sm"
                                            />
                                        ) : null}
                                        {permissions.can_pay ? (
                                            <AppIconAction
                                                icon={Wallet}
                                                label="Voucher Payment"
                                                onClick={() =>
                                                    setPaymentOpen(true)
                                                }
                                                variant="default"
                                                size="sm"
                                            />
                                        ) : null}
                                        {linkedGroup &&
                                        permissions.can_pay_combined ? (
                                            <AppIconAction
                                                icon={Wallet}
                                                label="Combined Payment"
                                                href={linkedGroup.show_url}
                                                variant="default"
                                                size="sm"
                                            />
                                        ) : null}
                                    </>
                                }
                            >
                                <FbInfoGrid>
                                    <FbInfoItem
                                        label="LR Number"
                                        value={lorryHire.lr_number}
                                        accent
                                    />
                                    <FbInfoItem
                                        label="GR Date"
                                        value={
                                            <DisplayDate
                                                value={lorryHire.lr_date}
                                            />
                                        }
                                    />
                                    <FbInfoItem
                                        label="Goods"
                                        value={goodsLabel}
                                    />
                                    <FbInfoItem
                                        label="Weight"
                                        value={totalWeightMt}
                                    />
                                    <FbInfoItem
                                        label="Truck"
                                        value={lorryHire.vehicle_registration}
                                        accent
                                    />
                                    <FbInfoItem
                                        label="Payee"
                                        value={lorryHire.transporter_name}
                                        sub={
                                            lorryHire.tds_percent
                                                ? `TDS ${formatPercent(lorryHire.tds_percent)}`
                                                : undefined
                                        }
                                    />
                                    <FbInfoItem
                                        label="Payee Type"
                                        value={
                                            lorryHire.payee_type_label ?? '—'
                                        }
                                    />
                                    <FbInfoItem
                                        label="Customer"
                                        value={lorryHire.billing_customer_name}
                                    />
                                    <FbInfoItem
                                        label="Delivery"
                                        value={deliveryStatusLabel}
                                    />
                                    <FbInfoItem
                                        label="Consignor"
                                        value={lorryHire.consignor_name}
                                    />
                                    <FbInfoItem
                                        label="Consignee"
                                        value={lorryHire.consignee_name}
                                    />
                                    <FbInfoItem
                                        label="Memo"
                                        value={delivery.memo_number}
                                    />
                                    <FbInfoItem
                                        label="POD"
                                        value={delivery.pod_number}
                                    />
                                    {lorryHire.remarks ? (
                                        <FbInfoItem
                                            label="Remark"
                                            value={lorryHire.remarks}
                                            full
                                        />
                                    ) : null}
                                </FbInfoGrid>
                            </FbDetailCard>

                            <FbRouteCard
                                from={lorryHire.from_station_name ?? '—'}
                                to={lorryHire.to_station_name ?? '—'}
                                customer={
                                    lorryHire.billing_customer_name ?? '—'
                                }
                                payee={lorryHire.transporter_name ?? '—'}
                                lrAmount={
                                    lorryHire.customer_freight_total
                                        ? formatAmount(
                                              lorryHire.customer_freight_total,
                                          )
                                        : null
                                }
                            />

                            <FbDetailCard title="Hire Charges">
                                <div className="overflow-x-auto px-4 py-3">
                                    <table className="min-w-full text-sm">
                                        <thead>
                                            <tr className="text-left text-xs text-slate-500">
                                                <th className="px-2 py-2">
                                                    Description
                                                </th>
                                                <th className="px-2 py-2">
                                                    Rate type
                                                </th>
                                                <th className="px-2 py-2">
                                                    Rate
                                                </th>
                                                <th className="px-2 py-2">
                                                    Weight
                                                </th>
                                                <th className="px-2 py-2">
                                                    Transporter Freight
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {lorryHire.goods_lines.map(
                                                (line) => (
                                                    <tr
                                                        key={line.id}
                                                        className="border-t border-slate-100"
                                                    >
                                                        <td className="px-2 py-2">
                                                            {line.goods_label ??
                                                                line.goods_description ??
                                                                line.goods_type_name ??
                                                                '—'}
                                                        </td>
                                                        <td className="px-2 py-2">
                                                            {line.rate_type_label ??
                                                                line.rate_type}
                                                        </td>
                                                        <td className="px-2 py-2 tabular-nums">
                                                            {formatRate(
                                                                line.rate,
                                                            )}
                                                        </td>
                                                        <td className="px-2 py-2">
                                                            {formatKgAsMt(
                                                                line.loading_weight,
                                                            )}
                                                        </td>
                                                        <td className="px-2 py-2 font-medium tabular-nums">
                                                            {formatAmount(
                                                                line.freight_amount,
                                                            )}
                                                        </td>
                                                    </tr>
                                                ),
                                            )}
                                        </tbody>
                                    </table>
                                </div>
                                {lorryHire.custom_amounts.length > 0 ? (
                                    <div className="border-t border-slate-100 px-4 py-3">
                                        <p className="mb-2 text-xs font-medium text-slate-600">
                                            Custom Amounts
                                        </p>
                                        <div className="overflow-x-auto">
                                            <table className="min-w-full text-sm">
                                                <thead>
                                                    <tr className="text-left text-xs text-slate-500">
                                                        <th className="px-2 py-1">
                                                            Particulars
                                                        </th>
                                                        <th className="px-2 py-1">
                                                            Amount (+/−)
                                                        </th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {lorryHire.custom_amounts.map(
                                                        (row) => (
                                                            <tr
                                                                key={row.id}
                                                                className="border-t border-slate-100"
                                                            >
                                                                <td className="px-2 py-1">
                                                                    {
                                                                        row.description
                                                                    }
                                                                </td>
                                                                <td className="px-2 py-1 tabular-nums">
                                                                    {formatAmount(
                                                                        row.amount,
                                                                    )}
                                                                </td>
                                                            </tr>
                                                        ),
                                                    )}
                                                </tbody>
                                            </table>
                                        </div>
                                        {lorryHire.custom_amounts_total ? (
                                            <p className="mt-2 text-xs text-slate-600">
                                                Custom Amounts total:{' '}
                                                {formatAmount(
                                                    lorryHire.custom_amounts_total,
                                                )}
                                            </p>
                                        ) : null}
                                    </div>
                                ) : null}
                            </FbDetailCard>

                            {revisions.length > 0 ? (
                                <FbDetailCard title="Edit History">
                                    <div className="overflow-x-auto px-4 py-3">
                                        <table className="min-w-full text-sm">
                                            <thead>
                                                <tr className="text-left text-xs text-slate-500">
                                                    <th className="px-2 py-2">
                                                        When
                                                    </th>
                                                    <th className="px-2 py-2">
                                                        By
                                                    </th>
                                                    <th className="px-2 py-2">
                                                        Freight
                                                    </th>
                                                    <th className="px-2 py-2">
                                                        TDS
                                                    </th>
                                                    <th className="px-2 py-2">
                                                        Net Payable
                                                    </th>
                                                    <th className="px-2 py-2">
                                                        Remark
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {revisions.map((revision) => (
                                                    <tr
                                                        key={revision.id}
                                                        className="border-t border-slate-100 align-top"
                                                    >
                                                        <td className="px-2 py-2 whitespace-nowrap">
                                                            {revision.created_at ??
                                                                '—'}
                                                        </td>
                                                        <td className="px-2 py-2">
                                                            {revision.created_by ??
                                                                '—'}
                                                        </td>
                                                        <td className="px-2 py-2 tabular-nums">
                                                            {revision.freight_before ??
                                                                '—'}{' '}
                                                            →{' '}
                                                            {revision.freight_after ??
                                                                '—'}
                                                        </td>
                                                        <td className="px-2 py-2 tabular-nums">
                                                            {revision.tds_before ??
                                                                '—'}{' '}
                                                            →{' '}
                                                            {revision.tds_after ??
                                                                '—'}
                                                        </td>
                                                        <td className="px-2 py-2 tabular-nums">
                                                            {revision.net_payable_before ??
                                                                '—'}{' '}
                                                            →{' '}
                                                            {revision.net_payable_after ??
                                                                '—'}
                                                        </td>
                                                        <td className="px-2 py-2 break-words">
                                                            {revision.remark}
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                </FbDetailCard>
                            ) : null}

                            <FbDetailCard title="Freight Adjustments">
                                {permissions.can_edit && urls.edit ? (
                                    <p className="border-b border-slate-100 px-4 py-3 text-sm text-muted-foreground">
                                        Detention, deviation, misc. expense,
                                        unloading weight, shortage and damage
                                        are edited on{' '}
                                        <a
                                            href={urls.edit}
                                            className="font-medium text-[#2FB36F] underline-offset-2 hover:underline"
                                        >
                                            Lorry Hire Edit
                                        </a>
                                        .
                                    </p>
                                ) : null}
                                <div
                                    className="lrf-grid lrf-grid--6 border-b border-slate-100 px-4 py-3"
                                    data-testid="lorry-hire-fixed-adjustments-readonly"
                                >
                                    <FbInfoItem
                                        label="Detention"
                                        value={
                                            fixed_adjustments.detention || '—'
                                        }
                                    />
                                    <FbInfoItem
                                        label="Deviation"
                                        value={
                                            fixed_adjustments.deviation || '—'
                                        }
                                    />
                                    <FbInfoItem
                                        label="Misc. Expense"
                                        value={
                                            fixed_adjustments.misc_expense ||
                                            '—'
                                        }
                                    />
                                    <FbInfoItem
                                        label="Unloading Wt."
                                        value={
                                            fixed_adjustments.unloading_weight ||
                                            '—'
                                        }
                                    />
                                    <FbInfoItem
                                        label="Shortage Amt."
                                        value={
                                            fixed_adjustments.shortage || '—'
                                        }
                                    />
                                    <FbInfoItem
                                        label="Damage Amt."
                                        value={fixed_adjustments.damage || '—'}
                                    />
                                </div>
                                {permissions.can_view_adjustment ? (
                                    <div className="overflow-x-auto px-4 pb-3">
                                        <table className="min-w-full text-sm">
                                            <thead>
                                                <tr className="text-left text-xs text-slate-500">
                                                    <th className="px-2 py-2">
                                                        Type
                                                    </th>
                                                    <th className="px-2 py-2">
                                                        Amount
                                                    </th>
                                                    <th className="px-2 py-2">
                                                        Weights
                                                    </th>
                                                    <th className="px-2 py-2">
                                                        When
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {adjustments.map((row) => (
                                                    <tr
                                                        key={row.id}
                                                        className="border-t border-slate-100"
                                                    >
                                                        <td className="px-2 py-2">
                                                            {row.type}
                                                        </td>
                                                        <td className="px-2 py-2">
                                                            {formatAmount(
                                                                row.amount,
                                                            )}
                                                        </td>
                                                        <td className="px-2 py-2 text-xs text-muted-foreground">
                                                            {row.previous_weight
                                                                ? `${formatWeightMt(row.previous_weight)} → ${formatWeightMt(row.new_weight)}`
                                                                : row.quantity
                                                                  ? `Qty ${formatQuantity(row.quantity)} @ ${formatRate(row.rate)}`
                                                                  : '—'}
                                                        </td>
                                                        <td className="px-2 py-2">
                                                            {row.created_at ??
                                                                '—'}
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                        {adjustments.length === 0 ? (
                                            <p className="px-2 py-3 text-sm text-muted-foreground">
                                                No adjustments yet.
                                            </p>
                                        ) : null}
                                    </div>
                                ) : null}
                            </FbDetailCard>

                            <FbDetailCard title="Delivery / Memo / POD">
                                {permissions.can_correct_memo &&
                                delivery.memo_number &&
                                urls.memo_update ? (
                                    <form
                                        className="space-y-3 border-b border-slate-100 px-4 py-3"
                                        data-testid="memo-id-correction"
                                        onSubmit={(event) => {
                                            event.preventDefault();
                                            memoForm.post(urls.memo_update!, {
                                                preserveScroll: true,
                                            });
                                        }}
                                    >
                                        <p className="text-sm text-muted-foreground">
                                            Correct the assigned Memo ID.
                                            Delivery status is unchanged.
                                        </p>
                                        <div className="grid gap-3 sm:grid-cols-2">
                                            <div className="space-y-1">
                                                <Label
                                                    htmlFor="memo_number_edit"
                                                    required
                                                >
                                                    Memo ID
                                                </Label>
                                                <Input
                                                    id="memo_number_edit"
                                                    value={
                                                        memoForm.data
                                                            .memo_number
                                                    }
                                                    onChange={(event) =>
                                                        memoForm.setData(
                                                            'memo_number',
                                                            event.target.value,
                                                        )
                                                    }
                                                />
                                                <InputError
                                                    message={
                                                        memoForm.errors
                                                            .memo_number
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label
                                                    htmlFor="memo_remark"
                                                    required
                                                >
                                                    Audit remark
                                                </Label>
                                                <Input
                                                    id="memo_remark"
                                                    value={memoForm.data.remark}
                                                    onChange={(event) =>
                                                        memoForm.setData(
                                                            'remark',
                                                            event.target.value,
                                                        )
                                                    }
                                                />
                                                <InputError
                                                    message={
                                                        memoForm.errors.remark
                                                    }
                                                />
                                            </div>
                                        </div>
                                        <div className="flex justify-end">
                                            <Button
                                                type="submit"
                                                disabled={memoForm.processing}
                                                variant="outline"
                                            >
                                                Update Memo ID
                                            </Button>
                                        </div>
                                    </form>
                                ) : null}
                                <FbInfoGrid>
                                    <FbInfoItem
                                        label="LR status"
                                        value={formatStatusLabel(
                                            delivery.lr_status,
                                        )}
                                    />
                                    <FbInfoItem
                                        label="Delivery Status"
                                        value={deliveryStatusLabel}
                                    />
                                    <FbInfoItem
                                        label="Delivery Date"
                                        value={
                                            delivery.delivery_date ??
                                            delivery.lr_delivered_at
                                        }
                                    />
                                    <FbInfoItem
                                        label="Memo / POD"
                                        value={
                                            delivery.memo_number ??
                                            'Not Assigned'
                                        }
                                    />
                                    <FbInfoItem
                                        label="Memo Date"
                                        value={delivery.memo_date}
                                    />
                                    <FbInfoItem
                                        label="POD"
                                        value={delivery.pod_number}
                                    />
                                </FbInfoGrid>
                                {delivery.can_mark_delivered ||
                                delivery.can_assign_memo ? null : permissions.can_manage_delivery ? (
                                    <div className="border-t border-slate-100 px-4 py-3">
                                        <AppIconAction
                                            icon={ExternalLink}
                                            label="Open Delivery / Memo workspace"
                                            href={urls.deliveries}
                                            variant="secondary"
                                            size="sm"
                                        />
                                    </div>
                                ) : null}
                            </FbDetailCard>

                            {linkedGroup ? (
                                <FbDetailCard title="Linked Bilty Group">
                                    <FbInfoGrid>
                                        <FbInfoItem
                                            label="Group Number"
                                            value={linkedGroup.group_number}
                                            accent
                                        />
                                        <FbInfoItem
                                            label="Bilties"
                                            value={String(
                                                linkedGroup.member_count,
                                            )}
                                        />
                                        <FbInfoItem
                                            label="Combined Amount"
                                            value={formatAmount(
                                                linkedGroup.combined_amount,
                                            )}
                                        />
                                        <FbInfoItem
                                            label="Shortage Amount"
                                            value={formatAmount(
                                                linkedGroup.shortage_amount,
                                            )}
                                        />
                                        <FbInfoItem
                                            label="Damage Amount"
                                            value={formatAmount(
                                                linkedGroup.damage_amount,
                                            )}
                                        />
                                    </FbInfoGrid>
                                    {permissions.can_pay_combined ? (
                                        <div className="border-t border-slate-100 px-4 py-3">
                                            <AppIconAction
                                                icon={Wallet}
                                                label="Combined Payment"
                                                href={linkedGroup.show_url}
                                                variant="default"
                                                size="sm"
                                            />
                                        </div>
                                    ) : null}
                                </FbDetailCard>
                            ) : null}

                            <FbDetailCard title="Payment History">
                                {(lorryHire.vouchers ?? []).length === 0 ? (
                                    <p className="px-4 py-3 text-sm text-muted-foreground">
                                        No payments recorded yet.
                                    </p>
                                ) : (
                                    <div className="overflow-x-auto px-4 py-3">
                                        <table className="min-w-full text-sm">
                                            <thead>
                                                <tr className="text-left text-xs text-slate-500">
                                                    <th className="px-2 py-2">
                                                        Voucher
                                                    </th>
                                                    <th className="px-2 py-2">
                                                        Date
                                                    </th>
                                                    <th className="px-2 py-2">
                                                        Type / Mode
                                                    </th>
                                                    <th className="px-2 py-2">
                                                        Account / Pump
                                                    </th>
                                                    <th className="px-2 py-2">
                                                        Status
                                                    </th>
                                                    <th className="px-2 py-2 text-end">
                                                        Amount
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {(lorryHire.vouchers ?? []).map(
                                                    (voucher) => (
                                                        <tr
                                                            key={voucher.id}
                                                            className="border-t border-slate-100"
                                                        >
                                                            <td className="px-2 py-2 font-medium">
                                                                <Link
                                                                    href={
                                                                        voucher
                                                                            .urls
                                                                            .show
                                                                    }
                                                                    className="text-[#2FB36F] underline-offset-2 hover:underline"
                                                                >
                                                                    {
                                                                        voucher.voucher_number
                                                                    }
                                                                </Link>
                                                            </td>
                                                            <td className="px-2 py-2 whitespace-nowrap">
                                                                {voucher.voucher_date ??
                                                                    '—'}
                                                            </td>
                                                            <td className="px-2 py-2">
                                                                {
                                                                    voucher.payment_type
                                                                }{' '}
                                                                /{' '}
                                                                {voucher.payment_mode ??
                                                                    '—'}
                                                            </td>
                                                            <td className="px-2 py-2">
                                                                {voucher.pump_reference
                                                                    ? `Pump: ${voucher.pump_reference}`
                                                                    : (voucher.bank_cash_account_name ??
                                                                      '—')}
                                                            </td>
                                                            <td className="px-2 py-2">
                                                                <span className="inline-flex items-center gap-1.5">
                                                                    <WorkspaceStatusBadge
                                                                        status={
                                                                            voucher.status
                                                                        }
                                                                    />
                                                                    {voucher.is_combined ? (
                                                                        <span className="rounded bg-emerald-100 px-1.5 py-0.5 text-[11px] font-medium text-emerald-800">
                                                                            Combined
                                                                        </span>
                                                                    ) : null}
                                                                </span>
                                                            </td>
                                                            <td className="px-2 py-2 text-end tabular-nums">
                                                                {formatAmount(
                                                                    voucher.amount,
                                                                )}
                                                            </td>
                                                        </tr>
                                                    ),
                                                )}
                                            </tbody>
                                        </table>
                                    </div>
                                )}
                            </FbDetailCard>

                            {permissions.can_cancel &&
                            lorryHire.status !== 'cancelled' &&
                            cancelPreview &&
                            urls.cancel ? (
                                <FbDetailCard title="Cancel Lorry Hire">
                                    <form
                                        id="lorry-hire-cancel-form"
                                        className="space-y-4 px-4 py-3"
                                        onSubmit={(event) => {
                                            event.preventDefault();
                                            setCancelErrors([]);
                                            setCancelConfirmOpen(true);
                                        }}
                                    >
                                        <p className="text-sm text-muted-foreground">
                                            Review amounts before confirming.
                                            This action cannot be undone.
                                        </p>
                                        <dl className="grid gap-2 rounded-md border border-border bg-background p-3 text-sm sm:grid-cols-2">
                                            <PreviewField
                                                label="Transporter freight"
                                                value={formatAmount(
                                                    lorryHire.freight_total,
                                                )}
                                                tone="info"
                                            />
                                            <PreviewField
                                                label="TDS"
                                                value={formatAmount(
                                                    lorryHire.tds_amount,
                                                )}
                                                tone={toneWhenNonZero(
                                                    lorryHire.tds_amount,
                                                    'warning',
                                                )}
                                            />
                                            <PreviewField
                                                label="Net payable"
                                                value={formatAmount(
                                                    lorryHire.net_payable,
                                                )}
                                                tone="emphasis"
                                            />
                                            <PreviewField
                                                label="Paid voucher amount"
                                                tone={toneWhenNonZero(
                                                    cancelPreview.paid_voucher_amount,
                                                    'positive',
                                                )}
                                                value={formatAmount(
                                                    cancelPreview.paid_voucher_amount ??
                                                        0,
                                                )}
                                            />
                                            <PreviewField
                                                label="Pending / In Progress"
                                                value={`${formatAmount(cancelPreview.pending_voucher_amount ?? 0)} / ${formatAmount(cancelPreview.in_progress_voucher_amount ?? 0)}`}
                                            />
                                            <PreviewField
                                                label="Unpaid balance"
                                                value={formatAmount(
                                                    cancelPreview.unpaid_balance ??
                                                        cancelPreview.outstanding_amount,
                                                )}
                                            />
                                            <PreviewField
                                                label="Eligible book settlement"
                                                value={
                                                    cancelPreview.eligible_settlement_total &&
                                                    cancelPreview.eligible_settlement_total !==
                                                        '0.00'
                                                        ? formatAmount(
                                                              cancelPreview.eligible_settlement_total,
                                                          )
                                                        : 'None'
                                                }
                                            />
                                        </dl>
                                        {cancelPreview.can_settle_to_book ? (
                                            <fieldset className="space-y-2">
                                                <legend className="text-sm font-medium">
                                                    Recover eligible paid
                                                    voucher amounts to
                                                    transporter book?
                                                </legend>
                                                <label className="flex cursor-pointer items-start gap-2 text-sm">
                                                    <input
                                                        type="radio"
                                                        name="settle_outstanding"
                                                        className="mt-1"
                                                        checked={
                                                            cancelForm.data
                                                                .settle_outstanding ===
                                                            true
                                                        }
                                                        onChange={() =>
                                                            cancelForm.setData(
                                                                'settle_outstanding',
                                                                true,
                                                            )
                                                        }
                                                    />
                                                    <span>
                                                        {
                                                            cancelPreview.settle_yes_description
                                                        }
                                                    </span>
                                                </label>
                                                <label className="flex cursor-pointer items-start gap-2 text-sm">
                                                    <input
                                                        type="radio"
                                                        name="settle_outstanding"
                                                        className="mt-1"
                                                        checked={
                                                            cancelForm.data
                                                                .settle_outstanding ===
                                                            false
                                                        }
                                                        onChange={() =>
                                                            cancelForm.setData(
                                                                'settle_outstanding',
                                                                false,
                                                            )
                                                        }
                                                    />
                                                    <span>
                                                        {
                                                            cancelPreview.settle_no_description
                                                        }
                                                    </span>
                                                </label>
                                            </fieldset>
                                        ) : (
                                            <p className="text-sm text-muted-foreground">
                                                No eligible paid voucher amount
                                                is available for book
                                                settlement. Unpaid transporter
                                                liability will not be
                                                transferred.
                                            </p>
                                        )}
                                        <div className="flex flex-wrap items-end gap-2">
                                            <div className="min-w-0 flex-1">
                                                <Label htmlFor="cancel_reason">
                                                    Reason (required)
                                                </Label>
                                                <Input
                                                    id="cancel_reason"
                                                    className="mt-1"
                                                    value={
                                                        cancelForm.data.reason
                                                    }
                                                    onChange={(e) =>
                                                        cancelForm.setData(
                                                            'reason',
                                                            e.target.value,
                                                        )
                                                    }
                                                    required
                                                    maxLength={2000}
                                                />
                                            </div>
                                            <Button
                                                type="submit"
                                                variant="destructive"
                                                className="shrink-0"
                                                disabled={cancelForm.processing}
                                            >
                                                Review Cancellation
                                            </Button>
                                        </div>
                                    </form>
                                </FbDetailCard>
                            ) : null}
                        </>
                    }
                    side={
                        <>
                            <FbFinancialSummary
                                balanceDue={balanceDue}
                                cleared={cleared}
                                trAmount={formatAmount(lorryHire.freight_total)}
                                deductions={formatAmount(lorryHire.tds_amount)}
                                balance={formatAmount(
                                    lorryHire.balance_due ??
                                        lorryHire.outstanding_amount,
                                )}
                                rows={[
                                    {
                                        label: 'TR Freight',
                                        value: formatAmount(
                                            lorryHire.freight_total,
                                        ),
                                        tone: 'info',
                                    },
                                    ...(lorryHire.tds_percent
                                        ? [
                                              {
                                                  label: 'TDS Rate',
                                                  value: formatPercent(
                                                      lorryHire.tds_percent,
                                                  ),
                                                  tone: 'warning' as const,
                                              },
                                          ]
                                        : []),
                                    {
                                        label: 'TDS',
                                        value: formatAmount(
                                            lorryHire.tds_amount,
                                        ),
                                        tone: toneWhenNonZero(
                                            lorryHire.tds_amount,
                                            'warning',
                                        ),
                                    },
                                    ...(lorryHire.tds_declaration_submitted ===
                                    null
                                        ? []
                                        : [
                                              {
                                                  label: 'TDS Declaration',
                                                  value: lorryHire.tds_declaration_submitted
                                                      ? 'Submitted'
                                                      : 'Declaration Not Submitted',
                                                  tone: lorryHire.tds_declaration_submitted
                                                      ? undefined
                                                      : ('warning' as const),
                                              },
                                          ]),
                                    {
                                        label: 'Net payable',
                                        value: formatAmount(
                                            lorryHire.net_payable,
                                        ),
                                        tone: 'emphasis',
                                    },
                                    {
                                        label: 'Balance Due',
                                        value: formatAmount(
                                            lorryHire.balance_due ??
                                                lorryHire.outstanding_amount,
                                        ),
                                        tone: balanceDue
                                            ? 'warning'
                                            : cleared
                                              ? 'positive'
                                              : undefined,
                                    },
                                    {
                                        label: 'Total Voucher Amount',
                                        value: formatAmount(
                                            lorryHire.active_voucher_amount ??
                                                lorryHire.paid_voucher_amount ??
                                                0,
                                        ),
                                        tone: toneWhenNonZero(
                                            lorryHire.active_voucher_amount ??
                                                lorryHire.paid_voucher_amount,
                                            'warning',
                                        ),
                                    },
                                    {
                                        label: 'Negative Adjusted Amount',
                                        value: formatAmount(
                                            lorryHire.negative_adjusted_amount ??
                                                0,
                                        ),
                                        tone: toneWhenNonZero(
                                            lorryHire.negative_adjusted_amount,
                                            'negative',
                                        ),
                                    },
                                    {
                                        label: 'Customer freight',
                                        value: formatAmount(
                                            lorryHire.customer_freight_total,
                                        ),
                                        tone: 'info',
                                    },
                                ]}
                            />
                            <FbDetailCard title="Record Info">
                                <FbInfoGrid>
                                    <FbInfoItem
                                        label="Created"
                                        span2
                                        value={
                                            <span className="whitespace-nowrap">
                                                {lorryHire.created_at ?? '—'}
                                            </span>
                                        }
                                    />
                                    <FbInfoItem
                                        label="Hire #"
                                        span2
                                        value={lorryHire.hire_number}
                                    />
                                    <FbInfoItem
                                        label="Status"
                                        span2
                                        value={
                                            <WorkspaceStatusBadge
                                                status={lorryHire.status}
                                            />
                                        }
                                    />
                                </FbInfoGrid>
                            </FbDetailCard>
                        </>
                    }
                />

                {cancelReview ? (
                    <LorryHireCancelDialog
                        open={cancelConfirmOpen}
                        onOpenChange={setCancelConfirmOpen}
                        review={cancelReview}
                        processing={cancelForm.processing}
                        errors={cancelErrors}
                        onConfirm={submitCancel}
                    />
                ) : null}

                {permissions.can_pay &&
                urls.payment_context &&
                urls.voucher_store ? (
                    <VoucherPaymentDialog
                        open={paymentOpen}
                        onOpenChange={closePayment}
                        hireIds={[lorryHire.id]}
                        urls={{
                            payment_context: urls.payment_context,
                            voucher_store: urls.voucher_store,
                        }}
                    />
                ) : null}

                {delivery.can_mark_delivered && delivery.lorry_receipt_id ? (
                    <MarkDeliveredDialog
                        open={markDeliveredOpen}
                        onOpenChange={setMarkDeliveredOpen}
                        lorryReceiptId={delivery.lorry_receipt_id}
                        lrNumber={lorryHire.lr_number}
                        onAssignMemoPod={() => {
                            setMarkDeliveredOpen(false);
                            setMemoPodMode('deliver');
                        }}
                    />
                ) : null}

                {memoPodUrls && delivery.lorry_receipt_id ? (
                    <MemoPodDialog
                        open={memoPodMode !== null}
                        onOpenChange={(open) => {
                            if (!open) {
                                setMemoPodMode(null);
                            }
                        }}
                        lorryReceiptIds={[delivery.lorry_receipt_id]}
                        urls={memoPodUrls}
                        markDelivered={memoPodMode === 'deliver'}
                    />
                ) : null}
                <div className="mt-4">
                    <DocumentCommunicationPanel communication={communication} />
                </div>
            </FbDetailPage>
        </>
    );
}

function PreviewField({
    label,
    value,
    tone,
}: {
    label: string;
    value: string | null | undefined;
    tone?: FinancialTone;
}) {
    return (
        <div>
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className={cn('font-medium', tone && financialToneClass[tone])}>
                {value ?? '—'}
            </dd>
        </div>
    );
}
