import {
    formatAmount,
    formatWeightKg,
    formatQuantity,
} from '@/lib/display-format';
import { GstPayableByTicks } from '@/components/bilty/gst-payable-by-ticks';
import { partloadCompanyAddressLine } from '@/components/partload/partload-legacy-print-chrome';
import { goodsDescriptionWithHsn } from '@/lib/bilty-goods';

type PrintCopy = {
    key: string;
    label: string;
    show_amount: boolean;
    payment_stamp: string;
};

type GstSummary = {
    gst_rate_percent: number;
    gst_exemption_limit: number;
    exempted: boolean;
    gst_amount: number;
    grand_total: number;
    gst_liability_by: string | null;
};

type GoodsRow = {
    id: string;
    goods_label?: string | null;
    goods_description: string | null;
    goods_type_name?: string | null;
    hsn_code?: string | null;
    package_count: string | null;
    actual_weight: string | null;
    charged_weight: string | null;
    freight_amount: string;
};

type AdditionalCharge = {
    id: string;
    description: string;
    amount: string;
};

type EwayBill = {
    id: string;
    ewb_number: string;
    valid_until: string | null;
    valid_until_formatted?: string | null;
};

type LorryReceipt = {
    lr_number: string;
    lr_date: string | null;
    from_station_name: string | null;
    to_station_name: string | null;
    to_text: string | null;
    consignor_name: string | null;
    consignor_gstin?: string | null;
    consignor_contact_number?: string | null;
    consignee_name: string | null;
    consignee_gstin?: string | null;
    consignee_contact_number?: string | null;
    client_invoice_number?: string | null;
    seal_number?: string | null;
    private_marka?: string | null;
    goods_value: string | null;
    goods: GoodsRow[];
    gst_payable_by?: {
        applicable: boolean;
        options: Array<{ key: string; label: string; ticked: boolean }>;
    } | null;
    eway_bills: EwayBill[];
    additional_charges: AdditionalCharge[];
    freight_total: string;
    less_advance_received?: string | null;
};

type Company = {
    name: string;
    logo_url?: string | null;
    gstin?: string | null;
    registered_address?: string | null;
    mobile?: string | null;
    signature_url?: string | null;
};

type Branch = {
    name: string;
    address?: string | null;
    contact_number?: string | null;
    gstin?: string | null;
};

type Props = {
    copy: PrintCopy;
    company: Company;
    branch: Branch;
    lorryReceipt: LorryReceipt;
    showFreight: boolean;
    gstSummary?: GstSummary | null;
};

function formatLegacyBiltyDate(lrDate: string | null): string {
    if (!lrDate) {
        return '—';
    }
    const [year, month, day] = lrDate.slice(0, 10).split('-');
    if (!year || !month || !day) {
        return lrDate;
    }
    const monthNames = [
        'Jan',
        'Feb',
        'Mar',
        'Apr',
        'May',
        'Jun',
        'Jul',
        'Aug',
        'Sep',
        'Oct',
        'Nov',
        'Dec',
    ];
    const monthLabel = monthNames[Number.parseInt(month, 10) - 1] ?? month;

    return `${day}-${monthLabel}-${year}`;
}

function goodsDescription(row: GoodsRow): string {
    const description =
        row.goods_label || row.goods_description || row.goods_type_name || '—';

    return goodsDescriptionWithHsn(
        description,
        description.includes('HSN ') ? '' : row.hsn_code,
    );
}

function sumPackages(goods: GoodsRow[]): string {
    let total = 0;
    let hasValue = false;
    for (const row of goods) {
        const parsed = Number.parseInt(String(row.package_count ?? ''), 10);
        if (!Number.isNaN(parsed)) {
            total += parsed;
            hasValue = true;
        }
    }

    return hasValue ? String(total) : '—';
}

function sumWeightDisplay(goods: GoodsRow[]): string {
    let totalKg = 0;
    let hasValue = false;
    for (const row of goods) {
        const charged = Number.parseFloat(String(row.charged_weight ?? ''));
        if (!Number.isNaN(charged)) {
            totalKg += charged;
            hasValue = true;
        }
    }

    return hasValue ? formatWeightKg(String(totalKg)) : '—';
}

