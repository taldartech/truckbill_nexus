import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { PrintDocumentShell } from '@/components/print/print-document-shell';
import type { PrintTemplateProps } from '@/lib/print-template';
import {
    formatAmount,
    formatKgAsMt,
    formatPercent,
} from '@/lib/display-format';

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

type LorryReceipt = {
    id: string;
    lr_number: string;
    lr_date: string | null;
    workflow_context: string;
    trip_pickup_code?: string | null;
    trip_drop_code?: string | null;
    status: string;
    from_text: string | null;
    to_text: string | null;
    from_station_name: string | null;
    to_station_name: string | null;
    consignor_name: string | null;
    consignee_name: string | null;
    billing_customer_name?: string | null;
    vehicle_registration?: string | null;
    driver_name?: string | null;
    intended_payee_type?: string | null;
    intended_payee_party_name?: string | null;
    reference_by?: string | null;
    reference_by_party_name?: string | null;
    goods_value: string | null;
    freight_total: string;
    additional_charges_total: string;
    freight_payment_term?: string | null;
    freight_payment_term_label?: string | null;
    gst_liability_by?: string | null;
    less_advance_received?: string | null;
    advance_payment_mode?: string | null;
    trip_planning?: {
        trip_type?: string | null;
        route_legs?: Array<{
            id: string;
            sequence_no: number;
            from_station_name: string | null;
            to_station_name: string | null;
            lorry_receipt_id: string | null;
            is_return_leg: boolean;
            is_empty_leg: boolean;
            goods_type_name: string | null;
            goods_description: string | null;
            actual_weight: string | null;
            charged_weight: string | null;
            freight_amount: string | null;
        }>;
        sibling_bilties?: Array<{
            id: string;
            lr_number: string;
            trip_pickup_code: string | null;
            trip_drop_code: string | null;
            from_station_name: string | null;
            to_station_name: string | null;
        }>;
    } | null;
    goods: Array<{
        id: string;
        goods_type_name?: string | null;
        goods_description: string | null;
        goods_label?: string | null;
        package_count: string | null;
        actual_weight: string | null;
        charged_weight: string | null;
        freight_rate_type: string;
        freight_rate: string;
        freight_amount: string;
    }>;
    eway_bills: Array<{
        id: string;
        ewb_number: string;
        ewb_date?: string | null;
        valid_until: string | null;
        valid_until_formatted?: string | null;
    }>;
    additional_charges: Array<{
        id: string;
        description: string;
        amount: string;
    }>;
};

type Props = {
    company: {
        name: string;
        gstin?: string | null;
        registered_address?: string | null;
        mobile?: string | null;
        logo_url?: string | null;
        signature_url?: string | null;
    };
    branch: {
        name: string;
        address?: string | null;
        gstin?: string | null;
        contact_number?: string | null;
    };
    lorryReceipt: LorryReceipt;
    copies?: PrintCopy[];
    gstSummary?: GstSummary | null;
    urls: { show: string };
    printTemplate?: PrintTemplateProps;
};

