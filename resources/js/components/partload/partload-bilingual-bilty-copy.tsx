import { goodsDescriptionWithHsn } from '@/lib/bilty-goods';
import {
    formatAmount,
    formatWeightKg,
    formatQuantity,
} from '@/lib/display-format';

type PrintCopy = {
    key: string;
    label: string;
    show_amount: boolean;
    payment_stamp: string;
};

type GstSummary = {
    gst_rate_percent: number;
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
    package_type_name?: string | null;
    package_count: string | null;
    charged_weight: string | null;
    freight_rate?: string | null;
    freight_amount: string;
};

type LorryReceipt = {
    lr_number: string;
    lr_date: string | null;
    from_station_name: string | null;
    to_station_name: string | null;
    consignor_name: string | null;
    consignor_gstin?: string | null;
    consignee_name: string | null;
    consignee_gstin?: string | null;
    private_marka?: string | null;
    reference_by?: string | null;
    gst_liability_by?: string | null;
    gst_payable_by?: {
        applicable: boolean;
        options: Array<{ key: string; label: string; ticked: boolean }>;
        display?: string;
    } | null;
    cartage_type?: string | null;
    cartage_account_name?: string | null;
    goods: GoodsRow[];
    additional_charges: Array<{
        id: string;
        description: string;
        amount: string;
    }>;
    freight_total: string;
};

type BranchItem = {
    name: string;
    address?: string | null;
    contact_number?: string | null;
};

type Company = {
    name: string;
    logo_url?: string | null;
    gstin?: string | null;
    pan?: string | null;
    registered_address?: string | null;
    city?: string | null;
    mobile?: string | null;
    signature_url?: string | null;
    branches?: BranchItem[];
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
    showInvocation?: boolean;
    showLogoWatermark?: boolean;
    showCompanyLogo?: boolean;
};

const COPY_TINT: Record<string, string> = {
    consignor: 'bg-emerald-50/90',
    consignee: 'bg-sky-50/90',
    driver: 'bg-rose-50/90',
    office: 'bg-amber-50/90',
};

function fmtDate(raw: string | null): string {
    if (!raw) return '—';
    const [y, m, d] = raw.slice(0, 10).split('-');
    return y && m && d ? `${d}-${m}-${y}` : raw;
}

