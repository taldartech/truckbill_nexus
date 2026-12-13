import { Head } from '@inertiajs/react';
import { PrintDocumentShell } from '@/components/print/print-document-shell';
import { PrintOuterFrame } from '@/components/print/print-outer-frame';
import { PrintToolbar } from '@/components/print/print-toolbar';
import { formatAmount, formatAmountInWords } from '@/lib/display-format';
import type { PrintTemplateProps } from '@/lib/print-template';

type Props = {
    company: {
        name: string;
        gstin: string | null;
        pan?: string | null;
        registered_address?: string | null;
        mobile?: string | null;
        logo_url?: string | null;
        signature_url?: string | null;
    };
    branch: {
        name: string;
        address?: string | null;
        contact_number?: string | null;
    };
    voucher: {
        voucher_number: string;
        voucher_date: string | null;
        status: string;
        status_label?: string | null;
        payment_type: string;
        payment_type_label?: string | null;
        payment_mode: string | null;
        payment_mode_label?: string | null;
        amount: string | null;
        payee_name: string | null;
        remark: string | null;
        cash_reference?: string | null;
        pump_reference?: string | null;
        bank_cash_account_name?: string | null;
        lorry_hire?: {
            hire_number: string | null;
            lr_number: string | null;
            vehicle_registration: string | null;
            driver_name?: string | null;
            route?: string | null;
            memo_number?: string | null;
            pod_number?: string | null;
            freight_total?: string | null;
            tds_amount?: string | null;
            net_payable?: string | null;
            remaining_payable?: string | null;
            voucher_history?: Array<{
                id: string;
                voucher_number: string;
                payment_type: string;
                amount: string | null;
                status: string;
                is_current: boolean;
            }>;
        } | null;
    };
    urls?: { show?: string; pdf?: string };
    sampleBanner?: string | null;
    printTemplate?: PrintTemplateProps | null;
};