export default function LorryReceiptPrint({
    company,
    branch,
    lorryReceipt,
    copies,
    gstSummary,
    urls,
    printTemplate,
}: Props) {
    const [showFreight, setShowFreight] = useState<boolean>(() => {
        if (typeof window !== 'undefined') {
            const params = new URLSearchParams(window.location.search);
            if (params.has('with_freight')) {
                return params.get('with_freight') === '1';
            }
        }
        return lorryReceipt.workflow_context !== 'own_fleet';
    });

    const activeCopies: PrintCopy[] =
        copies && copies.length > 0
            ? copies
            : [
                  {
                      key: 'office',
                      label: 'Office Copy',
                      show_amount: true,
                      payment_stamp:
                          lorryReceipt.freight_payment_term_label?.toUpperCase() ??
                          '',
                  },
              ];
    // Each Bilty prints only the legs it bills: a Round Trip return customer never sees outward freight.
    const printedRouteLegs = (
        lorryReceipt.trip_planning?.route_legs ?? []
    ).filter(
        (leg) =>
            leg.lorry_receipt_id === lorryReceipt.id ||
            leg.lorry_receipt_id === null,
    );

    return (
        <>
            <Head title={`Print LR ${lorryReceipt.lr_number}`} />
            <PrintDocumentShell
                printTemplate={printTemplate}
                className="mx-auto max-w-4xl space-y-8 p-6 print:p-0"
            >
                <div className="flex flex-wrap items-center justify-between gap-3 print:hidden">
                    <Button asChild variant="secondary">
                        <Link href={urls.show}>Back</Link>
                    </Button>
                    <div className="flex items-center gap-2">
                        <div
                            className="inline-flex rounded-md border border-border bg-muted/40 p-0.5 text-xs"
                            role="group"
                            aria-label="Freight display on bilty"
                        >
                            <button
                                type="button"
                                onClick={() => setShowFreight(false)}
                                className={`rounded px-2.5 py-1 font-medium transition ${
                                    !showFreight
                                        ? 'bg-background text-foreground shadow-xs'
                                        : 'text-muted-foreground hover:text-foreground'
                                }`}
                            >
                                Without freight
                            </button>
                            <button
                                type="button"
                                onClick={() => setShowFreight(true)}
                                className={`rounded px-2.5 py-1 font-medium transition ${
                                    showFreight
                                        ? 'bg-background text-foreground shadow-xs'
                                        : 'text-muted-foreground hover:text-foreground'
                                }`}
                            >
                                With freight
                            </button>
                        </div>
                        <Button type="button" onClick={() => window.print()}>
                            Print
                        </Button>
                    </div>
                </div>

                {activeCopies.map((copy, copyIndex) => (
                    <article
                        key={copy.key}
                        data-copy-label={copy.label}
                        className={`space-y-6 rounded-lg border border-border bg-background p-6 print:rounded-none print:border-0 print:p-0 ${
                            copyIndex > 0 ? 'print:break-before-page' : ''
                        }`}
                    >
                        <header className="flex flex-wrap items-start justify-between gap-4 border-b border-border pb-4">
                            <div className="flex items-start gap-3">
                                {company.logo_url ? (
                                    <img
                                        src={company.logo_url}
                                        alt={`${company.name} logo`}
                                        className="max-h-14 max-w-24 object-contain"
                                    />
                                ) : null}
                                <div className="space-y-1">
                                    <p className="text-sm text-muted-foreground">
                                        {company.name} · {branch.name}
                                    </p>
                                    <h1 className="text-2xl font-semibold tracking-tight">
                                        Lorry Receipt {lorryReceipt.lr_number}
                                    </h1>
                                    <p className="text-sm text-muted-foreground">
                                        {lorryReceipt.lr_date} ·{' '}
                                        {lorryReceipt.workflow_context.replaceAll(
                                            '_',
                                            ' ',
                                        )}
                                        {lorryReceipt.trip_planning?.trip_type
                                            ? ` · ${lorryReceipt.trip_planning.trip_type.replaceAll('_', ' ')}`
                                            : ''}
                                        {lorryReceipt.trip_pickup_code &&
                                        lorryReceipt.trip_drop_code
                                            ? ` (${lorryReceipt.trip_pickup_code} → ${lorryReceipt.trip_drop_code})`
                                            : ''}{' '}
                                        · {lorryReceipt.status}
                                    </p>
                                    {branch.gstin || company.gstin ? (
                                        <p className="text-xs text-muted-foreground">
                                            GSTIN:{' '}
                                            {branch.gstin || company.gstin}
                                        </p>
                                    ) : null}
                                </div>
                            </div>
                            <div className="text-right text-xs">
                                <span className="inline-block rounded border border-border px-2 py-0.5 font-semibold tracking-wide uppercase">
                                    {copy.label}
                                </span>
                                {copy.payment_stamp ? (
                                    <p className="mt-2 text-base font-bold tracking-wider uppercase">
                                        {copy.payment_stamp}
                                    </p>
                                ) : null}
                            </div>
                        </header>

                        <section className="grid gap-3 text-sm md:grid-cols-2">
                            <p>
                                <span className="text-muted-foreground">
                                    Loading Station:
                                </span>{' '}
                                {lorryReceipt.from_station_name ||
                                    lorryReceipt.from_text ||
                                    '—'}
                            </p>
                            <p>
                                <span className="text-muted-foreground">
                                    Unloading Station:
                                </span>{' '}
                                {lorryReceipt.to_station_name ||
                                    lorryReceipt.to_text ||
                                    '—'}
                            </p>
                            <p>
                                <span className="text-muted-foreground">
                                    Consignor:
                                </span>{' '}
                                {lorryReceipt.consignor_name || '—'}
                            </p>
                            <p>
                                <span className="text-muted-foreground">
                                    Consignee:
                                </span>{' '}
                                {lorryReceipt.consignee_name || '—'}
                            </p>
                            {lorryReceipt.vehicle_registration ? (
                                <p>
                                    <span className="text-muted-foreground">
                                        Vehicle:
                                    </span>{' '}
                                    {lorryReceipt.vehicle_registration}
                                </p>
                            ) : null}
                            {lorryReceipt.driver_name ? (
                                <p>
                                    <span className="text-muted-foreground">
                                        Driver:
                                    </span>{' '}
                                    {lorryReceipt.driver_name}
                                </p>
                            ) : null}
                            {lorryReceipt.billing_customer_name ? (
                                <p>
                                    <span className="text-muted-foreground">
                                        Billing Party:
                                    </span>{' '}
                                    {lorryReceipt.billing_customer_name}
                                </p>
                            ) : null}
                            {lorryReceipt.reference_by_party_name ||
                            lorryReceipt.reference_by ? (
                                <p>
                                    <span className="text-muted-foreground">
                                        Reference By:
                                    </span>{' '}
                                    {lorryReceipt.reference_by_party_name ??
                                        lorryReceipt.reference_by}
                                </p>
                            ) : null}
                        </section>

                        <section>
                            <h2 className="mb-2 text-sm font-semibold tracking-wide text-muted-foreground uppercase">
                                Goods
                            </h2>
                            <table className="w-full text-left text-sm">
                                <thead>
                                    <tr className="border-b border-border">
                                        <th className="py-2 font-medium">
                                            Description
                                        </th>
                                        <th className="py-2 font-medium">
                                            Pkgs
                                        </th>
                                        <th className="py-2 font-medium">
                                            Weight
                                        </th>
                                        {copy.show_amount && showFreight ? (
                                            <th className="py-2 font-medium">
                                                Freight
                                            </th>
                                        ) : null}
                                    </tr>
                                </thead>
                                <tbody>
                                    {lorryReceipt.goods.map((row) => (
                                        <tr
                                            key={row.id}
                                            className="border-b border-border/60"
                                        >
                                            <td className="py-2">
                                                {row.goods_label ||
                                                    row.goods_description ||
                                                    row.goods_type_name ||
                                                    '—'}
                                            </td>
                                            <td className="py-2">
                                                {row.package_count || '—'}
                                            </td>
                                            <td className="py-2">
                                                {formatKgAsMt(
                                                    row.actual_weight,
                                                )}{' '}
                                                /{' '}
                                                {formatKgAsMt(
                                                    row.charged_weight,
                                                )}
                                            </td>
                                            {copy.show_amount && showFreight ? (
                                                <td className="py-2">
                                                    {formatAmount(
                                                        row.freight_amount,
                                                    )}
                                                </td>
                                            ) : null}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </section>

                        {printedRouteLegs.length > 0 ? (
                            <section>
                                <h2 className="mb-2 text-sm font-semibold tracking-wide text-muted-foreground uppercase">
                                    {lorryReceipt.trip_planning?.trip_type ===
                                    'round_trip'
                                        ? 'Round Trip Route Legs'
                                        : lorryReceipt.trip_planning
                                                ?.trip_type === 'multi_point'
                                          ? 'Multi-Point Route Legs'
                                          : 'Route Legs'}
                                </h2>
                                <table className="w-full text-left text-sm">
                                    <thead>
                                        <tr className="border-b border-border">
                                            <th className="py-1.5 font-medium">
                                                Leg
                                            </th>
                                            <th className="py-1.5 font-medium">
                                                Route
                                            </th>
                                            <th className="py-1.5 font-medium">
                                                Cargo / Status
                                            </th>
                                            <th className="py-1.5 font-medium">
                                                Weight
                                            </th>
                                            {copy.show_amount && showFreight ? (
                                                <th className="py-1.5 font-medium">
                                                    Freight
                                                </th>
                                            ) : null}
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {printedRouteLegs.map((leg) => (
                                            <tr
                                                key={leg.id}
                                                className="border-b border-border/60"
                                            >
                                                <td className="py-1.5">
                                                    #{leg.sequence_no}{' '}
                                                    {leg.is_empty_leg
                                                        ? 'Empty'
                                                        : leg.is_return_leg
                                                          ? 'Return'
                                                          : 'Outward'}
                                                </td>
                                                <td className="py-1.5">
                                                    {leg.from_station_name ??
                                                        '—'}{' '}
                                                    →{' '}
                                                    {leg.to_station_name ?? '—'}
                                                </td>
                                                <td className="py-1.5">
                                                    {leg.is_empty_leg
                                                        ? 'Empty deadhead'
                                                        : leg.goods_description ||
                                                          leg.goods_type_name ||
                                                          'Loaded'}
                                                </td>
                                                <td className="py-1.5">
                                                    {leg.is_empty_leg
                                                        ? '0.000 MT'
                                                        : `${formatKgAsMt(leg.actual_weight)} / ${formatKgAsMt(leg.charged_weight)}`}
                                                </td>
                                                {copy.show_amount &&
                                                showFreight ? (
                                                    <td className="py-1.5">
                                                        {formatAmount(
                                                            leg.freight_amount,
                                                        )}
                                                    </td>
                                                ) : null}
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </section>
                        ) : null}

                        {lorryReceipt.eway_bills.length > 0 ? (
                            <section className="text-sm">
                                <h2 className="mb-2 font-semibold tracking-wide text-muted-foreground uppercase">
                                    E-Way Bills
                                </h2>
                                <ul className="space-y-1">
                                    {lorryReceipt.eway_bills.map((bill) => (
                                        <li key={bill.id}>
                                            {bill.ewb_number} (valid until{' '}
                                            {bill.valid_until_formatted ||
                                                bill.valid_until ||
                                                '—'}
                                            )
                                        </li>
                                    ))}
                                </ul>
                            </section>
                        ) : null}

                        {copy.show_amount && showFreight ? (
                            <section className="grid gap-2 border-t border-border pt-4 text-sm md:grid-cols-4">
                                <p>
                                    Freight total:{' '}
                                    <strong>
                                        {formatAmount(
                                            lorryReceipt.freight_total,
                                        )}
                                    </strong>
                                </p>
                                <p>
                                    Additional charges:{' '}
                                    <strong>
                                        {formatAmount(
                                            lorryReceipt.additional_charges_total,
                                        )}
                                    </strong>
                                </p>
                                {gstSummary && !gstSummary.exempted ? (
                                    <>
                                        <p>
                                            GST (
                                            {formatPercent(
                                                gstSummary.gst_rate_percent,
                                            )}
                                            ):{' '}
                                            <strong>
                                                {formatAmount(
                                                    gstSummary.gst_amount,
                                                )}
                                            </strong>
                                        </p>
                                        <p>
                                            Grand total:{' '}
                                            <strong>
                                                {formatAmount(
                                                    gstSummary.grand_total,
                                                )}
                                            </strong>
                                        </p>
                                    </>
                                ) : (
                                    <p>
                                        Goods value:{' '}
                                        <strong>
                                            {formatAmount(
                                                lorryReceipt.goods_value,
                                            )}
                                        </strong>
                                    </p>
                                )}
                            </section>
                        ) : (
                            <section className="border-t border-border pt-4 text-sm text-muted-foreground">
                                Freight amounts hidden per branch print rule (
                                {copy.payment_stamp || 'TBB'}).
                            </section>
                        )}

                        {company.signature_url ? (
                            <footer className="flex justify-end pt-4">
                                <div className="text-right text-xs">
                                    <img
                                        src={company.signature_url}
                                        alt="Authorized signature"
                                        className="ml-auto max-h-16 object-contain"
                                    />
                                    <p className="mt-1 border-t border-border pt-1 font-medium">
                                        Authorized Signatory ({company.name})
                                    </p>
                                </div>
                            </footer>
                        ) : null}
                    </article>
                ))}
            </PrintDocumentShell>
        </>
    );
}
