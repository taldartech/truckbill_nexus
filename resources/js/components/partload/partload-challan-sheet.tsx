import type { ReactNode } from 'react';
import { formatAmount } from '@/lib/display-format';

type Props = {
    companyName: string;
    logoUrl?: string | null;
    addressLine: string;
    documentTitle: string;
    numberLabel: string;
    documentNumber: string;
    dateLabel: string;
    vehicleNumber: string | null;
    driverName: string | null;
    fromStation: string | null;
    toStation: string | null;
    children: ReactNode;
    bookingFreight: number;
    crossingFreight: number;
    gstAmount: string | number | null;
    cartageDalaliPf: string | number | null;
    paidAmount: string | number | null;
    labourCharge: string | number | null;
    kat: string | number | null;
    homeDeliveryCharge: string | number | null;
    truckFreight: string | number | null;
    cashReceived: string | number | null;
    cashPaid: string | number | null;
    totalAmount: string | number | null;
    payByName?: string | null;
    deliveryAt?: string | null;
    remark?: string | null;
    preparedBy?: string | null;
};

export function formatChallanDate(raw: string | null | undefined): string {
    if (!raw) {
        return '—';
    }
    const [year, month, day] = raw.slice(0, 10).split('-');
    if (!year || !month || !day) {
        return raw;
    }
    const months = [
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
    const m = months[Number.parseInt(month, 10) - 1] ?? month;
    return `${day}-${m}-${year}`;
}

function moneyVal(val: string | number | null | undefined): number {
    if (val === null || val === undefined || val === '') {
        return 0;
    }
    const parsed = Number.parseFloat(String(val));
    return Number.isNaN(parsed) ? 0 : parsed;
}

function fmtMoney(val: string | number | null | undefined): string {
    if (val === null || val === undefined) {
        return '—';
    }
    return formatAmount(String(val));
}

export function PartloadChallanSheet({
    companyName,
    logoUrl,
    addressLine,
    documentTitle,
    numberLabel,
    documentNumber,
    dateLabel,
    vehicleNumber,
    driverName,
    fromStation,
    toStation,
    children,
    bookingFreight,
    crossingFreight,
    gstAmount,
    cartageDalaliPf,
    paidAmount,
    labourCharge,
    kat,
    homeDeliveryCharge,
    truckFreight,
    cashReceived,
    cashPaid,
    totalAmount,
    payByName,
    deliveryAt,
    remark,
    preparedBy,
}: Props) {
    const leftTotal = bookingFreight + crossingFreight;
    const rightTotal =
        moneyVal(labourCharge) +
        moneyVal(kat) +
        moneyVal(homeDeliveryCharge) +
        moneyVal(truckFreight);
    const netAmount = moneyVal(totalAmount);
    const drCr = netAmount >= 0 ? 'Dr' : 'Cr';

    return (
        <div className="break-inside-avoid border border-black bg-white px-1 pt-1 pb-0.5 text-black">
            <div className="border border-black bg-white p-2.5 text-[11px] leading-snug">
                <div className="mb-2 border-b-2 border-black pb-2">
                    <div className="flex items-center gap-3">
                        {logoUrl ? (
                            <img
                                src={logoUrl}
                                alt={`${companyName} logo`}
                                className="max-h-14 max-w-16 object-contain"
                            />
                        ) : null}
                        <div className="flex-1 text-center">
                            <h1 className="text-xl font-bold uppercase">
                                {companyName}
                            </h1>
                            {addressLine ? (
                                <div className="mt-0.5 text-xs font-semibold">
                                    {addressLine}
                                </div>
                            ) : null}
                            <div className="mt-1 text-xs font-bold tracking-wide uppercase">
                                {documentTitle}
                            </div>
                        </div>
                    </div>
                </div>

                <div className="mb-2 grid grid-cols-12 gap-2 text-[11px]">
                    <div className="col-span-5">
                        <div>
                            <strong>{numberLabel}:</strong> {documentNumber}
                        </div>
                        <div>
                            <strong>Date:</strong> {dateLabel}
                        </div>
                    </div>
                    <div className="col-span-4">
                        <div>
                            <strong>Truck No:</strong> {vehicleNumber || '—'}
                        </div>
                        <div>
                            <strong>Driver:</strong> {driverName || '—'}
                        </div>
                    </div>
                    <div className="col-span-3">
                        <div>
                            <strong>From:</strong> {fromStation || '—'}
                        </div>
                        <div>
                            <strong>To:</strong> {toStation || '—'}
                        </div>
                    </div>
                </div>

                {children}

                <div className="mt-2 grid grid-cols-2 border border-black text-[11px]">
                    <div className="border-r border-black p-1.5">
                        <table className="w-full">
                            <tbody>
                                <tr>
                                    <td className="py-0.5 font-bold">
                                        Total Booking Freight
                                    </td>
                                    <td className="py-0.5 text-right">
                                        {fmtMoney(bookingFreight)}
                                    </td>
                                </tr>
                                <tr>
                                    <td className="py-0.5 font-bold">
                                        Total Crossing Freight
                                    </td>
                                    <td className="py-0.5 text-right">
                                        {fmtMoney(crossingFreight)}
                                    </td>
                                </tr>
                                <tr>
                                    <td className="py-0.5 font-bold">Total</td>
                                    <td className="py-0.5 text-right font-bold">
                                        {fmtMoney(leftTotal)}
                                    </td>
                                </tr>
                                <tr>
                                    <td className="py-0.5 font-bold">
                                        GST Tax
                                    </td>
                                    <td className="py-0.5 text-right">
                                        {fmtMoney(gstAmount)}
                                    </td>
                                </tr>
                                <tr>
                                    <td className="py-0.5 font-bold">
                                        Cash Paid(Cartage/Dalali/PF)
                                    </td>
                                    <td className="py-0.5 text-right">
                                        {fmtMoney(cartageDalaliPf)}
                                    </td>
                                </tr>
                                <tr>
                                    <td className="py-0.5 font-bold">
                                        Paid Bilty
                                    </td>
                                    <td className="py-0.5 text-right">
                                        {fmtMoney(paidAmount)}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div className="p-1.5">
                        <table className="w-full">
                            <tbody>
                                <tr>
                                    <td className="py-0.5 font-bold">Labour</td>
                                    <td className="py-0.5 text-right">
                                        {fmtMoney(labourCharge)}
                                    </td>
                                </tr>
                                <tr>
                                    <td className="py-0.5 font-bold">Kat</td>
                                    <td className="py-0.5 text-right">
                                        {fmtMoney(kat)}
                                    </td>
                                </tr>
                                <tr>
                                    <td className="py-0.5 font-bold">
                                        Home Delivery
                                    </td>
                                    <td className="py-0.5 text-right">
                                        {fmtMoney(homeDeliveryCharge)}
                                    </td>
                                </tr>
                                <tr>
                                    <td className="py-0.5 font-bold">
                                        Truck Freight
                                    </td>
                                    <td className="py-0.5 text-right">
                                        {fmtMoney(truckFreight)}
                                    </td>
                                </tr>
                                <tr>
                                    <td className="py-0.5 font-bold">Total</td>
                                    <td className="py-0.5 text-right font-bold">
                                        {fmtMoney(rightTotal)}
                                    </td>
                                </tr>
                                <tr>
                                    <td className="py-0.5 font-bold">
                                        Cash Receive
                                    </td>
                                    <td className="py-0.5 text-right">
                                        {fmtMoney(cashReceived)}
                                    </td>
                                </tr>
                                <tr>
                                    <td className="py-0.5 font-bold">
                                        Cash Paid
                                    </td>
                                    <td className="py-0.5 text-right">
                                        {fmtMoney(cashPaid)}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div className="mt-2 text-[11px]">
                    <div>
                        <strong>Total Amount (Rs.) :-</strong>{' '}
                        {totalAmount !== null
                            ? payByName === undefined
                                ? fmtMoney(totalAmount)
                                : `${Math.abs(netAmount).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${drCr} To ${payByName || '—'}`
                            : '—'}
                    </div>
                    {deliveryAt !== undefined ? (
                        <div>
                            <strong>Delivery At :-</strong> {deliveryAt || '—'}
                        </div>
                    ) : null}
                    <div>
                        <strong>Remark :-</strong> {remark || '—'}
                    </div>
                </div>

                <div className="mt-10 flex justify-between gap-6 pt-4 text-[11px]">
                    <div className="min-w-[160px] border-t border-black pt-1 text-center">
                        Signature of Driver or Truck Owner
                    </div>
                    <div className="min-w-[140px] border-t border-black pt-1 text-center">
                        Loaded By
                    </div>
                    <div className="min-w-[160px] border-t border-black pt-1 text-center">
                        Prepared By: {preparedBy || '—'}
                    </div>
                </div>
            </div>
            <div className="mt-0.5 text-right text-[7px] leading-none font-bold text-slate-600">
                Digitally Managed by TruckBill (www.truckbill.in)
            </div>
        </div>
    );
}
