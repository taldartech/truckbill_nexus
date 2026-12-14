import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, IndianRupee, Pencil } from 'lucide-react';
import { useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    CombinedPaymentDialog,
    type CombinedPaymentHistoryRow,
} from '@/components/broker/combined-payment-dialog';
import {
    FbCompactTable,
    FbDetailCard,
    FbDetailLayout,
    FbDetailPage,
    FbInfoGrid,
    FbInfoItem,
} from '@/components/fb-detail';
import { VoucherStatusDialog } from '@/components/broker/voucher-status-dialog';
import { Button } from '@/components/ui/button';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { FinancialValue } from '@/components/form-confirmation/confirmation-financials';
import { formatKgAsMt } from '@/lib/display-format';
import { formatInr } from '@/lib/money';
import { cn } from '@/lib/utils';

type MemberRow = {
    member_id: string;
    lorry_receipt: {
        id: string;
        lr_number: string | null;
        lr_date: string | null;
        status: string;
        status_label: string;
        billing_customer_name: string | null;
        consignor_name: string | null;
        consignee_name: string | null;
        from_text: string | null;
        to_text: string | null;
        external_gr_number: string | null;
        client_invoice_number: string | null;
        actual_weight_kg: string;
        charged_weight_kg: string;
        units: number;
        freight_total: string | null;
        show_url: string;
    };
    lorry_hire: {
        id: string;
        hire_number: string;
        status: string;
        net_payable: string | null;
        paid: string | null;
        reserved: string | null;
        balance: string | null;
        show_url: string;
    } | null;
    create_hire_url: string | null;
};

type Props = {
    group: {
        id: string;
        group_number: string;
        group_date: string | null;
        status: string;
        vehicle_registration: string | null;
        vehicle_owner_name: string | null;
        driver_name: string | null;
        reference: string | null;
        remarks: string | null;
        payee: {
            name: string | null;
            mobile: string | null;
            bank_name: string | null;
            bank_account_masked: string | null;
            bank_ifsc: string | null;
        };
        edit_block_reason: string | null;
        payment_block_reason: string | null;
        combined_amount: string | null;
        shortage_amount: string | null;
        damage_amount: string | null;
        members: MemberRow[];
        totals: {
            count: number;
            actual_weight_kg: string;
            charged_weight_kg: string;
            units: number;
            freight: string | null;
            net_payable: string | null;
            paid: string | null;
            reserved: string | null;
            balance: string | null;
        };
    };
    payments: CombinedPaymentHistoryRow[];
    bankCashAccounts?: Array<{ id: string; name: string }>;
    permissions: {
        can_edit: boolean;
        can_pay: boolean;
        can_change_status: boolean;
        can_view_freight: boolean;
    };
    urls: {
        index: string;
        lorry_receipts: string;
        lorry_hires: string;
        edit: string | null;
        pay_context: string;
        pay_preview: string;
        pay: string;
    };
};

type PendingTransition = {
    payment: CombinedPaymentHistoryRow;
    url: string;
    status: string;
    label: string;
};

function money(value: string | null | undefined): string {
    return value === null || value === undefined ? '—' : formatInr(value);
}

function isNegative(value: string | null | undefined): boolean {
    return value !== null && value !== undefined && Number(value) < 0;
}

function shouldOpenPayment(): boolean {
    return (
        typeof window !== 'undefined' &&
        new URLSearchParams(window.location.search).get('pay') === '1'
    );
}