function buildChargeLines(
    lorryReceipt: LorryReceipt,
    showAmount: boolean,
    gstSummary?: GstSummary | null,
): Array<{ label: string; amount: string }> {
    if (!showAmount) {
        return [{ label: 'Total Freight', amount: '' }];
    }

    const lines: Array<{ label: string; amount: string }> = [];
    const freight = Number.parseFloat(lorryReceipt.freight_total || '0');
    if (freight !== 0) {
        lines.push({
            label: 'Total Freight',
            amount: formatAmount(lorryReceipt.freight_total),
        });
    }

    for (const charge of lorryReceipt.additional_charges) {
        if (Number.parseFloat(charge.amount || '0') !== 0) {
            lines.push({
                label: charge.description,
                amount: formatAmount(charge.amount),
            });
        }
    }

    if (gstSummary && !gstSummary.exempted && gstSummary.gst_amount !== 0) {
        lines.push({
            label: `GST (${gstSummary.gst_rate_percent}%)`,
            amount: formatAmount(String(gstSummary.gst_amount)),
        });
    }

    const lessAdvance = Number.parseFloat(
        lorryReceipt.less_advance_received || '0',
    );
    if (lessAdvance !== 0) {
        lines.push({
            label: 'Less Advance Received',
            amount: formatAmount(String(lessAdvance)),
        });
    }

    return lines;
}

function netAmount(
    lorryReceipt: LorryReceipt,
    showAmount: boolean,
    gstSummary?: GstSummary | null,
): string {
    if (!showAmount) {
        return '';
    }

    const additional = lorryReceipt.additional_charges.reduce(
        (sum, row) => sum + Number.parseFloat(row.amount || '0'),
        0,
    );
    const freight = Number.parseFloat(lorryReceipt.freight_total || '0');
    const chargesTotal = freight + additional;
    const gstInTotal =
        gstSummary &&
        !gstSummary.exempted &&
        gstSummary.gst_liability_by === 'Transporter'
            ? gstSummary.gst_amount
            : 0;
    const lessAdvance = Number.parseFloat(
        lorryReceipt.less_advance_received || '0',
    );
    const total =
        Math.round((chargesTotal + gstInTotal - lessAdvance) * 100) / 100;

    return formatAmount(String(total));
}

function ewayBillText(ewayBills: EwayBill[]): string {
    if (ewayBills.length === 0) {
        return '';
    }

    return ewayBills
        .map((eway) => {
            const valid =
                eway.valid_until_formatted || eway.valid_until || null;
            return valid ? `${eway.ewb_number} (${valid})` : eway.ewb_number;
        })
        .join(', ');
}