export default function VoucherPaymentPrint({
    company,
    branch,
    voucher,
    urls,
    sampleBanner,
    printTemplate,
}: Props) {
    const withMemo = printTemplate?.layout_variant === 'memo';
    const isEmerald =
        printTemplate?.template_key === 'emerald' ||
        printTemplate?.layout_variant === 'emerald';
    const amountWords = formatAmountInWords(voucher.amount);

    return (
        <PrintDocumentShell printTemplate={printTemplate}>
            <Head title={`Print ${voucher.voucher_number}`} />
            <div className="min-h-screen bg-slate-100 py-4 print:bg-white print:py-0">
                <PrintToolbar
                    backHref={urls?.show}
                    backLabel="Back to Voucher"
                    printLabel="Print Voucher"
                    templateName={printTemplate?.template_name}
                    pdfDownloadUrl={urls?.pdf}
                />

                {isEmerald ? (
                    <div
                        className="mx-auto max-w-[210mm] border border-slate-300 bg-white p-6 text-[11px] text-slate-900 shadow-sm print:border-none print:shadow-none"
                        data-testid="voucher-payment-print"
                    >
                        <div className="flex items-start justify-between border-b-2 border-[#0f6b49] bg-[#eef7f3] px-4 py-3">
                            <div className="flex items-center gap-3">
                                {company.logo_url ? (
                                    <img
                                        src={company.logo_url}
                                        alt={`${company.name} logo`}
                                        className="max-h-12 max-w-24 object-contain"
                                    />
                                ) : null}
                                <div>
                                    <div className="text-base font-bold text-[#0f6b49]">
                                        {company.name}
                                    </div>
                                    {company.registered_address ? (
                                        <div className="text-[10px] text-slate-700">
                                            {company.registered_address}
                                        </div>
                                    ) : null}
                                    <div className="text-[10px] text-slate-700">
                                        Branch: {branch.name}
                                        {branch.address
                                            ? ` · ${branch.address}`
                                            : ''}
                                    </div>
                                    <div className="text-[10px] font-semibold text-slate-800">
                                        GSTIN: {company.gstin ?? '—'}
                                        {company.pan
                                            ? ` | PAN: ${company.pan}`
                                            : ''}
                                        {branch.contact_number || company.mobile
                                            ? ` | Ph: ${branch.contact_number || company.mobile}`
                                            : ''}
                                    </div>
                                </div>
                            </div>
                            <div className="text-right">
                                <div className="text-sm font-bold text-[#0f6b49]">
                                    TRANSPORTER PAYMENT VOUCHER
                                </div>
                                <div className="text-[11px] font-semibold">
                                    No: {voucher.voucher_number}
                                </div>
                                <div className="text-[10px] text-slate-700">
                                    Date: {voucher.voucher_date ?? '—'}
                                </div>
                                <div className="text-[10px] font-bold text-[#0f6b49] uppercase">
                                    {voucher.status_label ?? voucher.status}
                                </div>
                            </div>
                        </div>

                        <div className="mt-3 grid grid-cols-3 border border-slate-300 text-[10px]">
                            <div className="border-r border-b border-slate-300 p-2">
                                <div className="font-semibold text-slate-500">
                                    PAYMENT TYPE
                                </div>
                                <div className="font-semibold">
                                    {voucher.payment_type_label ??
                                        voucher.payment_type}
                                </div>
                            </div>
                            <div className="border-r border-b border-slate-300 p-2">
                                <div className="font-semibold text-slate-500">
                                    PAYMENT MODE
                                </div>
                                <div className="font-semibold uppercase">
                                    {voucher.payment_mode_label ??
                                        voucher.payment_mode}
                                </div>
                            </div>
                            <div className="border-b border-slate-300 p-2">
                                <div className="font-semibold text-slate-500">
                                    LORRY HIRE
                                </div>
                                <div className="font-semibold">
                                    {voucher.lorry_hire?.hire_number ?? '—'}
                                </div>
                            </div>
                            <div className="border-r border-slate-300 p-2">
                                <div className="font-semibold text-slate-500">
                                    LR / ROUTE
                                </div>
                                <div>
                                    {voucher.lorry_hire?.lr_number ?? '—'}
                                    {voucher.lorry_hire?.route
                                        ? ` · ${voucher.lorry_hire.route}`
                                        : ''}
                                </div>
                            </div>
                            <div className="border-r border-slate-300 p-2">
                                <div className="font-semibold text-slate-500">
                                    MEMO / POD
                                </div>
                                <div>—</div>
                            </div>
                            <div className="p-2">
                                <div className="font-semibold text-slate-500">
                                    BANK / CASH A/C
                                </div>
                                <div>
                                    {voucher.bank_cash_account_name ?? '—'}
                                </div>
                            </div>
                        </div>

                        <div className="mt-3 border border-slate-300">
                            <div className="bg-[#eef7f3] px-2.5 py-1 text-[10px] font-bold text-[#0f6b49]">
                                PAYEE / TRANSPORTER
                            </div>
                            <div className="p-2.5 text-[10.5px]">
                                <div className="font-bold">
                                    {voucher.payee_name ?? '—'}
                                </div>
                            </div>
                        </div>

                        <div className="mt-3">
                            <div className="mb-1 text-[10px] font-bold text-[#0f6b49]">
                                VOUCHER PARTICULARS
                            </div>
                            <table className="w-full border-collapse border border-slate-300 text-[10.5px]">
                                <thead>
                                    <tr className="bg-[#0f6b49] text-white">
                                        <th className="p-1.5 text-left">
                                            Particulars
                                        </th>
                                        <th className="p-1.5 text-left">
                                            Reference
                                        </th>
                                        <th className="p-1.5 text-right">
                                            Amount
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td className="border-t border-slate-300 p-1.5">
                                            {voucher.payment_type_label ??
                                                voucher.payment_type}{' '}
                                            Payment towards{' '}
                                            {voucher.lorry_hire?.hire_number ??
                                                voucher.voucher_number}
                                        </td>
                                        <td className="border-t border-slate-300 p-1.5">
                                            {voucher.cash_reference ||
                                                voucher.pump_reference ||
                                                '—'}
                                        </td>
                                        <td className="border-t border-slate-300 p-1.5 text-right font-semibold">
                                            ₹
                                            {Number(
                                                voucher.amount || 0,
                                            ).toLocaleString('en-IN', {
                                                minimumFractionDigits: 2,
                                                maximumFractionDigits: 2,
                                            })}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div className="mt-3 grid grid-cols-12 gap-3">
                            <div className="col-span-7 border border-slate-300 bg-[#eef7f3] p-2.5 text-[10px]">
                                <div className="font-bold text-[#0f6b49]">
                                    AMOUNT IN WORDS
                                </div>
                                <div className="mt-0.5 font-semibold">
                                    {amountWords}
                                </div>
                            </div>
                            <div className="col-span-5 flex items-center justify-between border border-slate-300 p-2.5 text-[11px] font-bold">
                                <span>Voucher Amount</span>
                                <span>
                                    ₹
                                    {Number(voucher.amount || 0).toLocaleString(
                                        'en-IN',
                                        {
                                            minimumFractionDigits: 2,
                                            maximumFractionDigits: 2,
                                        },
                                    )}
                                </span>
                            </div>
                        </div>

                        <div className="mt-3 flex justify-between border border-slate-300 p-3 text-[10px]">
                            <div>
                                <div className="font-bold text-[#0f6b49]">
                                    TERMS &amp; REMARKS
                                </div>
                                <div>{voucher.remark ?? '—'}</div>
                                <div className="mt-4 text-slate-600">
                                    Receiver Signature
                                </div>
                            </div>
                            <div className="text-right">
                                <div className="font-bold text-[#0f6b49]">
                                    Authorised Signatory · {company.name}
                                </div>
                                <div className="mt-6 text-slate-600">
                                    Authorised Signatory
                                </div>
                            </div>
                        </div>
                    </div>
                ) : (
                    <PrintOuterFrame className="mx-auto max-w-[210mm] print:max-w-none">
                        <div
                            className="broker-op-print border border-black bg-white print:shadow-none"
                            data-testid="voucher-payment-print"
                        >
                            {sampleBanner ? (
                                <p className="broker-op-print__banner">
                                    {sampleBanner}
                                </p>
                            ) : null}
                            <header className="broker-op-print__header">
                                <div className="flex items-start gap-2.5">
                                    {company.logo_url ? (
                                        <img
                                            src={company.logo_url}
                                            alt={`${company.name} logo`}
                                            className="max-h-10 max-w-16 object-contain"
                                        />
                                    ) : null}
                                    <div>
                                        <h1 className="broker-op-print__title">
                                            {company.name}
                                        </h1>
                                        <p>
                                            Branch: {branch.name}
                                            {company.mobile
                                                ? ` · Mob: ${company.mobile}`
                                                : ''}
                                        </p>
                                        <p>
                                            GSTIN: {company.gstin ?? '—'}
                                            {company.pan
                                                ? ` · PAN: ${company.pan}`
                                                : ''}
                                        </p>
                                        {company.registered_address ? (
                                            <p className="text-[9px] text-slate-600">
                                                {company.registered_address}
                                            </p>
                                        ) : null}
                                    </div>
                                </div>
                                <div className="text-end">
                                    <p className="broker-op-print__title">
                                        PAYMENT VOUCHER {voucher.voucher_number}
                                    </p>
                                    <p>Date: {voucher.voucher_date ?? '—'}</p>
                                    <p>
                                        Status:{' '}
                                        {voucher.status_label ?? voucher.status}
                                    </p>
                                </div>
                            </header>

                            <table>
                                <tbody>
                                    <tr>
                                        <th>Lorry Hire / Challan</th>
                                        <td>
                                            {voucher.lorry_hire?.hire_number ??
                                                '—'}
                                        </td>
                                        <th>LR Number</th>
                                        <td>
                                            {voucher.lorry_hire?.lr_number ??
                                                '—'}
                                        </td>
                                    </tr>
                                    <tr>
                                        <th>Payee / Transporter</th>
                                        <td>{voucher.payee_name ?? '—'}</td>
                                        <th>Truck / Driver</th>
                                        <td>
                                            {voucher.lorry_hire
                                                ?.vehicle_registration ?? '—'}
                                            {voucher.lorry_hire?.driver_name
                                                ? ` · ${voucher.lorry_hire.driver_name}`
                                                : ''}
                                        </td>
                                    </tr>
                                    {voucher.lorry_hire?.route ? (
                                        <tr>
                                            <th>Route</th>
                                            <td colSpan={3}>
                                                {voucher.lorry_hire.route}
                                            </td>
                                        </tr>
                                    ) : null}
                                    <tr>
                                        <th>Payment Type</th>
                                        <td>
                                            {voucher.payment_type_label ??
                                                voucher.payment_type}
                                        </td>
                                        <th>Payment Mode</th>
                                        <td>
                                            {voucher.payment_mode_label ??
                                                voucher.payment_mode ??
                                                '—'}
                                        </td>
                                    </tr>
                                    <tr>
                                        <th>Bank / Cash Account</th>
                                        <td>
                                            {voucher.bank_cash_account_name ??
                                                '—'}
                                            {voucher.cash_reference
                                                ? ` · Ref: ${voucher.cash_reference}`
                                                : voucher.pump_reference
                                                  ? ` · Pump: ${voucher.pump_reference}`
                                                  : ''}
                                        </td>
                                        <th className="text-end">
                                            Amount Paid
                                        </th>
                                        <td className="text-end font-bold">
                                            {formatAmount(voucher.amount)}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>

                            {withMemo && voucher.lorry_hire ? (
                                <div className="mb-2 border border-purple-400 bg-purple-50/40 p-2">
                                    <p className="mb-1 text-[10px] font-bold tracking-wide text-purple-900 uppercase">
                                        Linked Memo / POD & Hire Summary
                                    </p>
                                    <table className="mb-1">
                                        <tbody>
                                            <tr>
                                                <th>Memo Number</th>
                                                <td>
                                                    {voucher.lorry_hire
                                                        .memo_number ??
                                                        'Pending'}
                                                </td>
                                                <th>POD Number</th>
                                                <td>
                                                    {voucher.lorry_hire
                                                        .pod_number ??
                                                        'Pending'}
                                                </td>
                                            </tr>
                                            <tr>
                                                <th>Hire Freight / TDS</th>
                                                <td>
                                                    {formatAmount(
                                                        voucher.lorry_hire
                                                            .freight_total,
                                                    )}{' '}
                                                    / TDS{' '}
                                                    {formatAmount(
                                                        voucher.lorry_hire
                                                            .tds_amount,
                                                    )}
                                                </td>
                                                <th>Remaining Balance</th>
                                                <td className="font-bold">
                                                    {formatAmount(
                                                        voucher.lorry_hire
                                                            .remaining_payable,
                                                    )}
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                    {voucher.lorry_hire.voucher_history &&
                                    voucher.lorry_hire.voucher_history.length >
                                        0 ? (
                                        <table className="mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Voucher No.</th>
                                                    <th>Type</th>
                                                    <th>Status</th>
                                                    <th className="text-end">
                                                        Amount
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {voucher.lorry_hire.voucher_history.map(
                                                    (row) => (
                                                        <tr key={row.id}>
                                                            <td>
                                                                {
                                                                    row.voucher_number
                                                                }
                                                                {row.is_current
                                                                    ? ' (Current)'
                                                                    : ''}
                                                            </td>
                                                            <td>
                                                                {
                                                                    row.payment_type
                                                                }
                                                            </td>
                                                            <td className="uppercase">
                                                                {row.status}
                                                            </td>
                                                            <td className="text-end">
                                                                {formatAmount(
                                                                    row.amount,
                                                                )}
                                                            </td>
                                                        </tr>
                                                    ),
                                                )}
                                            </tbody>
                                        </table>
                                    ) : null}
                                </div>
                            ) : null}

                            {amountWords ? (
                                <p className="mb-1 text-[10px]">
                                    <strong>Amount in Words:</strong>{' '}
                                    {amountWords}
                                </p>
                            ) : null}

                            {voucher.remark ? (
                                <p className="mb-2">
                                    <strong>Remark:</strong> {voucher.remark}
                                </p>
                            ) : null}

                            <div className="broker-op-print__signatures">
                                <p>Receiver&apos;s Signature</p>
                                <p>Prepared By</p>
                                <div>
                                    {company.signature_url ? (
                                        <img
                                            src={company.signature_url}
                                            alt="Authorised Signatory"
                                            className="mb-1 max-h-10 object-contain"
                                        />
                                    ) : null}
                                    <p>Authorised Signatory ({company.name})</p>
                                </div>
                            </div>
                        </div>
                    </PrintOuterFrame>
                )}
            </div>
        </PrintDocumentShell>
    );
}
