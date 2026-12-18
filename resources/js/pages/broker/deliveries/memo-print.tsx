import { Head } from '@inertiajs/react';
import { PrintDocumentShell } from '@/components/print/print-document-shell';
import { PrintOuterFrame } from '@/components/print/print-outer-frame';
import { PrintToolbar } from '@/components/print/print-toolbar';
import {
    formatAmount,
    formatAmountInWords,
    formatKgAsMt,
    formatQuantity,
} from '@/lib/display-format';
import type { PrintTemplateProps } from '@/lib/print-template';

type Props = {
    company: {
        name: string;
        gstin: string | null;
        pan?: string | null;
        registered_address?: string | null;
        city?: string | null;
        state?: string | null;
        pin?: string | null;
        mobile?: string | null;
        logo_url?: string | null;
        signature_url?: string | null;
    };
    branch: {
        name: string;
        address?: string | null;
        contact_number?: string | null;
    };
    memo: {
        memo_number: string | null;
        memo_date: string | null;
        delivery_date?: string | null;
        pod_number: string | null;
        remarks?: string | null;
        lr_number: string | null;
        lr_date: string | null;
        client_invoice_number?: string | null;
        customer_name: string | null;
        customer_address?: string | null;
        customer_gstin?: string | null;
        consignor_name?: string | null;
        consignee_name?: string | null;
        vehicle_registration: string | null;
        transporter_name?: string | null;
        from_station: string | null;
        to_station: string | null;
        hire_number: string | null;
        gross_freight?: string | null;
        shortage_amount?: string | null;
        damage_amount?: string | null;
        net_total?: string | null;
        goods_lines?: Array<{
            goods_label: string;
            package_count: string | number | null;
            actual_weight: string | null;
            charged_weight: string | null;
            freight_rate: string | null;
            freight_amount: string | null;
        }>;
    };
    urls?: { show?: string; pdf?: string };
    printTemplate?: PrintTemplateProps | null;
};