export function LegacyPartloadBiltyCopy({
    copy,
    company,
    branch,
    lorryReceipt,
    showFreight,
    gstSummary,
}: Props) {
    const showAmount = copy.show_amount && showFreight;
    const paymentStamp = showAmount ? copy.payment_stamp || 'TBB' : 'TBB';
    const showRotatedStamp = !showAmount && Boolean(copy.payment_stamp);
    const chargeLines = buildChargeLines(lorryReceipt, showAmount, gstSummary);
    const rowCount = Math.max(lorryReceipt.goods.length, chargeLines.length, 1);

    return (
        <div
            className="pl-bilty-copy flex flex-col border border-black bg-white p-1"
            data-copy-label={copy.label}
        >
            <div className="pl-bi-sheet min-h-0 flex-1">
                <div className="pl-bi-fixed-top">
                    <table className="pl-print-table pl-bi-header">
                        <tbody>
                            <tr>
                                {company.logo_url ? (
                                    <td className="pl-bi-logo">
                                        <img
                                            src={company.logo_url}
                                            alt={`${company.name} logo`}
                                        />
                                    </td>
                                ) : null}
                                <td>
                                    <div className="pl-company-name">
                                        {company.name}
                                    </div>
                                    <div className="pl-company-meta">
                                        {partloadCompanyAddressLine(
                                            company,
                                            branch,
                                        )}
                                    </div>
                                </td>
                                <td
                                    style={{
                                        textAlign: 'right',
                                        paddingRight: 0,
                                    }}
                                >
                                    <div className="pl-bi-doc-title">
                                        Bilty / Tax Invoice
                                    </div>
                                    <div
                                        className="pl-bi-payment-box"
                                        style={{
                                            marginLeft: 'auto',
                                            marginRight: 0,
                                        }}
                                    >
                                        {paymentStamp}
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>

                    <table className="pl-print-table pl-bi-meta">
                        <tbody>
                            <tr>
                                <td style={{ width: '40%' }}>
                                    <div>
                                        <span className="pl-lbl">
                                            Consignor:
                                        </span>{' '}
                                        <span className="pl-bi-party-name">
                                            {lorryReceipt.consignor_name ?? '—'}
                                        </span>
                                    </div>
                                    <div>
                                        <span className="pl-lbl">GST:</span>{' '}
                                        {lorryReceipt.consignor_gstin ?? ''}
                                        {lorryReceipt.consignor_contact_number ? (
                                            <>
                                                {' '}
                                                <span className="pl-lbl">
                                                    Mob:
                                                </span>{' '}
                                                {
                                                    lorryReceipt.consignor_contact_number
                                                }
                                            </>
                                        ) : null}
                                    </div>
                                    <div>
                                        <span className="pl-lbl">
                                            From Station:
                                        </span>{' '}
                                        {lorryReceipt.from_station_name ?? '—'}
                                    </div>
                                </td>
                                <td style={{ width: '40%' }}>
                                    <div>
                                        <span className="pl-lbl">
                                            Consignee:
                                        </span>{' '}
                                        <span className="pl-bi-party-name">
                                            {lorryReceipt.consignee_name ?? '—'}
                                        </span>
                                    </div>
                                    <div>
                                        <span className="pl-lbl">GST:</span>{' '}
                                        {lorryReceipt.consignee_gstin ?? ''}
                                        {lorryReceipt.consignee_contact_number ? (
                                            <>
                                                {' '}
                                                <span className="pl-lbl">
                                                    Mob:
                                                </span>{' '}
                                                {
                                                    lorryReceipt.consignee_contact_number
                                                }
                                            </>
                                        ) : null}
                                    </div>
                                    <div>
                                        <span className="pl-lbl">
                                            To Station:
                                        </span>{' '}
                                        <strong>
                                            {lorryReceipt.to_station_name ??
                                                '—'}
                                        </strong>
                                    </div>
                                </td>
                                <td style={{ width: '20%' }}>
                                    <div>
                                        <span className="pl-lbl">
                                            Bilty No:
                                        </span>{' '}
                                        <strong
                                            style={{
                                                fontSize: '16px',
                                            }}
                                        >
                                            {lorryReceipt.lr_number}
                                        </strong>
                                    </div>
                                    <div>
                                        <span className="pl-lbl">Date:</span>{' '}
                                        {formatLegacyBiltyDate(
                                            lorryReceipt.lr_date,
                                        )}
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div className="pl-bi-body">
                    <div className="pl-bi-grid-wrap">
                        {showRotatedStamp ? (
                            <div className="pl-bi-stamp">
                                <span>{copy.payment_stamp}</span>
                            </div>
                        ) : null}
                        <table className="pl-print-table pl-bi-grid">
                            <thead>
                                <tr>
                                    <th style={{ width: '40%' }}>
                                        Item Description
                                    </th>
                                    <th style={{ width: '10.5%' }}>Packages</th>
                                    <th style={{ width: '10.5%' }}>Weight</th>
                                    <th style={{ width: '26%' }}>Charges</th>
                                    <th style={{ width: '13%' }}>Amount</th>
                                </tr>
                            </thead>
                            <tbody>
                                {Array.from({ length: rowCount }).map(
                                    (_, index) => {
                                        const goods = lorryReceipt.goods[index];
                                        const charge = chargeLines[index];
                                        const showRow =
                                            showAmount || index === 0;
                                        if (!showRow) {
                                            return null;
                                        }

                                        return (
                                            <tr key={`row-${index}`}>
                                                <td>
                                                    {goods
                                                        ? goodsDescription(
                                                              goods,
                                                          )
                                                        : ''}
                                                </td>
                                                <td className="text-center">
                                                    {goods?.package_count
                                                        ? formatQuantity(
                                                              goods.package_count,
                                                          )
                                                        : ''}
                                                </td>
                                                <td className="text-center">
                                                    {goods?.charged_weight
                                                        ? formatWeightKg(
                                                              goods.charged_weight,
                                                          )
                                                        : ''}
                                                </td>
                                                <td>{charge?.label ?? ''}</td>
                                                <td className="text-right">
                                                    {charge?.amount ?? ''}
                                                </td>
                                            </tr>
                                        );
                                    },
                                )}
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td className="text-right">Total</td>
                                    <td className="text-center">
                                        {sumPackages(lorryReceipt.goods)}
                                    </td>
                                    <td className="text-center">
                                        {sumWeightDisplay(lorryReceipt.goods)}
                                    </td>
                                    <td className="text-right">Net Amount</td>
                                    <td className="text-right">
                                        {netAmount(
                                            lorryReceipt,
                                            showAmount,
                                            gstSummary,
                                        )}
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>

                <div className="pl-bi-fixed-bottom">
                    <table className="pl-print-table">
                        <tbody>
                            <tr>
                                <td style={{ width: '55%' }}>
                                    <span className="pl-lbl">
                                        Private Marka:
                                    </span>{' '}
                                    {lorryReceipt.private_marka ?? ''}
                                </td>
                                <td style={{ width: '22.5%' }}>
                                    <span className="pl-lbl">Invoice No:</span>{' '}
                                    {lorryReceipt.client_invoice_number ?? ''}
                                </td>
                                <td style={{ width: '22.5%' }}>
                                    <span className="pl-lbl">
                                        Declared Value:
                                    </span>{' '}
                                    {lorryReceipt.goods_value
                                        ? formatAmount(lorryReceipt.goods_value)
                                        : ''}
                                </td>
                            </tr>
                            <tr>
                                <td style={{ width: '40%' }}>
                                    <span className="pl-lbl">Delivery At:</span>{' '}
                                    <strong>
                                        {lorryReceipt.to_text ??
                                            lorryReceipt.to_station_name ??
                                            '—'}
                                    </strong>
                                </td>
                                <td colSpan={2}>
                                    <span className="pl-lbl">E-Way Bill:</span>{' '}
                                    {ewayBillText(lorryReceipt.eway_bills)}
                                </td>
                            </tr>
                            {lorryReceipt.seal_number ? (
                                <tr>
                                    <td colSpan={3}>
                                        <span className="pl-lbl">
                                            Seal Number:
                                        </span>{' '}
                                        {lorryReceipt.seal_number}
                                    </td>
                                </tr>
                            ) : null}
                            {lorryReceipt.gst_payable_by?.applicable ? (
                                <tr>
                                    <td colSpan={3}>
                                        <GstPayableByTicks
                                            applicable
                                            options={
                                                lorryReceipt.gst_payable_by
                                                    .options
                                            }
                                        />
                                    </td>
                                </tr>
                            ) : null}
                        </tbody>
                    </table>
                    <table className="pl-print-table">
                        <tbody>
                            <tr>
                                <td
                                    style={{
                                        width: '60%',
                                        fontSize: '8.5px',
                                        lineHeight: 1.35,
                                    }}
                                >
                                    <div>
                                        1. Goods are transported at the
                                        owner&apos;s risk, unless otherwise
                                        agreed in writing.
                                    </div>
                                    <div>
                                        2. The transporter shall not be
                                        responsible for any loss, damage,
                                        shortage, leakage, breakage, or delay
                                        caused by circumstances beyond its
                                        control.
                                    </div>
                                    <div>
                                        3. The consignor is responsible for the
                                        correct description, quantity, weight,
                                        value, packing, and documentation of the
                                        goods.
                                    </div>
                                    <div>
                                        4. Any applicable GST, freight,
                                        loading/unloading, detention, cartage,
                                        or other charges shall be payable as
                                        mentioned in the bilty.
                                    </div>
                                    <div>
                                        5. Delivery will be made against proper
                                        identification/authorization and subject
                                        to applicable transport documents.
                                    </div>
                                    <div>
                                        6. Any claim regarding shortage or
                                        damage must be reported to the
                                        transporter at the time of delivery.
                                    </div>
                                    <div>
                                        7. Disputes, if any, shall be subject to
                                        the jurisdiction of the
                                        transporter&apos;s registered office.
                                    </div>
                                    <div>
                                        8. This bilty is subject to the terms
                                        and conditions of the transporter.
                                    </div>
                                </td>
                                <td
                                    className="text-right"
                                    style={{
                                        fontWeight: 700,
                                        verticalAlign: 'bottom',
                                    }}
                                >
                                    <div style={{ marginTop: '24px' }}>
                                        For : {company.name}
                                    </div>
                                    {company.signature_url ? (
                                        <img
                                            src={company.signature_url}
                                            alt="Authorized signature"
                                            style={{
                                                display: 'block',
                                                marginLeft: 'auto',
                                                maxHeight: '40px',
                                                maxWidth: '90px',
                                            }}
                                        />
                                    ) : null}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <div className="pl-bi-footer-row">
                        <div className="pl-copy-label text-left">
                            {copy.label}
                        </div>
                    </div>
                </div>
            </div>
            <div className="mt-0.5 text-right text-[7px] leading-none font-bold text-slate-600">
                Digitally Managed by TruckBill (www.truckbill.in)
            </div>
        </div>
    );
}
