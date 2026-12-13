import { Head, Link } from '@inertiajs/react';
import { AppIconAction } from '@/components/app-icon-action';
import { DocumentCommunicationPanel } from '@/components/communications/document-communication-panel';
import type { DocumentCommunicationSummary } from '@/components/communications/types';
import {
    VoucherStatusDialog,
    voucherStatusLabel,
} from '@/components/broker/voucher-status-dialog';
import {
    FbCompactTable,
    FbDetailCard,
    FbDetailLayout,
    FbDetailPage,
    FbFinancialSummary,
    FbInfoGrid,
    FbInfoItem,
} from '@/components/fb-detail';
import { toneWhenNonZero } from '@/lib/financial-tone';
import {
    ArrowLeft,
    Eye,
    FileSearch,
    FileText,
    Pencil,
    Printer,
} from 'lucide-react';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { Button } from '@/components/ui/button';
import { useState } from 'react';
import { DisplayDate } from '@/components/display-date';
import { FinancialValue } from '@/components/form-confirmation/confirmation-financials';
import { formatAmount, formatPercent } from '@/lib/display-format';

type Props = {
    voucher: {
        id: string;
        voucher_number: string;
        status: string;
        status_label?: string | null;
        payment_mode: string | null;
        payment_mode_label?: string | null;
        payment_type: string;
        payment_type_label?: string | null;
        amount: string | null;
        voucher_date: string | null;
        bank_cash_account_id?: string | null;
        bank_cash_account_name: string | null;
        cash_reference: string | null;
        pump_reference: string | null;
        remark: string | null;
        payee_name: string | null;
        created_at: string | null;
        lorry_hire: {
            id: string;
            hire_number: string;
            lr_number: string | null;
            transporter_name: string | null;
            vehicle_registration: string | null;
            freight_total: string | null;
            tds_amount: string | null;
            tds_percent: string | null;
            net_payable: string | null;
            outstanding_amount: string | null;
            balance_due?: string | null;
            negative_adjusted_amount?: string | null;
            remaining_payable?: string | null;
            active_voucher_amount?: string | null;
            reserved_voucher_amount?: string | null;
            paid_amount: string | null;
            adjustments: Array<{
                type: string;
                amount: string | null;
                reason: string | null;
            }>;
            voucher_history: Array<{
                id: string;
                voucher_number: string;
                payment_type: string;
                amount: string | null;
                status: string;
                is_current: boolean;
                urls: { show: string };
            }>;
            paid_voucher_amount?: string | null;
            in_progress_voucher_amount?: string | null;
        } | null;
    };
    permissions: { can_status: boolean; can_edit?: boolean };
    nextStatus: string | null;
    bankCashAccounts?: Array<{ id: string; name: string }>;
    urls: {
        index: string;
        edit?: string | null;
        lorry_hire_show: string;
        status: string;
        print?: string | null;
        lr_show?: string | null;
        audit_history?: string | null;
    };
    communication?: DocumentCommunicationSummary | null;
};

