import {
    formatAmount,
    formatKgAsMt,
    formatQuantity,
} from '@/lib/display-format';
import { partloadCompanyAddressLine } from '@/components/partload/partload-legacy-print-chrome';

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
    goods_value: string | null;
    goods: GoodsRow[];
    eway_bills: EwayBill[];
    additional_charges: AdditionalCharge[];
    freight_total: string;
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
    return (
        row.goods_label || row.goods_description || row.goods_type_name || '—'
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

    return hasValue ? formatKgAsMt(String(totalKg)) : '—';
}

function buildChargeLines(
    lorryReceipt: LorryReceipt,
    showAmount: boolean,
    gstSummary?: GstSummary | null,
): Array<{ label: string; amount: string }> {
    if (!showAmount) {
        return [{ label: 'Total Freight', amount: '' }];
    }

    const lines: Array<{ label: string; amount: string }> = [
        { label: 'Freight', amount: formatAmount(lorryReceipt.freight_total) },
    ];

    for (const charge of lorryReceipt.additional_charges) {
        lines.push({
            label: charge.description,
            amount: formatAmount(charge.amount),
        });
    }

    if (gstSummary && !gstSummary.exempted) {
        lines.push({
            label: `GST (${gstSummary.gst_rate_percent}%)`,
            amount: formatAmount(String(gstSummary.gst_amount)),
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

    if (gstSummary && !gstSummary.exempted) {
        return formatAmount(String(gstSummary.grand_total));
    }

    const additional = lorryReceipt.additional_charges.reduce(
        (sum, row) => sum + Number.parseFloat(row.amount || '0'),
        0,
    );
    const freight = Number.parseFloat(lorryReceipt.freight_total || '0');
    const total = freight + additional;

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
    const gstin = branch.gstin || company.gstin || '';

    return (
        <div className="pl-bilty-copy" data-copy-label={copy.label}>
            <div className="pl-bi-sheet">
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
                                <td style={{ textAlign: 'right' }}>
                                    <div className="pl-bi-doc-title">
                                        Bilty / Tax Invoice
                                    </div>
                                    <div className="pl-bi-payment-box">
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
                                                        ? formatKgAsMt(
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
                                <td>
                                    <span className="pl-lbl">Invoice No:</span>{' '}
                                    {lorryReceipt.client_invoice_number ?? ''}
                                </td>
                                <td style={{ width: '45%' }}>
                                    <span className="pl-lbl">
                                        Declared Value:
                                    </span>{' '}
                                    {lorryReceipt.goods_value
                                        ? formatAmount(lorryReceipt.goods_value)
                                        : ''}
                                </td>
                            </tr>
                            <tr>
                                <td colSpan={2}>
                                    <span className="pl-lbl">Delivery At:</span>{' '}
                                    <strong>
                                        {lorryReceipt.to_text ??
                                            lorryReceipt.to_station_name ??
                                            '—'}
                                    </strong>
                                </td>
                            </tr>
                            <tr>
                                <td colSpan={2}>
                                    <span className="pl-lbl">E-Way Bill:</span>{' '}
                                    {ewayBillText(lorryReceipt.eway_bills)}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <table className="pl-print-table">
                        <tbody>
                            <tr>
                                <td style={{ width: '60%', fontSize: '10px' }}>
                                    GSTIN: {gstin}
                                </td>
                                <td
                                    className="text-right"
                                    style={{ fontWeight: 700 }}
                                >
                                    For {company.name}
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
                        <div className="pl-managed-by text-right">
                            Digitally managed by TruckBill (www.truckbill.in)
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