export default function LinkedBiltyShow({
    group,
    payments,
    bankCashAccounts = [],
    permissions,
    urls,
}: Props) {
    const canPay =
        permissions.can_pay &&
        group.status === 'open' &&
        group.payment_block_reason === null &&
        (group.combined_amount === null || Number(group.combined_amount) > 0);
    const [payOpen, setPayOpen] = useState(() => canPay && shouldOpenPayment());
    const [transition, setTransition] = useState<PendingTransition | null>(
        null,
    );

    return (
        <>
            <Head title={`Linked bilty ${group.group_number}`} />
            <FbDetailPage title={`Linked bilty ${group.group_number}`}>
                <FbDetailLayout
                    main={
                        <>
                            <FbDetailCard
                                title="Overview"
                                badges={
                                    <WorkspaceStatusBadge
                                        status={group.status}
                                    />
                                }
                                actions={
                                    <div className="flex flex-wrap gap-2">
                                        <AppIconAction
                                            icon={ArrowLeft}
                                            label="Linked Bilties"
                                            href={urls.index}
                                            variant="outline"
                                            size="sm"
                                        />
                                        {urls.edit ? (
                                            <AppIconAction
                                                icon={Pencil}
                                                label="Edit Linked Bilty"
                                                href={urls.edit}
                                                variant="outline"
                                                size="sm"
                                            />
                                        ) : null}
                                        {canPay ? (
                                            <Button
                                                type="button"
                                                size="sm"
                                                className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                                                onClick={() => setPayOpen(true)}
                                                data-testid="linked-bilty-combined-pay"
                                            >
                                                <IndianRupee className="size-4" />
                                                Combined Payment
                                            </Button>
                                        ) : null}
                                    </div>
                                }
                            >
                                <FbInfoGrid>
                                    <FbInfoItem
                                        label="Bilty Date"
                                        value={group.group_date ?? '—'}
                                    />
                                    <FbInfoItem
                                        label="Truck Number"
                                        value={
                                            group.vehicle_registration ?? '—'
                                        }
                                        accent
                                    />
                                    <FbInfoItem
                                        label="Vehicle Owner"
                                        value={group.vehicle_owner_name ?? '—'}
                                    />
                                    <FbInfoItem
                                        label="Driver"
                                        value={group.driver_name ?? '—'}
                                    />
                                    <FbInfoItem
                                        label="Pay To"
                                        value={group.payee.name ?? '—'}
                                        sub={group.payee.mobile ?? undefined}
                                    />
                                    <FbInfoItem
                                        label="Reference By"
                                        value={group.reference ?? '—'}
                                    />
                                    {permissions.can_view_freight ? (
                                        <>
                                            <FbInfoItem
                                                label="Combined Payable"
                                                value={money(
                                                    group.combined_amount,
                                                )}
                                                accent
                                            />
                                            <FbInfoItem
                                                label="Shortage Amount"
                                                value={money(
                                                    group.shortage_amount,
                                                )}
                                            />
                                            <FbInfoItem
                                                label="Damage Amount"
                                                value={money(
                                                    group.damage_amount,
                                                )}
                                            />
                                        </>
                                    ) : null}
                                </FbInfoGrid>
                                {group.edit_block_reason ||
                                group.payment_block_reason ? (
                                    <div className="space-y-1 border-t border-[#e2e8f0] px-4 py-2 text-xs text-slate-600">
                                        {group.edit_block_reason ? (
                                            <p>
                                                Edit unavailable:{' '}
                                                {group.edit_block_reason}
                                            </p>
                                        ) : null}
                                        {group.payment_block_reason ? (
                                            <p>{group.payment_block_reason}</p>
                                        ) : null}
                                    </div>
                                ) : null}
                            </FbDetailCard>
                        </>
                    }
                    side={
                        <>
                            <FbDetailCard title="Payee Bank Details">
                                <FbInfoGrid>
                                    <FbInfoItem
                                        label="Payee"
                                        value={group.payee.name ?? '—'}
                                        full
                                    />
                                    <FbInfoItem
                                        label="Bank"
                                        value={group.payee.bank_name ?? '—'}
                                    />
                                    <FbInfoItem
                                        label="Account"
                                        value={
                                            group.payee.bank_account_masked ??
                                            '—'
                                        }
                                    />
                                    <FbInfoItem
                                        label="IFSC"
                                        value={group.payee.bank_ifsc ?? '—'}
                                    />
                                </FbInfoGrid>
                            </FbDetailCard>
                            <FbDetailCard title="Weights">
                                <FbInfoGrid>
                                    <FbInfoItem
                                        label="Units"
                                        value={String(group.totals.units)}
                                    />
                                    <FbInfoItem
                                        label="Actual (MT)"
                                        value={formatKgAsMt(
                                            group.totals.actual_weight_kg,
                                        )}
                                    />
                                    <FbInfoItem
                                        label="Charged (MT)"
                                        value={formatKgAsMt(
                                            group.totals.charged_weight_kg,
                                        )}
                                    />
                                </FbInfoGrid>
                            </FbDetailCard>
                            {group.remarks ? (
                                <FbDetailCard title="Remarks">
                                    <p className="px-4 py-3 text-sm text-slate-700">
                                        {group.remarks}
                                    </p>
                                </FbDetailCard>
                            ) : null}
                            <FbDetailCard title="Registers">
                                <div className="flex flex-col gap-1 px-4 py-3 text-sm">
                                    <Link
                                        href={urls.lorry_receipts}
                                        className="text-[#2563eb] hover:underline"
                                    >
                                        Bilty Register
                                    </Link>
                                    <Link
                                        href={urls.lorry_hires}
                                        className="text-[#2563eb] hover:underline"
                                    >
                                        Good Hires Register
                                    </Link>
                                </div>
                            </FbDetailCard>
                        </>
                    }
                />
                <div className="mt-3 space-y-3">
                    <FbCompactTable
                        title="Linked Bilties"
                        count={group.members.length}
                        headers={[
                            'Bilty No',
                            'Customer',
                            'Consignor → Consignee',
                            'Route',
                            'Charged Weight',
                            'Freight',
                            'Lorry Hire',
                            'Net Payable',
                            'Paid',
                            'Balance',
                        ]}
                        empty="No Bilties in this Linked Bilty."
                    >
                        {group.members.map((member) => (
                            <tr
                                key={member.member_id}
                                data-testid="linked-bilty-member-row"
                            >
                                <td className="px-3 py-2">
                                    <Link
                                        href={member.lorry_receipt.show_url}
                                        className="font-semibold text-[#2563eb] hover:underline"
                                    >
                                        {member.lorry_receipt.lr_number ?? '—'}
                                    </Link>
                                    <div className="text-[11px] text-slate-500">
                                        {member.lorry_receipt.status_label}
                                    </div>
                                </td>
                                <td className="px-3 py-2">
                                    {member.lorry_receipt
                                        .billing_customer_name ?? '—'}
                                </td>
                                <td className="px-3 py-2">
                                    {member.lorry_receipt.consignor_name ?? '—'}{' '}
                                    →{' '}
                                    {member.lorry_receipt.consignee_name ?? '—'}
                                </td>
                                <td className="px-3 py-2">
                                    {member.lorry_receipt.from_text ?? '—'} →{' '}
                                    {member.lorry_receipt.to_text ?? '—'}
                                </td>
                                <td className="px-3 py-2 text-end tabular-nums">
                                    {formatKgAsMt(
                                        member.lorry_receipt.charged_weight_kg,
                                    )}
                                </td>
                                <td className="px-3 py-2 text-end tabular-nums">
                                    {money(member.lorry_receipt.freight_total)}
                                </td>
                                <td className="px-3 py-2">
                                    {member.lorry_hire ? (
                                        <Link
                                            href={member.lorry_hire.show_url}
                                            className="font-semibold text-[#2563eb] hover:underline"
                                        >
                                            {member.lorry_hire.hire_number}
                                        </Link>
                                    ) : member.create_hire_url ? (
                                        <Link
                                            href={member.create_hire_url}
                                            className="text-xs font-semibold text-[#2FB36F] hover:underline"
                                        >
                                            Create Lorry Hire
                                        </Link>
                                    ) : (
                                        '—'
                                    )}
                                </td>
                                <td className="px-3 py-2 text-end tabular-nums">
                                    {money(member.lorry_hire?.net_payable)}
                                </td>
                                <td className="px-3 py-2 text-end tabular-nums">
                                    {money(member.lorry_hire?.paid)}
                                </td>
                                <td
                                    className={cn(
                                        'px-3 py-2 text-end font-semibold tabular-nums',
                                        isNegative(
                                            member.lorry_hire?.balance,
                                        ) && 'text-destructive',
                                    )}
                                >
                                    {money(member.lorry_hire?.balance)}
                                </td>
                            </tr>
                        ))}
                        <tr className="border-t-2 border-slate-200 bg-slate-50 font-semibold">
                            <td className="px-3 py-2" colSpan={4}>
                                Total ({group.totals.count} Bilties)
                            </td>
                            <td className="px-3 py-2 text-end tabular-nums">
                                {formatKgAsMt(group.totals.charged_weight_kg)}
                            </td>
                            <td className="px-3 py-2 text-end tabular-nums">
                                {money(group.totals.freight)}
                            </td>
                            <td className="px-3 py-2" />
                            <td className="px-3 py-2 text-end tabular-nums">
                                {money(group.totals.net_payable)}
                            </td>
                            <td className="px-3 py-2 text-end tabular-nums">
                                {money(group.totals.paid)}
                            </td>
                            <td
                                className={cn(
                                    'px-3 py-2 text-end tabular-nums',
                                    isNegative(group.totals.balance) &&
                                        'text-destructive',
                                )}
                            >
                                {money(group.totals.balance)}
                            </td>
                        </tr>
                    </FbCompactTable>

                    <FbCompactTable
                        title="Combined Payment History"
                        count={payments.length}
                        headers={[
                            'Date',
                            'Type / Mode',
                            'Account',
                            'Vouchers',
                            'Amount',
                            'Negative Adjusted',
                            'Status',
                            '',
                        ]}
                        empty="No Combined Payments recorded yet."
                    >
                        {payments.map((payment) => (
                            <tr
                                key={payment.id}
                                data-testid="linked-bilty-payment-row"
                            >
                                <td className="px-3 py-2 text-nowrap">
                                    {payment.payment_date ?? '—'}
                                </td>
                                <td className="px-3 py-2">
                                    {payment.payment_type}
                                    {payment.payment_mode
                                        ? ` / ${payment.payment_mode}`
                                        : ''}
                                </td>
                                <td className="px-3 py-2">
                                    {payment.account ?? '—'}
                                </td>
                                <td className="px-3 py-2">
                                    <div className="flex flex-wrap gap-x-2">
                                        {payment.vouchers.map((voucher) => (
                                            <Link
                                                key={voucher.id}
                                                href={voucher.show_url}
                                                className="text-[#2563eb] hover:underline"
                                                title={`${voucher.hire_number ?? ''} · ${money(voucher.amount)}`}
                                            >
                                                {voucher.voucher_number}
                                            </Link>
                                        ))}
                                    </div>
                                </td>
                                <td className="px-3 py-2 text-end tabular-nums">
                                    {money(payment.amount)}
                                </td>
                                <td className="px-3 py-2 text-end tabular-nums">
                                    {money(payment.offset_amount)}
                                </td>
                                <td className="px-3 py-2">
                                    {payment.status_label ?? '—'}
                                </td>
                                <td className="px-3 py-2 text-end">
                                    {payment.status_url &&
                                    payment.next_status &&
                                    payment.next_status_label ? (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            onClick={() =>
                                                setTransition({
                                                    payment,
                                                    url: payment.status_url!,
                                                    status: payment.next_status!,
                                                    label: payment.next_status_label!,
                                                })
                                            }
                                        >
                                            Mark {payment.next_status_label}
                                        </Button>
                                    ) : null}
                                </td>
                            </tr>
                        ))}
                    </FbCompactTable>
                </div>
            </FbDetailPage>

            {canPay ? (
                <CombinedPaymentDialog
                    open={payOpen}
                    onOpenChange={setPayOpen}
                    urls={{
                        pay_context: urls.pay_context,
                        pay_preview: urls.pay_preview,
                        pay: urls.pay,
                    }}
                />
            ) : null}

            {transition ? (
                <VoucherStatusDialog
                    title={`Mark Combined Payment ${transition.label}?`}
                    identification={[
                        { label: 'Linked Bilty', value: group.group_number },
                        {
                            label: 'Payment Date',
                            value: transition.payment.payment_date,
                        },
                        {
                            label: 'Payment Mode',
                            value: transition.payment.payment_mode,
                        },
                        {
                            label: 'Amount',
                            value: (
                                <FinancialValue
                                    value={transition.payment.amount}
                                    role="payment"
                                />
                            ),
                        },
                        {
                            label: 'Account',
                            value: transition.payment.account,
                        },
                    ]}
                    vouchers={transition.payment.vouchers.map((voucher) => ({
                        id: voucher.id,
                        voucherNumber: voucher.voucher_number,
                        hireNumber: voucher.hire_number,
                        biltyNumber: voucher.lr_number,
                        amount: voucher.amount,
                        statusLabel: voucher.status_label,
                    }))}
                    currentStatusLabel={transition.payment.status_label ?? '—'}
                    nextStatus={transition.status}
                    url={transition.url}
                    paymentMode={transition.payment.payment_mode_value ?? null}
                    bankCashAccountId={transition.payment.bank_cash_account_id}
                    bankCashAccounts={bankCashAccounts}
                    onClose={() => setTransition(null)}
                />
            ) : null}
        </>
    );
}