export default function VoucherShow({
    voucher,
    permissions,
    nextStatus,
    bankCashAccounts = [],
    urls,
    communication = null,
}: Props) {
    const [statusOpen, setStatusOpen] = useState(false);
    const hire = voucher.lorry_hire;
    const outstandingNumber = Number(hire?.outstanding_amount ?? NaN);
    const balanceDue =
        Number.isFinite(outstandingNumber) && outstandingNumber > 0;
    const cleared =
        Number.isFinite(outstandingNumber) && outstandingNumber <= 0;

    return (
        <>
            <Head title={`Voucher ${voucher.voucher_number}`} />
            <FbDetailPage title={`Voucher ${voucher.voucher_number}`}>
                <FbDetailLayout
                    main={
                        <>
                            <FbDetailCard
                                title={`Voucher Payment (${voucher.voucher_number})`}
                                badges={
                                    <WorkspaceStatusBadge
                                        status={voucher.status}
                                    />
                                }
                                actions={
                                    <>
                                        <AppIconAction
                                            icon={ArrowLeft}
                                            label="Back"
                                            href={urls.index}
                                            variant="outline"
                                            size="sm"
                                        />
                                        <Button
                                            asChild
                                            variant="outline"
                                            size="sm"
                                        >
                                            <Link href={urls.index}>
                                                Back to List
                                            </Link>
                                        </Button>
                                        {permissions.can_edit && urls.edit ? (
                                            <AppIconAction
                                                icon={Pencil}
                                                label="Edit voucher"
                                                href={urls.edit}
                                                variant="warning"
                                                size="sm"
                                            />
                                        ) : null}
                                        {hire ? (
                                            <AppIconAction
                                                icon={Eye}
                                                label={`Open hire ${hire.hire_number}`}
                                                href={urls.lorry_hire_show}
                                                variant="info"
                                                size="sm"
                                            />
                                        ) : null}
                                        {urls.lr_show ? (
                                            <AppIconAction
                                                icon={FileText}
                                                label="Open bilty"
                                                href={urls.lr_show}
                                                variant="secondary"
                                                size="sm"
                                            />
                                        ) : null}
                                        {urls.print ? (
                                            <AppIconAction
                                                icon={Printer}
                                                label="Print voucher"
                                                href={urls.print}
                                                variant="secondary"
                                                size="sm"
                                            />
                                        ) : null}
                                        {urls.audit_history ? (
                                            <AppIconAction
                                                icon={FileSearch}
                                                label="View Audit History"
                                                href={urls.audit_history}
                                                variant="secondary"
                                                size="sm"
                                            />
                                        ) : null}
                                    </>
                                }
                            >
                                <FbInfoGrid>
                                    <FbInfoItem
                                        label="Amount"
                                        value={formatAmount(voucher.amount)}
                                        accent
                                    />
                                    <FbInfoItem
                                        label="Payment type"
                                        value={
                                            voucher.payment_type_label ??
                                            voucher.payment_type
                                        }
                                    />
                                    <FbInfoItem
                                        label="Payment mode"
                                        value={
                                            voucher.payment_mode_label ??
                                            voucher.payment_mode
                                        }
                                    />
                                    <FbInfoItem
                                        label="Date"
                                        value={
                                            <DisplayDate
                                                value={
                                                    voucher.voucher_date ??
                                                    voucher.created_at
                                                }
                                            />
                                        }
                                    />
                                    <FbInfoItem
                                        label="Payee"
                                        value={voucher.payee_name}
                                    />
                                    <FbInfoItem
                                        label="Account / reference"
                                        value={
                                            voucher.bank_cash_account_name ??
                                            voucher.cash_reference ??
                                            voucher.pump_reference
                                        }
                                    />
                                    {voucher.remark ? (
                                        <FbInfoItem
                                            label="Remark"
                                            value={voucher.remark}
                                            full
                                        />
                                    ) : null}
                                </FbInfoGrid>
                            </FbDetailCard>

                            {hire ? (
                                <FbDetailCard title="Lorry Hire context">
                                    <FbInfoGrid>
                                        <FbInfoItem
                                            label="Hire #"
                                            value={hire.hire_number}
                                            accent
                                        />
                                        <FbInfoItem
                                            label="LR"
                                            value={hire.lr_number}
                                        />
                                        <FbInfoItem
                                            label="Transporter"
                                            value={hire.transporter_name}
                                        />
                                        <FbInfoItem
                                            label="Truck"
                                            value={hire.vehicle_registration}
                                        />
                                        <FbInfoItem
                                            label="TR Freight"
                                            value={formatAmount(
                                                hire.freight_total,
                                            )}
                                        />
                                        <FbInfoItem
                                            label="TDS"
                                            value={
                                                hire.tds_percent
                                                    ? `${formatAmount(hire.tds_amount)} (${formatPercent(hire.tds_percent)})`
                                                    : formatAmount(
                                                          hire.tds_amount,
                                                      )
                                            }
                                        />
                                        <FbInfoItem
                                            label="Net payable"
                                            value={formatAmount(
                                                hire.net_payable,
                                            )}
                                        />
                                        <FbInfoItem
                                            label="Total Voucher Amount"
                                            value={formatAmount(
                                                hire.active_voucher_amount ??
                                                    hire.paid_voucher_amount ??
                                                    hire.paid_amount,
                                            )}
                                        />
                                        <FbInfoItem
                                            label="Balance Due"
                                            value={formatAmount(
                                                hire.balance_due ??
                                                    hire.remaining_payable ??
                                                    hire.outstanding_amount,
                                            )}
                                            accent
                                        />
                                        <FbInfoItem
                                            label="Negative Adjusted Amount"
                                            value={formatAmount(
                                                hire.negative_adjusted_amount ??
                                                    '0.00',
                                            )}
                                        />
                                    </FbInfoGrid>
                                </FbDetailCard>
                            ) : null}

                            {hire && hire.adjustments.length > 0 ? (
                                <FbCompactTable
                                    title="Adjustments"
                                    count={hire.adjustments.length}
                                    headers={['Type', 'Amount', 'Reason']}
                                    empty="No adjustments."
                                >
                                    {hire.adjustments.map((row, index) => (
                                        <tr key={`${row.type}-${index}`}>
                                            <td className="px-3 py-2">
                                                {row.type.replaceAll('_', ' ')}
                                            </td>
                                            <td className="px-3 py-2">
                                                {formatAmount(row.amount)}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.reason ?? '—'}
                                            </td>
                                        </tr>
                                    ))}
                                </FbCompactTable>
                            ) : null}

                            {hire && hire.voucher_history.length > 0 ? (
                                <FbCompactTable
                                    title="Voucher history on this hire"
                                    count={hire.voucher_history.length}
                                    headers={[
                                        'Voucher',
                                        'Type',
                                        'Amount',
                                        'Status',
                                    ]}
                                    empty="No voucher history."
                                >
                                    {hire.voucher_history.map((row) => (
                                        <tr
                                            key={row.id}
                                            className={
                                                row.is_current
                                                    ? 'bg-emerald-50/60'
                                                    : undefined
                                            }
                                        >
                                            <td className="px-3 py-2 font-medium">
                                                <Link
                                                    href={row.urls.show}
                                                    className="text-[#0f766e] hover:underline"
                                                >
                                                    {row.voucher_number}
                                                </Link>
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.payment_type}
                                            </td>
                                            <td className="px-3 py-2">
                                                {formatAmount(row.amount)}
                                            </td>
                                            <td className="px-3 py-2">
                                                <WorkspaceStatusBadge
                                                    status={row.status}
                                                />
                                            </td>
                                        </tr>
                                    ))}
                                </FbCompactTable>
                            ) : null}

                            {permissions.can_status && nextStatus ? (
                                <FbDetailCard title="Status action">
                                    <div className="flex flex-wrap items-center gap-3 px-4 py-3">
                                        <Button
                                            type="button"
                                            onClick={() => setStatusOpen(true)}
                                            className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                                        >
                                            Mark as{' '}
                                            {voucherStatusLabel(nextStatus)}
                                        </Button>
                                    </div>
                                </FbDetailCard>
                            ) : null}
                        </>
                    }
                    side={
                        <>
                            <FbFinancialSummary
                                balanceDue={balanceDue}
                                cleared={cleared}
                                trAmount={formatAmount(hire?.freight_total)}
                                deductions={formatAmount(hire?.tds_amount)}
                                balance={formatAmount(hire?.outstanding_amount)}
                                rows={[
                                    {
                                        label: 'Voucher amount',
                                        value: formatAmount(voucher.amount),
                                        tone: 'emphasis',
                                    },
                                    {
                                        label: 'TR Freight',
                                        value: formatAmount(
                                            hire?.freight_total,
                                        ),
                                        tone: 'info',
                                    },
                                    {
                                        label: 'TDS',
                                        value: formatAmount(hire?.tds_amount),
                                        tone: toneWhenNonZero(
                                            hire?.tds_amount,
                                            'warning',
                                        ),
                                    },
                                    {
                                        label: 'Net payable',
                                        value: formatAmount(hire?.net_payable),
                                        tone: 'emphasis',
                                    },
                                    {
                                        label: 'Outstanding',
                                        value: formatAmount(
                                            hire?.outstanding_amount,
                                        ),
                                        tone: toneWhenNonZero(
                                            hire?.outstanding_amount,
                                            'warning',
                                        ),
                                    },
                                ]}
                            />
                            <FbDetailCard title="Record Info">
                                <FbInfoGrid>
                                    <FbInfoItem
                                        label="Voucher #"
                                        value={voucher.voucher_number}
                                    />
                                    <FbInfoItem
                                        label="Status"
                                        value={voucher.status}
                                    />
                                    <FbInfoItem
                                        label="Created"
                                        value={voucher.created_at}
                                    />
                                </FbInfoGrid>
                            </FbDetailCard>
                        </>
                    }
                />
                <div className="mt-4">
                    <DocumentCommunicationPanel communication={communication} />
                </div>
            </FbDetailPage>
            {statusOpen && nextStatus ? (
                <VoucherStatusDialog
                    title={`Mark Voucher ${voucher.voucher_number} ${voucherStatusLabel(nextStatus)}?`}
                    identification={[
                        { label: 'Voucher No.', value: voucher.voucher_number },
                        { label: 'Lorry Hire No.', value: hire?.hire_number },
                        { label: 'Bilty No.', value: hire?.lr_number },
                        { label: 'Payee', value: voucher.payee_name },
                        {
                            label: 'Payment Mode',
                            value:
                                voucher.payment_mode_label ??
                                voucher.payment_mode,
                        },
                        {
                            label: 'Amount',
                            value: (
                                <FinancialValue
                                    value={voucher.amount}
                                    role="payment"
                                />
                            ),
                        },
                    ]}
                    currentStatusLabel={
                        voucher.status_label ??
                        voucherStatusLabel(voucher.status)
                    }
                    nextStatus={nextStatus}
                    url={urls.status}
                    paymentMode={voucher.payment_mode}
                    bankCashAccountId={voucher.bank_cash_account_id}
                    bankCashAccounts={bankCashAccounts}
                    onClose={() => setStatusOpen(false)}
                />
            ) : null}
        </>
    );
}