export default function BrokerMemoPrint({
    company,
    branch,
    memo,
    urls,
    printTemplate,
}: Props) {
    const variant = printTemplate?.layout_variant ?? null;
    const isPod = variant === 'pod';
    const isBrokerClassic = variant === 'broker_classic';
    const netWords = formatAmountInWords(memo.net_total);
    const companyAddress = [
        company.registered_address,
        company.city,
        company.state,
        company.pin,
    ]
        .filter(Boolean)
        .join(', ');

    return (
        <PrintDocumentShell printTemplate={printTemplate}>
            <Head title={`Memo ${memo.memo_number ?? ''}`} />
            <div className="min-h-screen bg-slate-100 py-4 print:bg-white print:py-0">
                <PrintToolbar
                    backHref={urls?.show}
                    backLabel="Back to Lorry Hire"
                    printLabel="Print Memo / POD"
                    templateName={printTemplate?.template_name}
                    pdfDownloadUrl={urls?.pdf}
                />

                <PrintOuterFrame className="mx-auto max-w-[210mm] print:max-w-none">
                    <div
                        className="broker-op-print border border-black bg-white print:shadow-none"
                        data-testid="memo-print"
                    >
                        {isBrokerClassic ? (
                            <div className="text-[9px] text-black">
                                <div className="border border-black">
                                    <div className="border-b border-black px-2 py-1 text-center">
                                        <h1 className="text-[15px] font-bold uppercase">
                                            {company.name}
                                        </h1>
                                        {companyAddress ? (
                                            <p className="text-[11px] font-bold">
                                                {companyAddress}
                                            </p>
                                        ) : null}
                                        <p className="text-[10px] font-bold">
                                            Phone No{' '}
                                            {company.mobile ??
                                                branch.contact_number ??
                                                '—'}
                                        </p>
                                    </div>
                                    <div className="grid grid-cols-[1.2fr_2.4fr_1fr] border-b border-black text-[10px] font-bold">
                                        <div className="border-r border-black px-2 py-1">
                                            Memo No.: {memo.memo_number ?? '—'}
                                        </div>
                                        <div className="border-r border-black px-2 py-1">
                                            {memo.customer_name ?? '—'}
                                            {memo.customer_address
                                                ? `, ${memo.customer_address}`
                                                : ''}
                                        </div>
                                        <div className="px-2 py-1 text-right">
                                            Dt: {memo.memo_date ?? '—'}
                                        </div>
                                    </div>
                                    <div className="border-b border-black px-2 py-1 text-center text-[11px] font-bold">
                                        Summary
                                    </div>
                                    <table className="w-full border-collapse text-[9px]">
                                        <thead>
                                            <tr className="bg-neutral-100">
                                                <th className="border border-black px-1 py-0.5 text-left">
                                                    Charge Type
                                                </th>
                                                <th className="border border-black px-1 py-0.5 text-right">
                                                    QTY (MT)
                                                </th>
                                                <th className="border border-black px-1 py-0.5 text-right">
                                                    Amount
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr>
                                                <td className="border border-black px-1 py-0.5">
                                                    {memo.from_station ?? '—'}-
                                                    {memo.to_station ?? '—'}
                                                </td>
                                                <td className="border border-black px-1 py-0.5 text-right">
                                                    {(memo.goods_lines ?? [])
                                                        .length > 0
                                                        ? formatKgAsMt(
                                                              (
                                                                  memo.goods_lines ??
                                                                  []
                                                              ).reduce(
                                                                  (sum, line) =>
                                                                      sum +
                                                                      Number(
                                                                          line.charged_weight ??
                                                                              0,
                                                                      ),
                                                                  0,
                                                              ),
                                                          )
                                                        : '0.00'}
                                                </td>
                                                <td className="border border-black px-1 py-0.5 text-right">
                                                    {memo.gross_freight
                                                        ? formatAmount(
                                                              memo.gross_freight,
                                                          )
                                                        : '0.00'}
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                    <table className="w-full border-collapse text-[8px]">
                                        <thead>
                                            <tr className="bg-neutral-100">
                                                {[
                                                    'Truck No',
                                                    'From Place',
                                                    'To Place',
                                                    'Consignment No',
                                                    'Date',
                                                    'Lane',
                                                    'Loading QTY(MT)',
                                                    'Unloading QTY(MT)',
                                                    'Rate',
                                                    'Damage',
                                                    'Shortage',
                                                    'Amt.',
                                                    'S.Tax',
                                                    'S.B.Cess',
                                                ].map((label) => (
                                                    <th
                                                        key={label}
                                                        className="border border-black px-0.5 py-0.5 font-bold"
                                                    >
                                                        {label}
                                                    </th>
                                                ))}
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr>
                                                <td className="border border-black px-0.5 py-0.5">
                                                    {memo.vehicle_registration ??
                                                        '—'}
                                                </td>
                                                <td className="border border-black px-0.5 py-0.5">
                                                    {memo.from_station ?? '—'}
                                                </td>
                                                <td className="border border-black px-0.5 py-0.5">
                                                    {memo.to_station ?? '—'}
                                                </td>
                                                <td className="border border-black px-0.5 py-0.5">
                                                    {memo.lr_number ?? '—'}
                                                </td>
                                                <td className="border border-black px-0.5 py-0.5">
                                                    {memo.lr_date ?? '—'}
                                                </td>
                                                <td className="border border-black px-0.5 py-0.5">
                                                    {memo.from_station ?? '—'}-
                                                    {memo.to_station ?? '—'}
                                                </td>
                                                <td className="border border-black px-0.5 py-0.5 text-right">
                                                    {(memo.goods_lines ?? [])
                                                        .length > 0
                                                        ? formatKgAsMt(
                                                              (
                                                                  memo.goods_lines ??
                                                                  []
                                                              ).reduce(
                                                                  (sum, line) =>
                                                                      sum +
                                                                      Number(
                                                                          line.charged_weight ??
                                                                              0,
                                                                      ),
                                                                  0,
                                                              ),
                                                          )
                                                        : '0.000'}
                                                </td>
                                                <td className="border border-black px-0.5 py-0.5 text-right">
                                                    {(memo.goods_lines ?? [])
                                                        .length > 0
                                                        ? formatKgAsMt(
                                                              (
                                                                  memo.goods_lines ??
                                                                  []
                                                              ).reduce(
                                                                  (sum, line) =>
                                                                      sum +
                                                                      Number(
                                                                          line.charged_weight ??
                                                                              0,
                                                                      ),
                                                                  0,
                                                              ),
                                                          )
                                                        : '0.000'}
                                                </td>
                                                <td className="border border-black px-0.5 py-0.5 text-right">
                                                    {(memo.goods_lines?.[0]
                                                        ?.freight_rate &&
                                                        formatAmount(
                                                            memo.goods_lines[0]
                                                                .freight_rate,
                                                        )) ||
                                                        '0.00'}
                                                </td>
                                                <td className="border border-black px-0.5 py-0.5 text-right">
                                                    {memo.damage_amount
                                                        ? formatAmount(
                                                              memo.damage_amount,
                                                          )
                                                        : '0.00'}
                                                </td>
                                                <td className="border border-black px-0.5 py-0.5 text-right">
                                                    {memo.shortage_amount
                                                        ? formatAmount(
                                                              memo.shortage_amount,
                                                          )
                                                        : '0.00'}
                                                </td>
                                                <td className="border border-black px-0.5 py-0.5 text-right">
                                                    {memo.gross_freight
                                                        ? formatAmount(
                                                              memo.gross_freight,
                                                          )
                                                        : '0.00'}
                                                </td>
                                                <td className="border border-black px-0.5 py-0.5 text-right">
                                                    0.00
                                                </td>
                                                <td className="border border-black px-0.5 py-0.5 text-right">
                                                    0.00
                                                </td>
                                            </tr>
                                            {[
                                                [
                                                    'Gross Total:',
                                                    memo.gross_freight,
                                                ],
                                                [
                                                    'Less :Shortage',
                                                    memo.shortage_amount,
                                                ],
                                                [
                                                    'Less: Damage',
                                                    memo.damage_amount,
                                                ],
                                                ['Net Total', memo.net_total],
                                                ['Service Tax', '0.00'],
                                                ['Swachh Bharat cess', '0.00'],
                                                [
                                                    'Total Value :',
                                                    memo.net_total,
                                                ],
                                            ].map(([label, value]) => (
                                                <tr key={String(label)}>
                                                    <td
                                                        colSpan={11}
                                                        className="border border-black px-1 py-0.5 text-right font-bold"
                                                    >
                                                        {label}
                                                    </td>
                                                    <td className="border border-black px-1 py-0.5 text-right font-bold">
                                                        {value
                                                            ? formatAmount(
                                                                  value,
                                                              )
                                                            : '0.00'}
                                                    </td>
                                                    <td
                                                        colSpan={2}
                                                        className="border border-black"
                                                    />
                                                </tr>
                                            ))}
                                            <tr>
                                                <td
                                                    colSpan={14}
                                                    className="border border-black px-1 py-0.5 font-bold"
                                                >
                                                    In Words: {netWords ?? '—'}
                                                </td>
                                            </tr>
                                            <tr>
                                                <td
                                                    colSpan={14}
                                                    className="border border-black px-1 py-0.5 text-center font-bold"
                                                >
                                                    DECLARATION
                                                </td>
                                            </tr>
                                            <tr>
                                                <td
                                                    colSpan={14}
                                                    className="border border-black px-1 py-1 text-[8px]"
                                                >
                                                    We hereby declare that we
                                                    have not availed GST credit
                                                    paid on input or capital
                                                    goods used for providing
                                                    services under GST rules
                                                    2017. GST service file under
                                                    RCM &amp; GST liabilities is
                                                    of service recipient.
                                                </td>
                                            </tr>
                                            <tr>
                                                <td
                                                    colSpan={14}
                                                    className="border border-black px-2 py-4 text-right"
                                                >
                                                    <p className="font-bold">
                                                        For {company.name}
                                                    </p>
                                                    <p className="mt-6 font-bold">
                                                        Authorised Signatory
                                                    </p>
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                                <p className="mt-1 text-right text-[7px] text-neutral-500">
                                    Digitally Managed by TruckBill
                                    (www.truckbill.in)
                                </p>
                            </div>
                        ) : (
                            <>
                                <header className="broker-op-print__header">
                                    <div className="flex items-start gap-2.5">
                                        {company.logo_url ? (
                                            <img
                                                src={company.logo_url}
                                                alt={`${company.name} logo`}
                                                className="max-h-12 max-w-20 object-contain"
                                            />
                                        ) : null}
                                        <div>
                                            <h1 className="broker-op-print__title uppercase">
                                                {company.name}
                                            </h1>
                                            {companyAddress ? (
                                                <p className="text-[9.5px]">
                                                    {companyAddress}
                                                </p>
                                            ) : null}
                                            <p>
                                                Branch: {branch.name}
                                                {company.mobile
                                                    ? ` · Phone: ${company.mobile}`
                                                    : ''}
                                            </p>
                                            <p>
                                                GSTIN: {company.gstin ?? '—'}
                                                {company.pan
                                                    ? ` · PAN: ${company.pan}`
                                                    : ''}
                                            </p>
                                        </div>
                                    </div>
                                    <div className="text-end">
                                        <p className="broker-op-print__title">
                                            {isPod
                                                ? 'PROOF OF DELIVERY & MEMO'
                                                : 'MEMO COPY'}
                                        </p>
                                        <p className="font-bold">
                                            Memo No: {memo.memo_number ?? '—'}
                                        </p>
                                        <p>Date: {memo.memo_date ?? '—'}</p>
                                        {memo.pod_number ? (
                                            <p className="font-semibold">
                                                POD No: {memo.pod_number}
                                            </p>
                                        ) : null}
                                    </div>
                                </header>

                                {isPod ? (
                                    <div className="mb-2 grid grid-cols-3 gap-2 border-2 border-cyan-700 bg-cyan-50/50 p-2 text-[10px]">
                                        <div>
                                            <span className="text-[8px] font-bold text-cyan-900 uppercase">
                                                POD Reference
                                            </span>
                                            <p className="font-bold">
                                                {memo.pod_number ?? 'Pending'}
                                            </p>
                                        </div>
                                        <div>
                                            <span className="text-[8px] font-bold text-cyan-900 uppercase">
                                                Delivery Date
                                            </span>
                                            <p className="font-bold">
                                                {memo.delivery_date ??
                                                    memo.memo_date ??
                                                    '—'}
                                            </p>
                                        </div>
                                        <div>
                                            <span className="text-[8px] font-bold text-cyan-900 uppercase">
                                                Acknowledgement
                                            </span>
                                            <p>Delivered in good condition</p>
                                        </div>
                                    </div>
                                ) : null}

                                <table>
                                    <tbody>
                                        <tr>
                                            <th>Billing Party / Customer</th>
                                            <td colSpan={3}>
                                                <strong>
                                                    {memo.customer_name ?? '—'}
                                                </strong>
                                                {memo.customer_address
                                                    ? ` · ${memo.customer_address}`
                                                    : ''}
                                                {memo.customer_gstin
                                                    ? ` · GSTIN: ${memo.customer_gstin}`
                                                    : ''}
                                            </td>
                                        </tr>
                                        <tr>
                                            <th>Consignor</th>
                                            <td>
                                                {memo.consignor_name ?? '—'}
                                            </td>
                                            <th>Consignee</th>
                                            <td>
                                                {memo.consignee_name ?? '—'}
                                            </td>
                                        </tr>
                                        <tr>
                                            <th>LR Number / Date</th>
                                            <td>
                                                {memo.lr_number ?? '—'} (
                                                {memo.lr_date ?? '—'})
                                            </td>
                                            <th>Lorry Hire / Truck</th>
                                            <td>
                                                {memo.hire_number ?? '—'} ·{' '}
                                                {memo.vehicle_registration ??
                                                    '—'}
                                            </td>
                                        </tr>
                                        <tr>
                                            <th>Route</th>
                                            <td>
                                                {memo.from_station ?? '—'} →{' '}
                                                {memo.to_station ?? '—'}
                                            </td>
                                            <th>Party Inv. / Transporter</th>
                                            <td>
                                                {memo.client_invoice_number ??
                                                    '—'}
                                                {memo.transporter_name
                                                    ? ` · ${memo.transporter_name}`
                                                    : ''}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>

                                <table>
                                    <thead>
                                        <tr>
                                            <th>Particulars / Goods</th>
                                            <th className="text-end">Pkgs</th>
                                            <th className="text-end">
                                                Actual Wt
                                            </th>
                                            <th className="text-end">
                                                Charged Wt
                                            </th>
                                            <th className="text-end">Rate</th>
                                            <th className="text-end">
                                                Freight (₹)
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {(memo.goods_lines ?? []).length ===
                                        0 ? (
                                            <tr>
                                                <td
                                                    colSpan={6}
                                                    className="text-center"
                                                >
                                                    No goods lines linked.
                                                </td>
                                            </tr>
                                        ) : (
                                            (memo.goods_lines ?? []).map(
                                                (line, index) => (
                                                    <tr
                                                        key={`${line.goods_label}-${index}`}
                                                    >
                                                        <td>
                                                            {line.goods_label}
                                                        </td>
                                                        <td className="text-end">
                                                            {line.package_count !==
                                                            null
                                                                ? formatQuantity(
                                                                      line.package_count,
                                                                  )
                                                                : '—'}
                                                        </td>
                                                        <td className="text-end">
                                                            {line.actual_weight
                                                                ? formatKgAsMt(
                                                                      line.actual_weight,
                                                                  )
                                                                : '—'}
                                                        </td>
                                                        <td className="text-end">
                                                            {line.charged_weight
                                                                ? formatKgAsMt(
                                                                      line.charged_weight,
                                                                  )
                                                                : '—'}
                                                        </td>
                                                        <td className="text-end">
                                                            {line.freight_rate
                                                                ? formatAmount(
                                                                      line.freight_rate,
                                                                  )
                                                                : '—'}
                                                        </td>
                                                        <td className="text-end">
                                                            {line.freight_amount
                                                                ? formatAmount(
                                                                      line.freight_amount,
                                                                  )
                                                                : '—'}
                                                        </td>
                                                    </tr>
                                                ),
                                            )
                                        )}
                                    </tbody>
                                </table>

                                <table>
                                    <tbody>
                                        <tr>
                                            <th>Gross Freight</th>
                                            <td className="text-end">
                                                {memo.gross_freight
                                                    ? formatAmount(
                                                          memo.gross_freight,
                                                      )
                                                    : '—'}
                                            </td>
                                            <th>Shortage Deduction</th>
                                            <td className="text-end">
                                                {memo.shortage_amount
                                                    ? formatAmount(
                                                          memo.shortage_amount,
                                                      )
                                                    : '—'}
                                            </td>
                                        </tr>
                                        <tr>
                                            <th>Damage Deduction</th>
                                            <td className="text-end">
                                                {memo.damage_amount
                                                    ? formatAmount(
                                                          memo.damage_amount,
                                                      )
                                                    : '—'}
                                            </td>
                                            <th>Net Total</th>
                                            <td className="text-end font-bold">
                                                {memo.net_total
                                                    ? formatAmount(
                                                          memo.net_total,
                                                      )
                                                    : '—'}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>

                                {netWords ? (
                                    <p className="mb-1 text-[10px]">
                                        <strong>Amount in Words:</strong>{' '}
                                        {netWords}
                                    </p>
                                ) : null}

                                {memo.remarks ? (
                                    <p className="mb-1">
                                        <strong>Remarks:</strong> {memo.remarks}
                                    </p>
                                ) : null}

                                <p className="mb-2 border border-slate-300 bg-slate-50 p-1.5 text-[9px] text-slate-700">
                                    <strong>DECLARATION:</strong> We hereby
                                    declare that we have not availed credit on
                                    inputs, input services and capital goods
                                    under the provisions of Central Goods and
                                    Services Tax Act, 2017. Goods transported
                                    under GTA RCM.
                                </p>

                                <div className="broker-op-print__signatures">
                                    <p>
                                        Consignee Receiver&apos;s Signature
                                        &amp; Seal
                                    </p>
                                    <p>Driver / Transporter</p>
                                    <div>
                                        {company.signature_url ? (
                                            <img
                                                src={company.signature_url}
                                                alt="Authorised Signatory"
                                                className="mb-1 max-h-10 object-contain"
                                            />
                                        ) : null}
                                        <p>
                                            For {company.name} · Authorised
                                            Signatory
                                        </p>
                                    </div>
                                </div>
                            </>
                        )}
                    </div>
                </PrintOuterFrame>
            </div>
        </PrintDocumentShell>
    );
}