export function PartloadBilingualBiltyCopy({
    copy,
    company,
    branch,
    lorryReceipt,
    showFreight,
    gstSummary,
    showInvocation = true,
    showLogoWatermark = true,
    showCompanyLogo = true,
}: Props) {
    const showAmount = copy.show_amount && showFreight;
    const tint = COPY_TINT[copy.key] ?? 'bg-sky-50/90';
    const gstin = branch.gstin || company.gstin || '';
    const branches = Array.from(
        { length: 4 },
        (_, i) => company.branches?.[i] ?? null,
    );
    const phones = [company.mobile, branch.contact_number].filter(Boolean);

    const chargeLines: Array<{ label: string; amount: string }> = showAmount
        ? [
              ...(Number.parseFloat(lorryReceipt.freight_total || '0') !== 0
                  ? [
                        {
                            label: 'Freight',
                            amount: formatAmount(lorryReceipt.freight_total),
                        },
                    ]
                  : []),
              ...lorryReceipt.additional_charges
                  .filter((c) => Number.parseFloat(c.amount || '0') !== 0)
                  .map((c) => {
                      const isCartage =
                          c.description.trim().toLowerCase() === 'cartage';
                      let label = c.description;
                      if (isCartage && lorryReceipt.cartage_type) {
                          label = `Cartage (${lorryReceipt.cartage_type}${
                              lorryReceipt.cartage_type === 'Due' &&
                              lorryReceipt.cartage_account_name
                                  ? ` · ${lorryReceipt.cartage_account_name}`
                                  : ''
                          })`;
                      }

                      return {
                          label,
                          amount: formatAmount(c.amount),
                      };
                  }),
              ...(gstSummary &&
              !gstSummary.exempted &&
              gstSummary.gst_amount !== 0
                  ? [
                        {
                            label: `GST (${gstSummary.gst_rate_percent}%)`,
                            amount: formatAmount(String(gstSummary.gst_amount)),
                        },
                    ]
                  : []),
          ]
        : [{ label: 'Total Freight', amount: '' }];

    const goodsRows = lorryReceipt.goods;
    const rowCount = Math.max(goodsRows.length, chargeLines.length, 1);
    const totalPkgs = goodsRows.reduce(
        (s, r) => s + (Number.parseInt(r.package_count || '0', 10) || 0),
        0,
    );
    const totalWt = goodsRows.reduce(
        (s, r) => s + (Number.parseFloat(r.charged_weight || '0') || 0),
        0,
    );

    return (
        <div
            className="flex h-[138mm] break-inside-avoid flex-col border border-black bg-white px-1 pt-1 pb-0.5 text-black"
            data-copy-label={copy.label}
        >
            <div
                className={`flex flex-1 flex-col border-[1.5px] border-[#1e3a8a] ${tint} p-1.5 text-[9.5px] text-[#1e3a8a] [print-color-adjust:exact]`}
            >
                {/* Top Invocation & Mobiles */}
                <div className="grid grid-cols-3 items-start text-[8px] font-semibold">
                    <span className="text-left">
                        {showInvocation ? '।। श्री गणेशाय नमः ।।' : ''}
                    </span>
                    <span className="text-center">
                        {showInvocation ? '।। ॐ श्री सतनाम साक्षी ।।' : ''}
                    </span>
                    <div className="flex flex-col items-end leading-tight">
                        {phones.map((p) => (
                            <div key={p} className="inline-flex items-baseline">
                                <span className="w-5 text-left">M.:</span>
                                <span className="font-mono">{p}</span>
                            </div>
                        ))}
                    </div>
                </div>

                {/* Logo + Maroon Company Name + H.O./B.O. */}
                <div className="mt-0.5 flex items-center gap-2 border-b border-[#1e3a8a] pb-1">
                    {showCompanyLogo && company.logo_url ? (
                        <div className="flex h-10 w-12 shrink-0 items-center justify-center">
                            <img
                                src={company.logo_url}
                                alt={company.name}
                                className="max-h-10 max-w-12 object-contain"
                            />
                        </div>
                    ) : null}
                    <div className="flex-1 text-center">
                        <div className="text-2xl leading-tight font-extrabold tracking-wide text-[#991b1b] uppercase">
                            {company.name}
                        </div>
                        <div className="mt-0.5 text-[8px] font-semibold text-[#1e3a8a]">
                            {company.registered_address
                                ? `H.O. : ${company.registered_address}`
                                : ''}
                            {company.mobile ? ` मो. ${company.mobile}` : ''}
                            {branch.address
                                ? `   B.O. : ${branch.address}`
                                : ''}
                            {branch.contact_number
                                ? ` मो. ${branch.contact_number}`
                                : ''}
                        </div>
                    </div>
                </div>

                {/* Sub-header: GSTIN/PAN (4) | Copy Label (4) | G.R. No/DATE/FROM/TO (4) */}
                <div className="mt-1 grid flex-1 grid-cols-12 grid-rows-[auto_auto_1fr] gap-1.5 text-[9px]">
                    <div className="col-span-4 flex flex-col justify-center rounded-md border border-[#1e3a8a] px-2 py-1 text-[10.5px] leading-snug font-bold text-[#991b1b]">
                        <div>GSTIN : {gstin}</div>
                        <div>PAN No. : {company.pan ?? ''}</div>
                    </div>
                    <div className="col-span-4 flex flex-col items-center justify-center p-1 text-center">
                        <div className="text-base leading-tight font-extrabold text-[#991b1b]">
                            {copy.label}
                        </div>
                        <div className="text-[9px] font-bold tracking-wide">
                            AT OWNER&apos;S RISK
                        </div>
                    </div>
                    <div className="col-span-4 row-span-2 grid grid-cols-2 overflow-hidden rounded-md border border-[#1e3a8a] text-[9.5px] font-bold">
                        <div className="flex items-center border-b border-[#1e3a8a] px-1.5 py-1">
                            G.R. No.:
                        </div>
                        <div className="flex items-center border-b border-[#1e3a8a] px-1.5 py-1 text-black">
                            {lorryReceipt.lr_number}
                        </div>
                        <div className="flex items-center border-b border-[#1e3a8a] px-1.5 py-1">
                            DATE :
                        </div>
                        <div className="flex items-center border-b border-[#1e3a8a] px-1.5 py-1 text-black">
                            {fmtDate(lorryReceipt.lr_date)}
                        </div>
                        <div className="flex items-center border-b border-[#1e3a8a] px-1.5 py-1">
                            FROM :
                        </div>
                        <div className="flex items-center border-b border-[#1e3a8a] px-1.5 py-1 text-black">
                            {lorryReceipt.from_station_name ?? '—'}
                        </div>
                        <div className="flex items-center px-1.5 py-1">
                            TO. :
                        </div>
                        <div className="flex items-center px-1.5 py-1 text-black">
                            {lorryReceipt.to_station_name ?? '—'}
                        </div>
                    </div>

                    {/* Left Sidebar (3 cols) + Consignor/Consignee (5 cols) + Goods Table (9 cols) */}
                    <div className="col-span-3 row-span-2 flex flex-col divide-y divide-[#1e3a8a] overflow-hidden rounded-md border border-[#1e3a8a] text-center text-[7.5px]">
                        <div className="flex flex-1 flex-col justify-center p-1 text-[13px] leading-tight font-bold text-[#991b1b]">
                            <div>नियमित सेवाएं</div>
                            <div>
                                डेली सर्विस{' '}
                                {company.city ||
                                    lorryReceipt.from_station_name ||
                                    ''}{' '}
                                से
                            </div>
                        </div>
                        {branches.map((b, idx) => (
                            <div
                                key={`br-${idx}`}
                                className="flex flex-1 flex-col justify-center p-1 leading-tight"
                            >
                                {b ? (
                                    <>
                                        <div className="font-bold text-[#991b1b] underline">
                                            {b.name}
                                        </div>
                                        {b.address ? (
                                            <div className="text-[7px] text-[#1e3a8a]">
                                                {b.address}
                                            </div>
                                        ) : null}
                                        {b.contact_number ? (
                                            <div className="text-[7px] font-semibold text-[#1e3a8a]">
                                                मो. {b.contact_number}
                                            </div>
                                        ) : null}
                                    </>
                                ) : null}
                            </div>
                        ))}
                        <div className="p-1 font-bold text-[#1e3a8a]">
                            GOODS CONSIGNMENT NOTE
                        </div>
                    </div>

                    {/* Consignor / Consignee (next to Left Sidebar & G.R. No.) */}
                    <div className="col-span-5 rounded-md border border-[#1e3a8a] px-2 py-1.5 text-[9.5px] leading-snug">
                        <div>
                            <strong>Consignor :</strong>{' '}
                            <span className="text-black">
                                {lorryReceipt.consignor_name ?? '—'}
                            </span>
                        </div>
                        <div>
                            <strong>GSTIN :</strong>{' '}
                            <span className="text-black">
                                {lorryReceipt.consignor_gstin ?? ''}
                            </span>
                        </div>
                        <div className="mt-0.5">
                            <strong>Consignee :</strong>{' '}
                            <span className="text-black">
                                {lorryReceipt.consignee_name ?? '—'}
                            </span>
                        </div>
                        <div>
                            <strong>GSTIN :</strong>{' '}
                            <span className="text-black">
                                {lorryReceipt.consignee_gstin ?? ''}
                            </span>
                        </div>
                    </div>

                    {/* Right Body: Goods Table + Terms & Signature */}
                    <div className="col-span-9 flex flex-1 flex-col gap-1">
                        {/* Goods & Charges Table with Watermark */}
                        <div className="relative flex-1 overflow-hidden rounded-md border border-[#1e3a8a]">
                            {showLogoWatermark && company.logo_url ? (
                                <div className="pointer-events-none absolute inset-0 flex items-center justify-center opacity-15">
                                    <img
                                        src={company.logo_url}
                                        alt=""
                                        className="max-h-24 max-w-28 object-contain"
                                    />
                                </div>
                            ) : null}
                            <table className="h-full w-full border-collapse text-[9px]">
                                <thead>
                                    <tr className="border-b border-[#1e3a8a] font-bold">
                                        <th className="w-[10%] border-r border-[#1e3a8a] px-1 py-0.5 text-center">
                                            NAGS
                                        </th>
                                        <th className="w-[34%] border-r border-[#1e3a8a] px-1 py-0.5 text-center">
                                            DESCRIPTION OF GOODS
                                            <div className="text-[7px] font-normal">
                                                (Said to Contain)
                                            </div>
                                        </th>
                                        <th className="w-[12%] border-r border-[#1e3a8a] px-1 py-0.5 text-center">
                                            WEIGHT
                                        </th>
                                        <th className="w-[10%] border-r border-[#1e3a8a] px-1 py-0.5 text-center">
                                            RATE
                                        </th>
                                        <th className="w-[18%] border-r border-[#1e3a8a] px-1 py-0.5 text-center">
                                            PARTICULAR
                                        </th>
                                        <th className="w-[16%] px-1 py-0.5 text-center">
                                            AMOUNT
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {Array.from({ length: rowCount }).map(
                                        (_, idx) => {
                                            const g = goodsRows[idx];
                                            const c = chargeLines[idx];
                                            return (
                                                <tr
                                                    key={`row-${idx}`}
                                                    className="text-black"
                                                >
                                                    <td className="border-r border-[#1e3a8a] px-1 py-0.5 text-center">
                                                        {g?.package_count
                                                            ? formatQuantity(
                                                                  g.package_count,
                                                              )
                                                            : ''}
                                                    </td>
                                                    <td className="border-r border-[#1e3a8a] px-1 py-0.5">
                                                        {g
                                                            ? `${goodsDescriptionWithHsn(
                                                                  g.goods_label ||
                                                                      g.goods_description ||
                                                                      g.goods_type_name ||
                                                                      '—',
                                                                  (
                                                                      g.goods_label ||
                                                                      ''
                                                                  ).includes(
                                                                      'HSN ',
                                                                  )
                                                                      ? ''
                                                                      : g.hsn_code,
                                                              )}${g.package_type_name ? ` (${g.package_type_name})` : ''}`
                                                            : ''}
                                                    </td>
                                                    <td className="border-r border-[#1e3a8a] px-1 py-0.5 text-center">
                                                        {g?.charged_weight
                                                            ? formatWeightKg(
                                                                  g.charged_weight,
                                                              )
                                                            : ''}
                                                    </td>
                                                    <td className="border-r border-[#1e3a8a] px-1 py-0.5 text-right">
                                                        {showAmount &&
                                                        g?.freight_rate
                                                            ? formatAmount(
                                                                  g.freight_rate,
                                                              )
                                                            : ''}
                                                    </td>
                                                    <td className="border-r border-[#1e3a8a] px-1 py-0.5">
                                                        {c?.label ?? ''}
                                                    </td>
                                                    <td className="px-1 py-0.5 text-right">
                                                        {c?.amount ?? ''}
                                                    </td>
                                                </tr>
                                            );
                                        },
                                    )}
                                    <tr className="h-full">
                                        <td className="border-r border-[#1e3a8a]" />
                                        <td className="border-r border-[#1e3a8a] px-1 pb-0.5 align-bottom text-[8.5px] font-bold">
                                            P.M.{' '}
                                            {lorryReceipt.private_marka ||
                                                lorryReceipt.reference_by ||
                                                ''}
                                        </td>
                                        <td className="border-r border-[#1e3a8a]" />
                                        <td className="border-r border-[#1e3a8a]" />
                                        <td className="border-r border-[#1e3a8a]" />
                                        <td />
                                    </tr>
                                </tbody>
                                <tfoot>
                                    <tr className="border-t border-b border-[#1e3a8a] font-bold text-black">
                                        <td className="border-r border-[#1e3a8a] px-1 py-0.5 text-center">
                                            {totalPkgs || ''}
                                        </td>
                                        <td className="border-r border-[#1e3a8a] px-1 py-0.5 text-[8px] text-[#1e3a8a]">
                                            {lorryReceipt.gst_payable_by
                                                ?.applicable
                                                ? `GST PAYABLE BY ${lorryReceipt.gst_payable_by.display ?? ''}`
                                                : lorryReceipt.gst_liability_by ||
                                                    gstSummary?.gst_liability_by
                                                  ? `GST Liability By : ${
                                                        lorryReceipt.gst_liability_by ||
                                                        gstSummary?.gst_liability_by ||
                                                        ''
                                                    }`
                                                  : ''}
                                        </td>
                                        <td className="border-r border-[#1e3a8a] px-1 py-0.5 text-center">
                                            {totalWt > 0
                                                ? formatWeightKg(
                                                      String(totalWt),
                                                  )
                                                : ''}
                                        </td>
                                        <td className="border-r border-[#1e3a8a]" />
                                        <td className="border-r border-[#1e3a8a] px-1 py-0.5 text-right text-[#1e3a8a]">
                                            Total
                                        </td>
                                        <td className="px-1 py-0.5 text-right">
                                            {showAmount
                                                ? formatAmount(
                                                      String(
                                                          gstSummary?.grand_total ??
                                                              lorryReceipt.freight_total,
                                                      ),
                                                  )
                                                : 'TBB'}
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>

                        {/* Terms & Signature */}
                        <div className="grid grid-cols-12 px-1 pt-0.5 pb-0 text-[7.5px] leading-tight">
                            <div className="col-span-8">
                                <div>
                                    1. Company is not responsible for rebooking
                                    after one month.
                                </div>
                                <div>
                                    2. Company is not responsible for leakage
                                    and breakage.
                                </div>
                                <div>
                                    3. All subject to local Jurisdiction only.
                                </div>
                                <div className="font-semibold">
                                    तेल, घी व कांच के सामान की टूट फूट व लीकेज की
                                    जिम्मेदारी हमारी नहीं होगी।
                                </div>
                            </div>
                            <div className="col-span-4 flex flex-col justify-between text-right">
                                <div className="text-[8.5px] font-bold text-[#991b1b]">
                                    वास्ते : {company.name}
                                </div>
                                <div className="mt-2.5 text-[7.5px] font-semibold">
                                    Signature of the Transport operator
                                </div>
                            </div>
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
